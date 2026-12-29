<?php

namespace App\Services\Assistant;

use App\Models\Center;
use App\Models\Cohort;
use App\Models\CohortSchedule;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\TeachingAssignment;
use App\Services\Learning\EffectiveCohortScheduleResolver;
use Illuminate\Database\Eloquent\Builder;

class PublicCourseAvailabilityService
{
    public function __construct(
        private EffectiveCohortScheduleResolver $resolver,
    ) {}

    /**
     * Return only the currently public, open cohorts and their effective published slots.
     *
     * @return array<int, array<string, mixed>>
     */
    public function groups(Center $center, Course $course): array
    {
        if ((int) $course->center_id !== (int) $center->id || ! $center->isActive() || ! $course->isPublished()) {
            return [];
        }

        $centerDate = now($center->timezone ?: config('app.timezone', 'UTC'))->toDateString();
        $nowUtc = now('UTC');

        $groups = $course->cohorts()
            ->where('center_id', $center->id)
            ->where('status', Cohort::STATUS_OPEN)
            ->whereNotNull('starts_at')
            ->whereNotNull('ends_at')
            ->whereColumn('ends_at', '>=', 'starts_at')
            ->where('ends_at', '>=', now())
            ->where('capacity', '>', 0)
            ->whereHas('teachingAssignments', function (Builder $assignmentQuery) use ($center, $centerDate): void {
                $assignmentQuery
                    ->where('center_id', $center->id)
                    ->where('assignment_scope', TeachingAssignment::SCOPE_COHORT)
                    ->effectiveOn($centerDate)
                    ->whereHas('teacher', function (Builder $teacherQuery) use ($center): void {
                        $teacherQuery->whereHas(
                            'centerMemberships',
                            function (Builder $membershipQuery) use ($center): void {
                                $membershipQuery
                                    ->where('center_id', $center->id)
                                    ->where('status', 'active')
                                    ->whereHas(
                                        'roles',
                                        static fn (Builder $roleQuery): Builder => $roleQuery->where('key', 'teacher')
                                    );
                            }
                        );
                    });
            })
            ->orderBy('starts_at')
            ->orderBy('id')
            ->select([
                'id',
                'center_id',
                'course_id',
                'name',
                'starts_at',
                'ends_at',
                'capacity',
                'location_label',
                'status',
            ])
            ->withCount([
                'enrollments as reserved_seats_count' => fn (Builder $enrollmentQuery) => $enrollmentQuery
                    ->where('center_id', $center->id)
                    ->whereIn('status', [Enrollment::STATUS_ACTIVE, Enrollment::STATUS_SUSPENDED]),
            ])
            ->get();

        return $groups->map(function (Cohort $cohort) use ($center, $course, $nowUtc): ?array {
            // Active and suspended enrollments reserve seats, including future-start enrollments.
            if ((int) $cohort->reserved_seats_count >= (int) $cohort->capacity) {
                return null;
            }

            $slots = $this->resolver->resolvePublicSlots($center, $cohort, $nowUtc)
                ->filter(static fn (CohortSchedule $schedule): bool => $schedule->day_of_week >= 1
                    && $schedule->day_of_week <= 7
                    && $schedule->start_time !== null
                    && $schedule->end_time !== null
                    && $schedule->end_time > $schedule->start_time)
                ->values();

            if ($slots->isEmpty()) {
                return null;
            }

            return [
                'id' => (string) $cohort->id,
                'name' => $cohort->name,
                'start_date' => $cohort->starts_at?->toIso8601String(),
                'end_date' => $cohort->ends_at?->toIso8601String(),
                'location_label' => $cohort->location_label,
                'room_label' => null,
                'enrollment_status' => 'open',
                'schedules' => $slots->map(static fn (CohortSchedule $schedule): array => [
                    'day_of_week' => CohortSchedule::DAYS_OF_WEEK[$schedule->day_of_week] ?? null,
                    'start_time' => substr((string) $schedule->start_time, 0, 5),
                    'end_time' => substr((string) $schedule->end_time, 0, 5),
                    'location_label' => $schedule->location_label,
                    'delivery_mode' => $course->study_format === 'online' ? 'online' : $schedule->delivery_mode,
                ])->values()->all(),
            ];
        })->filter()->values()->all();
    }
}
