<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Lead;
use App\Models\StudentProfile;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Services\Admissions\StudentEnrollmentHandoffService;
use App\Services\Learning\LearningAccessService;
use App\Services\Learning\StudentLearningActivityService;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class CenterAdminStudentController extends Controller
{
    public function __construct(
        private StudentEnrollmentHandoffService $handoff,
        private LearningAccessService $learningAccess,
        private StudentLearningActivityService $studentActivity,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $center = $this->currentCenter($request);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', 'string', 'in:active,suspended,archived'],
            'enrolled' => ['nullable', 'boolean'],
            'eligible' => ['nullable', 'boolean'],
            'inactive_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'course_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $centerNow = $this->centerNow($center);
        $nowUtc = $centerNow->copy()->utc();
        $courseId = isset($validated['course_id']) ? (int) $validated['course_id'] : null;

        $studentQuery = StudentProfile::query()
            ->forCenter($center->id);

        if (($validated['status'] ?? null) === StudentProfile::STATUS_ACTIVE) {
            $studentQuery->activeCenterStudent($center->id);
        }

        if ($courseId !== null) {
            $studentQuery->whereHas('enrollments', function ($query) use ($center, $courseId, $nowUtc): void {
                $query->forCenter($center->id)->where('course_id', $courseId)->activeAt($nowUtc);
            });
        }

        $students = $studentQuery
            ->with([
                'user:id,name,email,status',
                'enrollments' => fn ($query) => $query
                    ->where('center_id', $center->id)
                    ->with(['course:id,center_id,title,slug,status,published_at,pricing_mode,enrollment_mode', 'cohort:id,center_id,course_id,name,status'])
                    ->orderByDesc('start_at')
                    ->orderByDesc('id'),
                'convertedLeads' => fn ($query) => $query
                    ->where('center_id', $center->id)
                    ->with(['course:id,center_id,title,slug,status,published_at,pricing_mode,enrollment_mode'])
                    ->orderByDesc('converted_at')
                    ->orderByDesc('id'),
            ])
            ->when(! empty($validated['status']), fn ($query) => $query->where('status', $validated['status']))
            ->when(filter_var($validated['eligible'] ?? false, FILTER_VALIDATE_BOOLEAN), function ($query) use ($center): void {
                $query->where('status', StudentProfile::STATUS_ACTIVE)
                    ->whereHas('user', fn ($users) => $users->where('status', User::STATUS_ACTIVE))
                    ->whereHas('user.centerMemberships', function ($memberships) use ($center): void {
                        $memberships->where('center_id', $center->id)
                            ->where('status', 'active')
                            ->whereHas('roles', fn ($roles) => $roles->where('key', 'student'));
                    });
            })
            ->when(filter_var($validated['enrolled'] ?? false, FILTER_VALIDATE_BOOLEAN), function ($query) use ($center): void {
                $query->whereHas('enrollments', fn ($enrollments) => $enrollments
                    ->forCenter($center->id)
                    ->activeAt(now('UTC')));
            })
            ->when(isset($validated['inactive_days']), function ($query) use ($center, $validated): void {
                $now = now('UTC');
                $cutoff = $this->studentActivity->cutoffFor($center, (int) $validated['inactive_days']);

                $query->where('status', StudentProfile::STATUS_ACTIVE)
                    ->whereHas('user', fn ($users) => $users->where('status', User::STATUS_ACTIVE))
                    ->whereHas('user.centerMemberships', function ($memberships) use ($center): void {
                        $memberships->where('center_id', $center->id)
                            ->where('status', 'active')
                            ->whereHas('roles', fn ($roles) => $roles->where('key', 'student'));
                    })
                    ->whereHas('enrollments', fn ($enrollments) => $enrollments
                        ->forCenter($center->id)
                        ->activeAt($now));

                $this->studentActivity->applyInactiveFilter($query, $center, $cutoff);
            })
            ->when(! empty($validated['search']), function ($query) use ($validated): void {
                $search = trim((string) $validated['search']);
                $query->where(function ($builder) use ($search): void {
                    $builder->where('student_code', 'like', "%{$search}%")
                        ->orWhereHas('user', function ($userQuery) use ($search): void {
                            $userQuery->where('name', 'like', "%{$search}%")
                                ->orWhere('email', 'like', "%{$search}%");
                        });
                });
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate((int) ($validated['per_page'] ?? 15))
            ->withQueryString();

        $userIds = $students->getCollection()->pluck('user_id')->unique()->values();
        $memberships = CenterUser::query()
            ->where('center_id', $center->id)
            ->whereIn('user_id', $userIds)
            ->with('roles:id,key,name')
            ->get()
            ->keyBy('user_id');

        $students->through(fn (StudentProfile $profile): array => $this->studentPayload($center, $profile, $memberships->get($profile->user_id)));

        return response()->json([
            'center' => [
                'id' => $center->id,
                'name' => $center->name,
                'slug' => $center->slug,
                'status' => $center->status,
            ],
            'students' => $students,
            'course_options' => $this->courseOptions($center),
        ]);
    }

    public function show(Request $request): JsonResponse
    {
        $center = $this->currentCenter($request);
        $profileId = (string) $request->route('studentProfile');
        abort_unless(ctype_digit($profileId), 404, 'Student profile not found.');

        $profile = StudentProfile::query()
            ->forCenter($center->id)
            ->whereKey((int) $profileId)
            ->with([
                'user:id,name,email,status',
                'enrollments' => fn ($query) => $query
                    ->where('center_id', $center->id)
                    ->with(['course:id,center_id,title,slug,status,published_at,pricing_mode,enrollment_mode', 'cohort:id,center_id,course_id,name,status'])
                    ->orderByDesc('start_at')
                    ->orderByDesc('id'),
                'convertedLeads' => fn ($query) => $query
                    ->where('center_id', $center->id)
                    ->with(['course:id,center_id,title,slug,status,published_at,pricing_mode,enrollment_mode'])
                    ->orderByDesc('converted_at')
                    ->orderByDesc('id'),
            ])
            ->firstOrFail();

        $membership = CenterUser::query()
            ->where('center_id', $center->id)
            ->where('user_id', $profile->user_id)
            ->with('roles:id,key,name')
            ->first();

        return response()->json([
            'student' => $this->studentPayload($center, $profile, $membership),
            'course_options' => $this->courseOptions($center),
        ]);
    }

    public function enroll(Request $request): JsonResponse
    {
        $center = $this->currentCenter($request);
        $profileId = (string) $request->route('studentProfile');
        abort_unless(ctype_digit($profileId), 404, 'Student profile not found.');

        $actor = $request->user();
        abort_unless($actor instanceof User, 401, 'Authentication required.');

        $validated = $request->validate([
            'course_id' => ['required', 'integer', 'min:1'],
            'cohort_id' => ['nullable', 'integer', 'min:1'],
            'financial_confirmed' => ['sometimes', 'boolean'],
            'financial_authorization_note' => ['nullable', 'string', 'max:500'],
            'lead_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $profile = StudentProfile::query()
            ->forCenter($center->id)
            ->whereKey((int) $profileId)
            ->firstOrFail();

        $course = Course::query()
            ->forCenter($center->id)
            ->whereKey((int) $validated['course_id'])
            ->firstOrFail();

        $result = $this->handoff->enrollStudent(
            center: $center,
            studentProfile: $profile,
            course: $course,
            actor: $actor,
            cohortId: isset($validated['cohort_id']) ? (int) $validated['cohort_id'] : null,
            financialConfirmed: (bool) ($validated['financial_confirmed'] ?? false),
            financialNote: $validated['financial_authorization_note'] ?? null,
            leadId: isset($validated['lead_id']) ? (int) $validated['lead_id'] : null,
        );

        $enrollment = $result['enrollment'];
        $accessAvailable = $profile->user
            ? $this->learningAccess->canAccessCourse($profile->user, $course, $center)
            : false;

        return response()->json([
            'already_enrolled' => $result['already_enrolled'],
            'enrollment' => [
                'id' => $enrollment->id,
                'status' => $enrollment->status,
                'start_at' => $enrollment->start_at?->toIso8601String(),
                'end_at' => $enrollment->end_at?->toIso8601String(),
                'financial_confirmed_at' => $enrollment->financial_confirmed_at?->toIso8601String(),
                'financial_authorization_note' => $enrollment->financial_authorization_note,
                'learning_access_active' => $accessAvailable,
                'course' => $enrollment->course ? [
                    'id' => $enrollment->course->id,
                    'title' => $enrollment->course->title,
                    'slug' => $enrollment->course->slug,
                    'status' => $enrollment->course->status,
                    'pricing_mode' => $enrollment->course->pricing_mode,
                    'enrollment_mode' => $enrollment->course->enrollment_mode,
                ] : null,
                'cohort' => $enrollment->cohort ? [
                    'id' => $enrollment->cohort->id,
                    'name' => $enrollment->cohort->name,
                    'status' => $enrollment->cohort->status,
                ] : null,
            ],
        ], $result['already_enrolled'] ? 200 : 201);
    }

    private function currentCenter(Request $request): Center
    {
        $center = $request->attributes->get('current_center');
        abort_unless($center instanceof Center, 404, 'Center context missing.');

        return $center;
    }

    private function studentPayload(Center $center, StudentProfile $profile, ?CenterUser $membership): array
    {
        $user = $profile->user;

        $enrollments = $profile->enrollments->map(function (Enrollment $enrollment) use ($center, $user): array {
            $course = $enrollment->course;
            $accessActive = $user && $course
                ? $this->learningAccess->canAccessCourse($user, $course, $center) && $enrollment->isActiveAt()
                : false;

            return [
                'id' => $enrollment->id,
                'status' => $enrollment->status,
                'start_at' => $enrollment->start_at?->toIso8601String(),
                'end_at' => $enrollment->end_at?->toIso8601String(),
                'financial_confirmed_at' => $enrollment->financial_confirmed_at?->toIso8601String(),
                'financial_authorization_note' => $enrollment->financial_authorization_note,
                'learning_access_active' => $accessActive,
                'course' => $course ? [
                    'id' => $course->id,
                    'title' => $course->title,
                    'slug' => $course->slug,
                    'status' => $course->status,
                    'pricing_mode' => $course->pricing_mode,
                    'enrollment_mode' => $course->enrollment_mode,
                ] : null,
                'cohort' => $enrollment->cohort ? [
                    'id' => $enrollment->cohort->id,
                    'name' => $enrollment->cohort->name,
                    'status' => $enrollment->cohort->status,
                ] : null,
            ];
        })->values()->all();

        $requestedCourses = $profile->convertedLeads->map(function (Lead $lead) use ($profile): array {
            $course = $lead->course;
            $activeEnrollment = $course
                ? $profile->enrollments->first(fn (Enrollment $enr): bool => (int) $enr->course_id === (int) $course->id && $enr->isActiveAt())
                : null;

            $handoffState = 'no_course_requested';
            if ($course) {
                if ($activeEnrollment) {
                    $handoffState = 'active_enrollment';
                } elseif (! $course->isPublished()) {
                    $handoffState = 'course_unpublished';
                } elseif (($course->pricing_mode ?? Course::PRICING_UPON_REQUEST) !== Course::PRICING_FREE) {
                    $handoffState = 'pending_financial_confirmation';
                } else {
                    $handoffState = 'ready_to_enroll';
                }
            }

            return [
                'lead_id' => $lead->id,
                'converted_at' => $lead->converted_at?->toIso8601String(),
                'handoff_state' => $handoffState,
                'course' => $course ? [
                    'id' => $course->id,
                    'title' => $course->title,
                    'slug' => $course->slug,
                    'status' => $course->status,
                    'pricing_mode' => $course->pricing_mode,
                    'enrollment_mode' => $course->enrollment_mode,
                ] : null,
            ];
        })->values()->all();

        return [
            'id' => $profile->id,
            'student_code' => $profile->student_code,
            'phone' => $profile->phone,
            'status' => $profile->status,
            'created_at' => $profile->created_at?->toIso8601String(),
            'user' => $user ? [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'status' => $user->status,
            ] : null,
            'membership' => $membership ? [
                'status' => $membership->status,
                'roles' => $membership->roles->pluck('key')->values()->all(),
            ] : null,
            'requested_courses' => $requestedCourses,
            'enrollments' => $enrollments,
        ];
    }

    private function courseOptions(Center $center): array
    {
        $centerDate = $this->centerNow($center)->toDateString();

        return Course::query()
            ->forCenter($center->id)
            ->with([
                'teachingAssignments' => fn ($query) => $query
                    ->forCenter($center->id)
                    ->where('assignment_scope', TeachingAssignment::SCOPE_COURSE)
                    ->effectiveOn($centerDate)
                    ->with('teacher:id,name,email'),
                'cohorts' => function ($query) use ($center, $centerDate): void {
                    $query->with([
                        'teachingAssignments' => fn ($assignments) => $assignments
                            ->forCenter($center->id)
                            ->where('assignment_scope', TeachingAssignment::SCOPE_COHORT)
                            ->effectiveOn($centerDate)
                            ->with('teacher:id,name,email'),
                    ])
                        ->withCount(['enrollments as active_enrollment_count' => fn ($enrollments) => $enrollments->activeAt()])
                        ->orderBy('starts_at')
                        ->orderBy('id');
                },
            ])
            ->orderBy('title')
            ->get(['id', 'center_id', 'title', 'slug', 'status', 'study_format', 'enrollment_mode', 'pricing_mode', 'price', 'currency'])
            ->map(fn (Course $course): array => [
                'id' => $course->id,
                'title' => $course->title,
                'slug' => $course->slug,
                'status' => $course->status,
                'study_format' => $course->study_format,
                'enrollment_mode' => $course->enrollment_mode,
                'pricing_mode' => $course->pricing_mode,
                'price' => $course->price,
                'currency' => $course->currency,
                'teachers' => $course->teachingAssignments
                    ->filter(fn (TeachingAssignment $assignment): bool => $assignment->teacher !== null)
                    ->map(fn (TeachingAssignment $assignment): array => [
                        'id' => $assignment->teacher->id,
                        'name' => $assignment->teacher->name,
                        'email' => $assignment->teacher->email,
                    ])->values()->all(),
                'cohorts' => $course->cohorts->map(function (Cohort $cohort): array {
                    $lead = $cohort->teachingAssignments->firstWhere('role', TeachingAssignment::ROLE_LEAD)
                        ?? $cohort->teachingAssignments->first();

                    return [
                        'id' => $cohort->id,
                        'name' => $cohort->name,
                        'code' => $cohort->code,
                        'status' => $cohort->status,
                        'capacity' => $cohort->capacity,
                        'active_enrollment_count' => (int) ($cohort->active_enrollment_count ?? 0),
                        'starts_at' => $cohort->starts_at?->toIso8601String(),
                        'ends_at' => $cohort->ends_at?->toIso8601String(),
                        'teacher' => $lead?->teacher ? [
                            'id' => $lead->teacher->id,
                            'name' => $lead->teacher->name,
                            'email' => $lead->teacher->email,
                        ] : null,
                    ];
                })->values()->all(),
            ])
            ->values()
            ->all();
    }

    private function centerNow(Center $center): Carbon
    {
        $timezone = is_string($center->timezone) ? trim($center->timezone) : '';
        if ($timezone === '' || ! in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            report(new \InvalidArgumentException("Center {$center->id} has an invalid IANA timezone."));
            abort(500, 'Center timezone configuration is invalid.');
        }

        return Carbon::now($timezone);
    }
}
