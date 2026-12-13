<?php

namespace Tests\Feature\Learning;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Cohort;
use App\Models\CohortSchedule;
use App\Models\CohortScheduleVersion;
use App\Models\Course;
use App\Models\Role;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Services\Learning\EffectiveCohortScheduleResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CohortScheduleVersioningApiTest extends TestCase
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

    private function createTeacher(Center $center): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::create([
            'center_id' => $center->id,
            'user_id' => $user->id,
            'status' => 'active',
        ]);
        $role = Role::firstOrCreate(['key' => 'teacher'], ['name' => 'Teacher']);
        $membership->roles()->syncWithoutDetaching([$role->id]);

        return $user;
    }

    public function test_effective_resolver_respects_utc_boundary_future_activation_same_day_ordering_and_terminal_exclusion(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00', 'UTC'));

        try {
            $center = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
            $course = Course::factory()->forCenter($center)->published()->create(['enrollment_mode' => 'cohort_based']);
            $cohort = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_IN_PROGRESS,
                'starts_at' => Carbon::parse('2026-12-01 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2027-03-01 00:00:00', 'UTC'),
            ]);

            $v1 = CohortScheduleVersion::query()->create([
                'center_id' => $center->id,
                'cohort_id' => $cohort->id,
                'version_number' => 1,
                'status' => CohortScheduleVersion::STATUS_DRAFT,
                'timezone_snapshot' => 'Africa/Casablanca',
            ]);
            CohortSchedule::query()->create([
                'center_id' => $center->id,
                'cohort_id' => $cohort->id,
                'schedule_version_id' => $v1->id,
                'slot_key' => (string) Str::uuid(),
                'day_of_week' => CohortSchedule::MONDAY,
                'start_time' => '09:00:00',
                'end_time' => '11:00:00',
            ]);
            $v1->update([
                'status' => CohortScheduleVersion::STATUS_PUBLISHED,
                'effective_from_date' => '2026-12-12',
                'effective_from_at_utc' => '2026-12-12 09:00:00.000000',
                'published_at' => '2026-12-12 09:00:00',
            ]);

            // Same-day later publication overrides v1 immediately from its UTC instant.
            $v2SameDay = CohortScheduleVersion::query()->create([
                'center_id' => $center->id,
                'cohort_id' => $cohort->id,
                'version_number' => 2,
                'status' => CohortScheduleVersion::STATUS_DRAFT,
                'timezone_snapshot' => 'Africa/Casablanca',
            ]);
            CohortSchedule::query()->create([
                'center_id' => $center->id,
                'cohort_id' => $cohort->id,
                'schedule_version_id' => $v2SameDay->id,
                'slot_key' => (string) Str::uuid(),
                'day_of_week' => CohortSchedule::TUESDAY,
                'start_time' => '14:00:00',
                'end_time' => '16:00:00',
            ]);
            $v2SameDay->update([
                'status' => CohortScheduleVersion::STATUS_PUBLISHED,
                'effective_from_date' => '2026-12-12',
                'effective_from_at_utc' => '2026-12-12 09:30:00.000000',
                'published_at' => '2026-12-12 09:30:00',
            ]);

            // Future published version does not replace current before its UTC anchor.
            $v3Future = CohortScheduleVersion::query()->create([
                'center_id' => $center->id,
                'cohort_id' => $cohort->id,
                'version_number' => 3,
                'status' => CohortScheduleVersion::STATUS_PUBLISHED,
                'timezone_snapshot' => 'Africa/Casablanca',
                'effective_from_date' => '2026-12-20',
                'effective_from_at_utc' => '2026-12-19 23:00:00.000000',
                'published_at' => '2026-12-12 09:45:00',
            ]);

            // Draft version must never resolve.
            CohortScheduleVersion::query()->create([
                'center_id' => $center->id,
                'cohort_id' => $cohort->id,
                'version_number' => 4,
                'status' => CohortScheduleVersion::STATUS_DRAFT,
                'timezone_snapshot' => 'Africa/Casablanca',
            ]);

            /** @var EffectiveCohortScheduleResolver $resolver */
            $resolver = app(EffectiveCohortScheduleResolver::class);

            $beforeV2 = $resolver->resolveCurrent($center, $cohort, Carbon::parse('2026-12-12 09:15:00', 'UTC'));
            $this->assertSame($v1->id, $beforeV2?->id);

            $atNow = $resolver->resolveCurrent($center, $cohort, Carbon::parse('2026-12-12 10:00:00', 'UTC'));
            $this->assertSame($v2SameDay->id, $atNow?->id);
            $this->assertCount(1, $atNow->schedules);
            $this->assertSame(CohortSchedule::TUESDAY, $atNow->schedules->first()->day_of_week);

            $upcoming = $resolver->resolveUpcoming($center, $cohort, Carbon::parse('2026-12-12 10:00:00', 'UTC'));
            $this->assertSame([$v3Future->id], $upcoming->pluck('id')->all());

            $atFutureBoundary = $resolver->resolveCurrent($center, $cohort, Carbon::parse('2026-12-19 23:00:00', 'UTC'));
            $this->assertSame($v3Future->id, $atFutureBoundary?->id);
            $this->assertCount(0, $atFutureBoundary->schedules); // Empty schedule version resolves cleanly.

            // Cohort start/end boundaries.
            $beforeCohortStart = $resolver->resolveCurrent($center, $cohort, Carbon::parse('2026-11-30 23:59:59', 'UTC'));
            $this->assertNull($beforeCohortStart);
            $atCohortEnd = $resolver->resolveCurrent($center, $cohort, Carbon::parse('2027-03-01 00:00:00', 'UTC'));
            $this->assertNull($atCohortEnd);

            // Terminal cohort exclusion.
            $cohort->update(['status' => Cohort::STATUS_COMPLETED]);
            $this->assertNull($resolver->resolveCurrent($center, $cohort, Carbon::parse('2026-12-12 10:00:00', 'UTC')));
            $this->assertCount(0, $resolver->resolveUpcoming($center, $cohort, Carbon::parse('2026-12-12 10:00:00', 'UTC')));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_draft_idempotency_stale_version_stale_base_publish_withdraw_and_discard_lifecycle(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00', 'UTC'));

        try {
            $center = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
            $admin = $this->createCenterAdmin($center);
            $course = Course::factory()->forCenter($center)->published()->create(['enrollment_mode' => 'cohort_based']);
            $cohort = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2027-03-01 00:00:00', 'UTC'),
            ]);

            $token = auth('api')->login($admin);
            $auth = ['Authorization' => "Bearer {$token}"];

            // 1. Create Draft v1 with Idempotency-Key + retry + key reuse conflict.
            $createPayload = [
                'effective_from_date' => '2026-12-12',
                'notes' => 'Initial schedule',
                'slots' => [[
                    'day_of_week' => CohortSchedule::MONDAY,
                    'start_time' => '09:00',
                    'end_time' => '11:00',
                    'location_label' => 'Room A',
                ]],
            ];

            $res1 = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'req-v1']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions", $createPayload)
                ->assertCreated()
                ->assertJsonPath('schedule_version.version_number', 1)
                ->assertJsonPath('schedule_version.status', 'draft')
                ->assertJsonPath('schedule_version.lock_version', 1);

            $v1Id = $res1->json('schedule_version.id');
            $v1SlotKey = $res1->json('schedule_version.slots.0.slot_key');

            // Identical retry returns same draft.
            $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'req-v1']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions", $createPayload)
                ->assertOk()
                ->assertJsonPath('schedule_version.id', $v1Id);

            // Different payload with same key -> 409 idempotency_key_reused.
            $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'req-v1']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-15',
                    'notes' => 'Changed payload',
                ])
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'idempotency_key_reused');

            // Second concurrent draft with new key -> 409 draft_exists.
            $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'req-v1-second']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions", $createPayload)
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'draft_exists');

            // 2. Update Draft with lock_version, and test stale_version.
            $this->withHeaders($auth)
                ->putJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$v1Id}", [
                    'lock_version' => 1,
                    'notes' => 'Updated notes',
                ])
                ->assertOk()
                ->assertJsonPath('schedule_version.lock_version', 2);

            $this->withHeaders($auth)
                ->putJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$v1Id}", [
                    'lock_version' => 1,
                    'notes' => 'Stale update',
                ])
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'stale_version');

            // 3. Publish v1 + repeated publish idempotency.
            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$v1Id}/publish", [
                    'lock_version' => 2,
                    'effective_from_date' => '2026-12-12',
                ])
                ->assertOk()
                ->assertJsonPath('schedule_version.status', 'published');

            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$v1Id}/publish", [])
                ->assertOk()
                ->assertJsonPath('schedule_version.id', $v1Id)
                ->assertJsonPath('schedule_version.status', 'published');

            // Cannot withdraw active/past published version.
            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$v1Id}/withdraw", [
                    'reason' => 'Too late',
                ])
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'cannot_withdraw_active_or_past_version');

            // 4. Create future Draft v2 (clones v1 slot_key with new row ID), publish, then withdraw.
            $res2 = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'req-v2']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-25',
                    'base_version_id' => $v1Id,
                ])
                ->assertCreated()
                ->assertJsonPath('schedule_version.version_number', 2)
                ->assertJsonPath('schedule_version.copied_from_version_id', $v1Id)
                ->assertJsonPath('schedule_version.slots.0.slot_key', $v1SlotKey);

            $v2Id = $res2->json('schedule_version.id');

            // Stale base_version_id check when publishing.
            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$v2Id}/publish", [
                    'expected_base_version_id' => 999999,
                ])
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'stale_base');

            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$v2Id}/publish", [
                    'expected_base_version_id' => $v1Id,
                ])
                ->assertOk()
                ->assertJsonPath('schedule_version.status', 'published')
                ->assertJsonPath('schedule_version.effective_from_date', '2026-12-25');

            // Withdraw future published v2.
            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$v2Id}/withdraw", [
                    'reason' => 'Holiday schedule cancelled',
                ])
                ->assertOk()
                ->assertJsonPath('schedule_version.status', 'withdrawn')
                ->assertJsonPath('schedule_version.withdraw_reason', 'Holiday schedule cancelled');

            // 5. Create Draft v3 and discard it; verify snapshot retained.
            $res3 = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'req-v3']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-26',
                ])
                ->assertCreated();
            $v3Id = $res3->json('schedule_version.id');

            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$v3Id}/discard", [
                    'reason' => 'Wrong draft',
                ])
                ->assertOk()
                ->assertJsonPath('schedule_version.status', 'discarded')
                ->assertJsonPath('schedule_version.discard_reason', 'Wrong draft');

            $this->assertDatabaseHas('cohort_schedule_versions', [
                'id' => $v3Id,
                'status' => 'discarded',
            ]);
            $this->assertDatabaseHas('cohort_schedules', [
                'schedule_version_id' => $v3Id,
                'slot_key' => $v1SlotKey,
            ]);

            // Admin timeline endpoint returns current=v1, upcoming=[], draft=null, historical=[v3, v2].
            $timelineRes = $this->withHeaders($auth)
                ->getJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions")
                ->assertOk()
                ->assertJsonPath('timeline.current.id', $v1Id)
                ->assertJsonPath('timeline.draft', null)
                ->assertJsonCount(0, 'timeline.upcoming')
                ->assertJsonCount(2, 'timeline.historical');
            $this->assertSame([$v3Id, $v2Id], collect($timelineRes->json('timeline.historical'))->pluck('id')->all());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_compatibility_adapter_preserves_legacy_identity_rejects_ambiguous_assignments_and_keeps_draft_cohorts_unpublished(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00', 'UTC'));

        try {
            $center = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
            $admin = $this->createCenterAdmin($center);
            $teacher = $this->createTeacher($center);
            $course = Course::factory()->forCenter($center)->published()->create(['enrollment_mode' => 'cohort_based']);

            // Draft cohort remains draft after PUT /schedules.
            $draftCohort = Cohort::factory()->forCenter($center)->forCourse($course)->create(['status' => Cohort::STATUS_DRAFT]);
            $draftSlot = CohortSchedule::factory()->forCohort($draftCohort)->create([
                'day_of_week' => CohortSchedule::MONDAY,
                'start_time' => '09:00:00',
                'end_time' => '11:00:00',
            ]);

            $token = auth('api')->login($admin);
            $auth = ['Authorization' => "Bearer {$token}"];

            $this->withHeaders($auth)
                ->putJson("/api/centers/{$center->slug}/admin/cohorts/{$draftCohort->id}/schedules", [
                    'schedules' => [[
                        'day_of_week' => CohortSchedule::MONDAY,
                        'start_time' => '09:00',
                        'end_time' => '11:30',
                        'location_label' => 'Updated Room',
                    ]],
                ])
                ->assertOk()
                ->assertJsonPath('schedule_version.status', CohortScheduleVersion::STATUS_DRAFT)
                ->assertJsonPath('schedules.0.id', $draftSlot->id)
                ->assertJsonPath('schedules.0.slot_key', $draftSlot->slot_key);

            // Open cohort with ambiguous schedule-level teacher assignment rejects legacy payload without IDs.
            $openCohort = Cohort::factory()->forCenter($center)->forCourse($course)->create(['status' => Cohort::STATUS_OPEN]);
            $s1 = CohortSchedule::factory()->forCohort($openCohort)->create([
                'day_of_week' => CohortSchedule::WEDNESDAY,
                'start_time' => '09:00:00',
                'end_time' => '11:00:00',
            ]);
            $s2 = CohortSchedule::factory()->forCohort($openCohort)->create([
                'day_of_week' => CohortSchedule::WEDNESDAY,
                'start_time' => '14:00:00',
                'end_time' => '16:00:00',
            ]);

            DB::table('teaching_assignments')->insert([
                'center_id' => $center->id,
                'teacher_user_id' => $teacher->id,
                'course_id' => $course->id,
                'cohort_id' => $openCohort->id,
                'cohort_schedule_id' => $s1->id,
                'assignment_scope' => TeachingAssignment::SCOPE_SCHEDULE,
                'role' => TeachingAssignment::ROLE_LEAD,
                'status' => TeachingAssignment::STATUS_ACTIVE,
                'effective_from' => '2026-12-12',
                'assigned_by_user_id' => $admin->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Publish the baseline version first.
            CohortScheduleVersion::query()
                ->whereKey($s1->schedule_version_id)
                ->update([
                    'status' => CohortScheduleVersion::STATUS_PUBLISHED,
                    'effective_from_date' => '2026-12-12',
                    'effective_from_at_utc' => '2026-12-12 09:00:00.000000',
                    'published_at' => '2026-12-12 09:00:00',
                ]);

            $this->withHeaders($auth)
                ->putJson("/api/centers/{$center->slug}/admin/cohorts/{$openCohort->id}/schedules", [
                    'schedules' => [
                        ['day_of_week' => CohortSchedule::WEDNESDAY, 'start_time' => '10:00', 'end_time' => '12:00'],
                        ['day_of_week' => CohortSchedule::WEDNESDAY, 'start_time' => '15:00', 'end_time' => '17:00'],
                    ],
                ])
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'versioned_editor_required');

            // Terminal cohort rejects edits.
            $completedCohort = Cohort::factory()->forCenter($center)->forCourse($course)->create(['status' => Cohort::STATUS_COMPLETED]);
            $this->withHeaders($auth)
                ->putJson("/api/centers/{$center->slug}/admin/cohorts/{$completedCohort->id}/schedules", [
                    'schedules' => [],
                ])
                ->assertStatus(422);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_public_reader_excludes_drafts_future_versions_and_terminal_cohorts_and_blocks_teacher_conflicts(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00', 'UTC'));

        try {
            $center = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
            $otherCenter = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
            $admin = $this->createCenterAdmin($center);
            $teacher = $this->createTeacher($center);
            $course = Course::factory()->forCenter($center)->published()->create(['enrollment_mode' => 'cohort_based']);

            $cohort1 = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2027-03-01 00:00:00', 'UTC'),
                'capacity' => 20,
            ]);
            TeachingAssignment::query()->create([
                'center_id' => $center->id,
                'teacher_user_id' => $teacher->id,
                'course_id' => $course->id,
                'cohort_id' => $cohort1->id,
                'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
                'role' => TeachingAssignment::ROLE_LEAD,
                'status' => TeachingAssignment::STATUS_ACTIVE,
                'effective_from' => '2026-12-10',
                'assigned_by_user_id' => $admin->id,
            ]);

            $token = auth('api')->login($admin);
            $auth = ['Authorization' => "Bearer {$token}"];

            // Publish v1 for cohort1 (Monday 09:00-11:00).
            $v1 = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'c1-v1']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort1->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-12',
                    'slots' => [['day_of_week' => CohortSchedule::MONDAY, 'start_time' => '09:00', 'end_time' => '11:00']],
                ])
                ->assertCreated()
                ->json('schedule_version.id');
            $this->withHeaders($auth)->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort1->id}/schedule-versions/{$v1}/publish", [])->assertOk();

            // Publish future v2 for cohort1 (Friday 09:00-11:00) + create draft v3 (Sunday 09:00-11:00).
            $v2 = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'c1-v2']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort1->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-25',
                    'slots' => [['day_of_week' => CohortSchedule::FRIDAY, 'start_time' => '09:00', 'end_time' => '11:00']],
                ])
                ->assertCreated()
                ->json('schedule_version.id');
            $this->withHeaders($auth)->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort1->id}/schedule-versions/{$v2}/publish", [])->assertOk();

            $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'c1-v3']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort1->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-12',
                    'slots' => [['day_of_week' => CohortSchedule::SUNDAY, 'start_time' => '09:00', 'end_time' => '11:00']],
                ])
                ->assertCreated();

            // Public reader sees ONLY Monday 09:00-11:00 (v1), not Friday (future v2) or Sunday (draft v3).
            $this->getJson("/api/public/centers/{$center->slug}/courses/{$course->slug}")
                ->assertOk()
                ->assertJsonCount(1, 'data.available_groups')
                ->assertJsonCount(1, 'data.available_groups.0.schedules')
                ->assertJsonPath('data.available_groups.0.schedules.0.day_of_week', 'Monday');

            // Second cohort with same teacher conflicts with Monday 10:00-12:00.
            $cohort2 = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2027-03-01 00:00:00', 'UTC'),
            ]);
            TeachingAssignment::query()->create([
                'center_id' => $center->id,
                'teacher_user_id' => $teacher->id,
                'course_id' => $course->id,
                'cohort_id' => $cohort2->id,
                'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
                'role' => TeachingAssignment::ROLE_LEAD,
                'status' => TeachingAssignment::STATUS_ACTIVE,
                'effective_from' => '2026-12-10',
                'assigned_by_user_id' => $admin->id,
            ]);

            $c2Draft = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'c2-v1']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort2->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-12',
                    'slots' => [['day_of_week' => CohortSchedule::MONDAY, 'start_time' => '10:00', 'end_time' => '12:00']],
                ])
                ->assertCreated()
                ->json('schedule_version.id');

            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort2->id}/schedule-versions/{$c2Draft}/publish", [])
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'teacher_schedule_conflict');

            // Center isolation and role authorization checks.
            $this->withHeaders($auth)
                ->getJson("/api/centers/{$otherCenter->slug}/admin/cohorts/{$cohort1->id}/schedule-versions")
                ->assertStatus(403);

            $teacherToken = auth('api')->login($teacher);
            $this->withHeader('Authorization', "Bearer {$teacherToken}")
                ->getJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort1->id}/schedule-versions")
                ->assertStatus(403);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_duplicate_slot_id_and_slot_key_are_rejected(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00', 'UTC'));

        try {
            $center = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
            $admin = $this->createCenterAdmin($center);
            $course = Course::factory()->forCenter($center)->published()->create(['enrollment_mode' => 'cohort_based']);
            $cohort = Cohort::factory()->forCenter($center)->forCourse($course)->create(['status' => Cohort::STATUS_OPEN]);
            $slot = CohortSchedule::factory()->forCohort($cohort)->create([
                'day_of_week' => CohortSchedule::MONDAY,
                'start_time' => '09:00:00',
                'end_time' => '11:00:00',
            ]);
            $draft = CohortScheduleVersion::query()->findOrFail($slot->schedule_version_id);

            $token = auth('api')->login($admin);
            $auth = ['Authorization' => "Bearer {$token}"];

            // Duplicate slot id rejected.
            $this->withHeaders($auth)
                ->putJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$draft->id}", [
                    'lock_version' => 1,
                    'slots' => [
                        ['id' => $slot->id, 'day_of_week' => CohortSchedule::MONDAY, 'start_time' => '09:00', 'end_time' => '11:00'],
                        ['id' => $slot->id, 'day_of_week' => CohortSchedule::TUESDAY, 'start_time' => '09:00', 'end_time' => '11:00'],
                    ],
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['slots.1.id']);

            // Duplicate slot_key rejected.
            $duplicateKey = (string) Str::uuid();
            $this->withHeaders($auth)
                ->putJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$draft->id}", [
                    'lock_version' => 1,
                    'slots' => [
                        ['slot_key' => $duplicateKey, 'day_of_week' => CohortSchedule::MONDAY, 'start_time' => '09:00', 'end_time' => '11:00'],
                        ['slot_key' => $duplicateKey, 'day_of_week' => CohortSchedule::TUESDAY, 'start_time' => '09:00', 'end_time' => '11:00'],
                    ],
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['slots.1.slot_key']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_teacher_conflict_detection_respects_assignment_boundaries_scheduled_status_disjoint_versions_and_center_isolation(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00', 'UTC'));

        try {
            $center = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
            $otherCenter = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
            $admin = $this->createCenterAdmin($center);
            $teacher = $this->createTeacher($center);

            // Give the same teacher an active assignment in another center at the same time (must never conflict).
            $otherMembership = CenterUser::create([
                'center_id' => $otherCenter->id,
                'user_id' => $teacher->id,
                'status' => 'active',
            ]);
            $teacherRole = Role::firstOrCreate(['key' => 'teacher'], ['name' => 'Teacher']);
            $otherMembership->roles()->syncWithoutDetaching([$teacherRole->id]);
            $otherCourse = Course::factory()->forCenter($otherCenter)->published()->create(['enrollment_mode' => 'cohort_based']);
            $otherCenterCohort = Cohort::factory()->forCenter($otherCenter)->forCourse($otherCourse)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2027-03-01 00:00:00', 'UTC'),
            ]);
            TeachingAssignment::query()->create([
                'center_id' => $otherCenter->id,
                'teacher_user_id' => $teacher->id,
                'course_id' => $otherCourse->id,
                'cohort_id' => $otherCenterCohort->id,
                'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
                'role' => TeachingAssignment::ROLE_LEAD,
                'status' => TeachingAssignment::STATUS_ACTIVE,
                'effective_from' => '2026-12-10',
                'assigned_by_user_id' => $admin->id,
            ]);
            $otherCenterV1 = CohortScheduleVersion::query()->create([
                'center_id' => $otherCenter->id,
                'cohort_id' => $otherCenterCohort->id,
                'version_number' => 1,
                'status' => CohortScheduleVersion::STATUS_DRAFT,
                'timezone_snapshot' => 'Africa/Casablanca',
            ]);
            CohortSchedule::query()->create([
                'center_id' => $otherCenter->id,
                'cohort_id' => $otherCenterCohort->id,
                'schedule_version_id' => $otherCenterV1->id,
                'slot_key' => (string) Str::uuid(),
                'day_of_week' => CohortSchedule::MONDAY,
                'start_time' => '09:00:00',
                'end_time' => '11:00:00',
            ]);
            $otherCenterV1->update([
                'status' => CohortScheduleVersion::STATUS_PUBLISHED,
                'effective_from_date' => '2026-12-12',
                'effective_from_at_utc' => '2026-12-12 09:00:00.000000',
                'published_at' => '2026-12-12 09:00:00',
            ]);

            $course = Course::factory()->forCenter($center)->published()->create(['enrollment_mode' => 'cohort_based']);
            $token = auth('api')->login($admin);
            $auth = ['Authorization' => "Bearer {$token}"];

            // Cohort A: runs Dec 10 - Jan 10, teacher assigned until Dec 20 (exclusive), plus a scheduled future assignment on Cohort B.
            $cohortA = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2027-01-10 00:00:00', 'UTC'),
            ]);
            $cohortB = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2027-03-01 00:00:00', 'UTC'),
            ]);

            // Cohort A has an expired assignment (ended Dec 11) and an assignment ending at exclusive boundary Dec 20.
            TeachingAssignment::query()->create([
                'center_id' => $center->id,
                'teacher_user_id' => $teacher->id,
                'course_id' => $course->id,
                'cohort_id' => $cohortA->id,
                'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
                'role' => TeachingAssignment::ROLE_LEAD,
                'status' => TeachingAssignment::STATUS_ENDED,
                'effective_from' => '2026-12-01',
                'effective_until' => '2026-12-11',
                'assigned_by_user_id' => $admin->id,
            ]);
            TeachingAssignment::query()->create([
                'center_id' => $center->id,
                'teacher_user_id' => $teacher->id,
                'course_id' => $course->id,
                'cohort_id' => $cohortA->id,
                'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
                'role' => TeachingAssignment::ROLE_CO_TEACHER,
                'status' => TeachingAssignment::STATUS_ACTIVE,
                'effective_from' => '2026-12-12',
                'effective_until' => '2026-12-20',
                'assigned_by_user_id' => $admin->id,
            ]);

            // Publish Cohort A (Monday 09:00-11:00) -> succeeds even though otherCenterCohort has Monday 09:00-11:00.
            $aDraft = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'ca-v1']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortA->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-12',
                    'slots' => [['day_of_week' => CohortSchedule::MONDAY, 'start_time' => '09:00', 'end_time' => '11:00']],
                ])
                ->assertCreated()
                ->json('schedule_version.id');
            $this->withHeaders($auth)->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortA->id}/schedule-versions/{$aDraft}/publish", [])->assertOk();

            // Cohort B: teacher has a SCHEDULED assignment starting at Dec 20 (exclusive boundary of Cohort A's assignment!).
            $scheduledAssignment = TeachingAssignment::query()->create([
                'center_id' => $center->id,
                'teacher_user_id' => $teacher->id,
                'course_id' => $course->id,
                'cohort_id' => $cohortB->id,
                'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
                'role' => TeachingAssignment::ROLE_LEAD,
                'status' => TeachingAssignment::STATUS_SCHEDULED,
                'effective_from' => '2026-12-20',
                'assigned_by_user_id' => $admin->id,
            ]);

            // Future assignment (effective Dec 20) does not conflict with Cohort A's assignment ending at exclusive boundary Dec 20.
            $bFutureDraft = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'cb-v1']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortB->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-20',
                    'slots' => [
                        ['day_of_week' => CohortSchedule::MONDAY, 'start_time' => '09:00', 'end_time' => '11:00'],
                        ['day_of_week' => CohortSchedule::TUESDAY, 'start_time' => '09:00', 'end_time' => '11:00'],
                    ],
                ])
                ->assertCreated()
                ->json('schedule_version.id');
            $this->withHeaders($auth)->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortB->id}/schedule-versions/{$bFutureDraft}/publish", [])->assertOk();

            // Disjoint version periods on Cohort C vs Cohort B:
            // Cohort C publishes v2 (Wednesday) effective Dec 20, then v1 (Tuesday 09:00-11:00) effective Dec 12.
            // Because v2 supersedes v1 at Dec 20 (exactly when Cohort B's scheduled assignment starts), v1 and Cohort B are disjoint -> NO conflict!
            $cohortC = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2027-03-01 00:00:00', 'UTC'),
            ]);
            TeachingAssignment::query()->create([
                'center_id' => $center->id,
                'teacher_user_id' => $teacher->id,
                'course_id' => $course->id,
                'cohort_id' => $cohortC->id,
                'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
                'role' => TeachingAssignment::ROLE_LEAD,
                'status' => TeachingAssignment::STATUS_ACTIVE,
                'effective_from' => '2026-12-10',
                'assigned_by_user_id' => $admin->id,
            ]);

            // First publish v2 (Wednesday) effective Dec 20 on Cohort C.
            $cV2 = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'cc-v2']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortC->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-20',
                    'slots' => [['day_of_week' => CohortSchedule::WEDNESDAY, 'start_time' => '09:00', 'end_time' => '11:00']],
                ])
                ->assertCreated()
                ->json('schedule_version.id');
            $this->withHeaders($auth)->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortC->id}/schedule-versions/{$cV2}/publish", [])->assertOk();

            $cV1 = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'cc-v1']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortC->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-12',
                    'slots' => [['day_of_week' => CohortSchedule::TUESDAY, 'start_time' => '09:00', 'end_time' => '11:00']],
                ])
                ->assertCreated()
                ->json('schedule_version.id');
            // Superseded at Dec 20 by cV2 (Wednesday), so Tuesday never overlaps Cohort B's Dec 20+ Tuesday!
            $this->withHeaders($auth)->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortC->id}/schedule-versions/{$cV1}/publish", [])->assertOk();

            // Now verify SCHEDULED assignment effective on publication date IS included:
            // Cohort D with an active assignment tries to publish Tuesday 10:00-12:00 on Dec 20 -> conflicts with Cohort B's SCHEDULED assignment!
            $cohortD = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2027-03-01 00:00:00', 'UTC'),
            ]);
            TeachingAssignment::query()->create([
                'center_id' => $center->id,
                'teacher_user_id' => $teacher->id,
                'course_id' => $course->id,
                'cohort_id' => $cohortD->id,
                'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
                'role' => TeachingAssignment::ROLE_LEAD,
                'status' => TeachingAssignment::STATUS_ACTIVE,
                'effective_from' => '2026-12-10',
                'assigned_by_user_id' => $admin->id,
            ]);
            $dDraft = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'cd-v1']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortD->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-20',
                    'slots' => [['day_of_week' => CohortSchedule::TUESDAY, 'start_time' => '10:00', 'end_time' => '12:00']],
                ])
                ->assertCreated()
                ->json('schedule_version.id');

            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortD->id}/schedule-versions/{$dDraft}/publish", [])
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'teacher_schedule_conflict')
                ->assertJsonPath('conflicting_cohort_id', $cohortB->id);

            $this->assertSame(TeachingAssignment::STATUS_SCHEDULED, $scheduledAssignment->status);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_slot_override_replaces_cohort_team_and_conflicts_on_override_teacher(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00', 'UTC'));

        try {
            $center = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
            $admin = $this->createCenterAdmin($center);
            $cohortTeacher = $this->createTeacher($center);
            $overrideTeacher = $this->createTeacher($center);
            $course = Course::factory()->forCenter($center)->published()->create(['enrollment_mode' => 'cohort_based']);

            $cohortA = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2027-03-01 00:00:00', 'UTC'),
            ]);
            $cohortB = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2027-03-01 00:00:00', 'UTC'),
            ]);
            $cohortC = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2027-03-01 00:00:00', 'UTC'),
            ]);

            // Cohort A & B share cohortTeacher; Cohort C has overrideTeacher.
            TeachingAssignment::query()->create([
                'center_id' => $center->id,
                'teacher_user_id' => $cohortTeacher->id,
                'course_id' => $course->id,
                'cohort_id' => $cohortA->id,
                'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
                'role' => TeachingAssignment::ROLE_LEAD,
                'status' => TeachingAssignment::STATUS_ACTIVE,
                'effective_from' => '2026-12-10',
                'assigned_by_user_id' => $admin->id,
            ]);
            TeachingAssignment::query()->create([
                'center_id' => $center->id,
                'teacher_user_id' => $cohortTeacher->id,
                'course_id' => $course->id,
                'cohort_id' => $cohortB->id,
                'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
                'role' => TeachingAssignment::ROLE_LEAD,
                'status' => TeachingAssignment::STATUS_ACTIVE,
                'effective_from' => '2026-12-10',
                'assigned_by_user_id' => $admin->id,
            ]);
            TeachingAssignment::query()->create([
                'center_id' => $center->id,
                'teacher_user_id' => $overrideTeacher->id,
                'course_id' => $course->id,
                'cohort_id' => $cohortC->id,
                'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
                'role' => TeachingAssignment::ROLE_LEAD,
                'status' => TeachingAssignment::STATUS_ACTIVE,
                'effective_from' => '2026-12-10',
                'assigned_by_user_id' => $admin->id,
            ]);

            $token = auth('api')->login($admin);
            $auth = ['Authorization' => "Bearer {$token}"];

            // Publish Cohort B Monday 09:00-11:00 (taught by cohortTeacher).
            $bDraft = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'ov-b1']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortB->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-12',
                    'slots' => [['day_of_week' => CohortSchedule::MONDAY, 'start_time' => '09:00', 'end_time' => '11:00']],
                ])
                ->assertCreated()
                ->json('schedule_version.id');
            $this->withHeaders($auth)->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortB->id}/schedule-versions/{$bDraft}/publish", [])->assertOk();

            // Create Draft for Cohort A with Monday 09:00-11:00 and attach a schedule-level override for overrideTeacher.
            $aDraftRes = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'ov-a1']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortA->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-12',
                    'slots' => [['day_of_week' => CohortSchedule::MONDAY, 'start_time' => '09:00', 'end_time' => '11:00']],
                ])
                ->assertCreated();
            $aDraftId = $aDraftRes->json('schedule_version.id');
            $aSlotId = $aDraftRes->json('schedule_version.slots.0.id');

            DB::table('teaching_assignments')->insert([
                'center_id' => $center->id,
                'teacher_user_id' => $overrideTeacher->id,
                'course_id' => $course->id,
                'cohort_id' => $cohortA->id,
                'cohort_schedule_id' => $aSlotId,
                'assignment_scope' => TeachingAssignment::SCOPE_SCHEDULE,
                'role' => TeachingAssignment::ROLE_LEAD,
                'status' => TeachingAssignment::STATUS_ACTIVE,
                'effective_from' => '2026-12-10',
                'assigned_by_user_id' => $admin->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Publishing Cohort A succeeds because the slot override replaced cohortTeacher with overrideTeacher!
            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortA->id}/schedule-versions/{$aDraftId}/publish", [])
                ->assertOk();

            // Now Cohort C (taught by overrideTeacher) tries to publish Monday 10:00-12:00 -> conflicts with Cohort A's overrideTeacher!
            $cDraft = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'ov-c1']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortC->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-12',
                    'slots' => [['day_of_week' => CohortSchedule::MONDAY, 'start_time' => '10:00', 'end_time' => '12:00']],
                ])
                ->assertCreated()
                ->json('schedule_version.id');

            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortC->id}/schedule-versions/{$cDraft}/publish", [])
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'teacher_schedule_conflict')
                ->assertJsonPath('conflicting_cohort_id', $cohortA->id);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_assignment_window_overlap_without_recurring_occurrence_does_not_conflict(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00', 'UTC'));

        try {
            $center = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
            $admin = $this->createCenterAdmin($center);
            $teacher = $this->createTeacher($center);
            $course = Course::factory()->forCenter($center)->published()->create(['enrollment_mode' => 'cohort_based']);

            $cohort1 = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2027-03-01 00:00:00', 'UTC'),
            ]);
            $cohort2 = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2027-03-01 00:00:00', 'UTC'),
            ]);

            // Cohort 1 ends Dec 20 in Africa/Casablanca (2026-12-19 23:00Z).
            // Cohort 2 starts Dec 20 in Asia/Tokyo (2026-12-19 15:00Z).
            // The 8-hour overlap [2026-12-19 15:00Z, 2026-12-19 23:00Z) falls on Saturday,
            // so Thursday slots have NO recurring occurrence in that overlap -> 200 OK.
            TeachingAssignment::query()->create([
                'center_id' => $center->id,
                'teacher_user_id' => $teacher->id,
                'course_id' => $course->id,
                'cohort_id' => $cohort1->id,
                'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
                'role' => TeachingAssignment::ROLE_LEAD,
                'status' => TeachingAssignment::STATUS_ACTIVE,
                'effective_from' => '2026-12-10',
                'effective_until' => '2026-12-20',
                'assigned_by_user_id' => $admin->id,
            ]);
            TeachingAssignment::query()->create([
                'center_id' => $center->id,
                'teacher_user_id' => $teacher->id,
                'course_id' => $course->id,
                'cohort_id' => $cohort2->id,
                'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
                'role' => TeachingAssignment::ROLE_LEAD,
                'status' => TeachingAssignment::STATUS_SCHEDULED,
                'effective_from' => '2026-12-20',
                'assigned_by_user_id' => $admin->id,
            ]);

            $c1V1 = CohortScheduleVersion::query()->create([
                'center_id' => $center->id,
                'cohort_id' => $cohort1->id,
                'version_number' => 1,
                'status' => CohortScheduleVersion::STATUS_DRAFT,
                'timezone_snapshot' => 'Africa/Casablanca',
            ]);
            CohortSchedule::query()->create([
                'center_id' => $center->id,
                'cohort_id' => $cohort1->id,
                'schedule_version_id' => $c1V1->id,
                'slot_key' => (string) Str::uuid(),
                'day_of_week' => CohortSchedule::THURSDAY,
                'start_time' => '09:00:00',
                'end_time' => '11:00:00',
            ]);
            $c1V1->update([
                'status' => CohortScheduleVersion::STATUS_PUBLISHED,
                'effective_from_date' => '2026-12-12',
                'effective_from_at_utc' => '2026-12-12 09:00:00.000000',
                'published_at' => '2026-12-12 09:00:00',
            ]);

            $center->update(['timezone' => 'Asia/Tokyo']);
            $tokyoDraft = CohortScheduleVersion::query()->create([
                'center_id' => $center->id,
                'cohort_id' => $cohort2->id,
                'version_number' => 1,
                'status' => CohortScheduleVersion::STATUS_DRAFT,
                'timezone_snapshot' => 'Asia/Tokyo',
                'effective_from_date' => '2026-12-20',
            ]);
            CohortSchedule::query()->create([
                'center_id' => $center->id,
                'cohort_id' => $cohort2->id,
                'schedule_version_id' => $tokyoDraft->id,
                'slot_key' => (string) Str::uuid(),
                'day_of_week' => CohortSchedule::THURSDAY,
                'start_time' => '10:00:00',
                'end_time' => '12:00:00',
            ]);

            $token = auth('api')->login($admin);
            $this->withHeader('Authorization', "Bearer {$token}")
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort2->id}/schedule-versions/{$tokyoDraft->id}/publish", [])
                ->assertOk();
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_utc_occurrence_overlap_timezone_snapshots_and_weekday_rollover(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00', 'UTC'));

        try {
            $center = Center::factory()->create(['timezone' => 'UTC']);
            $admin = $this->createCenterAdmin($center);
            $teacher1 = $this->createTeacher($center);
            $teacher2 = $this->createTeacher($center);
            $course = Course::factory()->forCenter($center)->published()->create(['enrollment_mode' => 'cohort_based']);
            $token = auth('api')->login($admin);
            $auth = ['Authorization' => "Bearer {$token}"];

            // Part A: Same UTC occurrence across UTC vs America/New_York (EST UTC-5).
            $cUtc = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2027-02-01 00:00:00', 'UTC'),
            ]);
            $cNy = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2027-02-01 00:00:00', 'UTC'),
            ]);
            foreach ([$cUtc, $cNy] as $c) {
                TeachingAssignment::query()->create([
                    'center_id' => $center->id,
                    'teacher_user_id' => $teacher1->id,
                    'course_id' => $course->id,
                    'cohort_id' => $c->id,
                    'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
                    'role' => TeachingAssignment::ROLE_LEAD,
                    'status' => TeachingAssignment::STATUS_ACTIVE,
                    'effective_from' => '2026-12-10',
                    'assigned_by_user_id' => $admin->id,
                ]);
            }

            $vUtc = CohortScheduleVersion::query()->create([
                'center_id' => $center->id,
                'cohort_id' => $cUtc->id,
                'version_number' => 1,
                'status' => CohortScheduleVersion::STATUS_DRAFT,
                'timezone_snapshot' => 'UTC',
            ]);
            CohortSchedule::query()->create([
                'center_id' => $center->id,
                'cohort_id' => $cUtc->id,
                'schedule_version_id' => $vUtc->id,
                'slot_key' => (string) Str::uuid(),
                'day_of_week' => CohortSchedule::MONDAY,
                'start_time' => '14:00:00',
                'end_time' => '16:00:00',
            ]);
            $vUtc->update([
                'status' => CohortScheduleVersion::STATUS_PUBLISHED,
                'effective_from_date' => '2026-12-12',
                'effective_from_at_utc' => '2026-12-12 09:00:00.000000',
                'published_at' => '2026-12-12 09:00:00',
            ]);

            $center->update(['timezone' => 'America/New_York']);
            $vNy = CohortScheduleVersion::query()->create([
                'center_id' => $center->id,
                'cohort_id' => $cNy->id,
                'version_number' => 1,
                'status' => CohortScheduleVersion::STATUS_DRAFT,
                'timezone_snapshot' => 'America/New_York',
                'effective_from_date' => '2026-12-12',
            ]);
            // Monday 09:30-11:00 EST = 14:30-16:00 UTC -> overlaps 14:00-16:00 UTC!
            CohortSchedule::query()->create([
                'center_id' => $center->id,
                'cohort_id' => $cNy->id,
                'schedule_version_id' => $vNy->id,
                'slot_key' => (string) Str::uuid(),
                'day_of_week' => CohortSchedule::MONDAY,
                'start_time' => '09:30:00',
                'end_time' => '11:00:00',
            ]);
            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cNy->id}/schedule-versions/{$vNy->id}/publish", [])
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'teacher_schedule_conflict');

            // Part B: UTC weekday rollover (Sunday 20:00-22:00 America/Los_Angeles = Monday 04:00-06:00 UTC).
            $cLa = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2027-02-01 00:00:00', 'UTC'),
            ]);
            $cUtcMon = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2027-02-01 00:00:00', 'UTC'),
            ]);
            $cUtcSun = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2027-02-01 00:00:00', 'UTC'),
            ]);
            foreach ([$cLa, $cUtcMon, $cUtcSun] as $c) {
                TeachingAssignment::query()->create([
                    'center_id' => $center->id,
                    'teacher_user_id' => $teacher2->id,
                    'course_id' => $course->id,
                    'cohort_id' => $c->id,
                    'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
                    'role' => TeachingAssignment::ROLE_LEAD,
                    'status' => TeachingAssignment::STATUS_ACTIVE,
                    'effective_from' => '2026-12-10',
                    'assigned_by_user_id' => $admin->id,
                ]);
            }

            $center->update(['timezone' => 'America/Los_Angeles']);
            $vLa = CohortScheduleVersion::query()->create([
                'center_id' => $center->id,
                'cohort_id' => $cLa->id,
                'version_number' => 1,
                'status' => CohortScheduleVersion::STATUS_DRAFT,
                'timezone_snapshot' => 'America/Los_Angeles',
                'effective_from_date' => '2026-12-12',
            ]);
            CohortSchedule::query()->create([
                'center_id' => $center->id,
                'cohort_id' => $cLa->id,
                'schedule_version_id' => $vLa->id,
                'slot_key' => (string) Str::uuid(),
                'day_of_week' => CohortSchedule::SUNDAY,
                'start_time' => '20:00:00',
                'end_time' => '22:00:00',
            ]);
            $this->withHeaders($auth)->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cLa->id}/schedule-versions/{$vLa->id}/publish", [])->assertOk();

            $center->update(['timezone' => 'UTC']);
            // Same local Sunday 20:00-22:00 in UTC is 20:00-22:00 UTC Sunday (does NOT overlap Monday 04:00-06:00 UTC).
            $vUtcSun = CohortScheduleVersion::query()->create([
                'center_id' => $center->id,
                'cohort_id' => $cUtcSun->id,
                'version_number' => 1,
                'status' => CohortScheduleVersion::STATUS_DRAFT,
                'timezone_snapshot' => 'UTC',
                'effective_from_date' => '2026-12-12',
            ]);
            CohortSchedule::query()->create([
                'center_id' => $center->id,
                'cohort_id' => $cUtcSun->id,
                'schedule_version_id' => $vUtcSun->id,
                'slot_key' => (string) Str::uuid(),
                'day_of_week' => CohortSchedule::SUNDAY,
                'start_time' => '20:00:00',
                'end_time' => '22:00:00',
            ]);
            $this->withHeaders($auth)->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cUtcSun->id}/schedule-versions/{$vUtcSun->id}/publish", [])->assertOk();

            // Monday 05:00-07:00 UTC DOES overlap Sunday 20:00-22:00 PST (= Monday 04:00-06:00 UTC)!
            $vUtcMon = CohortScheduleVersion::query()->create([
                'center_id' => $center->id,
                'cohort_id' => $cUtcMon->id,
                'version_number' => 1,
                'status' => CohortScheduleVersion::STATUS_DRAFT,
                'timezone_snapshot' => 'UTC',
                'effective_from_date' => '2026-12-12',
            ]);
            CohortSchedule::query()->create([
                'center_id' => $center->id,
                'cohort_id' => $cUtcMon->id,
                'schedule_version_id' => $vUtcMon->id,
                'slot_key' => (string) Str::uuid(),
                'day_of_week' => CohortSchedule::MONDAY,
                'start_time' => '05:00:00',
                'end_time' => '07:00:00',
            ]);
            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cUtcMon->id}/schedule-versions/{$vUtcMon->id}/publish", [])
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'teacher_schedule_conflict');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_dst_transition_detects_unbounded_overlap_and_exclusive_end_avoids_conflict(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00', 'UTC'));

        try {
            $center = Center::factory()->create(['timezone' => 'UTC']);
            $admin = $this->createCenterAdmin($center);
            $dstTeacher = $this->createTeacher($center);
            $boundaryTeacher = $this->createTeacher($center);
            $course = Course::factory()->forCenter($center)->published()->create(['enrollment_mode' => 'cohort_based']);
            $token = auth('api')->login($admin);
            $auth = ['Authorization' => "Bearer {$token}"];

            // Unbounded cohorts: UTC Monday 18:00-19:00 vs America/New_York Monday 14:00-15:00.
            // In winter (EST UTC-5), 14:00-15:00 EST = 19:00-20:00 UTC (no conflict).
            // After March 14, 2027 DST spring-forward (EDT UTC-4), 14:00-15:00 EDT = 18:00-19:00 UTC (CONFLICT!).
            $cUtc = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                'ends_at' => null,
            ]);
            $cNy = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                'ends_at' => null,
            ]);
            foreach ([$cUtc, $cNy] as $c) {
                TeachingAssignment::query()->create([
                    'center_id' => $center->id,
                    'teacher_user_id' => $dstTeacher->id,
                    'course_id' => $course->id,
                    'cohort_id' => $c->id,
                    'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
                    'role' => TeachingAssignment::ROLE_LEAD,
                    'status' => TeachingAssignment::STATUS_ACTIVE,
                    'effective_from' => '2026-12-10',
                    'assigned_by_user_id' => $admin->id,
                ]);
            }

            $vUtc = CohortScheduleVersion::query()->create([
                'center_id' => $center->id,
                'cohort_id' => $cUtc->id,
                'version_number' => 1,
                'status' => CohortScheduleVersion::STATUS_DRAFT,
                'timezone_snapshot' => 'UTC',
                'effective_from_date' => '2026-12-12',
            ]);
            CohortSchedule::query()->create([
                'center_id' => $center->id,
                'cohort_id' => $cUtc->id,
                'schedule_version_id' => $vUtc->id,
                'slot_key' => (string) Str::uuid(),
                'day_of_week' => CohortSchedule::MONDAY,
                'start_time' => '18:00:00',
                'end_time' => '19:00:00',
            ]);
            $this->withHeaders($auth)->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cUtc->id}/schedule-versions/{$vUtc->id}/publish", [])->assertOk();

            $center->update(['timezone' => 'America/New_York']);
            $vNy = CohortScheduleVersion::query()->create([
                'center_id' => $center->id,
                'cohort_id' => $cNy->id,
                'version_number' => 1,
                'status' => CohortScheduleVersion::STATUS_DRAFT,
                'timezone_snapshot' => 'America/New_York',
                'effective_from_date' => '2026-12-12',
            ]);
            CohortSchedule::query()->create([
                'center_id' => $center->id,
                'cohort_id' => $cNy->id,
                'schedule_version_id' => $vNy->id,
                'slot_key' => (string) Str::uuid(),
                'day_of_week' => CohortSchedule::MONDAY,
                'start_time' => '14:00:00',
                'end_time' => '15:00:00',
            ]);
            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cNy->id}/schedule-versions/{$vNy->id}/publish", [])
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'teacher_schedule_conflict');

            // Exclusive assignment/version end on Monday 2026-12-21 does NOT conflict with Monday 2026-12-21 start.
            $center->update(['timezone' => 'UTC']);
            $cEnd = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2026-12-21 00:00:00', 'UTC'),
            ]);
            $cNext = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-21 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2027-02-01 00:00:00', 'UTC'),
            ]);
            TeachingAssignment::query()->create([
                'center_id' => $center->id,
                'teacher_user_id' => $boundaryTeacher->id,
                'course_id' => $course->id,
                'cohort_id' => $cEnd->id,
                'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
                'role' => TeachingAssignment::ROLE_LEAD,
                'status' => TeachingAssignment::STATUS_ACTIVE,
                'effective_from' => '2026-12-10',
                'effective_until' => '2026-12-21',
                'assigned_by_user_id' => $admin->id,
            ]);
            TeachingAssignment::query()->create([
                'center_id' => $center->id,
                'teacher_user_id' => $boundaryTeacher->id,
                'course_id' => $course->id,
                'cohort_id' => $cNext->id,
                'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
                'role' => TeachingAssignment::ROLE_LEAD,
                'status' => TeachingAssignment::STATUS_SCHEDULED,
                'effective_from' => '2026-12-21',
                'assigned_by_user_id' => $admin->id,
            ]);

            $vEnd = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'excl-1']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cEnd->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-12',
                    'slots' => [['day_of_week' => CohortSchedule::MONDAY, 'start_time' => '09:00', 'end_time' => '11:00']],
                ])->assertCreated()->json('schedule_version.id');
            $this->withHeaders($auth)->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cEnd->id}/schedule-versions/{$vEnd}/publish", [])->assertOk();

            $vNext = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'excl-2']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cNext->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-21',
                    'slots' => [['day_of_week' => CohortSchedule::MONDAY, 'start_time' => '09:00', 'end_time' => '11:00']],
                ])->assertCreated()->json('schedule_version.id');
            $this->withHeaders($auth)->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cNext->id}/schedule-versions/{$vNext}/publish", [])->assertOk();
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_temporal_override_inheritance_and_membership_validation_and_duplicate_future_date(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00', 'UTC'));

        try {
            $center = Center::factory()->create(['timezone' => 'UTC']);
            $admin = $this->createCenterAdmin($center);
            $cohortTeacher = $this->createTeacher($center);
            $overrideTeacher = $this->createTeacher($center);
            $course = Course::factory()->forCenter($center)->published()->create(['enrollment_mode' => 'cohort_based']);
            $token = auth('api')->login($admin);
            $auth = ['Authorization' => "Bearer {$token}"];

            $cohortA = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2027-03-01 00:00:00', 'UTC'),
            ]);
            TeachingAssignment::query()->create([
                'center_id' => $center->id,
                'teacher_user_id' => $cohortTeacher->id,
                'course_id' => $course->id,
                'cohort_id' => $cohortA->id,
                'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
                'role' => TeachingAssignment::ROLE_LEAD,
                'status' => TeachingAssignment::STATUS_ACTIVE,
                'effective_from' => '2026-12-10',
                'assigned_by_user_id' => $admin->id,
            ]);

            $aDraft = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'temp-a']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortA->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-12',
                    'slots' => [['day_of_week' => CohortSchedule::MONDAY, 'start_time' => '09:00', 'end_time' => '11:00']],
                ])->assertCreated();
            $aDraftId = $aDraft->json('schedule_version.id');
            $aSlotId = $aDraft->json('schedule_version.slots.0.id');

            // Override replaces cohortTeacher ONLY during [2026-12-21, 2026-12-28).
            DB::table('teaching_assignments')->insert([
                'center_id' => $center->id,
                'teacher_user_id' => $overrideTeacher->id,
                'course_id' => $course->id,
                'cohort_id' => $cohortA->id,
                'cohort_schedule_id' => $aSlotId,
                'assignment_scope' => TeachingAssignment::SCOPE_SCHEDULE,
                'role' => TeachingAssignment::ROLE_LEAD,
                'status' => TeachingAssignment::STATUS_SCHEDULED,
                'effective_from' => '2026-12-21',
                'effective_until' => '2026-12-28',
                'assigned_by_user_id' => $admin->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->withHeaders($auth)->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortA->id}/schedule-versions/{$aDraftId}/publish", [])->assertOk();

            // Cohort B uses cohortTeacher ONLY during [2026-12-21, 2026-12-28) -> NO conflict (override suppressed cohortTeacher)!
            $cohortB = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-21 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2026-12-28 00:00:00', 'UTC'),
            ]);
            TeachingAssignment::query()->create([
                'center_id' => $center->id,
                'teacher_user_id' => $cohortTeacher->id,
                'course_id' => $course->id,
                'cohort_id' => $cohortB->id,
                'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
                'role' => TeachingAssignment::ROLE_LEAD,
                'status' => TeachingAssignment::STATUS_SCHEDULED,
                'effective_from' => '2026-12-21',
                'effective_until' => '2026-12-28',
                'assigned_by_user_id' => $admin->id,
            ]);
            $bDraft = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'temp-b']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortB->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-21',
                    'slots' => [['day_of_week' => CohortSchedule::MONDAY, 'start_time' => '09:00', 'end_time' => '11:00']],
                ])->assertCreated()->json('schedule_version.id');
            $this->withHeaders($auth)->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortB->id}/schedule-versions/{$bDraft}/publish", [])->assertOk();

            // Cohort C uses cohortTeacher from 2026-12-28 onward (after override ends!) -> 409 conflict (inherited again)!
            $cohortC = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-28 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2027-02-01 00:00:00', 'UTC'),
            ]);
            TeachingAssignment::query()->create([
                'center_id' => $center->id,
                'teacher_user_id' => $cohortTeacher->id,
                'course_id' => $course->id,
                'cohort_id' => $cohortC->id,
                'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
                'role' => TeachingAssignment::ROLE_LEAD,
                'status' => TeachingAssignment::STATUS_SCHEDULED,
                'effective_from' => '2026-12-28',
                'assigned_by_user_id' => $admin->id,
            ]);
            $cDraft = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'temp-c']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortC->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-28',
                    'slots' => [['day_of_week' => CohortSchedule::MONDAY, 'start_time' => '09:00', 'end_time' => '11:00']],
                ])->assertCreated()->json('schedule_version.id');
            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortC->id}/schedule-versions/{$cDraft}/publish", [])
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'teacher_schedule_conflict');

            // Duplicate future effective date guard + withdrawn replacement:
            $futureV2 = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'dup-f1']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortA->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-25',
                    'slots' => [['day_of_week' => CohortSchedule::FRIDAY, 'start_time' => '09:00', 'end_time' => '11:00']],
                ])->assertCreated()->json('schedule_version.id');
            $this->withHeaders($auth)->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortA->id}/schedule-versions/{$futureV2}/publish", [])->assertOk();

            $futureV3 = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'dup-f2']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortA->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-25',
                    'slots' => [['day_of_week' => CohortSchedule::FRIDAY, 'start_time' => '14:00', 'end_time' => '16:00']],
                ])->assertCreated()->json('schedule_version.id');
            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortA->id}/schedule-versions/{$futureV3}/publish", [])
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'duplicate_future_effective_date');

            $this->withHeaders($auth)->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortA->id}/schedule-versions/{$futureV3}/discard", ['reason' => 'Blocked'])->assertOk();
            $this->withHeaders($auth)->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortA->id}/schedule-versions/{$futureV2}/withdraw", ['reason' => 'Replaced'])->assertOk();

            $futureV4 = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'dup-f4']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortA->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-25',
                    'slots' => [['day_of_week' => CohortSchedule::FRIDAY, 'start_time' => '14:00', 'end_time' => '16:00']],
                ])->assertCreated()->json('schedule_version.id');
            $this->withHeaders($auth)->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortA->id}/schedule-versions/{$futureV4}/publish", [])->assertOk();

            // Membership validation: suspended teacher membership is rejected on publish.
            CenterUser::query()
                ->where('center_id', $center->id)
                ->where('user_id', $cohortTeacher->id)
                ->update(['status' => 'suspended']);

            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortC->id}/schedule-versions/{$cDraft}/publish", [])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['teacher_user_id']);
        } finally {
            Carbon::setTestNow();
        }
    }
}
