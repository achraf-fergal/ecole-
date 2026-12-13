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

    public function test_schema_columns_and_sqlite_composite_foreign_keys(): void
    {
        $this->assertTrue(Schema::hasColumns('cohort_schedule_versions', [
            'id',
            'center_id',
            'cohort_id',
            'version_number',
            'status',
            'lock_version',
            'timezone_snapshot',
            'effective_from_date',
            'effective_until_date',
            'effective_from_at_utc',
            'effective_until_at_utc',
            'copied_from_version_id',
            'create_request_key',
            'create_request_hash',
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

        $this->assertFalse(Schema::hasColumn('cohort_schedule_versions', 'superseded_at_utc'));

        if (DB::connection()->getDriverName() === 'sqlite') {
            $timezoneColumn = collect(DB::select('PRAGMA table_info(cohort_schedule_versions)'))
                ->firstWhere('name', 'timezone_snapshot');

            $this->assertSame(1, (int) $timezoneColumn->notnull);
        }

        $centerA = Center::factory()->create();
        $centerB = Center::factory()->create();
        $courseA = Course::factory()->forCenter($centerA)->create();
        $courseB = Course::factory()->forCenter($centerB)->create();
        $cohortA1 = Cohort::factory()->forCenter($centerA)->forCourse($courseA)->create();
        $cohortA2 = Cohort::factory()->forCenter($centerA)->forCourse($courseA)->create();
        $cohortB1 = Cohort::factory()->forCenter($centerB)->forCourse($courseB)->create();
        $teacherA = $this->createTeacherMember($centerA);
        $teacherB = $this->createTeacherMember($centerB);

        $versionA1 = CohortScheduleVersion::create([
            'center_id' => $centerA->id,
            'cohort_id' => $cohortA1->id,
            'version_number' => 1,
            'status' => CohortScheduleVersion::STATUS_DRAFT,
        ]);

        $versionB1 = CohortScheduleVersion::create([
            'center_id' => $centerB->id,
            'cohort_id' => $cohortB1->id,
            'version_number' => 1,
            'status' => CohortScheduleVersion::STATUS_DRAFT,
        ]);

        try {
            CohortSchedule::create([
                'center_id' => $centerA->id,
                'cohort_id' => $cohortA1->id,
                'schedule_version_id' => $versionB1->id,
                'slot_key' => (string) Str::uuid(),
                'day_of_week' => CohortSchedule::MONDAY,
                'start_time' => '08:00:00',
                'end_time' => '09:00:00',
            ]);
            $this->fail('Expected QueryException for cross-center schedule_version_id.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $slotA1 = CohortSchedule::create([
            'center_id' => $centerA->id,
            'cohort_id' => $cohortA1->id,
            'schedule_version_id' => $versionA1->id,
            'slot_key' => (string) Str::uuid(),
            'day_of_week' => CohortSchedule::MONDAY,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
        ]);

        // 1. schedule_version from another cohort must fail
        try {
            CohortSchedule::create([
                'center_id' => $centerA->id,
                'cohort_id' => $cohortA2->id,
                'schedule_version_id' => $versionA1->id,
                'slot_key' => (string) Str::uuid(),
                'day_of_week' => CohortSchedule::MONDAY,
                'start_time' => '09:00:00',
                'end_time' => '11:00:00',
            ]);
            $this->fail('Expected QueryException for cross-cohort schedule_version_id.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $cohortScopeSource = TeachingAssignment::create([
            'center_id' => $centerA->id,
            'teacher_user_id' => $teacherA->id,
            'course_id' => $courseA->id,
            'cohort_id' => $cohortA1->id,
            'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
            'role' => TeachingAssignment::ROLE_ASSISTANT,
            'status' => TeachingAssignment::STATUS_ACTIVE,
        ]);

        try {
            TeachingAssignment::create([
                'center_id' => $centerA->id,
                'teacher_user_id' => $teacherA->id,
                'course_id' => $courseA->id,
                'cohort_id' => $cohortA1->id,
                'cohort_schedule_id' => $slotA1->id,
                'copied_from_assignment_id' => $cohortScopeSource->id,
                'assignment_scope' => TeachingAssignment::SCOPE_SCHEDULE,
                'role' => TeachingAssignment::ROLE_LEAD,
                'status' => TeachingAssignment::STATUS_ACTIVE,
            ]);
            $this->fail('Expected QueryException for copying a cohort-scope assignment into a schedule assignment.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $scheduleChild = TeachingAssignment::create([
            'center_id' => $centerA->id,
            'teacher_user_id' => $teacherA->id,
            'course_id' => $courseA->id,
            'cohort_id' => $cohortA1->id,
            'cohort_schedule_id' => $slotA1->id,
            'assignment_scope' => TeachingAssignment::SCOPE_SCHEDULE,
            'role' => TeachingAssignment::ROLE_ASSISTANT,
            'status' => TeachingAssignment::STATUS_ACTIVE,
        ]);

        try {
            DB::table('teaching_assignments')->where('id', $scheduleChild->id)->update([
                'copied_from_assignment_id' => $cohortScopeSource->id,
            ]);
            $this->fail('Expected QueryException updating a copied source to a cohort-scope assignment.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        // 2. copied_from_schedule from another cohort must fail
        $versionA2 = CohortScheduleVersion::create([
            'center_id' => $centerA->id,
            'cohort_id' => $cohortA2->id,
            'version_number' => 1,
            'status' => CohortScheduleVersion::STATUS_DRAFT,
        ]);

        $slotA2 = CohortSchedule::create([
            'center_id' => $centerA->id,
            'cohort_id' => $cohortA2->id,
            'schedule_version_id' => $versionA2->id,
            'slot_key' => (string) Str::uuid(),
            'day_of_week' => CohortSchedule::TUESDAY,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
        ]);

        try {
            CohortSchedule::create([
                'center_id' => $centerA->id,
                'cohort_id' => $cohortA2->id,
                'schedule_version_id' => $versionA2->id,
                'slot_key' => (string) Str::uuid(),
                'copied_from_schedule_id' => $slotA1->id,
                'day_of_week' => CohortSchedule::TUESDAY,
                'start_time' => '09:00:00',
                'end_time' => '11:00:00',
            ]);
            $this->fail('Expected QueryException for cross-cohort copied_from_schedule_id.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $sourceAssignment = TeachingAssignment::create([
            'center_id' => $centerA->id,
            'teacher_user_id' => $teacherA->id,
            'course_id' => $courseA->id,
            'cohort_id' => $cohortA1->id,
            'cohort_schedule_id' => $slotA1->id,
            'assignment_scope' => TeachingAssignment::SCOPE_SCHEDULE,
            'role' => TeachingAssignment::ROLE_LEAD,
            'status' => TeachingAssignment::STATUS_ACTIVE,
        ]);

        try {
            TeachingAssignment::create([
                'center_id' => $centerA->id,
                'teacher_user_id' => $teacherA->id,
                'course_id' => $courseA->id,
                'cohort_id' => $cohortA2->id,
                'cohort_schedule_id' => $slotA2->id,
                'copied_from_assignment_id' => $sourceAssignment->id,
                'assignment_scope' => TeachingAssignment::SCOPE_SCHEDULE,
                'role' => TeachingAssignment::ROLE_ASSISTANT,
                'status' => TeachingAssignment::STATUS_ACTIVE,
            ]);
            $this->fail('Expected QueryException for cross-cohort copied_from_assignment_id.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        // 3. copied_from_assignment from another center must fail
        // Reuse the existing Draft.
        // One Cohort may only have one active Draft.
        $versionB = $versionB1;
        $slotB = CohortSchedule::create([
            'center_id' => $centerB->id,
            'cohort_id' => $cohortB1->id,
            'schedule_version_id' => $versionB->id,
            'slot_key' => (string) Str::uuid(),
            'day_of_week' => CohortSchedule::MONDAY,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
        ]);
        $assignmentB = TeachingAssignment::create([
            'center_id' => $centerB->id,
            'teacher_user_id' => $teacherB->id,
            'course_id' => $courseB->id,
            'cohort_id' => $cohortB1->id,
            'cohort_schedule_id' => $slotB->id,
            'assignment_scope' => TeachingAssignment::SCOPE_SCHEDULE,
            'role' => TeachingAssignment::ROLE_LEAD,
            'status' => TeachingAssignment::STATUS_ACTIVE,
        ]);

        try {
            TeachingAssignment::create([
                'center_id' => $centerA->id,
                'teacher_user_id' => $teacherA->id,
                'course_id' => $courseA->id,
                'cohort_id' => $cohortA1->id,
                'cohort_schedule_id' => $slotA1->id,
                'copied_from_assignment_id' => $assignmentB->id,
                'assignment_scope' => TeachingAssignment::SCOPE_SCHEDULE,
                'role' => TeachingAssignment::ROLE_ASSISTANT,
                'status' => TeachingAssignment::STATUS_ACTIVE,
            ]);
            $this->fail('Expected QueryException for cross-center copied_from_assignment_id.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $this->assertNotNull($cohortB1->id);
    }

    public function test_database_rejects_a_second_active_draft_for_one_cohort(): void
    {
        $center = Center::factory()->create();
        $course = Course::factory()->forCenter($center)->create();
        $cohort = Cohort::factory()->forCenter($center)->forCourse($course)->create();

        CohortScheduleVersion::create([
            'center_id' => $center->id,
            'cohort_id' => $cohort->id,
            'version_number' => 1,
            'status' => CohortScheduleVersion::STATUS_DRAFT,
        ]);

        try {
            CohortScheduleVersion::create([
                'center_id' => $center->id,
                'cohort_id' => $cohort->id,
                'version_number' => 2,
                'status' => CohortScheduleVersion::STATUS_DRAFT,
            ]);
            $this->fail('Expected QueryException for a second active draft in one cohort.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_factory_never_attaches_to_published_and_creates_next_draft_version(): void
    {
        $center = Center::factory()->create();
        $course = Course::factory()->forCenter($center)->create();
        $cohort = Cohort::factory()->forCenter($center)->forCourse($course)->create(['status' => Cohort::STATUS_OPEN]);

        $v1 = CohortScheduleVersion::create([
            'center_id' => $center->id,
            'cohort_id' => $cohort->id,
            'version_number' => 1,
            'status' => CohortScheduleVersion::STATUS_PUBLISHED,
            'timezone_snapshot' => 'Africa/Casablanca',
            'effective_from_date' => '2026-12-01',
            'effective_from_at_utc' => '2026-12-01 00:00:00.000000',
        ]);

        $slot = CohortSchedule::factory()->forCohort($cohort)->create([
            'day_of_week' => CohortSchedule::MONDAY,
        ]);

        $this->assertNotSame($v1->id, $slot->schedule_version_id);
        $createdVersion = CohortScheduleVersion::findOrFail($slot->schedule_version_id);
        $this->assertSame(2, $createdVersion->version_number);
        $this->assertSame(CohortScheduleVersion::STATUS_DRAFT, $createdVersion->status);

        // Second factory slot reuses existing Draft v2
        $slot2 = CohortSchedule::factory()->forCohort($cohort)->create([
            'day_of_week' => CohortSchedule::WEDNESDAY,
        ]);
        $this->assertSame($createdVersion->id, $slot2->schedule_version_id);
        $this->assertCount(1, $cohort->publishedScheduleVersions);
    }

    public function test_slot_update_and_teaching_assignment_schedule_triggers_and_future_withdrawal(): void
    {
        $center = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
        $admin = User::factory()->create(['email_verified_at' => now()]);
        $teacher = $this->createTeacherMember($center);
        $course = Course::factory()->forCenter($center)->create();
        $cohort = Cohort::factory()->forCenter($center)->forCourse($course)->create(['status' => Cohort::STATUS_OPEN]);

        $draftV1 = CohortScheduleVersion::create([
            'center_id' => $center->id,
            'cohort_id' => $cohort->id,
            'version_number' => 1,
            'status' => CohortScheduleVersion::STATUS_DRAFT,
        ]);

        try {
            $draftV1->update([
                'status' => CohortScheduleVersion::STATUS_WITHDRAWN,
                'withdrawn_at' => now(),
                'withdrawn_by_user_id' => $admin->id,
                'withdraw_reason' => 'Invalid draft withdrawal',
            ]);
            $this->fail('Expected QueryException for draft -> withdrawn transition.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        try {
            $draftV1->update([
                'status' => CohortScheduleVersion::STATUS_DISCARDED,
            ]);
            $this->fail('Expected QueryException discarding a draft without complete audit data.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        try {
            $draftV1->update(['timezone_snapshot' => 'UTC']);
            $this->fail('Expected QueryException changing an existing timezone snapshot.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $slot = CohortSchedule::create([
            'center_id' => $center->id,
            'cohort_id' => $cohort->id,
            'schedule_version_id' => $draftV1->id,
            'slot_key' => (string) Str::uuid(),
            'day_of_week' => CohortSchedule::TUESDAY,
            'start_time' => '10:00:00',
            'end_time' => '12:00:00',
        ]);

        // Schedule-scope TeachingAssignment allowed against Draft slot
        $assignment = TeachingAssignment::create([
            'center_id' => $center->id,
            'teacher_user_id' => $teacher->id,
            'course_id' => $course->id,
            'cohort_id' => $cohort->id,
            'cohort_schedule_id' => $slot->id,
            'assignment_scope' => TeachingAssignment::SCOPE_SCHEDULE,
            'role' => TeachingAssignment::ROLE_LEAD,
            'status' => TeachingAssignment::STATUS_ACTIVE,
        ]);

        // Publish draftV1 with a future effective_from_at_utc
        $futureUtc = Carbon::now('UTC')->addDays(5)->format('Y-m-d H:i:s.u');
        $draftV1->update([
            'status' => CohortScheduleVersion::STATUS_PUBLISHED,
            'timezone_snapshot' => 'Africa/Casablanca',
            'effective_from_date' => Carbon::now('UTC')->addDays(5)->toDateString(),
            'effective_from_at_utc' => $futureUtc,
            'published_at' => now(),
            'published_by_user_id' => $admin->id,
        ]);

        // Published slot cannot be updated or moved to a draft version
        $draftV2 = CohortScheduleVersion::create([
            'center_id' => $center->id,
            'cohort_id' => $cohort->id,
            'version_number' => 2,
            'status' => CohortScheduleVersion::STATUS_DRAFT,
            'copied_from_version_id' => $draftV1->id,
        ]);

        try {
            DB::table('cohort_schedules')->where('id', $slot->id)->update(['schedule_version_id' => $draftV2->id]);
            $this->fail('Expected QueryException moving published slot to draft version.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        // Schedule-scope TeachingAssignment cannot be inserted against published slot
        $teacher2 = $this->createTeacherMember($center);
        try {
            TeachingAssignment::create([
                'center_id' => $center->id,
                'teacher_user_id' => $teacher2->id,
                'course_id' => $course->id,
                'cohort_id' => $cohort->id,
                'cohort_schedule_id' => $slot->id,
                'assignment_scope' => TeachingAssignment::SCOPE_SCHEDULE,
                'role' => TeachingAssignment::ROLE_CO_TEACHER,
                'status' => TeachingAssignment::STATUS_ACTIVE,
            ]);
            $this->fail('Expected QueryException inserting schedule assignment against published slot.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $cohortAssignment = TeachingAssignment::create([
            'center_id' => $center->id,
            'teacher_user_id' => $teacher2->id,
            'course_id' => $course->id,
            'cohort_id' => $cohort->id,
            'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
            'role' => TeachingAssignment::ROLE_ASSISTANT,
            'status' => TeachingAssignment::STATUS_ACTIVE,
        ]);

        try {
            DB::table('teaching_assignments')->where('id', $cohortAssignment->id)->update([
                'assignment_scope' => TeachingAssignment::SCOPE_SCHEDULE,
                'cohort_schedule_id' => $slot->id,
            ]);
            $this->fail('Expected QueryException converting a cohort assignment to a published schedule assignment.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        // Published schedule-scope TeachingAssignment cannot be updated or deleted directly
        try {
            DB::table('teaching_assignments')->where('id', $assignment->id)->update(['status' => 'ended']);
            $this->fail('Expected QueryException updating published schedule assignment.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        try {
            DB::table('teaching_assignments')->where('id', $assignment->id)->delete();
            $this->fail('Expected QueryException deleting published schedule assignment.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        // Future published version CAN transition published -> withdrawn
        $draftV1->update([
            'status' => CohortScheduleVersion::STATUS_WITHDRAWN,
            'withdrawn_at' => now(),
            'withdrawn_by_user_id' => $admin->id,
            'withdraw_reason' => 'Cancelled prior to effective date',
        ]);
        $this->assertSame(CohortScheduleVersion::STATUS_WITHDRAWN, $draftV1->fresh()->status);

        // Active/past published version CANNOT be withdrawn
        $pastPublished = CohortScheduleVersion::create([
            'center_id' => $center->id,
            'cohort_id' => $cohort->id,
            'version_number' => 3,
            'status' => CohortScheduleVersion::STATUS_PUBLISHED,
            'timezone_snapshot' => 'Africa/Casablanca',
            'effective_from_date' => '2026-01-01',
            'effective_from_at_utc' => '2026-01-01 00:00:00.000000',
            'published_at' => now(),
        ]);

        try {
            $pastPublished->update([
                'status' => CohortScheduleVersion::STATUS_DISCARDED,
                'discarded_at' => now(),
                'discarded_by_user_id' => $admin->id,
                'discard_reason' => 'Cannot discard a published version',
            ]);
            $this->fail('Expected QueryException for published -> discarded transition.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        try {
            $pastPublished->update([
                'status' => CohortScheduleVersion::STATUS_WITHDRAWN,
                'withdrawn_at' => now(),
                'withdraw_reason' => 'Illegal retroactive withdraw',
            ]);
            $this->fail('Expected QueryException withdrawing past/active published version.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_cutover_backfill_handles_past_future_terminal_empty_cohorts_and_rejects_bad_dates(): void
    {
        $finalizeMigration = require database_path('migrations/2026_12_10_000003_finalize_cohort_schedule_versioning_constraints.php');
        $finalizeMigration->down();

        $center = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
        $teacher = $this->createTeacherMember($center);
        $course = Course::factory()->forCenter($center)->create();

        $cutoverIso = '2026-12-11T10:00:00Z';

        $draftCohort = Cohort::factory()->forCenter($center)->forCourse($course)->create(['status' => Cohort::STATUS_DRAFT]);
        // Open cohort with PAST starts_at -> must anchor at cutover, NOT retroactive past starts_at
        $pastStartOpenCohort = Cohort::factory()->forCenter($center)->forCourse($course)->create([
            'status' => Cohort::STATUS_OPEN,
            'starts_at' => Carbon::parse('2026-10-01 09:00:00', 'UTC'),
            'ends_at' => Carbon::parse('2027-01-15 18:00:00', 'UTC'),
        ]);
        // Open cohort with FUTURE starts_at -> must anchor at future starts_at
        $futureStartOpenCohort = Cohort::factory()->forCenter($center)->forCourse($course)->create([
            'status' => Cohort::STATUS_OPEN,
            'starts_at' => Carbon::parse('2026-12-20 23:30:00', 'UTC'),
            'ends_at' => Carbon::parse('2027-02-01 18:00:00', 'UTC'),
        ]);
        $completedCohort = Cohort::factory()->forCenter($center)->forCourse($course)->create([
            'status' => Cohort::STATUS_COMPLETED,
            'starts_at' => Carbon::parse('2026-09-01 09:00:00', 'UTC'),
            'ends_at' => Carbon::parse('2026-11-01 18:00:00', 'UTC'),
        ]);
        $emptyCohort = Cohort::factory()->forCenter($center)->forCourse($course)->create(['status' => Cohort::STATUS_OPEN]);
        $sameDayEndCohort = Cohort::factory()->forCenter($center)->forCourse($course)->create([
            'status' => Cohort::STATUS_OPEN,
            'starts_at' => Carbon::parse('2026-12-20 00:00:00', 'UTC'),
            'ends_at' => Carbon::parse('2026-12-20 22:00:00', 'UTC'),
        ]);

        $pastSlotId = DB::table('cohort_schedules')->insertGetId([
            'center_id' => $center->id,
            'cohort_id' => $pastStartOpenCohort->id,
            'day_of_week' => CohortSchedule::MONDAY,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('cohort_schedules')->insertGetId([
            'center_id' => $center->id,
            'cohort_id' => $futureStartOpenCohort->id,
            'day_of_week' => CohortSchedule::WEDNESDAY,
            'start_time' => '14:00:00',
            'end_time' => '16:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('cohort_schedules')->insertGetId([
            'center_id' => $center->id,
            'cohort_id' => $draftCohort->id,
            'day_of_week' => CohortSchedule::FRIDAY,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('cohort_schedules')->insertGetId([
            'center_id' => $center->id,
            'cohort_id' => $completedCohort->id,
            'day_of_week' => CohortSchedule::SATURDAY,
            'start_time' => '10:00:00',
            'end_time' => '12:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('cohort_schedules')->insertGetId([
            'center_id' => $center->id,
            'cohort_id' => $sameDayEndCohort->id,
            'day_of_week' => CohortSchedule::SUNDAY,
            'start_time' => '10:00:00',
            'end_time' => '12:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $assignment = TeachingAssignment::create([
            'center_id' => $center->id,
            'teacher_user_id' => $teacher->id,
            'course_id' => $course->id,
            'cohort_id' => $pastStartOpenCohort->id,
            'cohort_schedule_id' => $pastSlotId,
            'assignment_scope' => TeachingAssignment::SCOPE_SCHEDULE,
            'role' => TeachingAssignment::ROLE_LEAD,
            'status' => TeachingAssignment::STATUS_ACTIVE,
        ]);

        // Run backfill with fixed --cutover-at twice (idempotent)
        $this->artisan('cohort-schedules:backfill-versions', ['--cutover-at' => $cutoverIso])->assertSuccessful();
        $this->artisan('cohort-schedules:backfill-versions', ['--cutover-at' => $cutoverIso])->assertSuccessful();

        $this->assertSame(0, CohortScheduleVersion::where('cohort_id', $emptyCohort->id)->count());

        // Past-start open cohort anchored at cutover 2026-12-11 (not 2026-10-01!)
        $this->assertDatabaseHas('cohort_schedule_versions', [
            'cohort_id' => $pastStartOpenCohort->id,
            'status' => CohortScheduleVersion::STATUS_PUBLISHED,
            'timezone_snapshot' => 'Africa/Casablanca',
            'effective_from_date' => '2026-12-11',
            'is_baseline_backfill' => 1,
        ]);

        $futureStartUtc = Carbon::parse('2026-12-20 23:30:00', 'UTC');
        $expectedFutureDate = $futureStartUtc->copy()->setTimezone('Africa/Casablanca')->toDateString();

        // Future-start open cohort anchored at future starts_at in center-local timezone
        $this->assertDatabaseHas('cohort_schedule_versions', [
            'cohort_id' => $futureStartOpenCohort->id,
            'status' => CohortScheduleVersion::STATUS_PUBLISHED,
            'effective_from_date' => $expectedFutureDate,
        ]);

        $this->assertDatabaseHas('cohort_schedule_versions', [
            'cohort_id' => $sameDayEndCohort->id,
            'status' => CohortScheduleVersion::STATUS_PUBLISHED,
            'effective_from_date' => '2026-12-20',
            'effective_until_date' => null,
            'effective_until_at_utc' => '2026-12-20 22:00:00.000000',
        ]);

        // Completed cohort gets published + is_baseline_backfill retained audit baseline at cutover
        $this->assertDatabaseHas('cohort_schedule_versions', [
            'cohort_id' => $completedCohort->id,
            'status' => CohortScheduleVersion::STATUS_PUBLISHED,
            'effective_from_date' => '2026-12-11',
            'is_baseline_backfill' => 1,
        ]);

        // Draft cohort remains draft
        $this->assertDatabaseHas('cohort_schedule_versions', [
            'cohort_id' => $draftCohort->id,
            'status' => CohortScheduleVersion::STATUS_DRAFT,
            'effective_from_date' => null,
        ]);

        $this->assertSame($pastSlotId, (int) $assignment->fresh()->cohort_schedule_id);

        // Finalize succeeds
        $finalizeMigration->up();
    }

    public function test_backfill_rejects_invalid_cohort_dates(): void
    {
        $finalizeMigration = require database_path('migrations/2026_12_10_000003_finalize_cohort_schedule_versioning_constraints.php');
        $finalizeMigration->down();

        $center = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
        $course = Course::factory()->forCenter($center)->create();
        $badCohort = Cohort::factory()->forCenter($center)->forCourse($course)->create([
            'status' => Cohort::STATUS_OPEN,
            'starts_at' => Carbon::parse('2026-12-20 00:00:00', 'UTC'),
            'ends_at' => Carbon::parse('2026-12-10 00:00:00', 'UTC'),
        ]);
        DB::table('cohort_schedules')->insert([
            'center_id' => $center->id,
            'cohort_id' => $badCohort->id,
            'day_of_week' => CohortSchedule::SUNDAY,
            'start_time' => '10:00:00',
            'end_time' => '12:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(RuntimeException::class);
        $this->artisan('cohort-schedules:backfill-versions', ['--cutover-at' => '2026-12-11T10:00:00Z']);
    }

    public function test_schedule_version_model_rejects_invalid_supplied_timezone_snapshot(): void
    {
        $center = Center::factory()->create();
        $course = Course::factory()->forCenter($center)->create();
        $cohort = Cohort::factory()->forCenter($center)->forCourse($course)->create();

        $this->expectException(RuntimeException::class);

        CohortScheduleVersion::create([
            'center_id' => $center->id,
            'cohort_id' => $cohort->id,
            'version_number' => 1,
            'status' => CohortScheduleVersion::STATUS_DRAFT,
            'timezone_snapshot' => 'Invalid/Zone',
        ]);
    }

    public function test_schedule_version_rejects_timezone_different_from_center(): void
    {
        $center = Center::factory()->create([
            'timezone' => 'Africa/Casablanca',
        ]);
        $course = Course::factory()->forCenter($center)->create();
        $cohort = Cohort::factory()
            ->forCenter($center)
            ->forCourse($course)
            ->create();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'Schedule version timezone must match its Center timezone at creation.'
        );

        CohortScheduleVersion::create([
            'center_id' => $center->id,
            'cohort_id' => $cohort->id,
            'version_number' => 1,
            'status' => CohortScheduleVersion::STATUS_DRAFT,
            'timezone_snapshot' => 'UTC',
        ]);
    }

    public function test_backfill_requires_an_explicit_cutover_timestamp(): void
    {
        $this->artisan('cohort-schedules:backfill-versions')
            ->expectsOutput(
                'The --cutover-at option is required. Reuse the exact same UTC instant for dry-run, apply and retries.'
            )
            ->assertExitCode(1);
    }

    public function test_backfill_rejects_a_center_with_a_missing_timezone(): void
    {
        $finalizeMigration = require database_path('migrations/2026_12_10_000003_finalize_cohort_schedule_versioning_constraints.php');
        $finalizeMigration->down();

        $center = Center::factory()->create(['timezone' => '']);
        $course = Course::factory()->forCenter($center)->create();
        $cohort = Cohort::factory()->forCenter($center)->forCourse($course)->create([
            'status' => Cohort::STATUS_OPEN,
        ]);
        DB::table('cohort_schedules')->insert([
            'center_id' => $center->id,
            'cohort_id' => $cohort->id,
            'day_of_week' => CohortSchedule::MONDAY,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectException(RuntimeException::class);

        $this->artisan('cohort-schedules:backfill-versions', ['--cutover-at' => '2026-12-11T10:00:00Z']);
    }

    public function test_sqlite_allows_future_withdrawal_without_mutating_published_fields(): void
    {
        $center = Center::factory()->create([
            'timezone' => 'Africa/Casablanca',
        ]);
        $actor = User::factory()->create(['email_verified_at' => now()]);
        $course = Course::factory()->forCenter($center)->create();
        $cohort = Cohort::factory()
            ->forCenter($center)
            ->forCourse($course)
            ->create();
        $version = CohortScheduleVersion::create([
            'center_id' => $center->id,
            'cohort_id' => $cohort->id,
            'version_number' => 1,
            'status' => CohortScheduleVersion::STATUS_PUBLISHED,
            'effective_from_date' => '2099-12-06',
            'effective_from_at_utc' => '2099-12-06 10:00:00.000000',
            'published_at' => now(),
            'notes' => 'Original notes',
        ]);

        foreach ([
            ['notes' => 'Changed notes'],
            ['lock_version' => 2],
        ] as $mutation) {
            try {
                DB::table('cohort_schedule_versions')
                    ->where('id', $version->id)
                    ->update($mutation + [
                        'status' => CohortScheduleVersion::STATUS_WITHDRAWN,
                        'withdrawn_at' => now(),
                        'withdrawn_by_user_id' => $actor->id,
                        'withdraw_reason' => 'Valid future withdrawal',
                    ]);
                $this->fail('Expected QueryException when a future withdrawal mutates published fields.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertDatabaseHas('cohort_schedule_versions', [
            'id' => $version->id,
            'status' => CohortScheduleVersion::STATUS_PUBLISHED,
            'lock_version' => 1,
            'notes' => 'Original notes',
        ]);

        DB::table('cohort_schedule_versions')
            ->where('id', $version->id)
            ->update([
                'status' => CohortScheduleVersion::STATUS_WITHDRAWN,
                'withdrawn_at' => now(),
                'withdrawn_by_user_id' => $actor->id,
                'withdraw_reason' => 'Valid future withdrawal',
                'updated_at' => now(),
            ]);

        $this->assertDatabaseHas('cohort_schedule_versions', [
            'id' => $version->id,
            'status' => CohortScheduleVersion::STATUS_WITHDRAWN,
            'lock_version' => 1,
            'notes' => 'Original notes',
            'withdrawn_by_user_id' => $actor->id,
            'withdraw_reason' => 'Valid future withdrawal',
        ]);
    }

    public function test_sqlite_restricts_deleting_schedule_history_references(): void
    {
        $center = Center::factory()->create();
        $teacher = $this->createTeacherMember($center);
        $course = Course::factory()->forCenter($center)->create();
        $cohort = Cohort::factory()->forCenter($center)->forCourse($course)->create();
        $version = CohortScheduleVersion::create([
            'center_id' => $center->id,
            'cohort_id' => $cohort->id,
            'version_number' => 1,
            'status' => CohortScheduleVersion::STATUS_DRAFT,
        ]);
        $sourceSlot = CohortSchedule::create([
            'center_id' => $center->id,
            'cohort_id' => $cohort->id,
            'schedule_version_id' => $version->id,
            'slot_key' => (string) Str::uuid(),
            'day_of_week' => CohortSchedule::MONDAY,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
        ]);
        $copiedSlot = CohortSchedule::create([
            'center_id' => $center->id,
            'cohort_id' => $cohort->id,
            'schedule_version_id' => $version->id,
            'slot_key' => (string) Str::uuid(),
            'copied_from_schedule_id' => $sourceSlot->id,
            'day_of_week' => CohortSchedule::TUESDAY,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
        ]);

        try {
            DB::table('cohort_schedule_versions')->where('id', $version->id)->delete();
            $this->fail('Expected QueryException deleting a version with child slots.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        try {
            DB::table('cohort_schedules')->where('id', $sourceSlot->id)->delete();
            $this->fail('Expected QueryException deleting a copied-from slot.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        $sourceAssignment = TeachingAssignment::create([
            'center_id' => $center->id,
            'teacher_user_id' => $teacher->id,
            'course_id' => $course->id,
            'cohort_id' => $cohort->id,
            'cohort_schedule_id' => $sourceSlot->id,
            'assignment_scope' => TeachingAssignment::SCOPE_SCHEDULE,
            'role' => TeachingAssignment::ROLE_LEAD,
            'status' => TeachingAssignment::STATUS_ACTIVE,
        ]);
        TeachingAssignment::create([
            'center_id' => $center->id,
            'teacher_user_id' => $teacher->id,
            'course_id' => $course->id,
            'cohort_id' => $cohort->id,
            'cohort_schedule_id' => $copiedSlot->id,
            'copied_from_assignment_id' => $sourceAssignment->id,
            'assignment_scope' => TeachingAssignment::SCOPE_SCHEDULE,
            'role' => TeachingAssignment::ROLE_ASSISTANT,
            'status' => TeachingAssignment::STATUS_ACTIVE,
        ]);

        try {
            DB::table('teaching_assignments')->where('id', $sourceAssignment->id)->delete();
            $this->fail('Expected QueryException deleting an assignment referenced by copied history.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_save_schedules_compatibility_adapter_preserves_published_slots_and_publishes_new_version(): void
    {
        $center = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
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
        $schedule = CohortSchedule::factory()->forCohort($cohort)->create([
            'day_of_week' => CohortSchedule::MONDAY,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
        ]);
        CohortScheduleVersion::query()
            ->whereKey($schedule->schedule_version_id)
            ->update([
                'status' => CohortScheduleVersion::STATUS_PUBLISHED,
                'effective_from_date' => now('Africa/Casablanca')->toDateString(),
                'effective_from_at_utc' => now('UTC')->subMinute()->format('Y-m-d H:i:s.u'),
                'published_at' => now('UTC')->subMinute()->format('Y-m-d H:i:s'),
            ]);

        $token = auth('api')->login($admin);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson("/api/centers/{$center->slug}/admin/cohorts/{$cohort->id}/schedules", [
                'schedules' => [[
                    'day_of_week' => CohortSchedule::TUESDAY,
                    'start_time' => '10:00',
                    'end_time' => '12:00',
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('schedule_version.version_number', 2)
            ->assertJsonPath('schedule_version.status', CohortScheduleVersion::STATUS_PUBLISHED);

        $this->assertDatabaseHas('cohort_schedules', ['id' => $schedule->id]);
    }
}
