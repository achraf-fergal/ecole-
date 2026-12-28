<?php

namespace Tests\Feature\Learning;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Cohort;
use App\Models\CohortSchedule;
use App\Models\Course;
use App\Models\Role;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ScheduleTeachingAssignmentTest extends TestCase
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

    public function test_schedule_assignment_crud_validation_roles_and_published_immutability(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00', 'UTC'));

        try {
            $center = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
            $otherCenter = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
            $admin = $this->createCenterAdmin($center);
            $lead1 = $this->createTeacher($center);
            $lead2 = $this->createTeacher($center);
            $co1 = $this->createTeacher($center);
            $co2 = $this->createTeacher($center);

            $course = Course::factory()->forCenter($center)->published()->create(['enrollment_mode' => 'cohort_based']);
            $cohort = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2027-03-01 00:00:00', 'UTC'),
            ]);
            $otherCohort = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2027-03-01 00:00:00', 'UTC'),
            ]);

            $token = auth('api')->login($admin);
            $auth = ['Authorization' => "Bearer {$token}"];

            $draftRes = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'pr4d-v1']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-15',
                    'slots' => [[
                        'day_of_week' => CohortSchedule::MONDAY,
                        'start_time' => '09:00',
                        'end_time' => '11:00',
                    ]],
                ])
                ->assertCreated();
            $versionId = $draftRes->json('schedule_version.id');
            $slotId = $draftRes->json('schedule_version.slots.0.id');

            $otherDraftRes = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'pr4d-other']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$otherCohort->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-15',
                    'slots' => [[
                        'day_of_week' => CohortSchedule::TUESDAY,
                        'start_time' => '09:00',
                        'end_time' => '11:00',
                    ]],
                ])
                ->assertCreated();
            $otherVersionId = $otherDraftRes->json('schedule_version.id');
            $otherSlotId = $otherDraftRes->json('schedule_version.slots.0.id');

            // Missing lock_version rejected for create (422).
            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$versionId}/slots/{$slotId}/teaching-assignments", [
                    'teacher_user_id' => $lead1->id,
                    'role' => TeachingAssignment::ROLE_LEAD,
                    'effective_from' => '2026-12-15',
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['lock_version']);

            // Wrong center/cohort/version/slot combinations rejected.
            $this->withHeaders($auth)
                ->postJson("/api/centers/{$otherCenter->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$versionId}/slots/{$slotId}/teaching-assignments", [
                    'teacher_user_id' => $lead1->id,
                    'role' => TeachingAssignment::ROLE_LEAD,
                    'effective_from' => '2026-12-15',
                    'lock_version' => 1,
                ])
                ->assertStatus(403);

            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$versionId}/slots/{$otherSlotId}/teaching-assignments", [
                    'teacher_user_id' => $lead1->id,
                    'role' => TeachingAssignment::ROLE_LEAD,
                    'effective_from' => '2026-12-15',
                    'lock_version' => 1,
                ])
                ->assertStatus(404);

            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$otherVersionId}/slots/{$otherSlotId}/teaching-assignments", [
                    'teacher_user_id' => $lead1->id,
                    'role' => TeachingAssignment::ROLE_LEAD,
                    'effective_from' => '2026-12-15',
                    'lock_version' => 1,
                ])
                ->assertStatus(404);

            // Create valid Lead + multiple co-teachers.
            $leadCreate = $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$versionId}/slots/{$slotId}/teaching-assignments", [
                    'teacher_user_id' => $lead1->id,
                    'role' => TeachingAssignment::ROLE_LEAD,
                    'effective_from' => '2026-12-15',
                    'effective_until' => '2027-01-15',
                    'lock_version' => 1,
                ])
                ->assertCreated()
                ->assertJsonPath('teaching_assignment.assignment_scope', TeachingAssignment::SCOPE_SCHEDULE)
                ->assertJsonPath('teaching_assignment.cohort_schedule_id', $slotId)
                ->assertJsonPath('schedule_version.lock_version', 2);
            $leadAssignmentId = $leadCreate->json('teaching_assignment.id');

            // Stale lock_version rejected on create.
            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$versionId}/slots/{$slotId}/teaching-assignments", [
                    'teacher_user_id' => $co1->id,
                    'role' => TeachingAssignment::ROLE_CO_TEACHER,
                    'effective_from' => '2026-12-15',
                    'lock_version' => 1,
                ])
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'stale_version');

            // One Lead per overlapping slot interval enforced.
            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$versionId}/slots/{$slotId}/teaching-assignments", [
                    'teacher_user_id' => $lead2->id,
                    'role' => TeachingAssignment::ROLE_LEAD,
                    'effective_from' => '2027-01-01',
                    'lock_version' => 2,
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['teacher_user_id']);

            // Exclusive effective_until boundary: Lead starting at 2027-01-15 is allowed!
            $lead2Create = $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$versionId}/slots/{$slotId}/teaching-assignments", [
                    'teacher_user_id' => $lead2->id,
                    'role' => TeachingAssignment::ROLE_LEAD,
                    'effective_from' => '2027-01-15',
                    'lock_version' => 2,
                ])
                ->assertCreated()
                ->assertJsonPath('schedule_version.lock_version', 3);
            $lead2AssignmentId = $lead2Create->json('teaching_assignment.id');

            // Multiple co-teachers allowed.
            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$versionId}/slots/{$slotId}/teaching-assignments", [
                    'teacher_user_id' => $co1->id,
                    'role' => TeachingAssignment::ROLE_CO_TEACHER,
                    'effective_from' => '2026-12-15',
                    'lock_version' => 3,
                ])
                ->assertCreated()
                ->assertJsonPath('schedule_version.lock_version', 4);
            $co2Create = $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$versionId}/slots/{$slotId}/teaching-assignments", [
                    'teacher_user_id' => $co2->id,
                    'role' => TeachingAssignment::ROLE_CO_TEACHER,
                    'effective_from' => '2026-12-15',
                    'lock_version' => 4,
                ])
                ->assertCreated()
                ->assertJsonPath('schedule_version.lock_version', 5);
            $co2AssignmentId = $co2Create->json('teaching_assignment.id');

            // List by slot returns all 4 assignments.
            $this->withHeaders($auth)
                ->getJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$versionId}/slots/{$slotId}/teaching-assignments")
                ->assertOk()
                ->assertJsonCount(4, 'teaching_assignments');

            // Missing lock_version rejected for cancel & end (including legacy endpoint).
            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$versionId}/slots/{$slotId}/teaching-assignments/{$lead2AssignmentId}/cancel", [
                    'end_reason' => 'Missing lock_version',
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['lock_version']);

            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$versionId}/slots/{$slotId}/teaching-assignments/{$co2AssignmentId}/end", [
                    'end_reason' => 'Missing lock_version',
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['lock_version']);

            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/teaching-assignments/{$co2AssignmentId}/end", [
                    'end_reason' => 'Legacy route missing lock_version',
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['lock_version']);

            // Stale lock_version rejected on cancel & end.
            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$versionId}/slots/{$slotId}/teaching-assignments/{$lead2AssignmentId}/cancel", [
                    'end_reason' => 'Stale',
                    'lock_version' => 4,
                ])
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'stale_version');

            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$versionId}/slots/{$slotId}/teaching-assignments/{$co2AssignmentId}/end", [
                    'end_reason' => 'Stale',
                    'lock_version' => 4,
                ])
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'stale_version');

            // Cancel future scheduled lead2 & end co2 while still Draft (increments lock_version).
            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$versionId}/slots/{$slotId}/teaching-assignments/{$lead2AssignmentId}/cancel", [
                    'end_reason' => 'Not needed',
                    'lock_version' => 5,
                ])
                ->assertOk()
                ->assertJsonPath('teaching_assignment.status', TeachingAssignment::STATUS_CANCELLED)
                ->assertJsonPath('schedule_version.lock_version', 6);

            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$versionId}/slots/{$slotId}/teaching-assignments/{$co2AssignmentId}/end", [
                    'end_reason' => 'Reassigned',
                    'lock_version' => 6,
                ])
                ->assertOk()
                ->assertJsonPath('teaching_assignment.status', TeachingAssignment::STATUS_ENDED)
                ->assertJsonPath('schedule_version.lock_version', 7);

            // Idempotent repeat end preserves status without incrementing lock_version.
            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$versionId}/slots/{$slotId}/teaching-assignments/{$co2AssignmentId}/end", [
                    'end_reason' => 'Repeat',
                    'lock_version' => 7,
                ])
                ->assertOk()
                ->assertJsonPath('teaching_assignment.status', TeachingAssignment::STATUS_ENDED)
                ->assertJsonPath('schedule_version.lock_version', 7);

            // Publish version -> published slot assignments become immutable!
            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$versionId}/publish", [])
                ->assertOk();

            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$versionId}/slots/{$slotId}/teaching-assignments", [
                    'teacher_user_id' => $co2->id,
                    'role' => TeachingAssignment::ROLE_ASSISTANT,
                    'effective_from' => '2026-12-15',
                    'lock_version' => 8,
                ])
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'invalid_lifecycle_state');

            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$versionId}/slots/{$slotId}/teaching-assignments/{$leadAssignmentId}/end", [
                    'end_reason' => 'Should fail',
                    'lock_version' => 8,
                ])
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'invalid_lifecycle_state');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_override_replaces_cohort_team_and_resumes_inheritance_and_revision_cloning_preserves_lineage(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00', 'UTC'));

        try {
            $center = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
            $admin = $this->createCenterAdmin($center);
            $cohortTeacher = $this->createTeacher($center);
            $overrideTeacher = $this->createTeacher($center);
            $courseTeacher = $this->createTeacher($center);

            $course = Course::factory()->forCenter($center)->published()->create(['enrollment_mode' => 'cohort_based']);
            $cohortA = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2027-03-01 00:00:00', 'UTC'),
            ]);

            // Course-level assignment never books recurring slots, and is NOT cloned to draft slots.
            TeachingAssignment::query()->create([
                'center_id' => $center->id,
                'teacher_user_id' => $courseTeacher->id,
                'course_id' => $course->id,
                'cohort_id' => null,
                'assignment_scope' => TeachingAssignment::SCOPE_COURSE,
                'role' => TeachingAssignment::ROLE_COURSE_INSTRUCTOR,
                'status' => TeachingAssignment::STATUS_ACTIVE,
                'effective_from' => '2026-12-10',
                'assigned_by_user_id' => $admin->id,
            ]);

            // Cohort-level default assignment.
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

            $token = auth('api')->login($admin);
            $auth = ['Authorization' => "Bearer {$token}"];

            $v1Res = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'clone-v1']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortA->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-15',
                    'slots' => [
                        ['day_of_week' => CohortSchedule::MONDAY, 'start_time' => '09:00', 'end_time' => '11:00'],
                        ['day_of_week' => CohortSchedule::WEDNESDAY, 'start_time' => '09:00', 'end_time' => '11:00'],
                    ],
                ])
                ->assertCreated();
            $v1Id = $v1Res->json('schedule_version.id');
            $monSlotId = $v1Res->json('schedule_version.slots.0.id');
            $monSlotKey = $v1Res->json('schedule_version.slots.0.slot_key');

            // Add schedule override on Monday slot for [2026-12-21, 2026-12-28).
            $overrideCreate = $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortA->id}/schedule-versions/{$v1Id}/slots/{$monSlotId}/teaching-assignments", [
                    'teacher_user_id' => $overrideTeacher->id,
                    'role' => TeachingAssignment::ROLE_LEAD,
                    'effective_from' => '2026-12-21',
                    'effective_until' => '2026-12-28',
                    'lock_version' => 1,
                ])
                ->assertCreated();
            $sourceOverrideId = $overrideCreate->json('teaching_assignment.id');

            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortA->id}/schedule-versions/{$v1Id}/publish", [])
                ->assertOk();

            // Cohort B using cohortTeacher on Monday 09:00-11:00 during [2026-12-21, 2026-12-28) succeeds (override replaced cohortTeacher).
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
            $bDraft = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'clone-b1']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortB->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-21',
                    'slots' => [['day_of_week' => CohortSchedule::MONDAY, 'start_time' => '09:00', 'end_time' => '11:00']],
                ])->assertCreated()->json('schedule_version.id');
            $this->withHeaders($auth)->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortB->id}/schedule-versions/{$bDraft}/publish", [])->assertOk();

            // Cohort C using cohortTeacher on Monday 09:00-11:00 from Dec 28 onward (after override ends) -> 409 conflict!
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
            $cDraft = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'clone-c1']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortC->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-28',
                    'slots' => [['day_of_week' => CohortSchedule::MONDAY, 'start_time' => '09:00', 'end_time' => '11:00']],
                ])->assertCreated()->json('schedule_version.id');
            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortC->id}/schedule-versions/{$cDraft}/publish", [])
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'teacher_schedule_conflict');

            // Create Draft v2 for Cohort A effective 2026-12-24:
            // Clones Monday slot's override clipped to [2026-12-24, 2026-12-28), with copied_from_assignment_id = $sourceOverrideId!
            // Wednesday slot (no override) creates NO empty override rows, and Course/Cohort defaults are NOT copied.
            $v2Res = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'clone-v2']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortA->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-24',
                ])
                ->assertCreated();
            $v2Id = $v2Res->json('schedule_version.id');
            $v2MonSlot = collect($v2Res->json('schedule_version.slots'))->firstWhere('slot_key', $monSlotKey);
            $v2WedSlot = collect($v2Res->json('schedule_version.slots'))->firstWhere('day_of_week', CohortSchedule::WEDNESDAY);

            $this->withHeaders($auth)
                ->getJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortA->id}/schedule-versions/{$v2Id}/slots/{$v2MonSlot['id']}/teaching-assignments")
                ->assertOk()
                ->assertJsonCount(1, 'teaching_assignments')
                ->assertJsonPath('teaching_assignments.0.copied_from_assignment_id', $sourceOverrideId)
                ->assertJsonPath('teaching_assignments.0.effective_from', '2026-12-24')
                ->assertJsonPath('teaching_assignments.0.effective_until', '2026-12-28');

            $this->withHeaders($auth)
                ->getJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortA->id}/schedule-versions/{$v2Id}/slots/{$v2WedSlot['id']}/teaching-assignments")
                ->assertOk()
                ->assertJsonCount(0, 'teaching_assignments');

            // Removing Monday slot from Draft v2 atomically removes its Draft assignments before deleting the slot,
            // while preserving v1's published slot and source override untouched.
            $this->withHeaders($auth)
                ->putJson("/api/centers/{$center->slug}/admin/cohorts/{$cohortA->id}/schedule-versions/{$v2Id}", [
                    'lock_version' => 1,
                    'slots' => [[
                        'id' => $v2WedSlot['id'],
                        'slot_key' => $v2WedSlot['slot_key'],
                        'day_of_week' => CohortSchedule::WEDNESDAY,
                        'start_time' => '09:00',
                        'end_time' => '11:00',
                    ]],
                ])
                ->assertOk()
                ->assertJsonCount(1, 'schedule_version.slots');

            $this->assertDatabaseMissing('cohort_schedules', ['id' => $v2MonSlot['id']]);
            $this->assertDatabaseHas('teaching_assignments', ['id' => $sourceOverrideId]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_schedule_assignment_enforces_version_start_and_exclusive_end_boundaries(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00', 'UTC'));

        try {
            $center = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
            $admin = $this->createCenterAdmin($center);
            $teacher1 = $this->createTeacher($center);
            $teacher2 = $this->createTeacher($center);

            $course = Course::factory()->forCenter($center)->published()->create(['enrollment_mode' => 'cohort_based']);
            $cohort = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2027-02-01 00:00:00', 'Africa/Casablanca')->utc(),
            ]);

            $token = auth('api')->login($admin);
            $auth = ['Authorization' => "Bearer {$token}"];

            $draftRes = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'bounds-v1']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-20',
                    'slots' => [[
                        'day_of_week' => CohortSchedule::MONDAY,
                        'start_time' => '09:00',
                        'end_time' => '11:00',
                    ]],
                ])
                ->assertCreated();
            $versionId = $draftRes->json('schedule_version.id');
            $slotId = $draftRes->json('schedule_version.slots.0.id');

            // 1. Assignment start before version start (2026-12-19 < 2026-12-20) -> rejected (422).
            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$versionId}/slots/{$slotId}/teaching-assignments", [
                    'teacher_user_id' => $teacher1->id,
                    'role' => TeachingAssignment::ROLE_LEAD,
                    'effective_from' => '2026-12-19',
                    'lock_version' => 1,
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['effective_from']);

            // 2. Assignment start at exclusive version end (2027-02-01) -> rejected (422).
            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$versionId}/slots/{$slotId}/teaching-assignments", [
                    'teacher_user_id' => $teacher1->id,
                    'role' => TeachingAssignment::ROLE_LEAD,
                    'effective_from' => '2027-02-01',
                    'lock_version' => 1,
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['effective_from']);

            // 3. Assignment end beyond version end (2027-02-02 > 2027-02-01) -> rejected (422).
            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$versionId}/slots/{$slotId}/teaching-assignments", [
                    'teacher_user_id' => $teacher1->id,
                    'role' => TeachingAssignment::ROLE_LEAD,
                    'effective_from' => '2026-12-20',
                    'effective_until' => '2027-02-02',
                    'lock_version' => 1,
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['effective_until']);

            // 4. Assignment start at version start (2026-12-20) and end equal to version end (2027-02-01) -> accepted (201).
            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$versionId}/slots/{$slotId}/teaching-assignments", [
                    'teacher_user_id' => $teacher1->id,
                    'role' => TeachingAssignment::ROLE_LEAD,
                    'effective_from' => '2026-12-20',
                    'effective_until' => '2027-02-01',
                    'lock_version' => 1,
                ])
                ->assertCreated()
                ->assertJsonPath('schedule_version.lock_version', 2);

            // 5. Co-teacher with start at version start and null effective_until is also accepted.
            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$versionId}/slots/{$slotId}/teaching-assignments", [
                    'teacher_user_id' => $teacher2->id,
                    'role' => TeachingAssignment::ROLE_CO_TEACHER,
                    'effective_from' => '2026-12-20',
                    'lock_version' => 2,
                ])
                ->assertCreated()
                ->assertJsonPath('schedule_version.lock_version', 3);
        } finally {
            Carbon::setTestNow();
        }
    }
    public function test_same_teacher_can_teach_overlapping_online_cohorts_but_not_mixed_delivery_modes(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00', 'UTC'));
    
        try {
            $center = Center::factory()->create([
                'timezone' => 'Africa/Casablanca',
            ]);
    
            $admin = $this->createCenterAdmin($center);
            $teacher = $this->createTeacher($center);
    
            $course = Course::factory()
                ->forCenter($center)
                ->published()
                ->create([
                    'enrollment_mode' => 'cohort_based',
                    'study_format' => 'hybrid',
                ]);
    
            $token = auth('api')->login($admin);
            $auth = [
                'Authorization' => "Bearer {$token}",
            ];
    
            $makeCohort = function (string $name) use ($center, $course): Cohort {
                return Cohort::factory()
                    ->forCenter($center)
                    ->forCourse($course)
                    ->create([
                        'name' => $name,
                        'status' => Cohort::STATUS_OPEN,
                        'starts_at' => Carbon::parse('2026-12-15 00:00:00', 'UTC'),
                        'ends_at' => Carbon::parse('2027-03-01 00:00:00', 'UTC'),
                    ]);
            };
    
            $makeDraft = function (
                Cohort $cohort,
                string $deliveryMode,
                string $idempotencyKey
            ) use ($center, $auth): int {
                $response = $this->withHeaders(array_merge($auth, [
                    'Idempotency-Key' => $idempotencyKey,
                ]))->postJson(
                    "/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions",
                    [
                        'effective_from_date' => '2026-12-15',
                        'slots' => [[
                            'day_of_week' => CohortSchedule::MONDAY,
                            'start_time' => '09:00',
                            'end_time' => '11:00',
                            'delivery_mode' => $deliveryMode,
                            'location_label' => $deliveryMode === 'in_person'
                                ? 'Room 101'
                                : null,
                        ]],
                    ]
                );
    
                $response->assertCreated();
    
                return (int) $response->json('schedule_version.id');
            };
    
            $assignTeacher = function (Cohort $cohort) use (
                $center,
                $course,
                $teacher,
                $admin
            ): void {
                TeachingAssignment::query()->create([
                    'center_id' => $center->id,
                    'teacher_user_id' => $teacher->id,
                    'course_id' => $course->id,
                    'cohort_id' => $cohort->id,
                    'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
                    'role' => TeachingAssignment::ROLE_LEAD,
                    'status' => TeachingAssignment::STATUS_ACTIVE,
                    'effective_from' => '2026-12-15',
                    'assigned_by_user_id' => $admin->id,
                ]);
            };
    
            $publish = function (Cohort $cohort, int $versionId) use (
                $center,
                $auth
            ) {
                return $this->withHeaders($auth)->postJson(
                    "/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$versionId}/publish",
                    []
                );
            };
    
            /*
             * Case 1:
             * Online + Online, same teacher, same Monday 09:00-11:00.
             * Both groups must be publishable.
             */
            $onlineA = $makeCohort('Online Group A');
            $versionA = $makeDraft($onlineA, 'online', 'online-group-a');
    
            $assignTeacher($onlineA);
    
            $publish($onlineA, $versionA)->assertOk();
    
            $onlineB = $makeCohort('Online Group B');
            $versionB = $makeDraft($onlineB, 'online', 'online-group-b');
    
            $assignTeacher($onlineB);
    
            $publish($onlineB, $versionB)->assertOk();
    
            /*
             * Case 2:
             * Online + In-person, same teacher, same time.
             * Publication must be rejected.
             */
            $physicalC = $makeCohort('Physical Group C');
            $versionC = $makeDraft($physicalC, 'in_person', 'physical-group-c');
    
            $assignTeacher($physicalC);
    
            $publish($physicalC, $versionC)
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'teacher_schedule_conflict');
    
            /*
             * Case 3:
             * The online schedule is already published without a teacher.
             * Assigning the same teacher afterwards must also be allowed.
             */
            $onlineD = $makeCohort('Online Group D');
            $versionD = $makeDraft($onlineD, 'online', 'online-group-d');
    
            $publish($onlineD, $versionD)->assertOk();
    
            $this->withHeaders($auth)
                ->patchJson(
                    "/api/centers/{$center->slug}/admin/cohorts/{$onlineD->id}",
                    ['teacher_user_id' => $teacher->id]
                )
                ->assertOk();
    
            /*
             * Case 4:
             * Assigning that teacher afterwards to an overlapping
             * in-person group must still be rejected.
             */
            $physicalE = $makeCohort('Physical Group E');
            $versionE = $makeDraft($physicalE, 'in_person', 'physical-group-e');
    
            $publish($physicalE, $versionE)->assertOk();
    
            $this->withHeaders($auth)
                ->patchJson(
                    "/api/centers/{$center->slug}/admin/cohorts/{$physicalE->id}",
                    ['teacher_user_id' => $teacher->id]
                )
                ->assertStatus(409)
                ->assertJsonPath('error_code', 'teacher_schedule_conflict');
    
        } finally {
            Carbon::setTestNow();
        }
    }




















































































    public function test_admin_timetable_is_center_scoped_and_filters_published_group_events(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00', 'UTC'));

        try {
            $center = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
            $otherCenter = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
            $admin = $this->createCenterAdmin($center);
            $otherAdmin = $this->createCenterAdmin($otherCenter);
            $teacher = $this->createTeacher($center);
            $courseOnlyTeacher = $this->createTeacher($center);
            $course = Course::factory()->forCenter($center)->published()->create(['enrollment_mode' => 'cohort_based']);
            $cohort = Cohort::factory()->forCenter($center)->forCourse($course)->create([
                'status' => Cohort::STATUS_OPEN,
                'starts_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
                'ends_at' => Carbon::parse('2027-03-01 00:00:00', 'UTC'),
                'code' => 'GRP-ADMIN-CAL',
            ]);

            TeachingAssignment::query()->create([
                'center_id' => $center->id,
                'teacher_user_id' => $courseOnlyTeacher->id,
                'course_id' => $course->id,
                'assignment_scope' => TeachingAssignment::SCOPE_COURSE,
                'role' => TeachingAssignment::ROLE_COURSE_INSTRUCTOR,
                'status' => TeachingAssignment::STATUS_ACTIVE,
                'effective_from' => '2026-12-10',
                'assigned_by_user_id' => $admin->id,
            ]);
            TeachingAssignment::query()->create([
                'center_id' => $center->id,
                'teacher_user_id' => $teacher->id,
                'course_id' => $course->id,
                'cohort_id' => $cohort->id,
                'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
                'role' => TeachingAssignment::ROLE_LEAD,
                'status' => TeachingAssignment::STATUS_ACTIVE,
                'effective_from' => '2026-12-10',
                'assigned_by_user_id' => $admin->id,
            ]);

            $auth = ['Authorization' => 'Bearer '.auth('api')->login($admin)];
            $version = $this->withHeaders(array_merge($auth, ['Idempotency-Key' => 'admin-calendar-version']))
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions", [
                    'effective_from_date' => '2026-12-15',
                    'slots' => [[
                        'day_of_week' => CohortSchedule::MONDAY,
                        'start_time' => '09:00',
                        'end_time' => '10:30',
                        'delivery_mode' => 'in_person',
                        'location_label' => 'Room 12',
                    ]],
                ])->assertCreated()->json('schedule_version.id');
            $this->withHeaders($auth)
                ->postJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedule-versions/{$version}/publish", [])
                ->assertOk();

            $url = "/api/centers/{$center->slug}/admin/timetable?week_date=2026-12-21";
            $response = $this->withHeaders($auth)->getJson($url)->assertOk()
                ->assertJsonPath('data.center.id', $center->id)
                ->assertJsonPath('data.week_start', '2026-12-21')
                ->assertJsonPath('data.events.0.course_id', $course->id)
                ->assertJsonPath('data.events.0.cohort_id', $cohort->id)
                ->assertJsonPath('data.events.0.cohort_code', 'GRP-ADMIN-CAL')
                ->assertJsonPath('data.events.0.location', 'Room 12');

            $this->assertSame([$teacher->id], collect($response->json('data.events.0.teachers'))->pluck('id')->all());
            $this->assertNotContains($courseOnlyTeacher->id, collect($response->json('data.events.0.teachers'))->pluck('id')->all());

            $this->withHeaders($auth)->getJson($url."&course_id={$course->id}&cohort_id={$cohort->id}&teacher_id={$teacher->id}")
                ->assertOk()->assertJsonCount(1, 'data.events');
            $this->withHeaders($auth)->getJson($url.'&teacher_id='.$courseOnlyTeacher->id)
                ->assertOk()->assertJsonCount(0, 'data.events');

            $otherAuth = ['Authorization' => 'Bearer '.auth('api')->login($otherAdmin)];
            $this->withHeaders($otherAuth)->getJson($url)->assertForbidden();
        } finally {
            Carbon::setTestNow();
        }
    }
}
