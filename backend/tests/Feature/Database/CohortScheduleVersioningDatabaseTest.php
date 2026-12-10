<?php

namespace Tests\Feature\Database;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Cohort;
use App\Models\CohortSchedule;
use App\Models\CohortScheduleVersion;
use App\Models\Course;
use App\Models\Role;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class CohortScheduleVersioningDatabaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('PRAGMA foreign_keys = ON');
        }
    }

    private function createTeacherMember(Center $center): User
    {
        $teacher = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::create([
            'center_id' => $center->id,
            'user_id' => $teacher->id,
            'status' => 'active',
        ]);
        $role = Role::firstOrCreate(['key' => 'teacher'], ['name' => 'Teacher']);
        $membership->roles()->syncWithoutDetaching([$role->id]);

        return $teacher;
    }

    public function test_schema_columns_and_sqlite_foreign_key_enforcement(): void
    {
        $this->assertTrue(Schema::hasColumns('cohort_schedule_versions', [
            'id',
            'center_id',
            'cohort_id',
            'version_number',
            'status',
            'effective_from_date',
            'effective_until_date',
            'published_effective_at_utc',
            'superseded_at_utc',
            'copied_from_version_id',
            'published_at',
            'published_by_user_id',
            'withdrawn_at',
            'withdrawn_by_user_id',
            'withdraw_reason',
            'discarded_at',
            'discarded_by_user_id',
            'discard_reason',
            'is_baseline_backfill',
            'active_draft_cohort_id',
        ]));

        $this->assertTrue(Schema::hasColumns('cohort_schedules', [
            'schedule_version_id',
            'slot_key',
            'copied_from_schedule_id',
        ]));

        $this->assertTrue(Schema::hasColumn('teaching_assignments', 'copied_from_assignment_id'));

        if (DB::connection()->getDriverName() === 'sqlite') {
            $fkEnabled = DB::selectOne('PRAGMA foreign_keys');
            $this->assertSame(1, (int) $fkEnabled->foreign_keys);
        }
    }

    public function test_duplicate_slots_are_rejected_within_version_and_allowed_across_versions(): void
    {
        $center = Center::factory()->create();
        $course = Course::factory()->forCenter($center)->create();
        $cohort = Cohort::factory()->forCenter($center)->forCourse($course)->create(['status' => Cohort::STATUS_OPEN]);

        $v1 = CohortScheduleVersion::create([
            'center_id' => $center->id,
            'cohort_id' => $cohort->id,
            'version_number' => 1,
            'status' => CohortScheduleVersion::STATUS_PUBLISHED,
            'effective_from_date' => '2026-12-01',
            'published_effective_at_utc' => now(),
        ]);

        // Use a draft v2 so we can test within-version duplicate vs across-version duplicate
        $v2 = CohortScheduleVersion::create([
            'center_id' => $center->id,
            'cohort_id' => $cohort->id,
            'version_number' => 2,
            'status' => CohortScheduleVersion::STATUS_DRAFT,
            'copied_from_version_id' => $v1->id,
        ]);

        $slotV2 = CohortSchedule::create([
            'center_id' => $center->id,
            'cohort_id' => $cohort->id,
            'schedule_version_id' => $v2->id,
            'slot_key' => (string) Str::uuid(),
            'day_of_week' => CohortSchedule::MONDAY,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
        ]);

        // Duplicate within same version v2 must fail
        try {
            CohortSchedule::create([
                'center_id' => $center->id,
                'cohort_id' => $cohort->id,
                'schedule_version_id' => $v2->id,
                'slot_key' => (string) Str::uuid(),
                'day_of_week' => CohortSchedule::MONDAY,
                'start_time' => '09:00:00',
                'end_time' => '11:30:00',
            ]);
            $this->fail('Expected QueryException for duplicate slot within same version.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        // Same day_of_week + start_time in a new version (after v2 is published and v3 is draft) must succeed
        $v2->update([
            'status' => CohortScheduleVersion::STATUS_PUBLISHED,
            'effective_from_date' => '2026-12-10',
            'published_effective_at_utc' => now(),
        ]);

        $v3 = CohortScheduleVersion::create([
            'center_id' => $center->id,
            'cohort_id' => $cohort->id,
            'version_number' => 3,
            'status' => CohortScheduleVersion::STATUS_DRAFT,
            'copied_from_version_id' => $v2->id,
        ]);

        $slotV3 = CohortSchedule::create([
            'center_id' => $center->id,
            'cohort_id' => $cohort->id,
            'schedule_version_id' => $v3->id,
            'slot_key' => $slotV2->slot_key,
            'copied_from_schedule_id' => $slotV2->id,
            'day_of_week' => CohortSchedule::MONDAY,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
        ]);

        $this->assertSame($slotV2->slot_key, $slotV3->slot_key);
        $this->assertSame($slotV2->id, $slotV3->copied_from_schedule_id);
    }

    public function test_one_draft_per_cohort_and_published_immutability_and_discarded_retention(): void
    {
        $center = Center::factory()->create();
        $admin = User::factory()->create(['email_verified_at' => now()]);
        $teacher = $this->createTeacherMember($center);
        $course = Course::factory()->forCenter($center)->create();
        $cohort = Cohort::factory()->forCenter($center)->forCourse($course)->create(['status' => Cohort::STATUS_OPEN]);

        $draft1 = CohortScheduleVersion::create([
            'center_id' => $center->id,
            'cohort_id' => $cohort->id,
            'version_number' => 1,
            'status' => CohortScheduleVersion::STATUS_DRAFT,
        ]);

        // Second concurrent draft for the same cohort must fail
        try {
            CohortScheduleVersion::create([
                'center_id' => $center->id,
                'cohort_id' => $cohort->id,
                'version_number' => 2,
                'status' => CohortScheduleVersion::STATUS_DRAFT,
            ]);
            $this->fail('Expected QueryException for second draft on same cohort.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $slot = CohortSchedule::create([
            'center_id' => $center->id,
            'cohort_id' => $cohort->id,
            'schedule_version_id' => $draft1->id,
            'slot_key' => (string) Str::uuid(),
            'day_of_week' => CohortSchedule::TUESDAY,
            'start_time' => '10:00:00',
            'end_time' => '12:00:00',
        ]);

        $assignment = TeachingAssignment::create([
            'center_id' => $center->id,
            'teacher_user_id' => $teacher->id,
            'course_id' => $course->id,
            'cohort_id' => $cohort->id,
            'cohort_schedule_id' => $slot->id,
            'assignment_scope' => TeachingAssignment::SCOPE_SCHEDULE,
            'role' => TeachingAssignment::ROLE_LEAD,
            'status' => TeachingAssignment::STATUS_SCHEDULED,
        ]);

        // Discard draft1: parent version, slot, and assignment snapshot remain retained
        $draft1->update([
            'status' => CohortScheduleVersion::STATUS_DISCARDED,
            'discarded_at' => now(),
            'discarded_by_user_id' => $admin->id,
            'discard_reason' => 'Replaced before launch',
        ]);

        $this->assertDatabaseHas('cohort_schedule_versions', [
            'id' => $draft1->id,
            'status' => CohortScheduleVersion::STATUS_DISCARDED,
            'discard_reason' => 'Replaced before launch',
        ]);
        $this->assertDatabaseHas('cohort_schedules', ['id' => $slot->id, 'schedule_version_id' => $draft1->id]);
        $this->assertDatabaseHas('teaching_assignments', ['id' => $assignment->id, 'cohort_schedule_id' => $slot->id]);

        // Discarded slot cannot be modified or deleted
        try {
            DB::table('cohort_schedules')->where('id', $slot->id)->update(['location_label' => 'Tampered']);
            $this->fail('Expected QueryException modifying discarded slot.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        // New draft can be created with version_number 2 (never reusing 1)
        $draft2 = CohortScheduleVersion::create([
            'center_id' => $center->id,
            'cohort_id' => $cohort->id,
            'version_number' => 2,
            'status' => CohortScheduleVersion::STATUS_PUBLISHED,
            'effective_from_date' => '2026-12-10',
            'published_effective_at_utc' => now(),
            'published_at' => now(),
            'published_by_user_id' => $admin->id,
        ]);

        // Published version cannot mutate effective_from_date or be deleted
        try {
            DB::table('cohort_schedule_versions')->where('id', $draft2->id)->update(['effective_from_date' => '2026-12-11']);
            $this->fail('Expected QueryException mutating published effective_from_date.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        try {
            DB::table('cohort_schedule_versions')->where('id', $draft2->id)->delete();
            $this->fail('Expected QueryException deleting published version.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        // Published -> withdrawn transition with actor/reason is allowed
        $draft2->update([
            'status' => CohortScheduleVersion::STATUS_WITHDRAWN,
            'withdrawn_at' => now(),
            'withdrawn_by_user_id' => $admin->id,
            'withdraw_reason' => 'Holiday week adjustment',
        ]);
        $this->assertSame(CohortScheduleVersion::STATUS_WITHDRAWN, $draft2->fresh()->status);
    }

    public function test_idempotent_and_interrupted_backfill_preserves_ids_and_fks_and_blocks_unsafe_rollback(): void
    {
        $finalizeMigration = require database_path('migrations/2026_12_10_000003_finalize_cohort_schedule_versioning_constraints.php');
        // Roll back finalization to simulate pre-finalization legacy data
        $finalizeMigration->down();

        $center = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
        $teacher = $this->createTeacherMember($center);
        $course = Course::factory()->forCenter($center)->create();

        $draftCohort = Cohort::factory()->forCenter($center)->forCourse($course)->create(['status' => Cohort::STATUS_DRAFT]);
        $openCohort = Cohort::factory()->forCenter($center)->forCourse($course)->create([
            'status' => Cohort::STATUS_OPEN,
            'starts_at' => Carbon::parse('2026-12-10 23:30:00', 'UTC'), // 2026-12-11 00:30 in Africa/Casablanca
            'ends_at' => Carbon::parse('2027-01-10 23:30:00', 'UTC'),
        ]);
        $completedCohort = Cohort::factory()->forCenter($center)->forCourse($course)->create([
            'status' => Cohort::STATUS_COMPLETED,
            'starts_at' => Carbon::parse('2026-09-01 09:00:00', 'UTC'),
            'ends_at' => Carbon::parse('2026-11-01 18:00:00', 'UTC'),
        ]);
        $emptyCohort = Cohort::factory()->forCenter($center)->forCourse($course)->create(['status' => Cohort::STATUS_OPEN]);

        $draftSlotId = DB::table('cohort_schedules')->insertGetId([
            'center_id' => $center->id,
            'cohort_id' => $draftCohort->id,
            'day_of_week' => CohortSchedule::MONDAY,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $openSlotId1 = DB::table('cohort_schedules')->insertGetId([
            'center_id' => $center->id,
            'cohort_id' => $openCohort->id,
            'day_of_week' => CohortSchedule::WEDNESDAY,
            'start_time' => '14:00:00',
            'end_time' => '16:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $openSlotId2 = DB::table('cohort_schedules')->insertGetId([
            'center_id' => $center->id,
            'cohort_id' => $openCohort->id,
            'day_of_week' => CohortSchedule::FRIDAY,
            'start_time' => '14:00:00',
            'end_time' => '16:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $completedSlotId = DB::table('cohort_schedules')->insertGetId([
            'center_id' => $center->id,
            'cohort_id' => $completedCohort->id,
            'day_of_week' => CohortSchedule::SATURDAY,
            'start_time' => '10:00:00',
            'end_time' => '12:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $assignment = TeachingAssignment::create([
            'center_id' => $center->id,
            'teacher_user_id' => $teacher->id,
            'course_id' => $course->id,
            'cohort_id' => $openCohort->id,
            'cohort_schedule_id' => $openSlotId1,
            'assignment_scope' => TeachingAssignment::SCOPE_SCHEDULE,
            'role' => TeachingAssignment::ROLE_LEAD,
            'status' => TeachingAssignment::STATUS_ACTIVE,
        ]);

        // Dry run must leave all schedule_version_id values null
        $this->artisan('cohort-schedules:backfill-versions', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(4, DB::table('cohort_schedules')->whereNull('schedule_version_id')->count());

        // Simulate interrupted backfill: baseline version exists for openCohort with 1 of 2 slots updated
        $partialVersionId = DB::table('cohort_schedule_versions')->insertGetId([
            'center_id' => $center->id,
            'cohort_id' => $openCohort->id,
            'version_number' => 1,
            'status' => CohortScheduleVersion::STATUS_PUBLISHED,
            'effective_from_date' => '2026-12-11',
            'published_effective_at_utc' => Carbon::parse('2026-12-10 23:30:00', 'UTC'),
            'is_baseline_backfill' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('cohort_schedules')->where('id', $openSlotId1)->update([
            'schedule_version_id' => $partialVersionId,
            'slot_key' => (string) Str::uuid(),
        ]);

        // Run actual backfill twice (resumes interrupted cohort + idempotent on repeat)
        $this->artisan('cohort-schedules:backfill-versions')->assertSuccessful();
        $this->artisan('cohort-schedules:backfill-versions')->assertSuccessful();

        $this->assertSame(0, DB::table('cohort_schedules')->whereNull('schedule_version_id')->count());
        $this->assertSame(0, DB::table('cohort_schedules')->whereNull('slot_key')->count());

        // Empty cohort must not have any fabricated schedule version
        $this->assertSame(0, CohortScheduleVersion::where('cohort_id', $emptyCohort->id)->count());

        // Draft cohort -> draft baseline; Open cohort -> published with Casablanca date 2026-12-11; Completed -> superseded
        $this->assertDatabaseHas('cohort_schedule_versions', [
            'cohort_id' => $draftCohort->id,
            'status' => CohortScheduleVersion::STATUS_DRAFT,
            'effective_from_date' => null,
        ]);
        $this->assertDatabaseHas('cohort_schedule_versions', [
            'id' => $partialVersionId,
            'cohort_id' => $openCohort->id,
            'status' => CohortScheduleVersion::STATUS_PUBLISHED,
            'effective_from_date' => '2026-12-11',
        ]);
        $this->assertDatabaseHas('cohort_schedule_versions', [
            'cohort_id' => $completedCohort->id,
            'status' => CohortScheduleVersion::STATUS_SUPERSEDED,
        ]);

        // Original schedule IDs and TeachingAssignment FK are preserved
        $this->assertSame($partialVersionId, (int) DB::table('cohort_schedules')->where('id', $openSlotId2)->value('schedule_version_id'));
        $this->assertSame($openSlotId1, (int) $assignment->fresh()->cohort_schedule_id);
        $this->assertDatabaseHas('cohort_schedules', ['id' => $draftSlotId]);
        $this->assertDatabaseHas('cohort_schedules', ['id' => $completedSlotId]);

        // Finalize constraints now succeeds
        $finalizeMigration->up();

        // Adding a v2 version blocks unsafe rollback
        CohortScheduleVersion::create([
            'center_id' => $center->id,
            'cohort_id' => $openCohort->id,
            'version_number' => 2,
            'status' => CohortScheduleVersion::STATUS_DRAFT,
            'copied_from_version_id' => $partialVersionId,
        ]);

        $this->expectException(RuntimeException::class);
        $finalizeMigration->down();
    }

    public function test_destructive_save_schedules_endpoint_is_paused_with_conflict(): void
    {
        $center = Center::factory()->create();
        $admin = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::create([
            'center_id' => $center->id,
            'user_id' => $admin->id,
            'status' => 'active',
        ]);
        $adminRole = Role::firstOrCreate(['key' => 'center_admin'], ['name' => 'Center Admin']);
        $membership->roles()->syncWithoutDetaching([$adminRole->id]);

        $course = Course::factory()->forCenter($center)->published()->create(['enrollment_mode' => 'cohort_based']);
        $cohort = Cohort::factory()->forCenter($center)->forCourse($course)->create(['status' => Cohort::STATUS_OPEN]);
        $schedule = CohortSchedule::factory()->forCohort($cohort)->create();

        $token = auth('api')->login($admin);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedules", [
                'schedules' => [[
                    'day_of_week' => CohortSchedule::TUESDAY,
                    'start_time' => '10:00',
                    'end_time' => '12:00',
                ]],
            ])
            ->assertStatus(409);

        $this->assertDatabaseHas('cohort_schedules', ['id' => $schedule->id]);
    }
}
