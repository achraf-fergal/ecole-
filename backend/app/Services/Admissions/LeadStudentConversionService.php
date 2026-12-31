<?php

namespace App\Services\Admissions;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadStudentInvitation;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\User;
use App\Notifications\LeadStudentInvitationNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class LeadStudentConversionService
{
    private const INELIGIBLE_LEAD_STATUSES = [
        Lead::STATUS_CONVERTED,
        Lead::STATUS_LOST,
        Lead::STATUS_INVALID,
        Lead::STATUS_DUPLICATE,
    ];

    /**
     * @return array{invitation: LeadStudentInvitation, lead: Lead}
     */
    public function createInvitation(Center $center, Lead $lead, User $actor, ?string $emailInput = null): array
    {
        $rawToken = null;
        $courseTitle = null;

        /** @var array{invitation: LeadStudentInvitation, lead: Lead} $result */
        $result = DB::transaction(function () use ($center, $lead, $actor, $emailInput, &$rawToken, &$courseTitle): array {
            $lockedLead = Lead::query()
                ->forCenter($center->id)
                ->whereKey($lead->id)
                ->with('course:id,title')
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertLeadEligibleForInvitation($lockedLead);
            $email = $this->resolveAndSyncInvitationEmail($center, $lockedLead, $actor, $emailInput);

            $hasActiveInvitation = LeadStudentInvitation::query()
                ->forCenter($center->id)
                ->where('lead_id', $lockedLead->id)
                ->whereNull('accepted_at')
                ->whereNull('cancelled_at')
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->exists();

            if ($hasActiveInvitation) {
                throw ValidationException::withMessages([
                    'invitation' => ['An active invitation already exists for this lead. Resend or cancel it instead.'],
                ]);
            }

            $rawToken = LeadStudentInvitation::generateRawToken();
            $invitation = LeadStudentInvitation::query()->create([
                'center_id' => $center->id,
                'lead_id' => $lockedLead->id,
                'invited_by_user_id' => $actor->id,
                'email' => $email,
                'token_hash' => LeadStudentInvitation::hashToken($rawToken),
                'expires_at' => now()->addDays(7),
            ]);

            LeadActivity::query()->create([
                'center_id' => $center->id,
                'lead_id' => $lockedLead->id,
                'actor_user_id' => $actor->id,
                'type' => LeadActivity::TYPE_STUDENT_INVITED,
                'body' => "Sent student invitation to {$email}.",
                'metadata' => [
                    'invitation_id' => $invitation->id,
                    'email' => $email,
                    'expires_at' => $invitation->expires_at?->toIso8601String(),
                ],
            ]);

            $courseTitle = $lockedLead->course?->title;

            return [
                'invitation' => $invitation,
                'lead' => $lockedLead,
            ];
        }, 3);

        $delivery = $this->sendInvitationNotification($center, $result['lead'], $result['invitation'], (string) $rawToken, $courseTitle);

        return [
            'invitation' => $result['invitation']->fresh(),
            'lead' => $result['lead'],
            'delivery_status' => $delivery['delivery_status'],
            'delivery_error' => $delivery['delivery_error'],
        ];
    }

    /**
     * @return array{invitation: LeadStudentInvitation, lead: Lead}
     */
    public function resendInvitation(Center $center, Lead $lead, User $actor, ?string $emailInput = null): array
    {
        $rawToken = null;
        $courseTitle = null;

        /** @var array{invitation: LeadStudentInvitation, lead: Lead} $result */
        $result = DB::transaction(function () use ($center, $lead, $actor, $emailInput, &$rawToken, &$courseTitle): array {
            $lockedLead = Lead::query()
                ->forCenter($center->id)
                ->whereKey($lead->id)
                ->with('course:id,title')
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertLeadEligibleForInvitation($lockedLead);

            $latestInvitation = LeadStudentInvitation::query()
                ->forCenter($center->id)
                ->where('lead_id', $lockedLead->id)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if (! $latestInvitation) {
                throw ValidationException::withMessages([
                    'invitation' => ['No student invitation exists for this lead yet.'],
                ]);
            }

            $email = $this->resolveAndSyncInvitationEmail(
                $center,
                $lockedLead,
                $actor,
                $emailInput ?? $latestInvitation->email
            );

            // Invalidate all previous pending invitations for this lead.
            LeadStudentInvitation::query()
                ->forCenter($center->id)
                ->where('lead_id', $lockedLead->id)
                ->whereNull('accepted_at')
                ->whereNull('cancelled_at')
                ->update(['cancelled_at' => now()]);

            $rawToken = LeadStudentInvitation::generateRawToken();
            $invitation = LeadStudentInvitation::query()->create([
                'center_id' => $center->id,
                'lead_id' => $lockedLead->id,
                'invited_by_user_id' => $actor->id,
                'email' => $email,
                'token_hash' => LeadStudentInvitation::hashToken($rawToken),
                'expires_at' => now()->addDays(7),
            ]);

            LeadActivity::query()->create([
                'center_id' => $center->id,
                'lead_id' => $lockedLead->id,
                'actor_user_id' => $actor->id,
                'type' => LeadActivity::TYPE_STUDENT_INVITED,
                'body' => "Resent student invitation to {$email}.",
                'metadata' => [
                    'invitation_id' => $invitation->id,
                    'email' => $email,
                    'resent' => true,
                    'expires_at' => $invitation->expires_at?->toIso8601String(),
                ],
            ]);

            $courseTitle = $lockedLead->course?->title;

            return [
                'invitation' => $invitation,
                'lead' => $lockedLead,
            ];
        }, 3);

        $delivery = $this->sendInvitationNotification($center, $result['lead'], $result['invitation'], (string) $rawToken, $courseTitle);

        return [
            'invitation' => $result['invitation']->fresh(),
            'lead' => $result['lead'],
            'delivery_status' => $delivery['delivery_status'],
            'delivery_error' => $delivery['delivery_error'],
        ];
    }

    public function cancelInvitation(Center $center, Lead $lead, User $actor): LeadStudentInvitation
    {
        return DB::transaction(function () use ($center, $lead, $actor): LeadStudentInvitation {
            $lockedLead = Lead::query()
                ->forCenter($center->id)
                ->whereKey($lead->id)
                ->lockForUpdate()
                ->firstOrFail();

            $invitation = LeadStudentInvitation::query()
                ->forCenter($center->id)
                ->where('lead_id', $lockedLead->id)
                ->whereNull('accepted_at')
                ->whereNull('cancelled_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if (! $invitation) {
                throw ValidationException::withMessages([
                    'invitation' => ['No pending student invitation was found to cancel.'],
                ]);
            }

            $invitation->cancelled_at = now();
            $invitation->save();

            LeadActivity::query()->create([
                'center_id' => $center->id,
                'lead_id' => $lockedLead->id,
                'actor_user_id' => $actor->id,
                'type' => LeadActivity::TYPE_INVITATION_CANCELLED,
                'body' => "Cancelled student invitation for {$invitation->email}.",
                'metadata' => [
                    'invitation_id' => $invitation->id,
                    'email' => $invitation->email,
                ],
            ]);

            return $invitation;
        });
    }

    /**
     * @return array{invitation: LeadStudentInvitation, already_accepted: bool, student_profile: StudentProfile, lead: Lead}
     */
    public function acceptInvitation(string $rawToken, User $user): array
    {
        if (! $user->isActive()) {
            throw ValidationException::withMessages([
                'account' => ['Your account is disabled or suspended and cannot accept student invitations.'],
            ]);
        }

        if (! $user->hasVerifiedEmail()) {
            throw ValidationException::withMessages([
                'email' => ['You must verify your email address before accepting a student invitation.'],
            ]);
        }

        $tokenHash = LeadStudentInvitation::hashToken($rawToken);

        $lookup = LeadStudentInvitation::query()
            ->where('token_hash', $tokenHash)
            ->first(['id', 'center_id', 'lead_id']);

        abort_unless($lookup instanceof LeadStudentInvitation, 404, 'Student invitation not found.');

        return DB::transaction(function () use ($lookup, $tokenHash, $user): array {
            // Consistent lock ordering across all endpoints: Lead -> Invitation.
            $lead = Lead::query()
                ->where('center_id', $lookup->center_id)
                ->whereKey($lookup->lead_id)
                ->lockForUpdate()
                ->first();

            abort_unless($lead instanceof Lead, 404, 'Associated lead not found.');

            $invitation = LeadStudentInvitation::query()
                ->where('center_id', $lookup->center_id)
                ->where('lead_id', $lookup->lead_id)
                ->whereKey($lookup->id)
                ->where('token_hash', $tokenHash)
                ->with(['center:id,name,slug,status'])
                ->lockForUpdate()
                ->first();

            abort_unless($invitation instanceof LeadStudentInvitation, 404, 'Student invitation not found.');

            $center = $invitation->center;
            if (! $center instanceof Center || ! $center->isActive()) {
                throw ValidationException::withMessages([
                    'center' => ['This learning center is currently inactive and cannot accept student invitations.'],
                ]);
            }

            // Idempotent repeat acceptance by the same user after conversion.
            if ($invitation->isAccepted()) {
                if ((int) $invitation->accepted_user_id === (int) $user->id && $lead->isConverted()) {
                    $existingProfile = StudentProfile::query()
                        ->forCenter($invitation->center_id)
                        ->whereKey($lead->converted_student_profile_id)
                        ->firstOrFail();

                    return [
                        'invitation' => $invitation,
                        'already_accepted' => true,
                        'student_profile' => $existingProfile,
                        'lead' => $lead,
                    ];
                }

                throw ValidationException::withMessages([
                    'token' => ['This student invitation has already been accepted.'],
                ]);
            }

            if ($invitation->isCancelled()) {
                throw ValidationException::withMessages([
                    'token' => ['This student invitation has been cancelled.'],
                ]);
            }

            if ($invitation->isExpired()) {
                throw ValidationException::withMessages([
                    'token' => ['This student invitation has expired.'],
                ]);
            }

            $userEmail = mb_strtolower(trim((string) $user->email));
            $invitedEmail = mb_strtolower(trim((string) $invitation->email));
            if (! hash_equals($invitedEmail, $userEmail)) {
                throw ValidationException::withMessages([
                    'email' => ['The authenticated account email does not match this invitation.'],
                ]);
            }

            if ($lead->isConverted() || in_array($lead->status, self::INELIGIBLE_LEAD_STATUSES, true)) {
                throw ValidationException::withMessages([
                    'lead' => ['This lead is no longer eligible for student conversion.'],
                ]);
            }

            $membership = CenterUser::query()
                ->where('center_id', $invitation->center_id)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if ($membership && ! $membership->isActive()) {
                throw ValidationException::withMessages([
                    'membership' => ['Your membership in this center is inactive. Contact a center administrator to reactivate it.'],
                ]);
            }

            if (! $membership) {
                $now = now();
                DB::table('center_user')->insertOrIgnore([
                    'center_id' => $invitation->center_id,
                    'user_id' => $user->id,
                    'status' => 'active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $membership = CenterUser::query()
                    ->where('center_id', $invitation->center_id)
                    ->where('user_id', $user->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! $membership->isActive()) {
                    throw ValidationException::withMessages([
                        'membership' => ['Your membership in this center is inactive. Contact a center administrator to reactivate it.'],
                    ]);
                }
            }

            $studentRole = Role::query()->where('key', 'student')->firstOrFail();
            $roleNow = now();
            DB::table('center_user_role')->insertOrIgnore([
                'center_user_id' => $membership->id,
                'role_id' => $studentRole->id,
                'created_at' => $roleNow,
                'updated_at' => $roleNow,
            ]);

            $profile = StudentProfile::query()
                ->forCenter($invitation->center_id)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if (! $profile) {
                $profileNow = now();
                DB::table('student_profiles')->insertOrIgnore([
                    'center_id' => $invitation->center_id,
                    'user_id' => $user->id,
                    'student_code' => 'STU-' . Str::upper((string) Str::ulid()),
                    'phone' => $lead->phone,
                    'status' => StudentProfile::STATUS_ACTIVE,
                    'created_at' => $profileNow,
                    'updated_at' => $profileNow,
                ]);

                $profile = StudentProfile::query()
                    ->forCenter($invitation->center_id)
                    ->where('user_id', $user->id)
                    ->lockForUpdate()
                    ->firstOrFail();
            }

            if (! $profile->isActive()) {
                throw ValidationException::withMessages([
                    'student_profile' => ['Your student profile in this center is suspended or archived. Contact a center administrator.'],
                ]);
            }

            $now = now();

            $lead->converted_student_profile_id = $profile->id;
            $lead->converted_by_user_id = $invitation->invited_by_user_id;
            $lead->converted_at = $now;
            $lead->status = Lead::STATUS_CONVERTED;
            $lead->save();

            $invitation->accepted_at = $now;
            $invitation->accepted_user_id = $user->id;
            $invitation->save();

            LeadActivity::query()->create([
                'center_id' => $invitation->center_id,
                'lead_id' => $lead->id,
                'actor_user_id' => $user->id,
                'type' => LeadActivity::TYPE_STUDENT_CONVERTED,
                'body' => "Accepted student invitation and converted lead to student profile {$profile->student_code}.",
                'metadata' => [
                    'invitation_id' => $invitation->id,
                    'student_profile_id' => $profile->id,
                    'accepted_user_id' => $user->id,
                    'invited_by_user_id' => $invitation->invited_by_user_id,
                ],
            ]);

            return [
                'invitation' => $invitation->fresh(['center:id,name,slug']),
                'already_accepted' => false,
                'student_profile' => $profile,
                'lead' => $lead,
            ];
        }, 3);
    }

    private function assertLeadEligibleForInvitation(Lead $lead): void
    {
        if ($lead->isConverted() || $lead->status === Lead::STATUS_CONVERTED) {
            throw ValidationException::withMessages([
                'lead' => ['This lead has already been converted to a student.'],
            ]);
        }

        if (in_array($lead->status, self::INELIGIBLE_LEAD_STATUSES, true)) {
            throw ValidationException::withMessages([
                'lead' => ["Leads with status '{$lead->status}' cannot be invited."],
            ]);
        }
    }

    private function resolveAndSyncInvitationEmail(Center $center, Lead $lead, User $actor, ?string $emailInput): string
    {
        $candidate = $emailInput !== null && trim($emailInput) !== ''
            ? mb_strtolower(trim($emailInput))
            : ($lead->email !== null && trim($lead->email) !== '' ? mb_strtolower(trim($lead->email)) : null);

        if ($candidate === null || ! filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages([
                'email' => ['A valid contact email is required before sending a student invitation.'],
            ]);
        }

        $previousEmail = $lead->email !== null ? mb_strtolower(trim($lead->email)) : null;
        if ($previousEmail !== $candidate) {
            $lead->email = $candidate;
            $lead->save();

            LeadActivity::query()->create([
                'center_id' => $center->id,
                'lead_id' => $lead->id,
                'actor_user_id' => $actor->id,
                'type' => LeadActivity::TYPE_EMAIL_UPDATED,
                'body' => $previousEmail
                    ? "Updated contact email from {$previousEmail} to {$candidate}."
                    : "Added contact email {$candidate} for student invitation.",
                'metadata' => [
                    'from' => $previousEmail,
                    'to' => $candidate,
                ],
            ]);
        }

        return $candidate;
    }

    /**
     * @return array{delivery_status: 'sent'|'failed', delivery_error: string|null}
     */
    private function sendInvitationNotification(
        Center $center,
        Lead $lead,
        LeadStudentInvitation $invitation,
        string $rawToken,
        ?string $courseTitle
    ): array {
        try {
            Notification::route('mail', $invitation->email)->notify(
                new LeadStudentInvitationNotification(
                    centerName: $center->name,
                    courseTitle: $courseTitle,
                    leadName: $lead->name,
                    rawToken: $rawToken,
                    expiresAtIso: $invitation->expires_at->toDayDateTimeString(),
                )
            );

            $invitation->forceFill([
                'email_sent_at' => now(),
                'email_error' => null,
            ])->save();

            return [
                'delivery_status' => 'sent',
                'delivery_error' => null,
            ];
        } catch (Throwable $exception) {
            $errorMessage = Str::limit($exception->getMessage() ?: 'Mail transport failed.', 500);

            Log::warning('Failed to deliver student invitation email.', [
                'center_id' => $center->id,
                'lead_id' => $lead->id,
                'invitation_id' => $invitation->id,
                'error' => $errorMessage,
            ]);

            $invitation->forceFill([
                'email_sent_at' => null,
                'email_error' => $errorMessage,
            ])->save();

            return [
                'delivery_status' => 'failed',
                'delivery_error' => 'Invitation was saved, but the email could not be delivered. Use Resend to try again.',
            ];
        }
    }
}
