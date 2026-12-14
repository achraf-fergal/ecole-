<?php

namespace Tests\Feature\Admin;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\Enrollment;
use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Models\Language;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Lesson;
use App\Models\LessonBlock;
use App\Models\LessonProgress;
use App\Models\LessonRevision;
use App\Models\LessonRevisionStep;
use App\Models\LessonStepProgress;
use App\Models\Level;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CenterAdminDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_center_admin_receives_center_scoped_kpis_and_learning_overview(): void
    {
        [$centerA, $adminA] = $this->createCenterWithRole('center_admin', [
            'name' => 'Atlas Language Institute',
            'logo_url' => 'https://example.com/atlas-logo.png',
        ]);
        [$centerB] = $this->createCenterWithRole('center_admin');

        // Leads in Center A
        $newLead = Lead::factory()->for($centerA)->create([
            'status' => Lead::STATUS_NEW,
            'name' => 'Salma Bennani',
            'next_follow_up_at' => now()->subHour(),
        ]);
        Lead::factory()->for($centerA)->create([
            'status' => Lead::STATUS_FOLLOW_UP,
            'name' => 'Youssef Alami',
            'next_follow_up_at' => now()->subMinutes(30),
        ]);
        Lead::factory()->for($centerA)->create([
            'status' => Lead::STATUS_CONVERTED,
        ]);
        LeadActivity::create([
            'center_id' => $centerA->id,
            'lead_id' => $newLead->id,
            'actor_user_id' => $adminA->id,
            'type' => 'note',
            'note' => 'Called prospective student',
            'created_at' => now()->subMinutes(10),
        ]);

        // Leads in Center B (must not leak)
        Lead::factory()->for($centerB)->count(3)->create(['status' => Lead::STATUS_NEW]);

        // Students in Center A:
        // 1 active + active membership (recent activity -> active)
        [, $studentUser1, $profile1] = $this->createStudent($centerA, 'active', StudentProfile::STATUS_ACTIVE);
        // 1 active + active membership (recent step-only activity keeps student off the inactive list)
        [, $studentUser2, $profile2] = $this->createStudent($centerA, 'active', StudentProfile::STATUS_ACTIVE);
        // 1 suspended membership (must NOT count in active_students)
        [, $suspendedUser, $suspendedProfile] = $this->createStudent($centerA, 'suspended', StudentProfile::STATUS_ACTIVE);
        // 1 suspended profile (must NOT count in active_students)
        $this->createStudent($centerA, 'active', StudentProfile::STATUS_SUSPENDED);

        // Student in Center B (must not leak)
        $this->createStudent($centerB, 'active', StudentProfile::STATUS_ACTIVE);

        // Courses in Center A: 1 published, 1 draft
        $publishedCourse = $this->createCourse($centerA, [
            'title' => 'English B2 Intensive',
            'status' => 'published',
            'published_at' => now()->subDays(10),
        ]);
        $this->createCourse($centerA, [
            'title' => 'French A1 Draft',
            'status' => 'draft',
        ]);

        // Course in Center B (must not leak)
        $this->createCourse($centerB, [
            'title' => 'Center B Course',
            'status' => 'published',
            'published_at' => now()->subDays(5),
        ]);

        $module = CourseModule::create([
            'center_id' => $centerA->id,
            'course_id' => $publishedCourse->id,
            'title' => 'Module 1',
            'status' => 'published',
            'sort_order' => 1,
        ]);
        $lesson1 = Lesson::create([
            'center_id' => $centerA->id,
            'course_module_id' => $module->id,
            'title' => 'Lesson 1',
            'content_type' => 'text',
            'content_locale' => $centerA->default_locale,
            'status' => Lesson::STATUS_PUBLISHED,
            'sort_order' => 1,
        ]);
        $lesson2 = Lesson::create([
            'center_id' => $centerA->id,
            'course_module_id' => $module->id,
            'title' => 'Lesson 2',
            'content_type' => 'text',
            'content_locale' => $centerA->default_locale,
            'status' => Lesson::STATUS_PUBLISHED,
            'sort_order' => 2,
        ]);

        // Published revisions & steps: 1 required + 1 optional on Lesson 1, 1 required on Lesson 2
        $rev1Superseded = LessonRevision::create([
            'center_id' => $centerA->id,
            'lesson_id' => $lesson1->id,
            'version_number' => 1,
            'status' => LessonRevision::STATUS_SUPERSEDED,
            'title' => 'Lesson 1 v1',
            'content_locale' => $centerA->default_locale,
        ]);
        $rev1 = LessonRevision::create([
            'center_id' => $centerA->id,
            'lesson_id' => $lesson1->id,
            'version_number' => 2,
            'status' => LessonRevision::STATUS_PUBLISHED,
            'title' => 'Lesson 1 v2',
            'content_locale' => $centerA->default_locale,
            'published_at' => now()->subDays(5),
        ]);
        $lesson1->forceFill(['published_revision_id' => $rev1->id])->save();

        $rev2 = LessonRevision::create([
            'center_id' => $centerA->id,
            'lesson_id' => $lesson2->id,
            'version_number' => 1,
            'status' => LessonRevision::STATUS_PUBLISHED,
            'title' => 'Lesson 2 v1',
            'content_locale' => $centerA->default_locale,
            'published_at' => now()->subDays(5),
        ]);
        $lesson2->forceFill(['published_revision_id' => $rev2->id])->save();

        [, $notEnrolledUser, $notEnrolledProfile] = $this->createStudent(
            $centerA,
            'active',
            StudentProfile::STATUS_ACTIVE
        );

        $block1Old = LessonBlock::create([
            'center_id' => $centerA->id,
            'lesson_id' => $lesson1->id,
            'lesson_revision_id' => $rev1Superseded->id,
            'block_type' => LessonBlock::TYPE_TEXT,
            'sort_order' => 1,
        ]);
        $step1Old = LessonRevisionStep::create([
            'center_id' => $centerA->id,
            'course_id' => $publishedCourse->id,
            'lesson_id' => $lesson1->id,
            'lesson_revision_id' => $rev1Superseded->id,
            'lesson_block_id' => $block1Old->id,
            'step_type' => 'text',
            'node_index' => 0,
            'sort_order' => 1,
            'is_required' => true,
        ]);

        $block1Req = LessonBlock::create([
            'center_id' => $centerA->id,
            'lesson_id' => $lesson1->id,
            'lesson_revision_id' => $rev1->id,
            'block_type' => LessonBlock::TYPE_TEXT,
            'sort_order' => 1,
        ]);
        $step1Req = LessonRevisionStep::create([
            'center_id' => $centerA->id,
            'course_id' => $publishedCourse->id,
            'lesson_id' => $lesson1->id,
            'lesson_revision_id' => $rev1->id,
            'lesson_block_id' => $block1Req->id,
            'step_type' => 'text',
            'node_index' => 0,
            'sort_order' => 1,
            'is_required' => true,
        ]);
        $block1Opt = LessonBlock::create([
            'center_id' => $centerA->id,
            'lesson_id' => $lesson1->id,
            'lesson_revision_id' => $rev1->id,
            'block_type' => LessonBlock::TYPE_TEXT,
            'sort_order' => 2,
        ]);
        LessonRevisionStep::create([
            'center_id' => $centerA->id,
            'course_id' => $publishedCourse->id,
            'lesson_id' => $lesson1->id,
            'lesson_revision_id' => $rev1->id,
            'lesson_block_id' => $block1Opt->id,
            'step_type' => 'text',
            'node_index' => 1,
            'sort_order' => 2,
            'is_required' => false,
        ]);

        $block2Req = LessonBlock::create([
            'center_id' => $centerA->id,
            'lesson_id' => $lesson2->id,
            'lesson_revision_id' => $rev2->id,
            'block_type' => LessonBlock::TYPE_TEXT,
            'sort_order' => 1,
        ]);
        LessonRevisionStep::create([
            'center_id' => $centerA->id,
            'course_id' => $publishedCourse->id,
            'lesson_id' => $lesson2->id,
            'lesson_revision_id' => $rev2->id,
            'lesson_block_id' => $block2Req->id,
            'step_type' => 'text',
            'node_index' => 0,
            'sort_order' => 1,
            'is_required' => true,
        ]);

        // Enrollments in Center A
        $enrollment1 = Enrollment::create([
            'center_id' => $centerA->id,
            'course_id' => $publishedCourse->id,
            'student_profile_id' => $profile1->id,
            'user_id' => $studentUser1->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'enrolled_at' => now()->subDays(20),
            'granted_by_user_id' => $adminA->id,
        ]);
        Enrollment::create([
            'center_id' => $centerA->id,
            'course_id' => $publishedCourse->id,
            'student_profile_id' => $profile2->id,
            'user_id' => $studentUser2->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'enrolled_at' => now()->subDays(25),
            'granted_by_user_id' => $adminA->id,
        ]);
        // Keep a separate suspended student for the cancelled enrollment case.
        [, $cancelledUser, $cancelledProfile] = $this->createStudent(
            $centerA,
            'suspended',
            StudentProfile::STATUS_ACTIVE
        );

        // Cancelled enrollment for suspended student (must NOT count in enrollments or completion)
        $cancelledEnrollment = Enrollment::create([
            'center_id' => $centerA->id,
            'course_id' => $publishedCourse->id,
            'student_profile_id' => $cancelledProfile->id,
            'user_id' => $cancelledUser->id,
            'status' => Enrollment::STATUS_CANCELLED,
            'enrolled_at' => now()->subDays(25),
            'granted_by_user_id' => $adminA->id,
        ]);

        // This enrollment is active in the database, but its CenterUser
        // membership is suspended. It must never enter dashboard aggregates.
        $suspendedMembershipEnrollment = Enrollment::create([
            'center_id' => $centerA->id,
            'course_id' => $publishedCourse->id,
            'student_profile_id' => $suspendedProfile->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'start_at' => now()->subDays(25),
            'end_at' => null,
            'granted_by_user_id' => $adminA->id,
        ]);

        // This student has an active membership but a disabled global account.
        [, $disabledStudentUser, $disabledStudentProfile] = $this->createStudent(
            $centerA,
            'active',
            StudentProfile::STATUS_ACTIVE
        );

        $disabledStudentUser->forceFill([
            'status' => User::STATUS_DISABLED,
        ])->save();

        $disabledStudentEnrollment = Enrollment::create([
            'center_id' => $centerA->id,
            'course_id' => $publishedCourse->id,
            'student_profile_id' => $disabledStudentProfile->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'start_at' => now()->subDays(25),
            'end_at' => null,
            'granted_by_user_id' => $adminA->id,
        ]);

        // Student 1 completed Lesson 1 required step on current published revision (1/4 total required steps = 25%)
        $recentStepOnlyActivity = LessonStepProgress::create([
            'center_id' => $centerA->id,
            'student_profile_id' => $profile1->id,
            'lesson_id' => $lesson1->id,
            'lesson_revision_id' => $rev1->id,
            'lesson_revision_step_id' => $step1Req->id,
            'status' => LessonStepProgress::STATUS_COMPLETED,
            'completion_source' => 'text_viewed',
            'completed_at' => now()->subDays(2),
            'last_accessed_at' => now()->subDays(2),
        ]);

        $ineligibleProgressFixtures = [
            [$suspendedProfile, $suspendedUser, $suspendedMembershipEnrollment],
            [$disabledStudentProfile, $disabledStudentUser, $disabledStudentEnrollment],
        ];

        foreach ($ineligibleProgressFixtures as [$ineligibleProfile]) {
            LessonStepProgress::create([
                'center_id' => $centerA->id,
                'student_profile_id' => $ineligibleProfile->id,
                'lesson_id' => $lesson1->id,
                'lesson_revision_id' => $rev1->id,
                'lesson_revision_step_id' => $step1Req->id,
                'status' => LessonStepProgress::STATUS_COMPLETED,
                'completion_source' => 'text_viewed',
                'completed_at' => now()->subDays(2),
                'last_accessed_at' => now()->subDays(2),
            ]);
        }
        // Superseded revision progress for Student 2 (must NOT count!)
        LessonStepProgress::create([
            'center_id' => $centerA->id,
            'student_profile_id' => $profile2->id,
            'lesson_id' => $lesson1->id,
            'lesson_revision_id' => $rev1Superseded->id,
            'lesson_revision_step_id' => $step1Old->id,
            'status' => LessonStepProgress::STATUS_COMPLETED,
            'completion_source' => 'text_viewed',
            'completed_at' => now()->subDays(10),
            'last_accessed_at' => now()->subDays(20),
        ]);
        $oldLessonOnlyActivity = LessonProgress::create([
            'center_id' => $centerA->id,
            'course_id' => $publishedCourse->id,
            'lesson_id' => $lesson1->id,
            'enrollment_id' => $enrollment1->id,
            'student_profile_id' => $profile1->id,
            'user_id' => $studentUser1->id,
            'status' => 'completed',
            'completed_at' => now()->subDays(2),
            'last_accessed_at' => now()->subDays(20),
        ]);
        LessonProgress::create([
            'center_id' => $centerA->id,
            'course_id' => $publishedCourse->id,
            'lesson_id' => $lesson1->id,
            'enrollment_id' => null,
            'student_profile_id' => $notEnrolledProfile->id,
            'user_id' => $notEnrolledUser->id,
            'status' => 'completed',
            'completed_at' => now()->subDays(20),
            'last_accessed_at' => now()->subDays(20),
        ]);

        foreach ($ineligibleProgressFixtures as [$ineligibleProfile, $ineligibleUser, $ineligibleEnrollment]) {
            LessonProgress::create([
                'center_id' => $centerA->id,
                'course_id' => $publishedCourse->id,
                'lesson_id' => $lesson1->id,
                'enrollment_id' => $ineligibleEnrollment->id,
                'student_profile_id' => $ineligibleProfile->id,
                'user_id' => $ineligibleUser->id,
                'status' => LessonProgress::STATUS_COMPLETED,
                'completed_at' => now()->subDays(2),
                'last_accessed_at' => now()->subDays(2),
            ]);
        }
        // Cancelled enrollment lesson progress (must NOT count!)
        LessonProgress::create([
            'center_id' => $centerA->id,
            'course_id' => $publishedCourse->id,
            'lesson_id' => $lesson1->id,
            'enrollment_id' => $cancelledEnrollment->id,
            'student_profile_id' => $cancelledProfile->id,
            'user_id' => $cancelledUser->id,
            'status' => 'completed',
            'completed_at' => now()->subDays(2),
            'last_accessed_at' => now()->subDays(2),
        ]);

        // Certificates in Center A: 1 valid issued, 1 revoked (must NOT count)
        $this->createCertificate($centerA, $publishedCourse, $profile1, $studentUser1, [
            'status' => Certificate::STATUS_ISSUED,
            'issued_at' => now()->subDays(3),
            'revoked_at' => null,
        ]);
        $this->createCertificate($centerA, $publishedCourse, $profile2, $studentUser2, [
            'status' => Certificate::STATUS_REVOKED,
            'issued_at' => now()->subDays(4),
            'revoked_at' => now()->subDay(),
        ]);

        $response = $this->getJson($this->asUser($adminA, "/api/centers/{$centerA->slug}/admin/dashboard?period=30d"))
            ->assertOk()
            ->assertJsonPath('center.name', 'Atlas Language Institute')
            ->assertJsonPath('center.logo_url', 'https://example.com/atlas-logo.png')
            ->assertJsonPath('reporting_period.key', '30d')
            ->assertJsonPath('kpis.new_leads_follow_up', 2)
            ->assertJsonPath('kpis.active_students', 3)
            ->assertJsonPath('kpis.active_enrollments', 2)
            ->assertJsonPath('kpis.active_enrolled_students', 2)
            ->assertJsonPath('kpis.published_courses', 1)
            ->assertJsonPath('kpis.certificates_issued_period', 1)
            ->assertJsonPath('needs_attention.leads_due_count', 2)
            ->assertJsonPath('needs_attention.draft_courses_count', 1)
            ->assertJsonPath('needs_attention.inactive_students_count', 1);

        $overview = $response->json('learning_overview');
        $this->assertCount(1, $overview);
        $this->assertSame('English B2 Intensive', $overview[0]['title']);
        $this->assertSame(2, $overview[0]['active_enrollments_count']);
        $this->assertSame(2, $overview[0]['total_lessons_count']);
        $this->assertSame(1, $overview[0]['completed_lessons_count']);
        $this->assertSame(4, $overview[0]['possible_lessons_count']);
        $this->assertEquals(25.0, $overview[0]['lesson_completion_rate']);
        $this->assertEquals(25.0, $overview[0]['required_step_completion_rate']);
        $this->assertEquals(25.0, $overview[0]['completion_rate']);
        $this->assertSame(1, $response->json('learning_overview_meta.total_courses'));
        $this->assertFalse($response->json('learning_overview_meta.has_more'));
        $this->assertSame(1, $overview[0]['valid_certificates_count']);
        $this->assertNotEmpty($response->json('recent_activity'));

        $inactiveResponse = $this->getJson($this->asUser(
            $adminA,
            "/api/centers/{$centerA->slug}/admin/students?status=active&enrolled=1&inactive_days=14"
        ))->assertOk();
        $this->assertCount(1, $inactiveResponse->json('students.data'));
        $this->assertSame($profile2->id, $inactiveResponse->json('students.data.0.id'));

        $recentStepOnlyActivity->update(['last_accessed_at' => now()->subDays(20)]);
        $this->getJson($this->asUser($adminA, "/api/centers/{$centerA->slug}/admin/dashboard"))
            ->assertOk()
            ->assertJsonPath('needs_attention.inactive_students_count', 2);
        $bothOldDirectory = $this->getJson($this->asUser(
            $adminA,
            "/api/centers/{$centerA->slug}/admin/students?status=active&enrolled=1&inactive_days=14"
        ))->assertOk();
        $this->assertEqualsCanonicalizing(
            [$profile1->id, $profile2->id],
            $bothOldDirectory->json('students.data.*.id')
        );

        $oldLessonOnlyActivity->update(['last_accessed_at' => now()->subDays(2)]);
        $this->getJson($this->asUser($adminA, "/api/centers/{$centerA->slug}/admin/dashboard"))
            ->assertOk()
            ->assertJsonPath('needs_attention.inactive_students_count', 1);
        $lessonProgressFreshDirectory = $this->getJson($this->asUser(
            $adminA,
            "/api/centers/{$centerA->slug}/admin/students?status=active&enrolled=1&inactive_days=14"
        ))->assertOk();
        $this->assertSame([$profile2->id], $lessonProgressFreshDirectory->json('students.data.*.id'));
    }

    public function test_non_center_admin_and_cross_center_admin_receive_forbidden(): void
    {
        [$centerA] = $this->createCenterWithRole('center_admin');
        [, $teacher] = $this->createCenterWithRole('teacher', [], $centerA);
        [, $student] = $this->createStudent($centerA, 'active', StudentProfile::STATUS_ACTIVE);
        [, $adminB] = $this->createCenterWithRole('center_admin');

        $url = "/api/centers/{$centerA->slug}/admin/dashboard";

        $this->getJson($url)->assertUnauthorized();
        $this->getJson($this->asUser($teacher, $url))->assertForbidden();
        $this->getJson($this->asUser($student, $url))->assertForbidden();
        $this->getJson($this->asUser($adminB, $url))->assertForbidden();
    }

    public function test_empty_center_returns_zero_counts_and_empty_collections(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');

        $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/dashboard"))
            ->assertOk()
            ->assertJsonPath('kpis.new_leads_follow_up', 0)
            ->assertJsonPath('kpis.active_students', 0)
            ->assertJsonPath('kpis.active_enrollments', 0)
            ->assertJsonPath('kpis.published_courses', 0)
            ->assertJsonPath('kpis.certificates_issued_period', 0)
            ->assertJsonPath('needs_attention.leads_due_count', 0)
            ->assertJsonPath('needs_attention.draft_courses_count', 0)
            ->assertJsonPath('needs_attention.inactive_students_count', 0)
            ->assertJsonCount(0, 'learning_overview')
            ->assertJsonCount(0, 'recent_activity');
    }

    public function test_period_filter_limits_certificates_and_validates_input(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        [, $studentUser, $profile] = $this->createStudent($center, 'active', StudentProfile::STATUS_ACTIVE);
        $course = $this->createCourse($center, ['status' => 'published', 'published_at' => now()->subDays(40)]);

        $this->createCertificate($center, $course, $profile, $studentUser, [
            'status' => Certificate::STATUS_ISSUED,
            'issued_at' => now()->subDays(20),
        ]);

        $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/dashboard?period=7d"))
            ->assertOk()
            ->assertJsonPath('kpis.certificates_issued_period', 0);

        $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/dashboard?period=30d"))
            ->assertOk()
            ->assertJsonPath('kpis.certificates_issued_period', 1);

        $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/dashboard?period=invalid"))
            ->assertUnprocessable();
    }

    public function test_dashboard_and_student_directory_reject_invalid_center_timezones(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin', ['timezone' => 'Invalid/Center']);

        $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/dashboard"))
            ->assertStatus(500)
            ->assertJsonPath('message', 'Center timezone configuration is invalid.');

        $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/students?enrolled=1&inactive_days=14"))
            ->assertStatus(500)
            ->assertJsonPath('message', 'Center timezone configuration is invalid.');

        $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/certificates"))
            ->assertStatus(500)
            ->assertJsonPath('message', 'Center timezone configuration is invalid.');
    }

    public function test_center_wide_certificates_directory_is_center_scoped_and_never_exposes_verification_tokens(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        [$otherCenter] = $this->createCenterWithRole('center_admin');
        [, $user, $profile] = $this->createStudent($center, 'active', StudentProfile::STATUS_ACTIVE);
        [, $recentUser, $recentProfile] = $this->createStudent($center, 'active', StudentProfile::STATUS_ACTIVE);
        [, $revokedUser, $revokedProfile] = $this->createStudent($center, 'active', StudentProfile::STATUS_ACTIVE);
        [, $oldUser, $oldProfile] = $this->createStudent($center, 'active', StudentProfile::STATUS_ACTIVE);
        [, $otherUser, $otherProfile] = $this->createStudent($otherCenter, 'active', StudentProfile::STATUS_ACTIVE);
        $course = $this->createCourse($center, ['title' => 'Directory course']);
        $otherCourse = $this->createCourse($otherCenter, ['title' => 'Other center course']);
        $certificate = $this->createCertificate($center, $course, $profile, $user, [
            'certificate_number' => 'CERT-DIRECTORY-1',
            'issued_at' => now()->subDay(),
        ]);
        $this->createCertificate($otherCenter, $otherCourse, $otherProfile, $otherUser, [
            'certificate_number' => 'CERT-OTHER-1',
            'issued_at' => now()->subDay(),
        ]);
        $this->createCertificate($center, $course, $recentProfile, $recentUser, [
            'certificate_number' => 'CERT-DIRECTORY-2',
            'issued_at' => now()->subDays(2),
        ]);
        $this->createCertificate($center, $course, $revokedProfile, $revokedUser, [
            'certificate_number' => 'CERT-REVOKED-1',
            'status' => Certificate::STATUS_REVOKED,
            'revoked_at' => now()->subDay(),
        ]);
        $this->createCertificate($center, $course, $oldProfile, $oldUser, [
            'certificate_number' => 'CERT-OLD-1',
            'issued_at' => now()->subDays(45),
        ]);

        $response = $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/certificates?period=all&search=CERT-DIRECTORY-1"))
            ->assertOk()
            ->assertJsonPath('certificates.total', 1)
            ->assertJsonPath('certificates.data.0.id', $certificate->id)
            ->assertJsonPath('certificates.data.0.certificate_number', 'CERT-DIRECTORY-1');

        $this->assertArrayNotHasKey('verification_token', $response->json('certificates.data.0'));

        $this->getJson($this->asUser(
            $admin,
            "/api/centers/{$center->slug}/admin/certificates?period=7d&status=issued&course_id={$course->id}&search=CERT-DIRECTORY"
        ))->assertOk()
            ->assertJsonPath('certificates.total', 2);

        $this->getJson($this->asUser(
            $admin,
            "/api/centers/{$center->slug}/admin/certificates?period=all&status=revoked&course_id={$course->id}"
        ))->assertOk()
            ->assertJsonPath('certificates.total', 1)
            ->assertJsonPath('certificates.data.0.certificate_number', 'CERT-REVOKED-1');

        $this->getJson($this->asUser(
            $admin,
            "/api/centers/{$center->slug}/admin/certificates?period=all&course_id={$course->id}&per_page=1&page=2"
        ))->assertOk()
            ->assertJsonPath('certificates.total', 4)
            ->assertJsonPath('certificates.current_page', 2)
            ->assertJsonCount(1, 'certificates.data');
    }

    /** @return array{Center, User} */
    private function createCenterWithRole(string $roleKey, array $centerOverrides = [], ?Center $existingCenter = null): array
    {
        $center = $existingCenter ?? Center::factory()->create($centerOverrides);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::create([
            'center_id' => $center->id,
            'user_id' => $user->id,
            'status' => 'active',
        ]);
        $membership->roles()->attach(Role::where('key', $roleKey)->firstOrFail()->id);

        return [$center, $user];
    }

    /**
     * Overloaded helper to match either createCenterWithRole('teacher', $centerA) or createCenterWithRole('center_admin', [...]).
     */
    private function createStudent(Center $center, string $membershipStatus, string $profileStatus): array
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::create([
            'center_id' => $center->id,
            'user_id' => $user->id,
            'status' => $membershipStatus,
        ]);
        $membership->roles()->attach(Role::where('key', 'student')->firstOrFail()->id);

        $profile = StudentProfile::create([
            'center_id' => $center->id,
            'user_id' => $user->id,
            'student_code' => 'STU-'.Str::upper(Str::random(6)),
            'status' => $profileStatus,
        ]);

        return [$membership, $user, $profile];
    }

    private function createCourse(Center $center, array $overrides = []): Course
    {
        $language = $center->languages()->first() ?? Language::factory()->for($center)->create();
        $level = $center->levels()->first() ?? Level::factory()->for($center)->create();

        return Course::factory()->create(array_merge([
            'center_id' => $center->id,
            'language_id' => $language->id,
            'level_id' => $level->id,
            'source_locale' => $center->default_locale,
            'title' => 'Sample Course',
            'slug' => 'course-'.Str::lower(Str::random(8)),
            'status' => 'draft',
        ], $overrides));
    }

    private function createCertificate(
        Center $center,
        Course $course,
        StudentProfile $profile,
        User $user,
        array $overrides = []
    ): Certificate {
        $exam = Exercise::firstOrCreate(
            [
                'center_id' => $center->id,
                'course_final_exam_course_id' => $course->id,
                'assessment_type' => 'course_final_exam',
            ],
            [
                'title' => 'Final Exam',
                'type' => 'mcq',
                'passing_score' => 70,
                'max_attempts' => 3,
                'enabled' => true,
            ]
        );

        $attempt = ExerciseAttempt::create([
            'center_id' => $center->id,
            'exercise_id' => $exam->id,
            'student_profile_id' => $profile->id,
            'attempt_number' => 1,
            'status' => ExerciseAttempt::STATUS_GRADED,
            'passing_score_snapshot' => 70,
            'max_attempts_snapshot' => 3,
            'score' => 90,
            'max_score' => 100,
            'percentage' => 90,
            'passed' => true,
            'started_at' => now()->subDays(5),
            'submitted_at' => now()->subDays(5),
            'graded_at' => now()->subDays(5),
        ]);

        return Certificate::create(array_merge([
            'center_id' => $center->id,
            'course_id' => $course->id,
            'student_profile_id' => $profile->id,
            'user_id' => $user->id,
            'final_exam_attempt_id' => $attempt->id,
            'certificate_number' => 'CERT-'.Str::upper(Str::random(10)),
            'verification_token' => hash('sha256', Str::random(32)),
            'student_name_snapshot' => $user->name,
            'course_title_snapshot' => $course->title,
            'center_name_snapshot' => $center->name,
            'certificate_title_snapshot' => 'Certificate of Completion',
            'issued_at' => now(),
            'status' => Certificate::STATUS_ISSUED,
        ], $overrides));
    }

    private function asUser(User $user, string $url): string
    {
        $token = auth('api')->login($user);
        $this->withHeader('Authorization', "Bearer {$token}");

        return $url;
    }
}
