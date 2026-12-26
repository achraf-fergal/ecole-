<?php

namespace App\Services\Learning;

use App\Models\Center;
use App\Models\Cohort;
use App\Models\CohortSchedule;
use App\Models\CohortScheduleVersion;
use App\Models\Enrollment;
use App\Models\StudentProfile;
use App\Models\TeachingAssignment;
use DateTimeZone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use RuntimeException;

class WeeklyTimetableService
{
    public function __construct(private LocalOccurrenceResolver $occurrenceResolver) {}

    /**
     * @param  Collection<int, Cohort>  $cohorts
     * @return Collection<int, array<string, mixed>>
     */
    public function occurrences(Center $center, Collection $cohorts, string $weekDate): Collection
    {
        $timezone = $center->timezone ?: config('app.timezone', 'UTC');
        if (! in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            throw new RuntimeException("Center {$center->id} has an invalid timezone.");
        }

        $weekStart = Carbon::createFromFormat('!Y-m-d', $weekDate, $timezone)->startOfWeek(Carbon::MONDAY);
        $weekEnd = $weekStart->copy()->addWeek();
        $cohortIds = $cohorts->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if ($cohortIds === []) {
            return collect();
        }

        $versionsByCohort = CohortScheduleVersion::query()
            ->where('center_id', $center->id)
            ->whereIn('cohort_id', $cohortIds)
            ->where('status', CohortScheduleVersion::STATUS_PUBLISHED)
            ->whereNotNull('effective_from_at_utc')
            ->where('effective_from_at_utc', '<', $weekEnd->copy()->addDays(2)->setTimezone('UTC')->format('Y-m-d H:i:s.u'))
            ->where(function ($query) use ($weekStart): void {
                $query->whereNull('effective_until_at_utc')
                    ->orWhere('effective_until_at_utc', '>', $weekStart->copy()->subDays(2)->setTimezone('UTC')->format('Y-m-d H:i:s.u'));
            })
            ->with('schedules')
            ->orderByDesc('effective_from_at_utc')
            ->orderByDesc('version_number')
            ->orderByDesc('id')
            ->get()
            ->groupBy('cohort_id');

        $assignmentsByCohort = TeachingAssignment::query()
            ->forCenter((int) $center->id)
            ->whereIn('cohort_id', $cohortIds)
            ->whereIn('assignment_scope', [TeachingAssignment::SCOPE_COHORT, TeachingAssignment::SCOPE_SCHEDULE])
            ->whereIn('status', [TeachingAssignment::STATUS_ACTIVE, TeachingAssignment::STATUS_SCHEDULED])
            ->with('teacher:id,name')
            ->get()
            ->groupBy('cohort_id');

        $occurrences = collect();
        foreach ($cohorts as $cohort) {
            if (! in_array($cohort->status, [Cohort::STATUS_OPEN, Cohort::STATUS_IN_PROGRESS], true)) {
                continue;
            }
            if (! in_array($cohort->course?->study_format, ['in_person', 'hybrid'], true)) {
                continue;
            }

            $versions = $versionsByCohort->get($cohort->id, collect());
            $cohortAssignments = $assignmentsByCohort->get($cohort->id, collect());
            for ($dayOffset = 0; $dayOffset < 7; $dayOffset++) {
                $localDate = $weekStart->copy()->addDays($dayOffset);
                $isoDay = $localDate->dayOfWeekIso;

                foreach ($versions as $version) {
                    $versionTimezone = trim((string) $version->timezone_snapshot);
                    if ($versionTimezone === '' || ! in_array($versionTimezone, DateTimeZone::listIdentifiers(), true)) {
                        continue;
                    }

                    foreach ($version->schedules->where('day_of_week', $isoDay) as $slot) {
                        $startsAt = $this->occurrenceResolver->resolve($localDate->toDateString(), (string) $slot->start_time, $versionTimezone);
                        $endsAt = $this->occurrenceResolver->resolve($localDate->toDateString(), (string) $slot->end_time, $versionTimezone);
                        if ($startsAt === null || $endsAt === null || $endsAt->lessThanOrEqualTo($startsAt)) {
                            continue;
                        }

                        if (! $this->isOccurrenceWithinBounds($cohort, $version, $startsAt)) {
                            continue;
                        }

                        $effectiveVersion = $versions->first(fn (CohortScheduleVersion $candidate): bool => $this->versionIsEffectiveAt($candidate, $startsAt));
                        if ($effectiveVersion === null || (int) $effectiveVersion->id !== (int) $version->id) {
                            continue;
                        }

                        $centerLocalDate = $startsAt->copy()->setTimezone($timezone)->toDateString();
                        $teachers = $this->resolveTeachersForOccurrence($slot, $cohortAssignments, $centerLocalDate);
                        $occurrences->push([
                            'id' => implode(':', [$center->id, $cohort->id, $slot->slot_key, $localDate->toDateString(), $version->id]),
                            'center_id' => (int) $center->id,
                            'course_id' => (int) $cohort->course_id,
                            'course_title' => (string) ($cohort->course?->title ?? ''),
                            'cohort_id' => (int) $cohort->id,
                            'cohort_name' => (string) $cohort->name,
                            'cohort_code' => $cohort->code,
                            'schedule_version_id' => (int) $version->id,
                            'schedule_slot_id' => (int) $slot->id,
                            'date' => $localDate->toDateString(),
                            'day_of_week' => $isoDay,
                            'start_time' => substr((string) $slot->start_time, 0, 5),
                            'end_time' => substr((string) $slot->end_time, 0, 5),
                            'starts_at' => $startsAt->toIso8601String(),
                            'ends_at' => $endsAt->toIso8601String(),
                            'timezone' => $versionTimezone,
                            'location' => $slot->delivery_mode === 'in_person' ? ($slot->location_label ?: $cohort->location_label) : null,
                            'delivery_mode' => (string) $slot->delivery_mode,
                            'teachers' => $teachers->map(fn (TeachingAssignment $assignment): array => [
                                'id' => (int) $assignment->teacher_user_id,
                                'name' => $assignment->teacher?->name,
                                'role' => $assignment->role,
                            ])->values()->all(),
                            'teacher_user_ids' => $teachers->pluck('teacher_user_id')->map(fn ($id): int => (int) $id)->unique()->values()->all(),
                        ]);
                    }
                }
            }
        }

        return $occurrences->sortBy([['starts_at', 'asc'], ['cohort_id', 'asc'], ['schedule_slot_id', 'asc']])->values();
    }

