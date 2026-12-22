<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\Lead;
use App\Models\LeadStudentInvitation;
use App\Models\User;
use App\Services\Admissions\LeadStudentConversionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LeadStudentInvitationController extends Controller
{
    public function __construct(
        private LeadStudentConversionService $conversion,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $center = $this->currentCenter($request);
        $lead = $this->resolveCenterLead($center, (string) $request->route('lead'));
        $actor = $request->user();
        abort_unless($actor instanceof User, 401, 'Authentication required.');

        $validated = $request->validate([
            'email' => ['nullable', 'email:rfc', 'max:254'],
        ]);

        $result = $this->conversion->createInvitation(
            $center,
            $lead,
            $actor,
            $validated['email'] ?? null
        );

        return response()->json([
            'invitation' => $this->adminInvitationPayload($result['invitation']),
            'email' => $result['lead']->email,
            'delivery_status' => $result['delivery_status'],
            'delivery_error' => $result['delivery_error'],
        ], 201);
    }

    public function resend(Request $request): JsonResponse
    {
        $center = $this->currentCenter($request);
        $lead = $this->resolveCenterLead($center, (string) $request->route('lead'));
        $actor = $request->user();
        abort_unless($actor instanceof User, 401, 'Authentication required.');

        $validated = $request->validate([
            'email' => ['nullable', 'email:rfc', 'max:254'],
        ]);

        $result = $this->conversion->resendInvitation(
            $center,
            $lead,
            $actor,
            $validated['email'] ?? null
        );

        return response()->json([
            'invitation' => $this->adminInvitationPayload($result['invitation']),
            'email' => $result['lead']->email,
            'delivery_status' => $result['delivery_status'],
            'delivery_error' => $result['delivery_error'],
        ]);
    }

    public function cancel(Request $request): JsonResponse
    {
        $center = $this->currentCenter($request);
        $lead = $this->resolveCenterLead($center, (string) $request->route('lead'));
        $actor = $request->user();
        abort_unless($actor instanceof User, 401, 'Authentication required.');

        $invitation = $this->conversion->cancelInvitation($center, $lead, $actor);

        return response()->json([
            'invitation' => $this->adminInvitationPayload($invitation),
        ]);
    }

    public function show(string $token): JsonResponse
    {
        $tokenHash = LeadStudentInvitation::hashToken($token);

        $invitation = LeadStudentInvitation::query()
            ->where('token_hash', $tokenHash)
            ->with([
                'center:id,name,slug',
                'lead:id,center_id,course_id,name',
                'lead.course:id,center_id,title,slug',
            ])
            ->first();

        abort_unless($invitation instanceof LeadStudentInvitation, 404, 'Student invitation not found.');

        return response()->json([
            'invitation' => [
                'status' => $invitation->computedStatus(),
                'email' => $invitation->email,
                'expires_at' => $invitation->expires_at?->toIso8601String(),
                'accepted_at' => $invitation->accepted_at?->toIso8601String(),
                'cancelled_at' => $invitation->cancelled_at?->toIso8601String(),
                'center' => $invitation->center ? [
                    'name' => $invitation->center->name,
                    'slug' => $invitation->center->slug,
                ] : null,
                'lead_name' => $invitation->lead?->name,
                'requested_course' => $invitation->lead?->course ? [
                    'title' => $invitation->lead->course->title,
                ] : null,
            ],
        ]);
    }

    public function accept(Request $request, string $token): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401, 'Authentication required.');

        $result = $this->conversion->acceptInvitation($token, $user);

        return response()->json([
            'already_accepted' => $result['already_accepted'],
            'invitation' => [
                'status' => $result['invitation']->computedStatus(),
                'accepted_at' => $result['invitation']->accepted_at?->toIso8601String(),
                'center' => $result['invitation']->center ? [
                    'name' => $result['invitation']->center->name,
                    'slug' => $result['invitation']->center->slug,
                ] : null,
            ],
            'student_profile' => [
                'id' => $result['student_profile']->id,
                'student_code' => $result['student_profile']->student_code,
                'status' => $result['student_profile']->status,
            ],
        ]);
    }

    private function currentCenter(Request $request): Center
    {
        $center = $request->attributes->get('current_center');
        abort_unless($center instanceof Center, 404, 'Center context missing.');

        return $center;
    }

    private function resolveCenterLead(Center $center, string $leadId): Lead
    {
        abort_unless(ctype_digit($leadId), 404, 'Lead not found.');

        return Lead::query()
            ->forCenter($center->id)
            ->whereKey((int) $leadId)
            ->firstOrFail();
    }

    private function adminInvitationPayload(LeadStudentInvitation $invitation): array
    {
        return [
            'id' => $invitation->id,
            'email' => $invitation->email,
            'status' => $invitation->computedStatus(),
            'delivery_status' => $invitation->email_sent_at ? 'sent' : ($invitation->email_error ? 'failed' : 'pending'),
            'email_sent_at' => $invitation->email_sent_at?->toIso8601String(),
            'email_error' => $invitation->email_error,
            'expires_at' => $invitation->expires_at?->toIso8601String(),
            'accepted_at' => $invitation->accepted_at?->toIso8601String(),
            'cancelled_at' => $invitation->cancelled_at?->toIso8601String(),
            'created_at' => $invitation->created_at?->toIso8601String(),
        ];
    }
}
