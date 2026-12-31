<?php

namespace Database\Factories;

use App\Models\Cohort;
use App\Models\CohortSchedule;
use App\Models\CohortScheduleVersion;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<CohortSchedule>
 */
class CohortScheduleFactory extends Factory
{
    protected $model = CohortSchedule::class;

    public function definition(): array
    {
        return [
            // Assigned through forCohort().
            'center_id' => null,
            'cohort_id' => null,
            'schedule_version_id' => null,
            'slot_key' => static fn (): string => (string) Str::uuid(),

            'day_of_week' => fake()->numberBetween(1, 5),

            'start_time' => '18:00:00',

            'end_time' => '20:00:00',

            'location_label' => null,
        ];
    }

    /**
     * Associate the schedule with a cohort and its center.
     */
    public function forCohort(Cohort $cohort): static
    {
        return $this->state([
            'center_id' => $cohort->center_id,
            'cohort_id' => $cohort->id,
            'schedule_version_id' => static function () use ($cohort): int {
                $existingDraftId = CohortScheduleVersion::query()
                    ->where('center_id', $cohort->center_id)
                    ->where('cohort_id', $cohort->id)
                    ->where('status', CohortScheduleVersion::STATUS_DRAFT)
                    ->value('id');

                if ($existingDraftId !== null) {
                    return (int) $existingDraftId;
                }

                $nextVersion = ((int) CohortScheduleVersion::query()
                    ->where('center_id', $cohort->center_id)
                    ->where('cohort_id', $cohort->id)
                    ->max('version_number')) + 1;

                return CohortScheduleVersion::create([
                    'center_id' => $cohort->center_id,
                    'cohort_id' => $cohort->id,
                    'version_number' => $nextVersion,
                    'status' => CohortScheduleVersion::STATUS_DRAFT,
                    'timezone_snapshot' => $cohort->center?->timezone ?: 'Africa/Casablanca',
                ])->id;
            },
        ]);
    }

    /**
     * Set a morning schedule.
     */
    public function morning(): static
    {
        return $this->state([
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
        ]);
    }

    /**
     * Set an afternoon schedule.
     */
    public function afternoon(): static
    {
        return $this->state([
            'start_time' => '14:00:00',
            'end_time' => '16:00:00',
        ]);
    }

    /**
     * Assign a physical location.
     */
    public function atLocation(string $location): static
    {
        return $this->state([
            'location_label' => $location,
        ]);
    }
}