    /**
     * Find active students whose in-person/hybrid cohort occurrences overlap this week.
     *
     * @param  Collection<int, StudentProfile>  $profiles
     * @return array<int, array<int, array<string, mixed>>> keyed by student profile ID
     */
    public function studentOverlapWarnings(Center $center, Collection $profiles): array
    {
        $profileIds = $profiles->pluck('id')->map(fn ($id): int => (int) $id)->all();
        if ($profileIds === []) {
            return [];
        }

        $timezone = $center->timezone ?: config('app.timezone', 'UTC');
        $today = Carbon::now($timezone)->toDateString();
        $weekStart = Carbon::createFromFormat('!Y-m-d', $today, $timezone)->startOfWeek(Carbon::MONDAY);
        $weekEnd = $weekStart->copy()->addWeek();
        $enrollments = Enrollment::query()
            ->where('center_id', $center->id)
            ->whereIn('student_profile_id', $profileIds)
            ->where('status', Enrollment::STATUS_ACTIVE)
            ->whereNotNull('cohort_id')
            ->where('start_at', '<', $weekEnd->copy()->setTimezone('UTC'))
            ->where(function ($query) use ($weekStart): void {
                $query->whereNull('end_at')->orWhere('end_at', '>', $weekStart->copy()->setTimezone('UTC'));
            })
            ->whereHas('course', fn ($courses) => $courses->whereColumn('courses.center_id', 'enrollments.center_id')
                ->published()->whereIn('study_format', ['in_person', 'hybrid']))
            ->with(['course:id,center_id,title,status,study_format', 'cohort:id,center_id,course_id,name,code,status'])
            ->get()
            ->filter(fn (Enrollment $enrollment): bool => $enrollment->course !== null
                && $enrollment->cohort !== null
                && (int) $enrollment->cohort->center_id === (int) $center->id
                && (int) $enrollment->cohort->course_id === (int) $enrollment->course_id
                && in_array($enrollment->cohort->status, [Cohort::STATUS_OPEN, Cohort::STATUS_IN_PROGRESS], true));

        $cohorts = Cohort::query()
            ->where('center_id', $center->id)
            ->whereIn('id', $enrollments->pluck('cohort_id')->unique())
            ->whereIn('status', [Cohort::STATUS_OPEN, Cohort::STATUS_IN_PROGRESS])
            ->whereHas('course', fn ($courses) => $courses->published()->whereIn('study_format', ['in_person', 'hybrid']))
            ->with('course:id,title,study_format')
            ->get();
        $events = $this->occurrences($center, $cohorts, $today);
        $warningsByProfile = [];

        foreach ($profiles as $profile) {
            $studentEnrollments = $enrollments->where('student_profile_id', $profile->id);
            $studentEvents = $events->filter(function (array $event) use ($studentEnrollments): bool {
                return $studentEnrollments->contains(fn (Enrollment $enrollment): bool => (int) $enrollment->cohort_id === (int) $event['cohort_id']
                    && $enrollment->isActiveAt(Carbon::parse($event['starts_at'])));
            })->values();
            $warnings = [];

            for ($left = 0; $left < $studentEvents->count(); $left++) {
                $first = $studentEvents[$left];
                for ($right = $left + 1; $right < $studentEvents->count(); $right++) {
                    $second = $studentEvents[$right];
                    if ($first['cohort_id'] === $second['cohort_id']) {
                        continue;
                    }

                    $firstStart = Carbon::parse($first['starts_at']);
                    $firstEnd = Carbon::parse($first['ends_at']);
                    $secondStart = Carbon::parse($second['starts_at']);
                    $secondEnd = Carbon::parse($second['ends_at']);
                    if ($firstStart->lt($secondEnd) && $firstEnd->gt($secondStart)) {
                        $warnings[] = [
                            'date' => $first['date'],
                            'first_course' => $first['course_title'],
                            'first_group' => $first['cohort_code'] ?: $first['cohort_name'],
                            'first_start_time' => $first['start_time'],
                            'first_end_time' => $first['end_time'],
                            'second_course' => $second['course_title'],
                            'second_group' => $second['cohort_code'] ?: $second['cohort_name'],
                            'second_start_time' => $second['start_time'],
                            'second_end_time' => $second['end_time'],
                        ];
                    }
                }
            }

            if ($warnings !== []) {
                $warningsByProfile[(int) $profile->id] = $warnings;
            }
        }

        return $warningsByProfile;
    }

