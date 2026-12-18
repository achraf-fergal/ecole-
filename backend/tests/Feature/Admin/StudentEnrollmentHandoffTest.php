<?php

namespace Tests\Feature\Admin;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\EnrollmentFinancialAuthorization;
use App\Models\Language;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Level;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\Learning\LearningAccessService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentEnrollmentHandoffTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_center_a_cannot_enroll_students_in_center_b(): void
    {
        [$centerA, $adminA] = $this->createCenterWithRole('center_admin');
        [$centerB] = $this->createCenterWithRole('center_admin');
        [, $studentB, $profileB] = $this->createActiveStudent($centerB);
        $courseB = $this->createCourse($centerB, ['status' => 'published', 'published_at' => now(), 'pricing_mode' => Course::PRICING_FREE, 'enrollment_mode' => 'individual']);

        $this->postJson($this->asUser($adminA, "/api/centers/{$centerB->slug}/admin/students/{$profileB->id}/enrollments"), [
            'course_id' => $courseB->id,
        ])->assertForbidden();

        $this->postJson($this->asUser($adminA, "/api/centers/{$centerA->slug}/admin/students/{$profileB->id}/enrollments"), [
            'course_id' => $courseB->id,
        ])->assertNotFound();

        $this->assertDatabaseCount('enrollments', 0);
    }

    public function test_student_directory_enrollment_and_course_filters_use_active_eligible_memberships(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        [$otherCenter] = $this->createCenterWithRole('center_admin');
        $course = $this->createCourse($center, ['status' => 'published', 'published_at' => now()]);
        $otherCenterCourse = $this->createCourse($otherCenter, ['status' => 'published', 'published_at' => now()]);
        [, $eligibleUser, $eligibleProfile] = $this->createActiveStudent($center);
        [, , $unmatchedProfile] = $this->createActiveStudent($center);
        Enrollment::create([
            'center_id' => $center->id,
            'course_id' => $course->id,
            'student_profile_id' => $eligibleProfile->id,
            'user_id' => $eligibleUser->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'start_at' => now()->subDay(),
            'enrolled_at' => now()->subDay(),
        ]);

        $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/students?enrolled=1"))
            ->assertOk()
            ->assertJsonPath('students.total', 1)
            ->assertJsonPath('students.data.0.id', $eligibleProfile->id);

        $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/students?course_id={$course->id}"))
            ->assertOk()
            ->assertJsonPath('students.total', 1)
            ->assertJsonPath('students.data.0.id', $eligibleProfile->id);

        $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/students?status=active&enrolled=1&inactive_days=14"))
            ->assertOk()
            ->assertJsonPath('students.total', 1)
            ->assertJsonPath('students.data.0.id', $eligibleProfile->id);

        $crossCenterCourseResponse = $this->getJson($this->asUser(
            $admin,
            "/api/centers/{$center->slug}/admin/students?course_id={$otherCenterCourse->id}"
        ))->assertOk();
        $crossCenterCourseResponse->assertJsonPath('students.total', 0)
            ->assertJsonMissing(['id' => $otherCenterCourse->id]);
        $this->assertNotContains(
            $otherCenterCourse->id,
            array_column($crossCenterCourseResponse->json('course_options'), 'id')
        );
        $this->assertDatabaseHas('courses', ['id' => $otherCenterCourse->id, 'center_id' => $otherCenter->id]);
    }

    public function test_teacher_and_student_cannot_access_enrollment_administration(): void
    {
        [$center, $teacher] = $this->createCenterWithRole('teacher');
        [, $student, $profile] = $this->createActiveStudent($center);
        $course = $this->createCourse($center, ['status' => 'published', 'published_at' => now(), 'pricing_mode' => Course::PRICING_FREE, 'enrollment_mode' => 'individual']);

        $this->getJson($this->asUser($teacher, "/api/centers/{$center->slug}/admin/students"))->assertForbidden();
        $this->postJson($this->asUser($teacher, "/api/centers/{$center->slug}/admin/students/{$profile->id}/enrollments"), [
            'course_id' => $course->id,
        ])->assertForbidden();

        $this->getJson($this->asUser($student, "/api/centers/{$center->slug}/admin/students"))->assertForbidden();
        $this->postJson($this->asUser($student, "/api/centers/{$center->slug}/admin/students/{$profile->id}/enrollments"), [
            'course_id' => $course->id,
        ])->assertForbidden();
    }

    public function test_active_student_directory_matches_operational_dashboard_student_scope(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');

        [, $activeUser, $activeProfile] = $this->createActiveStudent($center);

        [, $disabledUser, $disabledProfile] = $this->createActiveStudent($center);

        $disabledUser->update([
            'status' => User::STATUS_DISABLED,
        ]);

        $dashboard = $this->getJson(
            $this->asUser($admin, "/api/centers/{$center->slug}/admin/dashboard")
        )
            ->assertOk();

        $students = $this->getJson(
            $this->asUser(
                $admin,
                "/api/centers/{$center->slug}/admin/students?status=active"
            )
        )
            ->assertOk();

        $this->assertSame(
            $dashboard->json('kpis.active_students'),
            $students->json('students.total')
        );

        $this->assertSame(
            [$activeProfile->id],
            $students->json('students.data.*.id')
        );

        $this->assertNotContains(
            $disabledProfile->id,
            $students->json('students.data.*.id')
        );
    }

    public function test_student_profile_and_membership_must_be_active(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $course = $this->createCourse($center, ['status' => 'published', 'published_at' => now(), 'pricing_mode' => Course::PRICING_FREE, 'enrollment_mode' => 'individual']);

        [, , $suspendedProfile] = $this->createActiveStudent($center, ['profile_status' => StudentProfile::STATUS_SUSPENDED]);
        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/students/{$suspendedProfile->id}/enrollments"), [
            'course_id' => $course->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['student_profile']);

        [, , $inactiveMemberProfile] = $this->createActiveStudent($center, ['membership_status' => 'inactive']);
        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/students/{$inactiveMemberProfile->id}/enrollments"), [
            'course_id' => $course->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['membership']);

        $this->assertDatabaseCount('enrollments', 0);
    }

    public function test_course_must_be_published_before_enrollment_and_learning_access(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        [, $studentUser, $profile] = $this->createActiveStudent($center);
        $draftCourse = $this->createCourse($center, ['status' => 'draft', 'pricing_mode' => Course::PRICING_FREE, 'enrollment_mode' => 'individual']);

        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/students/{$profile->id}/enrollments"), [
            'course_id' => $draftCourse->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['course_id']);

        $this->assertFalse(app(LearningAccessService::class)->canAccessCourse($studentUser, $draftCourse, $center));
        $this->assertDatabaseCount('enrollments', 0);
    }

    public function test_cohort_must_belong_to_same_course_and_center_and_respects_capacity(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        [$otherCenter] = $this->createCenterWithRole('center_admin');
        [, , $profile1] = $this->createActiveStudent($center);
        [, , $profile2] = $this->createActiveStudent($center);

        $course1 = $this->createCourse($center, ['status' => 'published', 'published_at' => now(), 'pricing_mode' => Course::PRICING_FREE, 'enrollment_mode' => 'cohort_based']);
        $course2 = $this->createCourse($center, ['status' => 'published', 'published_at' => now(), 'pricing_mode' => Course::PRICING_FREE, 'enrollment_mode' => 'cohort_based']);
        $otherCourse = $this->createCourse($otherCenter, ['status' => 'published', 'published_at' => now(), 'pricing_mode' => Course::PRICING_FREE, 'enrollment_mode' => 'cohort_based']);

        $cohort1 = Cohort::factory()->forCourse($course1)->create(['status' => Cohort::STATUS_OPEN, 'capacity' => 1]);
        $cohort2 = Cohort::factory()->forCourse($course2)->create(['status' => Cohort::STATUS_OPEN, 'capacity' => 5]);
        $otherCohort = Cohort::factory()->forCourse($otherCourse)->create(['status' => Cohort::STATUS_OPEN, 'capacity' => 5]);

        // Missing cohort for cohort-based course
        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/students/{$profile1->id}/enrollments"), [
            'course_id' => $course1->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['cohort_id']);

        // Cohort from another course or center rejected
        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/students/{$profile1->id}/enrollments"), [
            'course_id' => $course1->id,
            'cohort_id' => $cohort2->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['cohort_id']);

        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/students/{$profile1->id}/enrollments"), [
            'course_id' => $course1->id,
            'cohort_id' => $otherCohort->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['cohort_id']);

        // First student enrolls successfully
        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/students/{$profile1->id}/enrollments"), [
            'course_id' => $course1->id,
            'cohort_id' => $cohort1->id,
        ])->assertCreated();

        // Full cohort rejects second student
        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/students/{$profile2->id}/enrollments"), [
            'course_id' => $course1->id,
            'cohort_id' => $cohort1->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['cohort_id']);
    }

    public function test_student_profile_returns_billing_lineage_for_transferred_enrollments_and_independent_courses(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        [, , $profile] = $this->createActiveStudent($center);
        $course = $this->createCourse($center, [
            'status' => 'published',
            'published_at' => now(),
            'pricing_mode' => Course::PRICING_UPON_REQUEST,
            'enrollment_mode' => 'cohort_based',
        ]);
        $sourceCohort = Cohort::factory()->forCourse($course)->create(['status' => Cohort::STATUS_OPEN, 'capacity' => 10]);
        $targetCohort = Cohort::factory()->forCourse($course)->create(['status' => Cohort::STATUS_OPEN, 'capacity' => 10]);
        $source = Enrollment::factory()->create([
            'center_id' => $center->id,
            'course_id' => $course->id,
            'student_profile_id' => $profile->id,
            'cohort_id' => $sourceCohort->id,
            'status' => Enrollment::STATUS_ACTIVE,
            'start_at' => now()->subDay(),
            'end_at' => null,
            'financial_confirmed_at' => now(),
            'financial_confirmed_by_user_id' => $admin->id,
            'financial_authorization_note' => 'Confirmed for cohort transfer',
            'monthly_billing_enabled_snapshot' => true,
            'monthly_fee_amount_snapshot' => '75.00',
            'monthly_fee_currency_snapshot' => 'MAD',
            'billing_anchor_date' => '2026-12-01',
            'monthly_billing_activated_at' => now('UTC'),
            'monthly_billing_activated_by_user_id' => $admin->id,
        ]);

        $this->getJson($this->asUser(
            $admin,
            "/api/centers/{$center->slug}/admin/students/{$profile->id}"
        ))->assertOk()->assertJsonPath('student.enrollments.0.billing_lineage_id', $source->id);

        $this->patchJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/enrollments/{$source->id}"), [
            'status' => Enrollment::STATUS_ACTIVE,
            'cohort_id' => $targetCohort->id,
        ])->assertOk();

        $source->refresh();
        $target = Enrollment::query()->where('student_profile_id', $profile->id)
            ->where('course_id', $course->id)->where('cohort_id', $targetCohort->id)->firstOrFail();
        $this->assertSame(Enrollment::STATUS_CANCELLED, $source->status);
        $this->assertSame(Enrollment::STATUS_ACTIVE, $target->status);
        $this->assertSame($source->id, $target->billing_origin_enrollment_id);

        $independentCourse = $this->createCourse($center, [
            'status' => 'published',
            'published_at' => now(),
            'pricing_mode' => Course::PRICING_FREE,
            'enrollment_mode' => 'individual',
        ]);
        $independent = Enrollment::factory()->create([
            'center_id' => $center->id,
            'course_id' => $independentCourse->id,
            'student_profile_id' => $profile->id,
        ]);

        $response = $this->getJson($this->asUser(
            $admin,
            "/api/centers/{$center->slug}/admin/students/{$profile->id}"
        ))->assertOk();
        $enrollments = collect($response->json('student.enrollments'))->keyBy('id');

        $this->assertSame($source->id, $enrollments[$source->id]['billing_lineage_id']);
        $this->assertSame($source->id, $enrollments[$target->id]['billing_lineage_id']);
        $this->assertSame($independent->id, $enrollments[$independent->id]['billing_lineage_id']);
        $this->assertNotSame($enrollments[$source->id]['billing_lineage_id'], $enrollments[$independent->id]['billing_lineage_id']);
    }

    public function test_individual_course_rejects_cohort_and_is_idempotent(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        [, $studentUser, $profile] = $this->createActiveStudent($center);
        $course = $this->createCourse($center, [
            'status' => 'published',
            'published_at' => now(),
            'pricing_mode' => Course::PRICING_FREE,
            'enrollment_mode' => 'individual',
        ]);
        $otherCohort = Cohort::factory()->forCourse($this->createCourse($center, ['status' => 'published', 'published_at' => now()]))->create(['status' => Cohort::STATUS_OPEN]);

        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/students/{$profile->id}/enrollments"), [
            'course_id' => $course->id,
            'cohort_id' => $otherCohort->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['cohort_id']);

        $first = $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/students/{$profile->id}/enrollments"), [
            'course_id' => $course->id,
        ]);
        $first->assertCreated()
            ->assertJsonPath('already_enrolled', false)
            ->assertJsonPath('enrollment.learning_access_active', true);

        $second = $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/students/{$profile->id}/enrollments"), [
            'course_id' => $course->id,
        ]);
        $second->assertOk()
            ->assertJsonPath('already_enrolled', true)
            ->assertJsonPath('enrollment.id', $first->json('enrollment.id'));

        $this->assertDatabaseCount('enrollments', 1);
        $this->assertTrue(app(LearningAccessService::class)->canAccessCourse($studentUser, $course, $center));
    }

    public function test_duplicate_enrollment_in_different_cohort_for_same_course_is_prevented(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        [, , $profile] = $this->createActiveStudent($center);
        $course = $this->createCourse($center, ['status' => 'published', 'published_at' => now(), 'pricing_mode' => Course::PRICING_FREE, 'enrollment_mode' => 'cohort_based']);
        $cohortA = Cohort::factory()->forCourse($course)->create(['status' => Cohort::STATUS_OPEN, 'capacity' => 5]);
        $cohortB = Cohort::factory()->forCourse($course)->create(['status' => Cohort::STATUS_OPEN, 'capacity' => 5]);

        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/students/{$profile->id}/enrollments"), [
            'course_id' => $course->id,
            'cohort_id' => $cohortA->id,
        ])->assertCreated();

        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/students/{$profile->id}/enrollments"), [
            'course_id' => $course->id,
            'cohort_id' => $cohortB->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['cohort_id']);

        $this->assertDatabaseCount('enrollments', 1);
    }

    public function test_paid_and_quote_courses_require_financial_authorization_and_audit_converted_lead(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        [, $studentUser, $profile] = $this->createActiveStudent($center);
        $paidCourse = $this->createCourse($center, [
            'title' => 'Business English Pro',
            'status' => 'published',
            'published_at' => now(),
            'pricing_mode' => Course::PRICING_FIXED,
            'price' => 1500,
            'enrollment_mode' => 'individual',
        ]);

        $lead = Lead::factory()->forCourse($paidCourse)->create([
            'status' => Lead::STATUS_CONVERTED,
            'converted_student_profile_id' => $profile->id,
            'converted_by_user_id' => $admin->id,
            'converted_at' => now(),
        ]);

        // Lead details shows pending_financial_confirmation before enrollment
        $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}"))
            ->assertOk()
            ->assertJsonPath('lead.enrollment_handoff.state', 'pending_financial_confirmation')
            ->assertJsonPath('lead.enrollment_handoff.learning_access_active', false);

        // Missing financial confirmation rejects and leaves student without learning access
        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/students/{$profile->id}/enrollments"), [
            'course_id' => $paidCourse->id,
            'lead_id' => $lead->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['financial_confirmation']);

        $this->assertFalse(app(LearningAccessService::class)->canAccessCourse($studentUser, $paidCourse, $center));
        $this->assertDatabaseCount('enrollments', 0);

        // With explicit financial authorization -> activates enrollment and records LeadActivity
        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/students/{$profile->id}/enrollments"), [
            'course_id' => $paidCourse->id,
            'financial_confirmed' => true,
            'financial_authorization_note' => 'Cash receipt #INV-2026-01',
            'lead_id' => $lead->id,
        ])->assertCreated()
            ->assertJsonPath('enrollment.learning_access_active', true)
            ->assertJsonPath('enrollment.financial_authorization_note', 'Cash receipt #INV-2026-01');

        $this->assertTrue(app(LearningAccessService::class)->canAccessCourse($studentUser, $paidCourse, $center));
        $this->assertDatabaseHas('lead_activities', [
            'center_id' => $center->id,
            'lead_id' => $lead->id,
            'type' => LeadActivity::TYPE_ENROLLMENT_ACTIVATED,
        ]);

        $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}"))
            ->assertOk()
            ->assertJsonPath('lead.enrollment_handoff.state', 'active_enrollment')
            ->assertJsonPath('lead.enrollment_handoff.learning_access_active', true);
    }

    public function test_financial_authorizations_are_append_only_across_reactivation(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        [, , $profile] = $this->createActiveStudent($center);
        $course = $this->createCourse($center, [
            'status' => 'published', 'published_at' => now(), 'pricing_mode' => Course::PRICING_FIXED,
            'enrollment_mode' => 'individual',
        ]);
        $enrollUrl = "/api/centers/{$center->slug}/admin/students/{$profile->id}/enrollments";
        $first = $this->postJson($this->asUser($admin, $enrollUrl), [
            'course_id' => $course->id, 'financial_confirmed' => true,
            'financial_authorization_note' => 'Receipt A-100',
        ])->assertCreated();
        $enrollmentId = $first->json('enrollment.id');

        $this->patchJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/enrollments/{$enrollmentId}"), [
            'status' => Enrollment::STATUS_CANCELLED,
        ])->assertOk();
        $this->postJson($this->asUser($admin, $enrollUrl), [
            'course_id' => $course->id, 'financial_confirmed' => true,
            'financial_authorization_note' => 'Receipt A-101',
        ])->assertCreated();

        $evidence = EnrollmentFinancialAuthorization::query()->where('enrollment_id', $enrollmentId)->orderBy('id')->get();
        $this->assertCount(2, $evidence);
        $this->assertSame(['Receipt A-100', 'Receipt A-101'], $evidence->pluck('authorization_note')->all());
        $this->expectException(\LogicException::class);
        $evidence->first()->update(['authorization_note' => 'rewritten']);
    }

    /** @return array{Center, User} */
    private function createCenterWithRole(string $roleKey, ?Center $center = null): array
    {
        $center ??= Center::factory()->create();
        $user = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::create(['center_id' => $center->id, 'user_id' => $user->id, 'status' => 'active']);
        $membership->roles()->attach(Role::where('key', $roleKey)->firstOrFail()->id);

        return [$center, $user];
    }

    /** @return array{CenterUser, User, StudentProfile} */
    private function createActiveStudent(Center $center, array $overrides = []): array
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::create([
            'center_id' => $center->id,
            'user_id' => $user->id,
            'status' => $overrides['membership_status'] ?? 'active',
        ]);
        $membership->roles()->attach(Role::where('key', 'student')->firstOrFail()->id);
        $profile = StudentProfile::create([
            'center_id' => $center->id,
            'user_id' => $user->id,
            'student_code' => 'STU-'.uniqid(),
            'status' => $overrides['profile_status'] ?? StudentProfile::STATUS_ACTIVE,
        ]);

        return [$membership, $user, $profile];
    }

    /** @param array<string, mixed> $attributes */
    private function createCourse(Center $center, array $attributes = []): Course
    {
        $language = $center->languages()->first() ?? Language::factory()->for($center)->create();
        $level = $center->levels()->first() ?? Level::factory()->for($center)->create();

        return Course::factory()->create(array_merge([
            'center_id' => $center->id,
            'language_id' => $language->id,
            'level_id' => $level->id,
            'source_locale' => $center->default_locale,
            'title' => 'Course Title',
            'slug' => 'course-'.uniqid(),
            'status' => 'draft',
        ], $attributes));
    }

    private function asUser(User $user, string $url): string
    {
        $token = auth('api')->login($user);
        $this->withHeader('Authorization', "Bearer {$token}");

        return $url;
    }
}
