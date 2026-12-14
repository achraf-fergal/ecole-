<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadStudentInvitation;
use App\Models\User;
use App\Services\Learning\LearningAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CenterAdminLeadController extends Controller
{
    private const ACTIVITY_TIMELINE_LIMIT = 50;

    /**
     * Explicit CRM state transition map (PR05.1 excludes conversion).
     *
     * @var array<string, list<string>>
     */
    public const ALLOWED_TRANSITIONS = [
        Lead::STATUS_NEW => [
            Lead::STATUS_CONTACTED,
            Lead::STATUS_INTERESTED,
            Lead::STATUS_FOLLOW_UP,
            Lead::STATUS_LOST,
            Lead::STATUS_INVALID,
            Lead::STATUS_DUPLICATE,
        ],
        Lead::STATUS_CONTACTED => [
            Lead::STATUS_INTERESTED,
            Lead::STATUS_FOLLOW_UP,
            Lead::STATUS_OFFER_SENT,
            Lead::STATUS_LOST,
            Lead::STATUS_INVALID,
            Lead::STATUS_DUPLICATE,
        ],
        Lead::STATUS_INTERESTED => [
            Lead::STATUS_CONTACTED,
            Lead::STATUS_FOLLOW_UP,
            Lead::STATUS_OFFER_SENT,
            Lead::STATUS_AWAITING_PAYMENT,
            Lead::STATUS_LOST,
            Lead::STATUS_INVALID,
            Lead::STATUS_DUPLICATE,
        ],
        Lead::STATUS_FOLLOW_UP => [
            Lead::STATUS_CONTACTED,
            Lead::STATUS_INTERESTED,
            Lead::STATUS_OFFER_SENT,
            Lead::STATUS_AWAITING_PAYMENT,
            Lead::STATUS_LOST,
            Lead::STATUS_INVALID,
            Lead::STATUS_DUPLICATE,
        ],
        Lead::STATUS_OFFER_SENT => [
            Lead::STATUS_FOLLOW_UP,
            Lead::STATUS_INTERESTED,
            Lead::STATUS_AWAITING_PAYMENT,
            Lead::STATUS_LOST,
            Lead::STATUS_INVALID,
            Lead::STATUS_DUPLICATE,
        ],
        Lead::STATUS_AWAITING_PAYMENT => [
            Lead::STATUS_FOLLOW_UP,
            Lead::STATUS_OFFER_SENT,
            Lead::STATUS_LOST,
            Lead::STATUS_INVALID,
            Lead::STATUS_DUPLICATE,
        ],
        Lead::STATUS_LOST => [
            Lead::STATUS_FOLLOW_UP,
            Lead::STATUS_CONTACTED,
        ],
        Lead::STATUS_INVALID => [
            Lead::STATUS_NEW,
            Lead::STATUS_CONTACTED,
        ],
        Lead::STATUS_DUPLICATE => [],
        Lead::STATUS_CONVERTED => [],
    ];

    private const CLOSED_STATUSES = [
        Lead::STATUS_CONVERTED,
        Lead::STATUS_LOST,
        Lead::STATUS_INVALID,
        Lead::STATUS_DUPLICATE,
    ];

    public function index(Request $request): JsonResponse
    {
        $center = $this->currentCenter($request);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', 'string', Rule::in(Lead::STATUSES)],
            'source' => ['nullable', 'string', Rule::in(Lead::SOURCES)],
            'course_id' => ['nullable', 'integer', 'min:1'],
            'assigned_to_user_id' => ['nullable', 'integer', 'min:1'],
            'follow_up_due' => ['nullable', Rule::in(['1', '0', 'true', 'false', true, false])],
            'needs_follow_up' => ['nullable', Rule::in(['1', '0', 'true', 'false', true, false])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $followUpDue = filter_var($validated['follow_up_due'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $needsFollowUp = filter_var($validated['needs_follow_up'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $leads = Lead::query()
            ->forCenter($center->id)
            ->with([
                'course:id,center_id,title,slug,status',
                'assignedTo:id,name,email',
            ])
            ->withCount('activities')
            ->when(! empty($validated['search']), function ($query) use ($validated): void {
                $search = trim((string) $validated['search']);
                $query->where(function ($builder) use ($search): void {
                    $builder->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%");
                });
            })
            ->when(! empty($validated['status']), fn ($query) => $query->where('status', $validated['status']))
            ->when(! empty($validated['source']), fn ($query) => $query->where('source', $validated['source']))
            ->when(! empty($validated['course_id']), fn ($query) => $query->where('course_id', (int) $validated['course_id']))
            ->when(! empty($validated['assigned_to_user_id']), fn ($query) => $query->where('assigned_to_user_id', (int) $validated['assigned_to_user_id']))
            ->when($followUpDue, function ($query): void {
                $query->whereNotNull('next_follow_up_at')
                    ->where('next_follow_up_at', '<=', now())
                    ->whereNotIn('status', self::CLOSED_STATUSES);
            })
            ->when($needsFollowUp, fn ($query) => $query->whereIn('status', [
                Lead::STATUS_NEW,
                Lead::STATUS_FOLLOW_UP,
            ]))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate((int) ($validated['per_page'] ?? 15))
            ->withQueryString();

        $leads->through(fn (Lead $lead): array => $this->leadSummaryPayload($lead));

        $statusCounts = Lead::query()
            ->forCenter($center->id)
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->map(fn ($count): int => (int) $count)
            ->all();

        $sourceCounts = Lead::query()
            ->forCenter($center->id)
            ->selectRaw('source, count(*) as aggregate')
            ->groupBy('source')
            ->pluck('aggregate', 'source')
            ->map(fn ($count): int => (int) $count)
            ->all();

        $followUpDueCount = Lead::query()
            ->forCenter($center->id)
            ->whereNotNull('next_follow_up_at')
            ->where('next_follow_up_at', '<=', now())
            ->whereNotIn('status', self::CLOSED_STATUSES)
            ->count();

        return response()->json([
            'center' => [
                'id' => $center->id,
                'name' => $center->name,
                'slug' => $center->slug,
                'status' => $center->status,
            ],
            'leads' => $leads,
            'counts' => [
                'total' => array_sum($statusCounts),
                'follow_up_due' => $followUpDueCount,
                'by_status' => $statusCounts,
                'by_source' => $sourceCounts,
            ],
            'filter_options' => [
                'courses' => $center->courses()
                    ->orderBy('title')
                    ->get(['id', 'title', 'status']),
                'staff' => $this->assignableStaff($center),
            ],
        ]);
    }

    public function show(Request $request): JsonResponse
    {
        $center = $this->currentCenter($request);
        $lead = $this->resolveCenterLead($center, (string) $request->route('lead'));

        $this->loadLeadDetailRelations($lead);

        return response()->json([
            'lead' => $this->leadDetailPayload($lead),
            'staff_options' => $this->assignableStaff($center),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $center = $this->currentCenter($request);
        $leadId = (string) $request->route('lead');
        $actor = $request->user();

        abort_unless($actor instanceof User, 401, 'Authentication required.');

        $validated = $request->validate([
            'status' => [
                'sometimes',
                'string',
                Rule::in(array_values(array_diff(Lead::STATUSES, [Lead::STATUS_CONVERTED]))),
            ],
            'assigned_to_user_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'next_follow_up_at' => ['sometimes', 'nullable', 'date'],
            'lost_reason' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $updatedLead = DB::transaction(function () use ($center, $leadId, $validated, $actor): Lead {
            $lead = $this->resolveCenterLead($center, $leadId, lockForUpdate: true);

            $oldStatus = $lead->status;
            $newStatus = $validated['status'] ?? $oldStatus;

            if ($newStatus !== $oldStatus) {
                $allowed = self::ALLOWED_TRANSITIONS[$oldStatus] ?? [];
                if (! in_array($newStatus, $allowed, true)) {
                    throw ValidationException::withMessages([
                        'status' => ["Invalid status transition from '{$oldStatus}' to '{$newStatus}'."],
                    ]);
                }
            }

            $lostReason = array_key_exists('lost_reason', $validated)
                ? ($validated['lost_reason'] !== null ? trim((string) $validated['lost_reason']) : null)
                : $lead->lost_reason;

            if ($newStatus === Lead::STATUS_LOST && ($lostReason === null || $lostReason === '')) {
                throw ValidationException::withMessages([
                    'lost_reason' => ['A lost reason is required when marking a lead as lost.'],
                ]);
            }

            $nextFollowUpAt = array_key_exists('next_follow_up_at', $validated)
                ? $validated['next_follow_up_at']
                : $lead->next_follow_up_at;

            if ($oldStatus === Lead::STATUS_FOLLOW_UP && $newStatus !== Lead::STATUS_FOLLOW_UP) {
                $nextFollowUpAt = null;
            }

            if ($newStatus === Lead::STATUS_FOLLOW_UP && $nextFollowUpAt === null) {
                throw ValidationException::withMessages([
                    'next_follow_up_at' => ['A follow-up date is required when setting status to follow_up.'],
                ]);
            }

            $oldAssigneeId = $lead->assigned_to_user_id;
            $newAssigneeId = array_key_exists('assigned_to_user_id', $validated)
                ? ($validated['assigned_to_user_id'] !== null ? (int) $validated['assigned_to_user_id'] : null)
                : $oldAssigneeId;

            $newAssigneeName = null;
            if ($newAssigneeId !== null && $newAssigneeId !== $oldAssigneeId) {
                $assignee = $this->validateAssignableStaff($center, $newAssigneeId);
                $newAssigneeName = $assignee->name;
            }

            $oldFollowUpIso = $lead->next_follow_up_at?->toIso8601String();
            $previousLostReason = $oldStatus === Lead::STATUS_LOST && $newStatus !== Lead::STATUS_LOST
                ? $lead->lost_reason
                : null;

            $lead->status = $newStatus;
            $lead->assigned_to_user_id = $newAssigneeId;
            $lead->next_follow_up_at = $nextFollowUpAt;
            $lead->lost_reason = $newStatus === Lead::STATUS_LOST
                ? $lostReason
                : ($previousLostReason !== null ? null : ($validated['lost_reason'] ?? $lead->lost_reason));
            $lead->save();

            $newFollowUpIso = $lead->next_follow_up_at?->toIso8601String();

            if ($newStatus !== $oldStatus) {
                LeadActivity::query()->create([
                    'center_id' => $center->id,
                    'lead_id' => $lead->id,
                    'actor_user_id' => $actor->id,
                    'type' => LeadActivity::TYPE_STATUS_CHANGED,
                    'body' => "Status changed from {$oldStatus} to {$newStatus}.",
                    'metadata' => [
                        'from' => $oldStatus,
                        'to' => $newStatus,
                        ...($newStatus === Lead::STATUS_LOST && $lostReason ? ['lost_reason' => $lostReason] : []),
                        ...($previousLostReason !== null ? [
                            'previous_lost_reason' => $previousLostReason,
                            'lost_reason_cleared' => true,
                        ] : []),
                        ...($oldStatus === Lead::STATUS_FOLLOW_UP && $newStatus !== Lead::STATUS_FOLLOW_UP && $oldFollowUpIso !== null ? [
                            'cancelled_follow_up_at' => $oldFollowUpIso,
                        ] : []),
                    ],
                ]);
            }

            if ($newAssigneeId !== $oldAssigneeId) {
                LeadActivity::query()->create([
                    'center_id' => $center->id,
                    'lead_id' => $lead->id,
                    'actor_user_id' => $actor->id,
                    'type' => LeadActivity::TYPE_ASSIGNED,
                    'body' => $newAssigneeId !== null
                        ? "Assigned lead to {$newAssigneeName}."
                        : 'Unassigned lead.',
                    'metadata' => [
                        'from_user_id' => $oldAssigneeId,
                        'to_user_id' => $newAssigneeId,
                        'to_user_name' => $newAssigneeName,
                    ],
                ]);
            }

            if ($newFollowUpIso !== $oldFollowUpIso && $newFollowUpIso !== null) {
                LeadActivity::query()->create([
                    'center_id' => $center->id,
                    'lead_id' => $lead->id,
                    'actor_user_id' => $actor->id,
                    'type' => LeadActivity::TYPE_FOLLOW_UP_SCHEDULED,
                    'body' => 'Scheduled follow-up.',
                    'metadata' => [
                        'from' => $oldFollowUpIso,
                        'to' => $newFollowUpIso,
                    ],
                ]);
            } elseif ($oldFollowUpIso !== null && $newFollowUpIso === null) {
                LeadActivity::query()->create([
                    'center_id' => $center->id,
                    'lead_id' => $lead->id,
                    'actor_user_id' => $actor->id,
                    'type' => LeadActivity::TYPE_FOLLOW_UP_CANCELLED,
                    'body' => 'Cancelled scheduled follow-up.',
                    'metadata' => [
                        'from' => $oldFollowUpIso,
                        'to' => null,
                    ],
                ]);
            }

            return $lead;
        });

        $this->loadLeadDetailRelations($updatedLead);

        return response()->json([
            'lead' => $this->leadDetailPayload($updatedLead),
            'staff_options' => $this->assignableStaff($center),
        ]);
    }

    public function olderActivities(Request $request): JsonResponse
    {
        $center = $this->currentCenter($request);

        $lead = $this->resolveCenterLead(
            $center,
            (string) $request->route('lead')
        );

        $validated = $request->validate([
            'before_created_at' => [
                'required',
                'date',
            ],
            'before_id' => [
                'required',
                'integer',
                'min:1',
            ],
        ]);

        $beforeCreatedAt = \Illuminate\Support\Carbon::parse(
            $validated['before_created_at']
        )->utc()->format('Y-m-d H:i:s');

        $beforeId = (int) $validated['before_id'];

        $activities = LeadActivity::query()
            ->forCenter($center->id)
            ->where('lead_id', $lead->id)
            ->where(function ($query) use (
                $beforeCreatedAt,
                $beforeId
            ): void {
                $query
                    ->where('created_at', '<', $beforeCreatedAt)
                    ->orWhere(function ($query) use (
                        $beforeCreatedAt,
                        $beforeId
                    ): void {
                        $query
                            ->where('created_at', '=', $beforeCreatedAt)
                            ->where('id', '<', $beforeId);
                    });
            })
            ->with('actor:id,name,email')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(31)
            ->get();

        $hasMore = $activities->count() > 30;

        $items = $activities
            ->take(30)
            ->map(fn (LeadActivity $activity): array =>
                $this->activityPayload($activity)
            )
            ->values()
            ->all();

        return response()->json([
            'data' => $items,
            'has_more' => $hasMore,
        ]);
    }

    public function storeActivity(Request $request): JsonResponse
    {
        $center = $this->currentCenter($request);
        $lead = $this->resolveCenterLead($center, (string) $request->route('lead'));
        $actor = $request->user();

        abort_unless($actor instanceof User, 401, 'Authentication required.');

        $activeMembership = CenterUser::query()
            ->where('center_id', $center->id)
            ->where('user_id', $actor->id)
            ->where('status', 'active')
            ->exists();
        abort_unless($activeMembership, 403, 'Active center membership required.');

        $validated = $request->validate([
            'type' => ['sometimes', 'string', Rule::in([LeadActivity::TYPE_NOTE])],
            'body' => ['required', 'string', 'max:4000'],
        ]);

        $body = trim((string) $validated['body']);
        if ($body === '') {
            throw ValidationException::withMessages([
                'body' => ['Note body cannot be empty.'],
            ]);
        }

        $activity = LeadActivity::query()->create([
            'center_id' => $center->id,
            'lead_id' => $lead->id,
            'actor_user_id' => $actor->id,
            'type' => LeadActivity::TYPE_NOTE,
            'body' => $body,
            'metadata' => null,
        ]);

        $activity->load('actor:id,name,email');

        return response()->json([
            'activity' => $this->activityPayload($activity),
        ], 201);
    }

    private function currentCenter(Request $request): Center
    {
        $center = $request->attributes->get('current_center');
        abort_unless($center instanceof Center, 404, 'Center context missing.');

        return $center;
    }

    private function loadLeadDetailRelations(Lead $lead): void
    {
        $lead->load([
            'course:id,center_id,title,slug,status,published_at,pricing_mode,enrollment_mode',
            'assignedTo:id,name,email',
            'convertedStudent.user:id,name,email,status',
            'studentInvitations',
            'activities' => fn ($query) => $query
                ->with('actor:id,name,email')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit(self::ACTIVITY_TIMELINE_LIMIT),
        ])->loadCount('activities');
    }

    private function resolveCenterLead(Center $center, string $leadId, bool $lockForUpdate = false): Lead
    {
        abort_unless(ctype_digit($leadId), 404, 'Lead not found.');

        $query = Lead::query()
            ->forCenter($center->id)
            ->whereKey((int) $leadId);

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->firstOrFail();
    }

    private function validateAssignableStaff(Center $center, int $userId): User
    {
        $membership = CenterUser::query()
            ->where('center_id', $center->id)
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->whereHas('user', fn ($query) => $query->where('status', User::STATUS_ACTIVE))
            ->whereHas('roles', fn ($query) => $query->where('key', 'center_admin'))
            ->with('user:id,name,email')
            ->first();

        if (! $membership || ! $membership->user) {
            throw ValidationException::withMessages([
                'assigned_to_user_id' => ['Assignee must be an active center_admin member of this center.'],
            ]);
        }

        return $membership->user;
    }

    /**
     * @return array<int, array{id: int, name: string, email: string}>
     */
    private function assignableStaff(Center $center): array
    {
        return User::query()
            ->where('status', User::STATUS_ACTIVE)
            ->whereHas('centerMemberships', function ($query) use ($center): void {
                $query->where('center_id', $center->id)
                    ->where('status', 'active')
                    ->whereHas('roles', fn ($roleQuery) => $roleQuery->where('key', 'center_admin'));
            })
            ->orderBy('name')
            ->get(['id', 'name', 'email'])
            ->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ])
            ->values()
            ->all();
    }

    private function leadSummaryPayload(Lead $lead): array
    {
        return [
            'id' => $lead->id,
            'name' => $lead->name,
            'phone' => $lead->phone,
            'email' => $lead->email,
            'preferred_contact_method' => $lead->preferred_contact_method,
            'source' => $lead->source,
            'source_detail' => $lead->source_detail,
            'status' => $lead->status,
            'next_follow_up_at' => $lead->next_follow_up_at?->toIso8601String(),
            'created_at' => $lead->created_at?->toIso8601String(),
            'updated_at' => $lead->updated_at?->toIso8601String(),
            'activities_count' => (int) ($lead->activities_count ?? 0),
            'course' => $lead->course ? [
                'id' => $lead->course->id,
                'title' => $lead->course->title,
                'slug' => $lead->course->slug,
                'status' => $lead->course->status,
            ] : null,
            'assigned_to' => $lead->assignedTo ? [
                'id' => $lead->assignedTo->id,
                'name' => $lead->assignedTo->name,
                'email' => $lead->assignedTo->email,
            ] : null,
        ];
    }

    private function leadDetailPayload(Lead $lead): array
    {
        /** @var LeadStudentInvitation|null $latestInvitation */
        $latestInvitation = $lead->studentInvitations->first();

        $convertedStudent = $lead->convertedStudent;
        $enrollmentHandoff = null;
        if ($lead->isConverted() && $convertedStudent) {
            $activeEnrollment = $lead->course_id
                ? Enrollment::query()
                    ->forCenter($lead->center_id)
                    ->forStudentProfile($convertedStudent->id)
                    ->where('course_id', $lead->course_id)
                    ->activeAt()
                    ->with('cohort:id,name,status')
                    ->first()
                : null;

            $course = $lead->course;
            $state = 'no_course_requested';
            $accessActive = false;

            if ($course) {
                if ($activeEnrollment) {
                    $state = 'active_enrollment';
                    $center = $lead->center;
                    $user = $convertedStudent->user;
                    if ($center && $user) {
                        $accessActive = app(LearningAccessService::class)->canAccessCourse($user, $course, $center);
                    }
                } elseif (! $course->isPublished()) {
                    $state = 'course_unpublished';
                } elseif (($course->pricing_mode ?? Course::PRICING_UPON_REQUEST) !== Course::PRICING_FREE) {
                    $state = 'pending_financial_confirmation';
                } else {
                    $state = 'ready_to_enroll';
                }
            }

            $enrollmentHandoff = [
                'state' => $state,
                'learning_access_active' => $accessActive,
                'active_enrollment' => $activeEnrollment ? [
                    'id' => $activeEnrollment->id,
                    'status' => $activeEnrollment->status,
                    'start_at' => $activeEnrollment->start_at?->toIso8601String(),
                    'cohort' => $activeEnrollment->cohort ? [
                        'id' => $activeEnrollment->cohort->id,
                        'name' => $activeEnrollment->cohort->name,
                        'status' => $activeEnrollment->cohort->status,
                    ] : null,
                ] : null,
            ];
        }

        return [
            ...$this->leadSummaryPayload($lead),
            'message' => $lead->message,
            'lost_reason' => $lead->lost_reason,
            'converted_at' => $lead->converted_at?->toIso8601String(),
            'converted_student' => $convertedStudent ? [
                'id' => $convertedStudent->id,
                'student_code' => $convertedStudent->student_code,
                'status' => $convertedStudent->status,
                'user' => $convertedStudent->user ? [
                    'id' => $convertedStudent->user->id,
                    'name' => $convertedStudent->user->name,
                    'email' => $convertedStudent->user->email,
                ] : null,
            ] : null,
            'enrollment_handoff' => $enrollmentHandoff,
            'allowed_transitions' => self::ALLOWED_TRANSITIONS[$lead->status] ?? [],
            'latest_invitation' => $latestInvitation ? [
                'id' => $latestInvitation->id,
                'email' => $latestInvitation->email,
                'status' => $latestInvitation->computedStatus(),
                'delivery_status' => $latestInvitation->email_sent_at ? 'sent' : ($latestInvitation->email_error ? 'failed' : 'pending'),
                'email_sent_at' => $latestInvitation->email_sent_at?->toIso8601String(),
                'email_error' => $latestInvitation->email_error,
                'expires_at' => $latestInvitation->expires_at?->toIso8601String(),
                'accepted_at' => $latestInvitation->accepted_at?->toIso8601String(),
                'cancelled_at' => $latestInvitation->cancelled_at?->toIso8601String(),
                'created_at' => $latestInvitation->created_at?->toIso8601String(),
            ] : null,
            'activities' => $lead->activities
                ->map(fn (LeadActivity $activity): array => $this->activityPayload($activity))
                ->values()
                ->all(),
            'activities_has_more' => (int) ($lead->activities_count ?? 0) > $lead->activities->count(),
        ];
    }

    private function activityPayload(LeadActivity $activity): array
    {
        return [
            'id' => $activity->id,
            'type' => $activity->type,
            'body' => $activity->body,
            'metadata' => $activity->metadata,
            'created_at' => $activity->created_at?->toIso8601String(),
            'actor' => $activity->actor ? [
                'id' => $activity->actor->id,
                'name' => $activity->actor->name,
                'email' => $activity->actor->email,
            ] : null,
        ];
    }
}
