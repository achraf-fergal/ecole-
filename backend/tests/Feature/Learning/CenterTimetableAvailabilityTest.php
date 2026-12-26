<?php

namespace Tests\Feature\Learning;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Cohort;
use App\Models\CohortSchedule;
use App\Models\Course;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class CenterTimetableAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private function createCenterAdmin(Center $center): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::create([
            'center_id' => $center->id,
            'user_id' => $user->id,
            'status' => 'active',
        ]);
        $role = Role::firstOrCreate(['key' => 'center_admin'], ['name' => 'Center Admin']);
        $membership->roles()->syncWithoutDetaching([$role->id]);

        return $user;
    }

    /**
     * @return array{center: Center, admin: User, headers: array<string, string>}
     */
    private function createAuthorizedCenter(): array
    {
        $center = Center::factory()->create([
            'timezone' => 'Africa/Casablanca',
        ]);
        $admin = $this->createCenterAdmin($center);

        return [
            'center' => $center,
            'admin' => $admin,
            'headers' => [
                'Authorization' => 'Bearer '.auth('api')->login($admin),
            ],
        ];
    }

    /**
     * Publish one recurring weekly slot using the same API path as an administrator.
     *
     * @param array{day_of_week?: int, start_time: string, end_time: string, delivery_mode?: string} $slot
     */
    private function publishSlot(
        Center $center,
        array $headers,
        string $deliveryMode,
        array $slot,
        string $key,
        string $cohortStartsAt = '2026-12-10 00:00:00',
        string $roomLabel = 'Room 101',
    ): Cohort {
        $course = Course::factory()
            ->forCenter($center)
            ->published()
            ->create([
                'enrollment_mode' => 'cohort_based',
                'study_format' => $deliveryMode === 'online' ? 'online' : 'hybrid',
            ]);

        $cohort = Cohort::factory()
            ->forCenter($center)
            ->forCourse($course)
            ->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse($cohortStartsAt, 'UTC'),
                'ends_at' => Carbon::parse('2027-03-01 00:00:00', 'UTC'),
            ]);

        $draft = $this->withHeaders(array_merge($headers, [
            'Idempotency-Key' => $key,
        ]))->postJson(
            "/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions",
            [
                'effective_from_date' => substr($cohortStartsAt, 0, 10) > '2026-12-15'
                    ? substr($cohortStartsAt, 0, 10)
                    : '2026-12-15',
                'slots' => [[
                    'day_of_week' => $slot['day_of_week'] ?? CohortSchedule::MONDAY,
                    'start_time' => $slot['start_time'],
                    'end_time' => $slot['end_time'],
                    'delivery_mode' => $deliveryMode,
                    'location_label' => $deliveryMode === 'online' ? null : $roomLabel,
                ]],
            ],
        )->assertCreated();

        $this->withHeaders($headers)->postJson(
            "/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$draft->json('schedule_version.id')}/publish",
            [],
        )->assertOk();

        return $cohort;
    }

    /**
     * @param array<int, array{start: string, end: string}> $mondayPeriods
     * @return array{version: int, revision: int, days: array<string, array<int, array{start: string, end: string}>>}
     */
    private function availabilityPayload(array $mondayPeriods, int $revision = 0): array
    {
        $days = [];
        for ($day = 1; $day <= 7; $day++) {
            $days[(string) $day] = [];
        }
        $days['1'] = $mondayPeriods;

        return [
            'version' => 1,
            'revision' => $revision,
            'days' => $days,
        ];
    }

    public function test_rejects_removing_hours_used_by_a_published_in_person_lesson_without_saving(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00', 'UTC'));

        try {
            ['center' => $center, 'headers' => $headers] = $this->createAuthorizedCenter();
            $this->publishSlot($center, $headers, 'in_person', [
                'start_time' => '08:00',
                'end_time' => '09:00',
            ], 'availability-existing-morning');

            $this->withHeaders($headers)
                ->putJson(
                    "/api/centers/{$center->slug}/admin/timetable/availability",
                    $this->availabilityPayload([
                        ['start' => '09:00', 'end' => '12:00'],
                    ]),
                )
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'center_timetable_availability_conflict')
                ->assertJsonPath('conflicts.0.start_time', '08:00')
                ->assertJsonPath('conflicts.0.end_time', '09:00');

            $this->assertDatabaseHas('centers', [
                'id' => $center->id,
                'timetable_availability' => null,
                'timetable_availability_revision' => 0,
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_accepts_evening_hours_and_rejects_a_stale_revision(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00', 'UTC'));

        try {
            ['center' => $center, 'headers' => $headers] = $this->createAuthorizedCenter();
            $this->publishSlot($center, $headers, 'in_person', [
                'start_time' => '20:00',
                'end_time' => '21:00',
            ], 'availability-evening-slot');

            $payload = $this->availabilityPayload([
                ['start' => '20:00', 'end' => '22:00'],
            ]);

            $this->withHeaders($headers)
                ->putJson(
                    "/api/centers/{$center->slug}/admin/timetable/availability",
                    $payload,
                )
                ->assertOk()
                ->assertJsonPath('data.revision', 1)
                ->assertJsonPath('data.days.1.0.start', '20:00');

            $this->withHeaders($headers)
                ->putJson(
                    "/api/centers/{$center->slug}/admin/timetable/availability",
                    $this->availabilityPayload([
                        ['start' => '19:00', 'end' => '23:00'],
                    ], revision: 0),
                )
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'stale_timetable_availability_revision')
                ->assertJsonPath('current_revision', 1);

            $this->assertDatabaseHas('centers', [
                'id' => $center->id,
                'timetable_availability_revision' => 1,
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_online_lessons_do_not_consume_physical_center_availability(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00', 'UTC'));

        try {
            ['center' => $center, 'headers' => $headers] = $this->createAuthorizedCenter();
            $this->publishSlot($center, $headers, 'online', [
                'start_time' => '20:00',
                'end_time' => '21:00',
            ], 'availability-online-slot');

            $this->withHeaders($headers)
                ->putJson(
                    "/api/centers/{$center->slug}/admin/timetable/availability",
                    $this->availabilityPayload([
                        ['start' => '09:00', 'end' => '17:00'],
                    ]),
                )
                ->assertOk()
                ->assertJsonPath('data.revision', 1);
        } finally {
            Carbon::setTestNow();
        }
    }


    public function test_overlapping_in_person_lessons_cannot_reserve_the_same_room(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00', 'UTC'));

        try {
            ['center' => $center, 'headers' => $headers] = $this->createAuthorizedCenter();

            $firstCohort = $this->publishSlot($center, $headers, 'in_person', [
                'start_time' => '09:00',
                'end_time' => '11:00',
            ], 'room-conflict-first');
            $course = Course::query()->findOrFail($firstCohort->course_id);

            $secondCohort = Cohort::factory()
                ->forCenter($center)
                ->forCourse($course)
                ->create([
                    'status' => Cohort::STATUS_OPEN,
                    'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                    'ends_at' => Carbon::parse('2027-03-01 00:00:00', 'UTC'),
                ]);

            $secondDraft = $this->withHeaders(array_merge($headers, [
                'Idempotency-Key' => 'room-conflict-second',
            ]))->postJson(
                "/api/centers/{$center->slug}/admin/cohorts/{$secondCohort->id}/schedule-versions",
                [
                    'effective_from_date' => '2026-12-15',
                    'slots' => [[
                        'day_of_week' => CohortSchedule::MONDAY,
                        'start_time' => '09:30',
                        'end_time' => '10:30',
                        'delivery_mode' => 'in_person',
                        'location_label' => 'Room 101',
                    ]],
                ],
            )->assertCreated();

            $this->withHeaders($headers)->postJson(
                "/api/centers/{$center->slug}/admin/cohorts/{$secondCohort->id}/schedule-versions/{$secondDraft->json('schedule_version.id')}/publish",
                [],
            )
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'cohort_location_conflict')
                ->assertJsonPath('location', 'Room 101');

            $thirdCohort = Cohort::factory()
                ->forCenter($center)
                ->forCourse($course)
                ->create([
                    'status' => Cohort::STATUS_OPEN,
                    'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                    'ends_at' => Carbon::parse('2027-03-01 00:00:00', 'UTC'),
                ]);

            $thirdDraft = $this->withHeaders(array_merge($headers, [
                'Idempotency-Key' => 'room-conflict-different-room',
            ]))->postJson(
                "/api/centers/{$center->slug}/admin/cohorts/{$thirdCohort->id}/schedule-versions",
                [
                    'effective_from_date' => '2026-12-15',
                    'slots' => [[
                        'day_of_week' => CohortSchedule::MONDAY,
                        'start_time' => '09:30',
                        'end_time' => '10:30',
                        'delivery_mode' => 'in_person',
                        'location_label' => 'Room 102',
                    ]],
                ],
            )->assertCreated();

            $this->withHeaders($headers)->postJson(
                "/api/centers/{$center->slug}/admin/cohorts/{$thirdCohort->id}/schedule-versions/{$thirdDraft->json('schedule_version.id')}/publish",
                [],
            )->assertOk();
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_a_group_cannot_have_overlapping_weekly_slots(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00', 'UTC'));

        try {
            ['center' => $center, 'headers' => $headers] = $this->createAuthorizedCenter();
            $course = Course::factory()
                ->forCenter($center)
                ->published()
                ->create([
                    'enrollment_mode' => 'cohort_based',
                    'study_format' => 'hybrid',
                ]);
            $cohort = Cohort::factory()
                ->forCenter($center)
                ->forCourse($course)
                ->create([
                    'status' => Cohort::STATUS_OPEN,
                    'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                    'ends_at' => Carbon::parse('2027-03-01 00:00:00', 'UTC'),
                ]);

            $this->withHeaders(array_merge($headers, [
                'Idempotency-Key' => 'same-group-overlap',
            ]))->postJson(
                "/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions",
                [
                    'effective_from_date' => '2026-12-15',
                    'slots' => [
                        [
                            'day_of_week' => CohortSchedule::MONDAY,
                            'start_time' => '09:00',
                            'end_time' => '10:00',
                            'delivery_mode' => 'in_person',
                        ],
                        [
                            'day_of_week' => CohortSchedule::MONDAY,
                            'start_time' => '09:30',
                            'end_time' => '10:30',
                            'delivery_mode' => 'in_person',
                        ],
                    ],
                ],
            )
                ->assertStatus(422)
                ->assertJsonValidationErrors(['slots']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_future_published_versions_are_checked_against_new_availability(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00', 'UTC'));

        try {
            ['center' => $center, 'headers' => $headers] = $this->createAuthorizedCenter();
            $this->publishSlot($center, $headers, 'in_person', [
                'start_time' => '08:00',
                'end_time' => '09:00',
            ], 'availability-future-morning', '2026-12-24 00:00:00');

            $this->withHeaders($headers)
                ->putJson(
                    "/api/centers/{$center->slug}/admin/timetable/availability",
                    $this->availabilityPayload([
                        ['start' => '09:00', 'end' => '12:00'],
                    ]),
                )
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'center_timetable_availability_conflict')
                ->assertJsonPath('conflicts.0.start_time', '08:00');
        } finally {
            Carbon::setTestNow();
        }
    }
}
