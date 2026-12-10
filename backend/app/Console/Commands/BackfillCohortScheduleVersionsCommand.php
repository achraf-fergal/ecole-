<?php

namespace App\Console\Commands;

use App\Models\Center;
use App\Models\Cohort;
use App\Models\CohortScheduleVersion;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BackfillCohortScheduleVersionsCommand extends Command
{
    protected $signature = 'cohort-schedules:backfill-versions {--dry-run : Compute counts without modifying the database} {--center= : Optional center slug}';

    protected $description = 'Backfill baseline cohort_schedule_versions and UUID slot_keys for existing cohort_schedules without modifying row IDs';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $centerSlug = $this->option('center');

        $centerQuery = Center::query()->orderBy('id');
        if (is_string($centerSlug) && $centerSlug !== '') {
            $centerQuery->where('slug', $centerSlug);
        }

        $centersById = $centerQuery->get()->keyBy('id');
        if ($centersById->isEmpty()) {
            $this->info('No matching centers found.');

            return self::SUCCESS;
        }

        $stats = [
            'cohorts_scanned' => 0,
            'cohorts_skipped_empty' => 0,
            'cohorts_already_backfilled' => 0,
            'versions_created' => 0,
            'schedules_updated' => 0,
            'draft_versions' => 0,
            'published_versions' => 0,
            'audit_superseded_versions' => 0,
        ];

        Cohort::query()
            ->whereIn('center_id', $centersById->keys()->all())
            ->orderBy('id')
            ->chunkById(100, function ($cohorts) use ($centersById, $dryRun, &$stats): void {
                foreach ($cohorts as $cohort) {
                    $stats['cohorts_scanned']++;

                    $schedules = DB::table('cohort_schedules')
                        ->where('center_id', $cohort->center_id)
                        ->where('cohort_id', $cohort->id)
                        ->orderBy('id')
                        ->get(['id', 'schedule_version_id', 'slot_key']);

                    if ($schedules->isEmpty()) {
                        $stats['cohorts_skipped_empty']++;

                        continue;
                    }

                    $needsUpdate = $schedules->contains(
                        fn ($row): bool => $row->schedule_version_id === null || $row->slot_key === null
                    );

                    if (! $needsUpdate) {
                        $stats['cohorts_already_backfilled']++;

                        continue;
                    }

                    $center = $centersById->get($cohort->center_id);
                    $versionSpec = $this->resolveBaselineVersionSpec($cohort, $center);

                    $existingBaseline = DB::table('cohort_schedule_versions')
                        ->where('center_id', $cohort->center_id)
                        ->where('cohort_id', $cohort->id)
                        ->where('version_number', 1)
                        ->first(['id', 'status']);

                    if ($dryRun) {
                        if (! $existingBaseline) {
                            $stats['versions_created']++;
                            $this->incrementVersionBucket($stats, $versionSpec['status']);
                        }
                        $stats['schedules_updated'] += $schedules->filter(
                            fn ($row): bool => $row->schedule_version_id === null || $row->slot_key === null
                        )->count();

                        continue;
                    }

                    DB::transaction(function () use ($cohort, $schedules, $versionSpec, $existingBaseline, &$stats): void {
                        $versionId = $existingBaseline?->id;

                        if ($versionId === null) {
                            $versionId = DB::table('cohort_schedule_versions')->insertGetId($versionSpec + [
                                'center_id' => $cohort->center_id,
                                'cohort_id' => $cohort->id,
                                'version_number' => 1,
                                'is_baseline_backfill' => true,
                                'created_at' => now(),
                                'updated_at' => now(),
                            ]);

                            $stats['versions_created']++;
                            $this->incrementVersionBucket($stats, $versionSpec['status']);
                        }

                        foreach ($schedules as $row) {
                            if ($row->schedule_version_id !== null && $row->slot_key !== null) {
                                continue;
                            }

                            DB::table('cohort_schedules')
                                ->where('id', $row->id)
                                ->where('center_id', $cohort->center_id)
                                ->update([
                                    'schedule_version_id' => $row->schedule_version_id ?? $versionId,
                                    'slot_key' => $row->slot_key ?? (string) Str::uuid(),
                                ]);

                            $stats['schedules_updated']++;
                        }
                    });
                }
            });

        $modeLabel = $dryRun ? 'DRY RUN' : 'APPLIED';
        $this->info("[{$modeLabel}] Cohort schedule version backfill summary:");
        foreach ($stats as $key => $value) {
            $this->line("  {$key}: {$value}");
        }

        return self::SUCCESS;
    }

    /** @return array<string, mixed> */
    private function resolveBaselineVersionSpec(Cohort $cohort, ?Center $center): array
    {
        if ($cohort->status === Cohort::STATUS_DRAFT) {
            return [
                'status' => CohortScheduleVersion::STATUS_DRAFT,
                'effective_from_date' => null,
                'effective_until_date' => null,
                'published_effective_at_utc' => null,
                'superseded_at_utc' => null,
                'published_at' => null,
            ];
        }

        $timezone = $center?->timezone ?: 'Africa/Casablanca';
        $anchorUtc = ($cohort->starts_at ?? $cohort->created_at ?? now())->copy()->setTimezone('UTC');
        $effectiveFromDate = $anchorUtc->copy()->setTimezone($timezone)->toDateString();

        $effectiveUntilDate = null;
        if ($cohort->ends_at !== null) {
            $candidateUntil = $cohort->ends_at->copy()->setTimezone($timezone)->toDateString();
            if ($candidateUntil > $effectiveFromDate) {
                $effectiveUntilDate = $candidateUntil;
            }
        }

        if (in_array($cohort->status, [Cohort::STATUS_COMPLETED, Cohort::STATUS_CANCELLED], true)) {
            $supersededAt = ($cohort->ends_at ?? $cohort->updated_at ?? now())->copy()->setTimezone('UTC');

            return [
                'status' => CohortScheduleVersion::STATUS_SUPERSEDED,
                'effective_from_date' => $effectiveFromDate,
                'effective_until_date' => $effectiveUntilDate,
                'published_effective_at_utc' => $anchorUtc,
                'superseded_at_utc' => $supersededAt,
                'published_at' => ($cohort->updated_at ?? $cohort->created_at ?? Carbon::now('UTC'))->copy()->setTimezone('UTC'),
            ];
        }

        return [
            'status' => CohortScheduleVersion::STATUS_PUBLISHED,
            'effective_from_date' => $effectiveFromDate,
            'effective_until_date' => $effectiveUntilDate,
            'published_effective_at_utc' => $anchorUtc,
            'superseded_at_utc' => null,
            'published_at' => ($cohort->updated_at ?? $cohort->created_at ?? Carbon::now('UTC'))->copy()->setTimezone('UTC'),
        ];
    }

    /** @param array<string, int> $stats */
    private function incrementVersionBucket(array &$stats, string $status): void
    {
        if ($status === CohortScheduleVersion::STATUS_DRAFT) {
            $stats['draft_versions']++;
        } elseif ($status === CohortScheduleVersion::STATUS_PUBLISHED) {
            $stats['published_versions']++;
        } elseif ($status === CohortScheduleVersion::STATUS_SUPERSEDED) {
            $stats['audit_superseded_versions']++;
        }
    }
}
