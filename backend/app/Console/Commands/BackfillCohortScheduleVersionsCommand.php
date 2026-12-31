<?php

namespace App\Console\Commands;

use App\Models\Center;
use App\Models\Cohort;
use App\Models\CohortScheduleVersion;
use DateTimeZone;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class BackfillCohortScheduleVersionsCommand extends Command
{
    protected $signature = 'cohort-schedules:backfill-versions
        {--dry-run : Compute counts without modifying the database}
        {--center= : Optional center slug}
        {--cutover-at= : Fixed UTC ISO-8601 cutover instant for repeatable/interrupted runs}';

    protected $description = 'Backfill baseline cohort_schedule_versions and UUID slot_keys for existing cohort_schedules without modifying row IDs';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $centerSlug = $this->option('center');
        $cutoverOption = trim((string) $this->option('cutover-at'));

        if ($cutoverOption === '') {
            $this->error(
                'The --cutover-at option is required. Reuse the exact same UTC instant for dry-run, apply and retries.'
            );

            return self::FAILURE;
        }

        try {
            $cutoverUtc = Carbon::parse($cutoverOption, 'UTC')
                ->setTimezone('UTC');
        } catch (\Throwable $exception) {
            $this->error('Invalid --cutover-at UTC value.');

            return self::FAILURE;
        }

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
            'terminal_audit_baselines' => 0,
        ];

        Cohort::query()
            ->whereIn('center_id', $centersById->keys()->all())
            ->orderBy('id')
            ->chunkById(100, function ($cohorts) use ($centersById, $cutoverUtc, $dryRun, &$stats): void {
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
                    $versionSpec = $this->resolveBaselineVersionSpec($cohort, $center, $cutoverUtc);

                    $existingBaseline = DB::table('cohort_schedule_versions')
                        ->where('center_id', $cohort->center_id)
                        ->where('cohort_id', $cohort->id)
                        ->where('version_number', 1)
                        ->first(['id', 'status']);

                    if ($dryRun) {
                        if (! $existingBaseline) {
                            $stats['versions_created']++;
                            $this->incrementVersionBucket($stats, $cohort->status, $versionSpec['status']);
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
                                'lock_version' => 1,
                                'is_baseline_backfill' => true,
                                'created_at' => now(),
                                'updated_at' => now(),
                            ]);

                            $stats['versions_created']++;
                            $this->incrementVersionBucket($stats, $cohort->status, $versionSpec['status']);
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
        $this->info("[{$modeLabel}] Cutover UTC: {$cutoverUtc->format('Y-m-d H:i:s.u')}");
        foreach ($stats as $key => $value) {
            $this->line("  {$key}: {$value}");
        }

        return self::SUCCESS;
    }

    /** @return array<string, mixed> */
    private function resolveBaselineVersionSpec(Cohort $cohort, ?Center $center, Carbon $cutoverUtc): array
    {
        $timezone = $this->resolveValidatedTimezone($center);

        if ($cohort->starts_at !== null && $cohort->ends_at !== null && $cohort->ends_at->lt($cohort->starts_at)) {
            throw new RuntimeException("Cohort {$cohort->id} has ends_at earlier than starts_at.");
        }

        if ($cohort->status === Cohort::STATUS_DRAFT) {
            return [
                'status' => CohortScheduleVersion::STATUS_DRAFT,
                'timezone_snapshot' => $timezone,
                'effective_from_date' => null,
                'effective_until_date' => null,
                'effective_from_at_utc' => null,
                'effective_until_at_utc' => null,
                'published_at' => null,
            ];
        }

        // Terminal cohorts retain an audit baseline at cutover, excluded from operational/public resolution.
        if (in_array($cohort->status, [Cohort::STATUS_COMPLETED, Cohort::STATUS_CANCELLED], true)) {
            return [
                'status' => CohortScheduleVersion::STATUS_PUBLISHED,
                'timezone_snapshot' => $timezone,
                'effective_from_date' => $cutoverUtc->copy()->setTimezone($timezone)->toDateString(),
                'effective_until_date' => null,
                'effective_from_at_utc' => $cutoverUtc->format('Y-m-d H:i:s.u'),
                'effective_until_at_utc' => null,
                'published_at' => $cutoverUtc->format('Y-m-d H:i:s'),
            ];
        }

        // For open/in_progress cohorts: anchor = max(cutover UTC, future starts_at UTC).
        $anchorUtc = $cutoverUtc->copy();
        if ($cohort->starts_at !== null) {
            $startsAtUtc = $cohort->starts_at->copy()->setTimezone('UTC');
            if ($startsAtUtc->gt($cutoverUtc)) {
                $anchorUtc = $startsAtUtc;
            }
        }

        $effectiveFromDate = $anchorUtc->copy()->setTimezone($timezone)->toDateString();
        $effectiveUntilDate = null;
        $effectiveUntilAtUtc = null;

        if ($cohort->ends_at !== null) {
            $endsAtUtc = $cohort->ends_at->copy()->setTimezone('UTC');
            if ($endsAtUtc->lessThanOrEqualTo($anchorUtc)) {
                throw new RuntimeException("Cohort {$cohort->id} has no valid active interval.");
            }
            $effectiveUntilAtUtc = $endsAtUtc->format('Y-m-d H:i:s.u');
            $candidateUntil = $endsAtUtc->copy()->setTimezone($timezone)->toDateString();
            if ($candidateUntil > $effectiveFromDate) {
                $effectiveUntilDate = $candidateUntil;
            }
        }

        return [
            'status' => CohortScheduleVersion::STATUS_PUBLISHED,
            'timezone_snapshot' => $timezone,
            'effective_from_date' => $effectiveFromDate,
            'effective_until_date' => $effectiveUntilDate,
            'effective_from_at_utc' => $anchorUtc->format('Y-m-d H:i:s.u'),
            'effective_until_at_utc' => $effectiveUntilAtUtc,
            'published_at' => $cutoverUtc->format('Y-m-d H:i:s'),
        ];
    }

    private function resolveValidatedTimezone(?Center $center): string
    {
        $raw = $center?->timezone;
        if (! is_string($raw) || trim($raw) === '') {
            throw new RuntimeException("Center {$center?->id} is missing its timezone.");
        }

        $timezone = trim($raw);
        if (! in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            throw new RuntimeException("Center {$center?->id} has invalid IANA timezone '{$timezone}'.");
        }

        return $timezone;
    }

    /** @param array<string, int> $stats */
    private function incrementVersionBucket(array &$stats, string $cohortStatus, string $versionStatus): void
    {
        if ($versionStatus === CohortScheduleVersion::STATUS_DRAFT) {
            $stats['draft_versions']++;
        } elseif (in_array($cohortStatus, [Cohort::STATUS_COMPLETED, Cohort::STATUS_CANCELLED], true)) {
            $stats['terminal_audit_baselines']++;
        } elseif ($versionStatus === CohortScheduleVersion::STATUS_PUBLISHED) {
            $stats['published_versions']++;
        }
    }
}
