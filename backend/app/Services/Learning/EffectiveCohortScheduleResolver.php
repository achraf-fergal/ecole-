<?php

namespace App\Services\Learning;

use App\Models\Center;
use App\Models\Cohort;
use App\Models\CohortSchedule;
use App\Models\CohortScheduleVersion;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class EffectiveCohortScheduleResolver
{
    /**
     * Resolve the single effective published schedule version for a cohort at a captured UTC instant.
     */
    public function resolveCurrent(
        Center $center,
        Cohort $cohort,
        ?CarbonInterface $atUtc = null,
    ): ?CohortScheduleVersion {
        if ((int) $cohort->center_id !== (int) $center->id) {
            return null;
        }

        if ($this->isTerminalCohort($cohort)) {
            return null;
        }

        $instantUtc = $this->normalizeUtc($atUtc);

        if (! $this->isInstantWithinCohortBounds($cohort, $instantUtc)) {
            return null;
        }

        $instantKey = $instantUtc->format('Y-m-d H:i:s.u');

        return CohortScheduleVersion::query()
            ->where('center_id', $center->id)
            ->where('cohort_id', $cohort->id)
            ->where('status', CohortScheduleVersion::STATUS_PUBLISHED)
            ->where('effective_from_at_utc', '<=', $instantKey)
            ->where(function ($query) use ($instantKey): void {
                $query->whereNull('effective_until_at_utc')
                    ->orWhere('effective_until_at_utc', '>', $instantKey);
            })
            ->orderByDesc('effective_from_at_utc')
            ->orderByDesc('version_number')
            ->orderByDesc('id')
            ->with(['schedules'])
            ->first();
    }

    /**
     * Resolve future published schedule versions (starting strictly after the captured UTC instant)
     * whose effective range intersects the cohort's active bounds.
     *
     * @return Collection<int, CohortScheduleVersion>
     */
    public function resolveUpcoming(
        Center $center,
        Cohort $cohort,
        ?CarbonInterface $atUtc = null,
    ): Collection {
        if ((int) $cohort->center_id !== (int) $center->id) {
            return collect();
        }

        if ($this->isTerminalCohort($cohort)) {
            return collect();
        }

        $instantUtc = $this->normalizeUtc($atUtc);

        if ($cohort->ends_at !== null && $instantUtc->greaterThanOrEqualTo($cohort->ends_at->copy()->setTimezone('UTC'))) {
            return collect();
        }

        $instantKey = $instantUtc->format('Y-m-d H:i:s.u');

        $query = CohortScheduleVersion::query()
            ->where('center_id', $center->id)
            ->where('cohort_id', $cohort->id)
            ->where('status', CohortScheduleVersion::STATUS_PUBLISHED)
            ->where('effective_from_at_utc', '>', $instantKey);

        if ($cohort->ends_at !== null) {
            $endsAtKey = $cohort->ends_at->copy()->setTimezone('UTC')->format('Y-m-d H:i:s.u');
            $query->where('effective_from_at_utc', '<', $endsAtKey);
        }

        return $query
            ->orderBy('effective_from_at_utc')
            ->orderBy('version_number')
            ->orderBy('id')
            ->with(['schedules'])
            ->get();
    }

    /**
     * Resolve the active draft schedule version for a cohort, if one exists.
     */
    public function resolveDraft(Center $center, Cohort $cohort): ?CohortScheduleVersion
    {
        if ((int) $cohort->center_id !== (int) $center->id) {
            return null;
        }

        return CohortScheduleVersion::query()
            ->where('center_id', $center->id)
            ->where('cohort_id', $cohort->id)
            ->where('status', CohortScheduleVersion::STATUS_DRAFT)
            ->with(['schedules'])
            ->first();
    }

    /**
     * Resolve the full admin timeline (current, upcoming, draft, historical) at one captured UTC instant.
     *
     * @return array{
     *     current: ?CohortScheduleVersion,
     *     upcoming: Collection<int, CohortScheduleVersion>,
     *     draft: ?CohortScheduleVersion,
     *     historical: Collection<int, CohortScheduleVersion>
     * }
     */
    public function resolveTimeline(
        Center $center,
        Cohort $cohort,
        ?CarbonInterface $atUtc = null,
    ): array {
        if ((int) $cohort->center_id !== (int) $center->id) {
            return [
                'current' => null,
                'upcoming' => collect(),
                'draft' => null,
                'historical' => collect(),
            ];
        }

        $instantUtc = $this->normalizeUtc($atUtc);
        $current = $this->resolveCurrent($center, $cohort, $instantUtc);
        $upcoming = $this->resolveUpcoming($center, $cohort, $instantUtc);
        $draft = $this->resolveDraft($center, $cohort);

        $excludedIds = collect([$current?->id, $draft?->id])
            ->merge($upcoming->pluck('id'))
            ->filter()
            ->values()
            ->all();

        $historical = CohortScheduleVersion::query()
            ->where('center_id', $center->id)
            ->where('cohort_id', $cohort->id)
            ->when(
                $excludedIds !== [],
                fn ($query) => $query->whereNotIn('id', $excludedIds)
            )
            ->orderByDesc('version_number')
            ->orderByDesc('id')
            ->with(['schedules'])
            ->get();

        return [
            'current' => $current,
            'upcoming' => $upcoming,
            'draft' => $draft,
            'historical' => $historical,
        ];
    }

    /**
     * Resolve current effective published slots for public/course-catalog readers.
     * For open cohorts whose starts_at is still in the future, evaluates at starts_at
     * so prospective students see the opening schedule without exposing drafts or later changes.
     *
     * @return Collection<int, CohortSchedule>
     */
    public function resolvePublicSlots(
        Center $center,
        Cohort $cohort,
        ?CarbonInterface $atUtc = null,
    ): Collection {
        if ((int) $cohort->center_id !== (int) $center->id) {
            return collect();
        }

        if ($cohort->status !== Cohort::STATUS_OPEN) {
            return collect();
        }

        $instantUtc = $this->normalizeUtc($atUtc);
        $evaluationUtc = $instantUtc;

        if ($cohort->starts_at !== null) {
            $startsAtUtc = $cohort->starts_at->copy()->setTimezone('UTC');
            if ($startsAtUtc->gt($evaluationUtc)) {
                $evaluationUtc = $startsAtUtc;
            }
        }

        $version = $this->resolveCurrent($center, $cohort, $evaluationUtc);

        return $version?->schedules ?? collect();
    }

    /**
     * Intersect a schedule version's UTC bounds with the cohort's starts_at/ends_at.
     *
     * @return array{effective_from_at_utc: Carbon, effective_until_at_utc: ?Carbon}|null
     */
    public function intersectedUtcBounds(Cohort $cohort, CohortScheduleVersion $version): ?array
    {
        if ($version->effective_from_at_utc === null) {
            return null;
        }

        $from = $version->effective_from_at_utc->copy()->setTimezone('UTC');
        $until = $version->effective_until_at_utc?->copy()->setTimezone('UTC');

        if ($cohort->starts_at !== null) {
            $cohortStart = $cohort->starts_at->copy()->setTimezone('UTC');
            if ($cohortStart->gt($from)) {
                $from = $cohortStart;
            }
        }

        if ($cohort->ends_at !== null) {
            $cohortEnd = $cohort->ends_at->copy()->setTimezone('UTC');
            if ($until === null || $cohortEnd->lt($until)) {
                $until = $cohortEnd;
            }
        }

        if ($until !== null && $until->lessThanOrEqualTo($from)) {
            return null;
        }

        return [
            'effective_from_at_utc' => $from,
            'effective_until_at_utc' => $until,
        ];
    }

    private function isTerminalCohort(Cohort $cohort): bool
    {
        return in_array($cohort->status, [Cohort::STATUS_COMPLETED, Cohort::STATUS_CANCELLED], true);
    }

    private function isInstantWithinCohortBounds(Cohort $cohort, Carbon $instantUtc): bool
    {
        $startsAtUtc = $cohort->starts_at?->copy()->setTimezone('UTC');
        $endsAtUtc = $cohort->ends_at?->copy()->setTimezone('UTC');

        if ($startsAtUtc !== null && $endsAtUtc !== null && $endsAtUtc->lessThanOrEqualTo($startsAtUtc)) {
            return false;
        }

        if ($startsAtUtc !== null && $instantUtc->lt($startsAtUtc)) {
            return false;
        }

        if ($endsAtUtc !== null && $instantUtc->greaterThanOrEqualTo($endsAtUtc)) {
            return false;
        }

        return true;
    }

    private function normalizeUtc(?CarbonInterface $atUtc): Carbon
    {
        if ($atUtc === null) {
            return Carbon::now('UTC');
        }

        return Carbon::instance($atUtc)->setTimezone('UTC');
    }
}
