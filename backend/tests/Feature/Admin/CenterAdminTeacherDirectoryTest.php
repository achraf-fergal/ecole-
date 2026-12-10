<?php

namespace Tests\Feature\Admin;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\PlatformAdmin;
use App\Models\Role;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Services\Learning\TeachingAssignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class CenterAdminTeacherDirectoryTest extends TestCase
{
    use RefreshDatabase;

    private function createCenterMember(
        Center $center,
        string $roleKey,
        string $membershipStatus = 'active',
        array $userOverrides = []
    ): User {
        $user = User::factory()->create(array_merge(['email_verified_at' => now()], $userOverrides));
        $membership = CenterUser::create([
            'center_id' => $center->id,
            'user_id' => $user->id,
            'status' => $membershipStatus,
        ]);
        $role = Role::firstOrCreate(['key' => $roleKey], ['name' => ucfirst(str_replace('_', ' ', $roleKey))]);
        $membership->roles()->syncWithoutDetaching([$role->id]);

        return $user;
    }

    private function asUser(User $user): array
    {
        return ['Authorization' => 'Bearer '.auth('api')->login($user)];
    }

    public function test_center_admin_can_paginate_search_and_filter_teachers_by_membership_status(): void
    {
        $center = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
        $admin = $this->createCenterMember($center, 'center_admin');
        $teacherAlpha = $this->createCenterMember($center, 'teacher', 'active', [
            'name' => 'Amine Bennani',
            'email' => 'amine.bennani@example.com',
        ]);
        $teacherBeta = $this->createCenterMember($center, 'teacher', 'suspended', [
            'name' => 'Salma Idrissi',
            'email' => 'salma.idrissi@example.com',
        ]);
        $teacherGamma = $this->createCenterMember($center, 'teacher', 'active', [
            'name' => 'Youssef Tazi',
            'email' => 'youssef.tazi@example.com',
        ]);
        // Non-teacher member must never appear in teacher directory
        $studentOnly = $this->createCenterMember($center, 'student', 'active', [
            'name' => 'Student Only',
            'email' => 'student.only@example.com',
        ]);

        // Unfiltered list returns all 3 teachers, paginated
        $page1 = $this->withHeaders($this->asUser($admin))
            ->getJson("/api/centers/{$center->slug}/admin/teachers?per_page=2&page=1")
            ->assertOk()
            ->assertJsonPath('teachers.total', 3)
            ->assertJsonPath('teachers.last_page', 2)
            ->assertJsonCount(2, 'teachers.data');

        $idsPage1 = collect($page1->json('teachers.data'))->pluck('user.id')->all();
        $this->assertNotContains($studentOnly->id, $idsPage1);

        // Filter suspended membership
        $this->withHeaders($this->asUser($admin))
            ->getJson("/api/centers/{$center->slug}/admin/teachers?status=suspended")
            ->assertOk()
            ->assertJsonPath('teachers.total', 1)
            ->assertJsonPath('teachers.data.0.user.id', $teacherBeta->id)
            ->assertJsonPath('teachers.data.0.membership.status', 'suspended');

        // Filter active membership
        $this->withHeaders($this->asUser($admin))
            ->getJson("/api/centers/{$center->slug}/admin/teachers?status=active")
            ->assertOk()
            ->assertJsonPath('teachers.total', 2);

        // Search by name and email
        $this->withHeaders($this->asUser($admin))
            ->getJson("/api/centers/{$center->slug}/admin/teachers?search=bennani")
            ->assertOk()
            ->assertJsonPath('teachers.total', 1)
            ->assertJsonPath('teachers.data.0.user.id', $teacherAlpha->id);

        $this->withHeaders($this->asUser($admin))
            ->getJson("/api/centers/{$center->slug}/admin/teachers?search=youssef.tazi@example.com")
            ->assertOk()
            ->assertJsonPath('teachers.total', 1)
            ->assertJsonPath('teachers.data.0.user.id', $teacherGamma->id);

        // Requesting non-teacher profile returns 404
        $this->withHeaders($this->asUser($admin))
            ->getJson("/api/centers/{$center->slug}/admin/teachers/{$studentOnly->id}")
            ->assertNotFound();
    }

    public function test_teacher_profile_returns_current_scheduled_historical_assignments_and_no_courses_state(): void
    {
        $center = Center::factory()->create(['timezone' => 'Africa/Casablanca']);
        $admin = $this->createCenterMember($center, 'center_admin');
        $busyTeacher = $this->createCenterMember($center, 'teacher');
        $idleTeacher = $this->createCenterMember($center, 'teacher');

        $course1 = Course::factory()->forCenter($center)->published()->create(['enrollment_mode' => 'cohort_based']);
        $course2 = Course::factory()->forCenter($center)->published()->create([
            'language_id' => $course1->language_id,
            'level_id' => $course1->level_id,
            'enrollment_mode' => 'cohort_based',
        ]);
        $cohort1 = Cohort::factory()->forCenter($center)->forCourse($course1)->create(['status' => Cohort::STATUS_OPEN]);
        $cohort2 = Cohort::factory()->forCenter($center)->forCourse($course2)->create(['status' => Cohort::STATUS_IN_PROGRESS]);
        $cohort3 = Cohort::factory()->forCenter($center)->forCourse($course2)->create(['status' => Cohort::STATUS_OPEN]);

        $this->travelTo(Carbon::parse('2026-12-09 10:00:00', 'Africa/Casablanca'));

        /** @var TeachingAssignmentService $service */
        $service = app(TeachingAssignmentService::class);
        // 2 current course assignments
        $service->assignCourseTeacher($center, $course1, $busyTeacher, $admin);
        $service->assignCourseTeacher($center, $course2, $busyTeacher, $admin);
        // 2 current cohort assignments
        $service->assignCohortTeacher($center, $cohort1, $busyTeacher, $admin, TeachingAssignment::ROLE_LEAD);
        $service->assignCohortTeacher($center, $cohort2, $busyTeacher, $admin, TeachingAssignment::ROLE_CO_TEACHER);
        // 1 scheduled future assignment
        $service->assignCohortTeacher($center, $cohort3, $busyTeacher, $admin, TeachingAssignment::ROLE_ASSISTANT, [
            'effective_from' => '2026-12-20',
        ]);
        // 1 ended historical assignment
        $ended = $service->assignCohortTeacher($center, $cohort3, $busyTeacher, $admin, TeachingAssignment::ROLE_LEAD);
        $service->endAssignment($center, $ended, $admin, 'Reassigned to another group');

        // Directory counts match real state
        $dir = $this->withHeaders($this->asUser($admin))
            ->getJson("/api/centers/{$center->slug}/admin/teachers?per_page=10")
            ->assertOk();

        $busyRow = collect($dir->json('teachers.data'))->firstWhere('user.id', $busyTeacher->id);
        $this->assertSame(2, $busyRow['assignment_counts']['current_course_assignments']);
        $this->assertSame(2, $busyRow['assignment_counts']['current_cohort_assignments']);
        $this->assertSame(2, $busyRow['assignment_counts']['assigned_courses']);
        $this->assertSame(1, $busyRow['assignment_counts']['scheduled_assignments']);
        $this->assertSame(1, $busyRow['assignment_counts']['historical_assignments']);

        $idleRow = collect($dir->json('teachers.data'))->firstWhere('user.id', $idleTeacher->id);
        $this->assertSame(0, $idleRow['assignment_counts']['total_assignments']);

        // Profile detail for busy teacher
        $profile = $this->withHeaders($this->asUser($admin))
            ->getJson("/api/centers/{$center->slug}/admin/teachers/{$busyTeacher->id}")
            ->assertOk()
            ->assertJsonPath('teacher.user.id', $busyTeacher->id)
            ->assertJsonPath('teacher.membership.status', 'active')
            ->assertJsonCount(2, 'teacher.current_course_assignments')
            ->assertJsonCount(2, 'teacher.current_cohort_assignments')
            ->assertJsonCount(1, 'teacher.scheduled_assignments')
            ->assertJsonCount(1, 'teacher.historical_assignments')
            ->assertJsonPath('teacher.current_course_assignments.0.effective_state', 'current')
            ->assertJsonPath('teacher.scheduled_assignments.0.effective_state', 'scheduled')
            ->assertJsonPath('teacher.historical_assignments.0.effective_state', 'ended')
            ->assertJsonPath('teacher.historical_assignments.0.end_reason', 'Reassigned to another group')
            ->assertJsonPath('teacher.historical_assignments.0.ended_by.id', $admin->id)
            ->assertJsonPath('teacher.historical_assignments.0.assigned_by.id', $admin->id);

        $this->assertArrayNotHasKey('weekly_schedule', $profile->json('teacher'));
        $this->assertArrayNotHasKey('salary', $profile->json('teacher'));

        // Profile detail for idle teacher
        $this->withHeaders($this->asUser($admin))
            ->getJson("/api/centers/{$center->slug}/admin/teachers/{$idleTeacher->id}")
            ->assertOk()
            ->assertJsonCount(0, 'teacher.current_course_assignments')
            ->assertJsonCount(0, 'teacher.current_cohort_assignments')
            ->assertJsonCount(0, 'teacher.scheduled_assignments')
            ->assertJsonCount(0, 'teacher.historical_assignments');
    }

    public function test_center_isolation_and_role_authorization_boundaries(): void
    {
        $centerA = Center::factory()->create();
        $centerB = Center::factory()->create();
        $adminA = $this->createCenterMember($centerA, 'center_admin');
        $adminB = $this->createCenterMember($centerB, 'center_admin');

        // Same user teaches in both Center A and Center B
        $sharedTeacher = $this->createCenterMember($centerA, 'teacher');
        $membershipB = CenterUser::create([
            'center_id' => $centerB->id,
            'user_id' => $sharedTeacher->id,
            'status' => 'active',
        ]);
        $teacherRole = Role::where('key', 'teacher')->firstOrFail();
        $membershipB->roles()->syncWithoutDetaching([$teacherRole->id]);

        $courseA = Course::factory()->forCenter($centerA)->published()->create();
        $courseB = Course::factory()->forCenter($centerB)->published()->create();

        /** @var TeachingAssignmentService $service */
        $service = app(TeachingAssignmentService::class);
        $service->assignCourseTeacher($centerA, $courseA, $sharedTeacher, $adminA);
        $service->assignCourseTeacher($centerB, $courseB, $sharedTeacher, $adminB);

        // Center A profile only includes Center A assignment (never Center B)
        $this->withHeaders($this->asUser($adminA))
            ->getJson("/api/centers/{$centerA->slug}/admin/teachers/{$sharedTeacher->id}")
            ->assertOk()
            ->assertJsonCount(1, 'teacher.current_course_assignments')
            ->assertJsonPath('teacher.current_course_assignments.0.course.id', $courseA->id);

        // Center A admin cannot access Center B teacher directory or profile
        $this->withHeaders($this->asUser($adminA))
            ->getJson("/api/centers/{$centerB->slug}/admin/teachers")
            ->assertForbidden();
        $this->withHeaders($this->asUser($adminA))
            ->getJson("/api/centers/{$centerB->slug}/admin/teachers/{$sharedTeacher->id}")
            ->assertForbidden();

        // Teacher and Student cannot access admin teacher directory/profile
        $student = $this->createCenterMember($centerA, 'student');
        foreach ([$sharedTeacher, $student] as $unauthorized) {
            $this->withHeaders($this->asUser($unauthorized))
                ->getJson("/api/centers/{$centerA->slug}/admin/teachers")
                ->assertForbidden();
            $this->withHeaders($this->asUser($unauthorized))
                ->getJson("/api/centers/{$centerA->slug}/admin/teachers/{$sharedTeacher->id}")
                ->assertForbidden();
        }

        // Platform Super Admin without center_admin membership cannot access operational center admin teacher endpoints
        $superAdmin = User::factory()->create(['email_verified_at' => now()]);
        PlatformAdmin::create(['user_id' => $superAdmin->id]);

        $this->withHeaders($this->asUser($superAdmin))
            ->getJson("/api/centers/{$centerA->slug}/admin/teachers")
            ->assertForbidden();
        $this->withHeaders($this->asUser($superAdmin))
            ->getJson("/api/centers/{$centerA->slug}/admin/teachers/{$sharedTeacher->id}")
            ->assertForbidden();
    }
}