    /**
     * @param  Collection<int, TeachingAssignment>  $cohortAssignments
     * @return Collection<int, TeachingAssignment>
     */
    private function resolveTeachersForOccurrence(
        CohortSchedule $slot,
        Collection $cohortAssignments,
        string $localDate,
    ): Collection {
        $appliesOnDate = fn (TeachingAssignment $assignment): bool => ($assignment->effective_from === null || $assignment->effective_from->toDateString() <= $localDate)
            && ($assignment->effective_until === null || $assignment->effective_until->toDateString() > $localDate);

        $scheduleOverrides = $cohortAssignments
            ->where('assignment_scope', TeachingAssignment::SCOPE_SCHEDULE)
            ->where('cohort_schedule_id', $slot->id)
            ->filter($appliesOnDate)
            ->values();

        if ($scheduleOverrides->isNotEmpty()) {
            return $scheduleOverrides;
        }

        return $cohortAssignments
            ->where('assignment_scope', TeachingAssignment::SCOPE_COHORT)
            ->filter($appliesOnDate)
            ->unique('teacher_user_id')
            ->values();
    }

    private function versionIsEffectiveAt(CohortScheduleVersion $version, Carbon $instantUtc): bool
    {
        $from = $version->effective_from_at_utc?->copy()->setTimezone('UTC');
        $until = $version->effective_until_at_utc?->copy()->setTimezone('UTC');

        return $version->status === CohortScheduleVersion::STATUS_PUBLISHED
            && $from !== null
            && $from->lessThanOrEqualTo($instantUtc)
            && ($until === null || $until->greaterThan($instantUtc));
    }

    private function isOccurrenceWithinBounds(Cohort $cohort, CohortScheduleVersion $version, Carbon $startsAt): bool
    {
        $cohortStartsAt = $cohort->starts_at?->copy()->setTimezone('UTC');
        $cohortEndsAt = $cohort->ends_at?->copy()->setTimezone('UTC');
        $versionStartsAt = $version->effective_from_at_utc?->copy()->setTimezone('UTC');
        $versionEndsAt = $version->effective_until_at_utc?->copy()->setTimezone('UTC');

        return ($cohortStartsAt === null || $startsAt->greaterThanOrEqualTo($cohortStartsAt))
            && ($cohortEndsAt === null || $startsAt->lessThan($cohortEndsAt))
            && ($versionStartsAt === null || $startsAt->greaterThanOrEqualTo($versionStartsAt))
            && ($versionEndsAt === null || $startsAt->lessThan($versionEndsAt));
    }
}
