<?php

namespace Tests\Feature\Database;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Cohort;
use App\Models\CohortSchedule;
use App\Models\Course;
use App\Models\Language;
use App\Models\Level;
use App\Models\Role;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TeachingAssignmentDatabaseTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_teaching_assignments_and_course_period_columns_exist(): void
    {
        $this->assertTrue(Schema::hasColumns('courses', ['starts_on', 'ends_on']));

        $this->assertTrue(Schema::hasColumns('teaching_assignments', [
            'id',
            'center_id',
            'teacher_user_id',
            'course_id',
            'cohort_id',
            'cohort_schedule_id',
            'assignment_scope',
            'role',
            'status',
            'effective_from',
            'effective_until',
            'ended_at',
            'end_reason',
            'assigned_by_user_id',
            'ended_by_user_id',
            'notes',
            'source_type',
            'source_id',
            'created_at',
            'updated_at',
        ]));
    }

    public function test_course_period_dates_are_nullable_and_reject_invalid_range(): void
    {
        $center = Center::factory()->create();
        $course = Course::factory()->forCenter($center)->create([
            'starts_on' => null,
            'ends_on' => null,
        ]);

        $this->assertNull($course->starts_on);
        $this->assertNull($course->ends_on);

        $course->update([
            'starts_on' => '2026-09-01',
            'ends_on' => '2026-12-15',
        ]);
        $this->assertSame('2026-09-01', $course->fresh()->starts_on?->toDateString());
        $this->assertSame('2026-12-15', $course->fresh()->ends_on?->toDateString());

        $this->expectException(QueryException::class);
        DB::table('courses')->where('id', $course->id)->update([
            'starts_on' => '2026-12-15',
            'ends_on' => '2026-09-01',
        ]);
    }

    public function test_center_admin_course_creation_validates_starts_on_and_ends_on(): void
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

        $language = Language::factory()->create(['center_id' => $center->id, 'is_active' => true]);
        $level = Level::factory()->create(['center_id' => $center->id, 'is_active' => true]);
        $token = auth('api')->login($admin);

        $invalid = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/centers/{$center->slug}/admin/courses", [
                'title' => 'Invalid Dates Course',
                'slug' => 'invalid-dates-course',
                'language_id' => $language->id,
                'level_id' => $level->id,
                'study_format' => 'in_person',
                'source_locale' => 'en',
                'starts_on' => '2026-10-10',
                'ends_on' => '2026-10-01',
            ]);
        $invalid->assertStatus(422)->assertJsonValidationErrors(['ends_on']);

        $valid = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/centers/{$center->slug}/admin/courses", [
                'title' => 'Valid Dates Course',
                'slug' => 'valid-dates-course',
                'language_id' => $language->id,
                'level_id' => $level->id,
                'study_format' => 'in_person',
                'source_locale' => 'en',
                'starts_on' => '2026-10-01',
                'ends_on' => '2026-12-20',
            ]);
        $valid->assertCreated()
            ->assertJsonPath('data.starts_on', '2026-10-01')
            ->assertJsonPath('data.ends_on', '2026-12-20');
    }

    public function test_valid_course_cohort_and_schedule_assignments_and_relationships(): void
    {
        $center = Center::factory()->create();
        $teacherA = $this->createTeacherMember($center);
        $teacherB = $this->createTeacherMember($center);
        $course = Course::factory()->forCenter($center)->create();
        $cohort = Cohort::factory()->forCenter($center)->forCourse($course)->create(['teacher_user_id' => null]);
        $schedule = CohortSchedule::create([
            'center_id' => $center->id,
            'cohort_id' => $cohort->id,
            'day_of_week' => CohortSchedule::MONDAY,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
        ]);

        $courseAssignment = TeachingAssignment::create([
            'center_id' => $center->id,
            'teacher_user_id' => $teacherA->id,
            'course_id' => $course->id,
            'assignment_scope' => TeachingAssignment::SCOPE_COURSE,
            'role' => TeachingAssignment::ROLE_COURSE_INSTRUCTOR,
            'status' => TeachingAssignment::STATUS_ACTIVE,
        ]);

        $cohortAssignment = TeachingAssignment::create([
            'center_id' => $center->id,
            'teacher_user_id' => $teacherA->id,
            'course_id' => $course->id,
            'cohort_id' => $cohort->id,
            'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
            'role' => TeachingAssignment::ROLE_LEAD,
            'status' => TeachingAssignment::STATUS_ACTIVE,
        ]);

        $scheduleAssignment = TeachingAssignment::create([
            'center_id' => $center->id,
            'teacher_user_id' => $teacherB->id,
            'course_id' => $course->id,
            'cohort_id' => $cohort->id,
            'cohort_schedule_id' => $schedule->id,
            'assignment_scope' => TeachingAssignment::SCOPE_SCHEDULE,
            'role' => TeachingAssignment::ROLE_CO_TEACHER,
            'status' => TeachingAssignment::STATUS_ACTIVE,
        ]);

        $this->assertTrue($courseAssignment->teacher->is($teacherA));
        $this->assertTrue($cohortAssignment->cohort->is($cohort));
        $this->assertTrue($scheduleAssignment->cohortSchedule->is($schedule));
        $this->assertCount(3, $course->teachingAssignments);
        $this->assertCount(2, $cohort->teachingAssignments);
        $this->assertCount(1, $schedule->teachingAssignments);
        $this->assertCount(2, $teacherA->teachingAssignments);
    }

    public function test_cross_center_teacher_membership_is_rejected_by_foreign_key(): void
    {
        $centerA = Center::factory()->create();
        $centerB = Center::factory()->create();
        $teacherB = $this->createTeacherMember($centerB);
        $courseA = Course::factory()->forCenter($centerA)->create();

        $this->expectException(QueryException::class);

        TeachingAssignment::create([
            'center_id' => $centerA->id,
            'teacher_user_id' => $teacherB->id,
            'course_id' => $courseA->id,
            'assignment_scope' => TeachingAssignment::SCOPE_COURSE,
            'role' => TeachingAssignment::ROLE_COURSE_INSTRUCTOR,
            'status' => TeachingAssignment::STATUS_ACTIVE,
        ]);
    }

    public function test_schedule_from_different_cohort_is_rejected_by_composite_foreign_key(): void
    {
        $center = Center::factory()->create();
        $teacher = $this->createTeacherMember($center);
        $course = Course::factory()->forCenter($center)->create();
        $cohort1 = Cohort::factory()->forCenter($center)->forCourse($course)->create(['teacher_user_id' => null]);
        $cohort2 = Cohort::factory()->forCenter($center)->forCourse($course)->create(['teacher_user_id' => null]);
        $schedule2 = CohortSchedule::create([
            'center_id' => $center->id,
            'cohort_id' => $cohort2->id,
            'day_of_week' => CohortSchedule::WEDNESDAY,
            'start_time' => '14:00:00',
            'end_time' => '16:00:00',
        ]);

        $this->expectException(QueryException::class);

        TeachingAssignment::create([
            'center_id' => $center->id,
            'teacher_user_id' => $teacher->id,
            'course_id' => $course->id,
            'cohort_id' => $cohort1->id,
            'cohort_schedule_id' => $schedule2->id,
            'assignment_scope' => TeachingAssignment::SCOPE_SCHEDULE,
            'role' => TeachingAssignment::ROLE_LEAD,
            'status' => TeachingAssignment::STATUS_ACTIVE,
        ]);
    }

    public function test_teaching_assignment_cannot_pair_a_course_with_another_courses_cohort(): void
    {
        $center = Center::factory()->create();
        $teacher = $this->createTeacherMember($center);
        $courseA = Course::factory()->forCenter($center)->create();
        $courseB = Course::factory()->forCenter($center)
            ->withLanguage(Language::query()->where('center_id', $center->id)->firstOrFail())
            ->withLevel(Level::query()->where('center_id', $center->id)->firstOrFail())
            ->create();
        $cohortB = Cohort::factory()->forCenter($center)->forCourse($courseB)->create(['teacher_user_id' => null]);

        $this->expectException(QueryException::class);

        TeachingAssignment::create([
            'center_id' => $center->id,
            'teacher_user_id' => $teacher->id,
            'course_id' => $courseA->id,
            'cohort_id' => $cohortB->id,
            'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
            'role' => TeachingAssignment::ROLE_LEAD,
            'status' => TeachingAssignment::STATUS_ACTIVE,
        ]);
    }

    public function test_assignment_dates_are_exclusive_and_source_pair_is_complete(): void
    {
        $center = Center::factory()->create();
        $teacher = $this->createTeacherMember($center);
        $course = Course::factory()->forCenter($center)->create();
        $assignment = TeachingAssignment::create([
            'center_id' => $center->id,
            'teacher_user_id' => $teacher->id,
            'course_id' => $course->id,
            'assignment_scope' => TeachingAssignment::SCOPE_COURSE,
            'role' => TeachingAssignment::ROLE_COURSE_INSTRUCTOR,
            'status' => TeachingAssignment::STATUS_ACTIVE,
            'effective_from' => '2026-12-01',
            'effective_until' => '2026-12-10',
        ]);

        $this->assertSame('2026-12-01', $assignment->fresh()->effective_from->toDateString());
        $this->assertSame('2026-12-10', $assignment->fresh()->effective_until->toDateString());

        try {
            DB::table('teaching_assignments')->where('id', $assignment->id)->update([
                'effective_until' => '2026-12-01',
            ]);
            $this->fail('Expected the exclusive assignment end date to be after its start date.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        try {
            DB::table('teaching_assignments')->where('id', $assignment->id)->update([
                'source_type' => 'legacy_source',
                'source_id' => null,
            ]);
            $this->fail('Expected source_type and source_id to be set together.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_invalid_scope_and_role_combinations_are_rejected(): void
    {
        $center = Center::factory()->create();
        $teacher = $this->createTeacherMember($center);
        $course = Course::factory()->forCenter($center)->create();
        $cohort = Cohort::factory()->forCenter($center)->forCourse($course)->create(['teacher_user_id' => null]);

        // 1. course scope cannot carry cohort_id
        try {
            TeachingAssignment::create([
                'center_id' => $center->id,
                'teacher_user_id' => $teacher->id,
                'course_id' => $course->id,
                'cohort_id' => $cohort->id,
                'assignment_scope' => TeachingAssignment::SCOPE_COURSE,
                'role' => TeachingAssignment::ROLE_COURSE_INSTRUCTOR,
                'status' => TeachingAssignment::STATUS_ACTIVE,
            ]);
            $this->fail('Expected QueryException for course scope with cohort_id.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        // 2. course scope cannot use cohort role 'lead'
        try {
            TeachingAssignment::create([
                'center_id' => $center->id,
                'teacher_user_id' => $teacher->id,
                'course_id' => $course->id,
                'assignment_scope' => TeachingAssignment::SCOPE_COURSE,
                'role' => TeachingAssignment::ROLE_LEAD,
                'status' => TeachingAssignment::STATUS_ACTIVE,
            ]);
            $this->fail('Expected QueryException for course scope with lead role.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        // 3. cohort scope cannot use 'course_instructor' role
        try {
            TeachingAssignment::create([
                'center_id' => $center->id,
                'teacher_user_id' => $teacher->id,
                'course_id' => $course->id,
                'cohort_id' => $cohort->id,
                'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
                'role' => TeachingAssignment::ROLE_COURSE_INSTRUCTOR,
                'status' => TeachingAssignment::STATUS_ACTIVE,
            ]);
            $this->fail('Expected QueryException for cohort scope with course_instructor role.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_backfill_is_idempotent_reconciles_counts_and_rolls_back_cleanly(): void
    {
        $center = Center::factory()->create();
        $teacher1 = $this->createTeacherMember($center);
        $teacher2 = $this->createTeacherMember($center);
        $course = Course::factory()->forCenter($center)->create();

        $courseTeacherId = DB::table('course_teachers')->insertGetId([
            'center_id' => $center->id,
            'course_id' => $course->id,
            'teacher_user_id' => $teacher1->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $openCohort = Cohort::factory()->forCenter($center)->forCourse($course)->create([
            'teacher_user_id' => $teacher1->id,
            'status' => Cohort::STATUS_OPEN,
        ]);

        $draftCohort = Cohort::factory()->forCenter($center)->forCourse($course)->create([
            'teacher_user_id' => $teacher1->id,
            'status' => Cohort::STATUS_DRAFT,
        ]);

        $cancelledCohort = Cohort::factory()->forCenter($center)->forCourse($course)->create([
            'teacher_user_id' => $teacher2->id,
            'status' => Cohort::STATUS_CANCELLED,
        ]);

        $completedCohort = Cohort::factory()->forCenter($center)->forCourse($course)->create([
            'teacher_user_id' => $teacher2->id,
            'status' => Cohort::STATUS_COMPLETED,
        ]);

        Cohort::factory()->forCenter($center)->forCourse($course)->create([
            'teacher_user_id' => null,
            'status' => Cohort::STATUS_DRAFT,
        ]);

        $migration = require database_path('migrations/2026_12_08_000003_backfill_teaching_assignments.php');

        // Run backfill twice to verify idempotency.
        $migration->up();
        $migration->up();

        $this->assertSame(
            DB::table('course_teachers')->count(),
            TeachingAssignment::where('source_type', 'course_teachers')->count()
        );
        $this->assertSame(
            DB::table('cohorts')->whereNotNull('teacher_user_id')->count(),
            TeachingAssignment::where('source_type', 'cohorts')->count()
        );

        $backfilledCourse = TeachingAssignment::where('source_type', 'course_teachers')
            ->where('source_id', $courseTeacherId)
            ->firstOrFail();
        $this->assertSame(TeachingAssignment::SCOPE_COURSE, $backfilledCourse->assignment_scope);
        $this->assertSame(TeachingAssignment::ROLE_COURSE_INSTRUCTOR, $backfilledCourse->role);
        $this->assertNull($backfilledCourse->effective_from);
        $this->assertNull($backfilledCourse->effective_until);

        $backfilledOpen = TeachingAssignment::where('source_type', 'cohorts')
            ->where('source_id', $openCohort->id)
            ->firstOrFail();
        $this->assertSame(TeachingAssignment::SCOPE_COHORT, $backfilledOpen->assignment_scope);
        $this->assertSame(TeachingAssignment::ROLE_LEAD, $backfilledOpen->role);
        $this->assertSame(TeachingAssignment::STATUS_ACTIVE, $backfilledOpen->status);
        $this->assertNull($backfilledOpen->effective_from);

        $backfilledDraft = TeachingAssignment::where('source_type', 'cohorts')
            ->where('source_id', $draftCohort->id)
            ->firstOrFail();
        $this->assertSame(TeachingAssignment::STATUS_SCHEDULED, $backfilledDraft->status);

        $backfilledCancelled = TeachingAssignment::where('source_type', 'cohorts')
            ->where('source_id', $cancelledCohort->id)
            ->firstOrFail();
        $this->assertSame(TeachingAssignment::STATUS_CANCELLED, $backfilledCancelled->status);

        $backfilledCompleted = TeachingAssignment::where('source_type', 'cohorts')
            ->where('source_id', $completedCohort->id)
            ->firstOrFail();
        $this->assertSame(TeachingAssignment::STATUS_ENDED, $backfilledCompleted->status);

        // Simulate an environment where the original backfill already ran with the old status mapping.
        DB::table('teaching_assignments')->where('id', $backfilledDraft->id)->update(['status' => 'active']);
        $alignmentMigration = require database_path('migrations/2026_12_09_131218_align_teaching_assignment_dates_constraints_and_membership.php');
        $alignmentMigration->down();
        $alignmentMigration->up();
        $this->assertSame(
            TeachingAssignment::STATUS_SCHEDULED,
            TeachingAssignment::where('source_type', 'cohorts')->where('source_id', $draftCohort->id)->value('status')
        );

        // Legacy tables remain intact and rollback removes only backfilled rows.
        $migration->down();
        $this->assertSame(0, TeachingAssignment::whereIn('source_type', ['course_teachers', 'cohorts'])->count());
        $this->assertSame(1, DB::table('course_teachers')->count());
        $this->assertSame(4, DB::table('cohorts')->whereNotNull('teacher_user_id')->count());
    }

    public function test_removing_teacher_membership_suspends_it_and_preserves_assignment_history(): void
    {
        $center = Center::factory()->create();
        $admin = User::factory()->create(['email_verified_at' => now()]);
        $adminMembership = CenterUser::create([
            'center_id' => $center->id,
            'user_id' => $admin->id,
            'status' => 'active',
        ]);
        $adminRole = Role::firstOrCreate(['key' => 'center_admin'], ['name' => 'Center Admin']);
        $adminMembership->roles()->syncWithoutDetaching([$adminRole->id]);
        $teacher = $this->createTeacherMember($center);
        $course = Course::factory()->forCenter($center)->create();
        $assignment = TeachingAssignment::create([
            'center_id' => $center->id,
            'teacher_user_id' => $teacher->id,
            'course_id' => $course->id,
            'assignment_scope' => TeachingAssignment::SCOPE_COURSE,
            'role' => TeachingAssignment::ROLE_COURSE_INSTRUCTOR,
            'status' => TeachingAssignment::STATUS_ACTIVE,
        ]);
        $token = auth('api')->login($admin);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->deleteJson("/api/centers/{$center->slug}/admin/users/{$teacher->id}");

        $response->assertOk()
            ->assertJsonPath('status', 'suspended');
        $this->assertDatabaseHas('center_user', [
            'center_id' => $center->id,
            'user_id' => $teacher->id,
            'status' => 'suspended',
        ]);
        $this->assertDatabaseHas('teaching_assignments', [
            'id' => $assignment->id,
            'teacher_user_id' => $teacher->id,
        ]);
    }
}
