<?php

namespace Tests\Feature\Admin;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Course;
use App\Models\Language;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadStudentInvitation;
use App\Models\Level;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\User;
use App\Notifications\LeadStudentInvitationNotification;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class LeadStudentInvitationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        Notification::fake();
    }

    public function test_center_a_cannot_invite_center_b_leads(): void
    {
        [$centerA, $adminA] = $this->createCenterWithRole('center_admin');
        $centerB = Center::factory()->create();
        $leadB = Lead::factory()->create(['center_id' => $centerB->id, 'email' => 'leadb@example.com']);

        $this->postJson($this->asUser($adminA, "/api/centers/{$centerB->slug}/admin/leads/{$leadB->id}/student-invitations"))
            ->assertForbidden();

        $this->postJson($this->asUser($adminA, "/api/centers/{$centerA->slug}/admin/leads/{$leadB->id}/student-invitations"))
            ->assertNotFound();

        $this->assertDatabaseCount('lead_student_invitations', 0);
    }

    public function test_teacher_and_student_cannot_create_invitations(): void
    {
        [$center, $teacher] = $this->createCenterWithRole('teacher');
        [, $student] = $this->createCenterWithRole('student', $center);
        $lead = Lead::factory()->create(['center_id' => $center->id, 'email' => 'prospect@example.com']);

        $this->postJson($this->asUser($teacher, "/api/centers/{$center->slug}/admin/leads/{$lead->id}/student-invitations"))
            ->assertForbidden();

        $this->postJson($this->asUser($student, "/api/centers/{$center->slug}/admin/leads/{$lead->id}/student-invitations"))
            ->assertForbidden();

        $this->assertDatabaseCount('lead_student_invitations', 0);
    }

    public function test_invitation_token_is_never_stored_in_plaintext_or_exposed(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $lead = Lead::factory()->create(['center_id' => $center->id, 'email' => 'secure@example.com']);

        $response = $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}/student-invitations"));
        $response->assertCreated()
            ->assertJsonMissingPath('invitation.token_hash')
            ->assertJsonMissingPath('invitation.token');

        $rawToken = $this->extractRawTokenFor($lead->email);
        $invitation = LeadStudentInvitation::query()->firstOrFail();

        $this->assertNotSame($rawToken, $invitation->token_hash);
        $this->assertSame(LeadStudentInvitation::hashToken($rawToken), $invitation->token_hash);
    }

    public function test_email_verification_is_required_to_accept(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $lead = Lead::factory()->create(['center_id' => $center->id, 'email' => 'unverified@example.com']);

        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}/student-invitations"))->assertCreated();
        $rawToken = $this->extractRawTokenFor('unverified@example.com');

        $unverifiedUser = User::factory()->unverified()->create(['email' => 'unverified@example.com']);

        $this->postJson($this->asUser($unverifiedUser, "/api/student-invitations/{$rawToken}/accept"))
            ->assertForbidden();

        $this->assertSame(Lead::STATUS_NEW, $lead->fresh()->status);
        $this->assertDatabaseCount('student_profiles', 0);
    }

    public function test_wrong_authenticated_email_cannot_accept(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $lead = Lead::factory()->create(['center_id' => $center->id, 'email' => 'invited@example.com']);

        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}/student-invitations"))->assertCreated();
        $rawToken = $this->extractRawTokenFor('invited@example.com');

        $wrongUser = User::factory()->create(['email' => 'other@example.com', 'email_verified_at' => now()]);

        $this->postJson($this->asUser($wrongUser, "/api/student-invitations/{$rawToken}/accept"))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        $this->assertSame(Lead::STATUS_NEW, $lead->fresh()->status);
    }

    public function test_expired_and_cancelled_tokens_cannot_be_accepted(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $lead = Lead::factory()->create(['center_id' => $center->id, 'email' => 'exp@example.com']);

        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}/student-invitations"))->assertCreated();
        $rawToken = $this->extractRawTokenFor('exp@example.com');

        $invitation = LeadStudentInvitation::query()->firstOrFail();
        $invitation->expires_at = now()->subMinute();
        $invitation->save();

        $user = User::factory()->create(['email' => 'exp@example.com', 'email_verified_at' => now()]);

        $this->postJson($this->asUser($user, "/api/student-invitations/{$rawToken}/accept"))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['token']);

        // Resend then cancel
        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}/student-invitations/resend"))->assertOk();
        $newToken = $this->extractLatestRawTokenFor('exp@example.com');

        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}/student-invitations/cancel"))->assertOk();

        $this->postJson($this->asUser($user, "/api/student-invitations/{$newToken}/accept"))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['token']);
    }

    public function test_resend_invalidates_old_token(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $lead = Lead::factory()->create(['center_id' => $center->id, 'email' => 'resend@example.com']);

        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}/student-invitations"))->assertCreated();
        $oldToken = $this->extractRawTokenFor('resend@example.com');

        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}/student-invitations/resend"))->assertOk();
        $newToken = $this->extractLatestRawTokenFor('resend@example.com');

        $this->assertNotSame($oldToken, $newToken);

        $user = User::factory()->create(['email' => 'resend@example.com', 'email_verified_at' => now()]);

        $this->postJson($this->asUser($user, "/api/student-invitations/{$oldToken}/accept"))
            ->assertUnprocessable();

        $this->postJson($this->asUser($user, "/api/student-invitations/{$newToken}/accept"))
            ->assertOk()
            ->assertJsonPath('already_accepted', false);
    }

    public function test_repeated_acceptance_is_idempotent_and_creates_profile_once(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $course = $this->createCourse($center);
        $lead = Lead::factory()->forCourse($course)->create(['email' => 'idem@example.com']);

        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}/student-invitations"))->assertCreated();
        $rawToken = $this->extractRawTokenFor('idem@example.com');

        $user = User::factory()->create(['email' => 'idem@example.com', 'email_verified_at' => now()]);

        $first = $this->postJson($this->asUser($user, "/api/student-invitations/{$rawToken}/accept"));
        $first->assertOk()->assertJsonPath('already_accepted', false);

        $second = $this->postJson($this->asUser($user, "/api/student-invitations/{$rawToken}/accept"));
        $second->assertOk()
            ->assertJsonPath('already_accepted', true)
            ->assertJsonPath('student_profile.id', $first->json('student_profile.id'));

        $this->assertDatabaseCount('student_profiles', 1);
        $this->assertDatabaseCount('enrollments', 0);

        $lead->refresh();
        $this->assertSame(Lead::STATUS_CONVERTED, $lead->status);
        $this->assertSame($admin->id, $lead->converted_by_user_id);
        $this->assertSame($course->id, $lead->course_id);
        $this->assertDatabaseHas('lead_activities', [
            'center_id' => $center->id,
            'lead_id' => $lead->id,
            'type' => LeadActivity::TYPE_STUDENT_CONVERTED,
        ]);
    }

    public function test_existing_account_from_another_center_joins_invited_center_preserving_roles_and_password(): void
    {
        [$centerA] = $this->createCenterWithRole('center_admin');
        [$centerB, $adminB] = $this->createCenterWithRole('center_admin');

        $existingUser = User::factory()->create([
            'name' => 'Existing Teacher',
            'email' => 'hybrid@example.com',
            'password' => Hash::make('MySecretPass123!'),
            'email_verified_at' => now(),
        ]);

        // Give existingUser a teacher role in centerA and also a teacher role in centerB
        $teacherRole = Role::where('key', 'teacher')->firstOrFail();
        $membershipA = CenterUser::create(['center_id' => $centerA->id, 'user_id' => $existingUser->id, 'status' => 'active']);
        $membershipA->roles()->attach($teacherRole->id);
        $membershipB = CenterUser::create(['center_id' => $centerB->id, 'user_id' => $existingUser->id, 'status' => 'active']);
        $membershipB->roles()->attach($teacherRole->id);

        $lead = Lead::factory()->create(['center_id' => $centerB->id, 'email' => 'hybrid@example.com']);
        $this->postJson($this->asUser($adminB, "/api/centers/{$centerB->slug}/admin/leads/{$lead->id}/student-invitations"))->assertCreated();
        $rawToken = $this->extractRawTokenFor('hybrid@example.com');

        $response = $this->postJson($this->asUser($existingUser, "/api/student-invitations/{$rawToken}/accept"));
        $response->assertOk()->assertJsonMissingPath('other_centers');

        $existingUser->refresh();
        $this->assertSame('Existing Teacher', $existingUser->name);
        $this->assertTrue(Hash::check('MySecretPass123!', $existingUser->password));
        $this->assertTrue($existingUser->hasRoleInCenter($centerB, 'teacher'));
        $this->assertTrue($existingUser->hasRoleInCenter($centerB, 'student'));
        $this->assertTrue($existingUser->hasRoleInCenter($centerA, 'teacher'));
    }

    public function test_inactive_membership_and_disabled_global_account_are_rejected(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $lead1 = Lead::factory()->create(['center_id' => $center->id, 'email' => 'inactive-member@example.com']);
        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead1->id}/student-invitations"))->assertCreated();
        $token1 = $this->extractRawTokenFor('inactive-member@example.com');

        $inactiveUser = User::factory()->create(['email' => 'inactive-member@example.com', 'email_verified_at' => now()]);
        CenterUser::create(['center_id' => $center->id, 'user_id' => $inactiveUser->id, 'status' => 'inactive']);

        $this->postJson($this->asUser($inactiveUser, "/api/student-invitations/{$token1}/accept"))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['membership']);

        // Disabled global user
        $lead2 = Lead::factory()->create(['center_id' => $center->id, 'email' => 'disabled@example.com']);
        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead2->id}/student-invitations"))->assertCreated();
        $token2 = $this->extractRawTokenFor('disabled@example.com');

        $disabledUser = User::factory()->create(['email' => 'disabled@example.com', 'status' => User::STATUS_DISABLED, 'email_verified_at' => now()]);

        $this->postJson($this->asUser($disabledUser, "/api/student-invitations/{$token2}/accept"))
            ->assertForbidden();
    }

    public function test_active_student_profile_is_reused_and_inactive_profile_is_rejected(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $user = User::factory()->create(['email' => 'reuse@example.com', 'email_verified_at' => now()]);
        $membership = CenterUser::create(['center_id' => $center->id, 'user_id' => $user->id, 'status' => 'active']);
        $membership->roles()->attach(Role::where('key', 'student')->firstOrFail()->id);
        $existingProfile = StudentProfile::create([
            'center_id' => $center->id,
            'user_id' => $user->id,
            'student_code' => 'STU-EXISTING-01',
            'status' => StudentProfile::STATUS_ACTIVE,
        ]);

        $lead = Lead::factory()->create(['center_id' => $center->id, 'email' => 'reuse@example.com']);
        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}/student-invitations"))->assertCreated();
        $token = $this->extractRawTokenFor('reuse@example.com');

        $this->postJson($this->asUser($user, "/api/student-invitations/{$token}/accept"))
            ->assertOk()
            ->assertJsonPath('student_profile.id', $existingProfile->id)
            ->assertJsonPath('student_profile.student_code', 'STU-EXISTING-01');
        $this->assertDatabaseCount('student_profiles', 1);

        // Suspended profile is rejected without mutating lead or invitation
        $suspendedUser = User::factory()->create(['email' => 'suspended@example.com', 'email_verified_at' => now()]);
        $suspendedMembership = CenterUser::create(['center_id' => $center->id, 'user_id' => $suspendedUser->id, 'status' => 'active']);
        $suspendedMembership->roles()->attach(Role::where('key', 'student')->firstOrFail()->id);
        StudentProfile::create([
            'center_id' => $center->id,
            'user_id' => $suspendedUser->id,
            'student_code' => 'STU-SUSP-01',
            'status' => StudentProfile::STATUS_SUSPENDED,
        ]);

        $lead2 = Lead::factory()->create(['center_id' => $center->id, 'email' => 'suspended@example.com']);
        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead2->id}/student-invitations"))->assertCreated();
        $token2 = $this->extractLatestRawTokenFor('suspended@example.com');

        $this->postJson($this->asUser($suspendedUser, "/api/student-invitations/{$token2}/accept"))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['student_profile']);

        $this->assertSame(Lead::STATUS_NEW, $lead2->fresh()->status);
        $this->assertNull(LeadStudentInvitation::query()->where('lead_id', $lead2->id)->firstOrFail()->accepted_at);
    }

    public function test_phone_only_lead_requires_email_and_converted_lead_cannot_be_invited_again(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $phoneOnlyLead = Lead::factory()->create(['center_id' => $center->id, 'email' => null, 'phone' => '+212600000001']);

        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$phoneOnlyLead->id}/student-invitations"))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        $this->assertSame(Lead::STATUS_NEW, $phoneOnlyLead->fresh()->status);
        $this->assertDatabaseCount('lead_student_invitations', 0);

        // Provide explicit email -> recorded in LeadActivity
        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$phoneOnlyLead->id}/student-invitations"), [
            'email' => 'corrected@example.com',
        ])->assertCreated();

        $this->assertSame('corrected@example.com', $phoneOnlyLead->fresh()->email);
        $this->assertDatabaseHas('lead_activities', [
            'lead_id' => $phoneOnlyLead->id,
            'type' => LeadActivity::TYPE_EMAIL_UPDATED,
        ]);

        // Accept and verify converted lead cannot be invited again
        $rawToken = $this->extractRawTokenFor('corrected@example.com');
        $user = User::factory()->create(['email' => 'corrected@example.com', 'email_verified_at' => now()]);
        $this->postJson($this->asUser($user, "/api/student-invitations/{$rawToken}/accept"))->assertOk();

        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$phoneOnlyLead->id}/student-invitations"))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['lead']);
    }

    public function test_inactive_center_rejects_acceptance_without_creating_membership_or_profile(): void
    {
        $inactiveCenter = Center::factory()->inactive()->create();
        [, $admin] = $this->createCenterWithRole('center_admin', $inactiveCenter);
        $lead = Lead::factory()->create(['center_id' => $inactiveCenter->id, 'email' => 'inactive-center@example.com']);

        $this->postJson($this->asUser($admin, "/api/centers/{$inactiveCenter->slug}/admin/leads/{$lead->id}/student-invitations"))
            ->assertCreated();
        $rawToken = $this->extractLatestRawTokenFor('inactive-center@example.com');

        $user = User::factory()->create(['email' => 'inactive-center@example.com', 'email_verified_at' => now()]);

        $this->postJson($this->asUser($user, "/api/student-invitations/{$rawToken}/accept"))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['center']);

        $this->assertSame(Lead::STATUS_NEW, $lead->fresh()->status);
        $this->assertNull($lead->fresh()->converted_student_profile_id);
        $this->assertDatabaseCount('student_profiles', 0);
        $this->assertDatabaseMissing('center_user', ['center_id' => $inactiveCenter->id, 'user_id' => $user->id]);
    }

    public function test_center_deactivated_after_invitation_creation_rejects_acceptance(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $lead = Lead::factory()->create(['center_id' => $center->id, 'email' => 'deactivated@example.com']);

        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}/student-invitations"))
            ->assertCreated();
        $rawToken = $this->extractLatestRawTokenFor('deactivated@example.com');

        $center->update(['status' => 'inactive']);
        $user = User::factory()->create(['email' => 'deactivated@example.com', 'email_verified_at' => now()]);

        $this->postJson($this->asUser($user, "/api/student-invitations/{$rawToken}/accept"))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['center']);

        $this->assertSame(Lead::STATUS_NEW, $lead->fresh()->status);
        $this->assertDatabaseCount('student_profiles', 0);
        $this->assertDatabaseMissing('center_user', ['center_id' => $center->id, 'user_id' => $user->id]);
    }

    public function test_mail_transport_failure_is_observable_preserves_token_and_allows_clean_resend(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $lead = Lead::factory()->create(['center_id' => $center->id, 'email' => 'mailfail@example.com']);

        Notification::swap(new class {
            public function route(string $channel, mixed $route): object
            {
                return new class {
                    public function notify(object $notification): void
                    {
                        throw new \RuntimeException('SMTP connection refused');
                    }
                };
            }
        });

        $failedResponse = $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}/student-invitations"));

        $failedResponse->assertCreated()
            ->assertJsonPath('delivery_status', 'failed')
            ->assertJsonPath('invitation.delivery_status', 'failed')
            ->assertJsonMissingPath('invitation.token_hash');

        $this->assertDatabaseCount('lead_student_invitations', 1);
        $saved = LeadStudentInvitation::query()->firstOrFail();
        $this->assertNull($saved->email_sent_at);
        $this->assertNotNull($saved->email_error);
        $this->assertNotEmpty($saved->token_hash);

        // Now reset Notification fake and verify resend succeeds cleanly
        Notification::fake();
        $resendResponse = $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}/student-invitations/resend"));
        $resendResponse->assertOk()
            ->assertJsonPath('delivery_status', 'sent')
            ->assertJsonPath('invitation.delivery_status', 'sent');
    }

    private function extractRawTokenFor(string $email): string
    {
        $sent = Notification::sent(new AnonymousNotifiable, LeadStudentInvitationNotification::class);
        foreach ($sent as $notification) {
            $mail = $notification->toMail(new AnonymousNotifiable);
            if (preg_match('/\/student-invitations\/([A-Za-z0-9_-]+)/', (string) $mail->actionUrl, $matches)) {
                return urldecode($matches[1]);
            }
        }
        $this->fail("No invitation notification found for {$email}");
    }

    private function extractLatestRawTokenFor(string $email): string
    {
        $sent = Notification::sent(new AnonymousNotifiable, LeadStudentInvitationNotification::class);
        $latest = $sent->last();
        $this->assertNotNull($latest, "No invitation notification found for {$email}");
        $mail = $latest->toMail(new AnonymousNotifiable);
        $this->assertMatchesRegularExpression('/\/student-invitations\/([A-Za-z0-9_-]+)/', (string) $mail->actionUrl);
        preg_match('/\/student-invitations\/([A-Za-z0-9_-]+)/', (string) $mail->actionUrl, $matches);

        return urldecode($matches[1]);
    }

    /** @return array{Center, User} */
    private function createCenterWithRole(string $roleKey, ?Center $center = null): array
    {
        $center ??= Center::factory()->create();
        $user = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::create([
            'center_id' => $center->id,
            'user_id' => $user->id,
            'status' => 'active',
        ]);
        $membership->roles()->attach(Role::where('key', $roleKey)->firstOrFail()->id);

        return [$center, $user];
    }

    private function createCourse(Center $center): Course
    {
        $language = $center->languages()->first() ?? Language::factory()->for($center)->create();
        $level = $center->levels()->first() ?? Level::factory()->for($center)->create();

        return Course::factory()->create([
            'center_id' => $center->id,
            'language_id' => $language->id,
            'level_id' => $level->id,
            'source_locale' => $center->default_locale,
            'title' => 'English A1',
            'slug' => 'english-a1-' . uniqid(),
            'status' => 'published',
            'published_at' => now(),
        ]);
    }

    private function asUser(User $user, string $url): string
    {
        $token = auth('api')->login($user);
        $this->withHeader('Authorization', "Bearer {$token}");

        return $url;
    }
}
