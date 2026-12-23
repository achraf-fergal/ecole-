<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\Cohort;
use App\Models\CohortSchedule;
use App\Models\CohortScheduleVersion;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Services\Admissions\StudentEnrollmentHandoffService;
use App\Services\Learning\CohortScheduleCompatibilityService;
use App\Services\Learning\CohortScheduleVersionService;
use App\Services\Learning\DiscardCohortScheduleVersionService;
use App\Services\Learning\EffectiveCohortScheduleResolver;
use App\Services\Learning\PublishCohortScheduleVersionService;
use App\Services\Learning\TeachingAssignmentService;
use App\Services\Learning\WithdrawCohortScheduleVersionService;
use App\Services\Learning\WeeklyTimetableService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TenantLearningAssignmentController extends Controller
{
    public function __construct(
        private StudentEnrollmentHandoffService $enrollmentHandoff,
        private TeachingAssignmentService $teachingAssignments,
        private EffectiveCohortScheduleResolver $scheduleResolver,
        private CohortScheduleVersionService $scheduleVersionService,
        private PublishCohortScheduleVersionService $publishScheduleService,
        private WithdrawCohortScheduleVersionService $withdrawScheduleService,
        private DiscardCohortScheduleVersionService $discardScheduleService,
        private CohortScheduleCompatibilityService $scheduleCompatibilityService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var Center $center */
        $center = $request->attributes->get('current_center');
        $centerDate = now($center->timezone ?: config('app.timezone', 'UTC'))->toDateString();
        $nowUtc = now('UTC');

        $courses = Course::query()
            ->forCenter($center->id)
            ->published()
            ->with([
                'teachingAssignments' => fn ($query) => $query
                    ->forCenter($center->id)
                    ->effectiveOn($centerDate)
                    ->with('teacher:id,name,email'),
                'cohorts' => function ($query) use ($center, $centerDate) {
                    $query->with([
                        'teachingAssignments' => fn ($assignments) => $assignments
                            ->forCenter($center->id)
                            ->effectiveOn($centerDate)
                            ->with('teacher:id,name,email'),
                    ])
                        ->withCount(['enrollments as active_enrollment_count' => fn ($enrollments) => $enrollments->activeAt()]);
                },
            ])
            ->withCount(['enrollments as active_student_count' => fn ($enrollments) => $enrollments->activeAt()])
            ->orderBy('title')
            ->get(['id', 'center_id', 'title', 'slug', 'study_format', 'enrollment_mode', 'pricing_mode'])
            ->map(function (Course $course) use ($center, $nowUtc): array {
                $courseTeachers = $course->teachingAssignments
                    ->where('assignment_scope', TeachingAssignment::SCOPE_COURSE)
                    ->filter(fn (TeachingAssignment $assignment) => $assignment->teacher !== null)
                    ->map(fn (TeachingAssignment $assignment) => [
                        'id' => $assignment->teacher->id,
                        'name' => $assignment->teacher->name,
                        'email' => $assignment->teacher->email,
                        'assignment_id' => $assignment->id,
                        'role' => $assignment->role,
                    ])
                    ->values();

                return [
                    'id' => $course->id,
                    'title' => $course->title,
                    'slug' => $course->slug,
                    'study_format' => $course->study_format,
                    'enrollment_mode' => $course->enrollment_mode,
                    'pricing_mode' => $course->pricing_mode ?? Course::PRICING_UPON_REQUEST,
                    'active_student_count' => $course->active_student_count,
                    'teachers' => $courseTeachers,
                    'cohorts' => $course->cohorts->map(function (Cohort $cohort) use ($center, $nowUtc, $course): array {
                        $cohortTeachers = $cohort->teachingAssignments
                            ->where('assignment_scope', TeachingAssignment::SCOPE_COHORT)
                            ->filter(fn (TeachingAssignment $assignment) => $assignment->teacher !== null)
                            ->values();
                        $lead = $cohortTeachers->firstWhere('role', TeachingAssignment::ROLE_LEAD)
                            ?? $cohortTeachers->first();
                        $timeline = $this->scheduleResolver->resolveTimeline($center, $cohort, $nowUtc);
                        $currentSlots = $timeline['current']?->schedules ?? collect();

                        // Draft cohorts have no published "current" schedule yet.
                        // Keep their draft slots visible to the admin editor after a reload.
                        if ($currentSlots->isEmpty() && $cohort->status === Cohort::STATUS_DRAFT) {
                            $draftVersion = $cohort->scheduleVersions()
                                ->where('status', CohortScheduleVersion::STATUS_DRAFT)
                                ->with('schedules')
                                ->first();

                            $currentSlots = $draftVersion?->schedules ?? collect();
                        }

                        return [
                            'id' => $cohort->id,
                            'name' => $cohort->name,
                            'code' => $cohort->code,
                            'status' => $cohort->status,
                            'capacity' => $cohort->capacity,
                            'starts_at' => $cohort->starts_at?->toIso8601String(),
                            'ends_at' => $cohort->ends_at?->toIso8601String(),
                            'location_label' => $cohort->location_label,
                            'schedules' => $currentSlots->map(fn (CohortSchedule $schedule) => [
                                'id' => $schedule->id,
                                'slot_key' => $schedule->slot_key,
                                'day_of_week' => $schedule->day_of_week,
                                'start_time' => $schedule->start_time,
                                'end_time' => $schedule->end_time,
                                'location_label' => $schedule->location_label,
                                'delivery_mode' => $course->study_format === 'online' ? 'online' : $schedule->delivery_mode,
                            ])->values(),
                            'schedule_timeline' => $this->scheduleTimelinePayload($timeline),
                            'active_enrollment_count' => $cohort->active_enrollment_count,
                            'teacher' => $lead?->teacher ? [
                                'id' => $lead->teacher->id,
                                'name' => $lead->teacher->name,
                                'email' => $lead->teacher->email,
                            ] : null,
                            'teachers' => $cohortTeachers->map(fn (TeachingAssignment $assignment) => [
                                'id' => $assignment->teacher->id,
                                'name' => $assignment->teacher->name,
                                'email' => $assignment->teacher->email,
                                'assignment_id' => $assignment->id,
                                'role' => $assignment->role,
                            ])->values(),
                        ];
                    })->values(),
                ];
            })->values();

        return response()->json([
            'center' => [
                'id' => $center->id,
                'name' => $center->name,
                'slug' => $center->slug,
                'timezone' => $center->timezone ?: 'Africa/Casablanca',
            ],
            'courses' => $courses,
        ]);
    }

    public function timetable(Request $request, WeeklyTimetableService $timetable): JsonResponse
    {
        /** @var Center $center */
        $center = $request->attributes->get('current_center');
        abort_unless($center instanceof Center, 404);

        $validated = $request->validate([
            'week_date' => ['nullable', 'date_format:Y-m-d'],
            'course_id' => ['nullable', 'integer'],
            'cohort_id' => ['nullable', 'integer'],
            'teacher_id' => ['nullable', 'integer'],
        ]);
        $timezone = $center->timezone ?: config('app.timezone', 'UTC');
        $weekDate = $validated['week_date'] ?? now($timezone)->toDateString();

        $courses = Course::query()
            ->forCenter((int) $center->id)
            ->published()
            ->whereIn('study_format', ['in_person', 'hybrid'])
            ->with(['cohorts' => fn ($query) => $query
                ->whereIn('status', [Cohort::STATUS_OPEN, Cohort::STATUS_IN_PROGRESS])
                ->with('course:id,title,study_format')
                ->orderBy('name')])
            ->orderBy('title')
            ->get(['id', 'center_id', 'title', 'study_format']);

        $cohorts = $courses->flatMap(fn (Course $course) => $course->cohorts)
            ->when(isset($validated['course_id']), fn ($rows) => $rows->where('course_id', (int) $validated['course_id']))
            ->when(isset($validated['cohort_id']), fn ($rows) => $rows->where('id', (int) $validated['cohort_id']))
            ->values();

        $events = $timetable->occurrences($center, $cohorts, $weekDate);
        if (isset($validated['teacher_id'])) {
            $teacherId = (int) $validated['teacher_id'];
            $events = $events->filter(fn (array $event): bool => in_array($teacherId, $event['teacher_user_ids'], true))->values();
        }

        $teacherIds = $events->flatMap(fn (array $event) => $event['teacher_user_ids'])->unique()->values();
        $teachers = User::query()->whereIn('id', $teacherIds)->orderBy('name')->get(['id', 'name']);

        return response()->json(['data' => [
            'center' => ['id' => (int) $center->id, 'name' => $center->name, 'slug' => $center->slug, 'timezone' => $timezone],
            'week_start' => ($weekStart = \Illuminate\Support\Carbon::createFromFormat('!Y-m-d', $weekDate, $timezone)->startOfWeek(\Illuminate\Support\Carbon::MONDAY))->toDateString(),
            'week_end' => $weekStart->copy()->addDays(6)->toDateString(),
            'events' => $events,
            'filters' => [
                'courses' => $courses->map(fn (Course $course): array => ['id' => (int) $course->id, 'title' => $course->title])->values(),
                'cohorts' => $cohorts->map(fn (Cohort $cohort): array => [
                    'id' => (int) $cohort->id,
                    'course_id' => (int) $cohort->course_id,
                    'name' => $cohort->name,
                    'code' => $cohort->code,
                ])->values(),
                'teachers' => $teachers->map(fn (User $teacher): array => ['id' => (int) $teacher->id, 'name' => $teacher->name])->values(),
            ],
        ]])->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function enrollStudent(Request $request, string $center, int $cohort): JsonResponse
    {
        $centerModel = $request->attributes->get('current_center');
        abort_unless($centerModel instanceof Center, 404);
        $group = Cohort::query()->forCenter($centerModel->id)->whereKey($cohort)->firstOrFail();
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'financial_confirmed' => ['sometimes', 'boolean'],
            'financial_authorization_note' => ['nullable', 'string', 'max:500'],
        ]);
        $student = User::query()->whereKey($validated['user_id'])->where('status', User::STATUS_ACTIVE)->firstOrFail();
        $actor = $request->user();
        abort_unless($actor instanceof User, 401, 'Authentication required.');
        $courseModel = Course::query()->forCenter($centerModel->id)->whereKey($group->course_id)->firstOrFail();
        $result = $this->enrollmentHandoff->enrollMember(
            $centerModel, $courseModel, $student, $actor, $group->id,
            (bool) ($validated['financial_confirmed'] ?? false), $validated['financial_authorization_note'] ?? null,
        );
        $enrollment = $result['enrollment'];

        return response()->json([
            'message' => $result['already_enrolled']
                ? 'Student is already actively enrolled in this class group.'
                : 'Student linked to the training group successfully.',
            'already_enrolled' => $result['already_enrolled'],
            'enrollment' => ['id' => $enrollment->id, 'status' => $enrollment->status],
        ], 201);
    }

    public function enrollCourseStudent(Request $request, string $center, string $course): JsonResponse
    {
        $centerModel = $request->attributes->get('current_center');
        abort_unless($centerModel instanceof Center, 404);
        $courseModel = Course::query()->forCenter($centerModel->id)->where(fn ($query) => ctype_digit($course) ? $query->whereKey((int) $course) : $query->where('slug', $course))->firstOrFail();
        if ($request->isMethod('get')) {
            $search = trim((string) $request->query('search', ''));
            $rows = Enrollment::query()->where('center_id', $centerModel->id)->where('course_id', $courseModel->id)
                ->when($search !== '', fn ($query) => $query->whereHas('studentProfile.user', fn ($users) => $users->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%")))
                ->with('studentProfile.user:id,name,email', 'cohort:id,name,status')->orderByDesc('created_at')->paginate(20);

            return response()->json($rows->through(fn (Enrollment $enrollment) => [
                'id' => $enrollment->id, 'status' => $enrollment->status,
                'start_at' => $enrollment->start_at?->toIso8601String(), 'end_at' => $enrollment->end_at?->toIso8601String(),
                'student' => ['id' => $enrollment->studentProfile->user->id, 'name' => $enrollment->studentProfile->user->name, 'email' => $enrollment->studentProfile->user->email],
                'cohort' => $enrollment->cohort ? ['id' => $enrollment->cohort->id, 'name' => $enrollment->cohort->name, 'status' => $enrollment->cohort->status] : null,
            ]));
        }
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'], 'cohort_id' => ['nullable', 'integer'],
            'financial_confirmed' => ['sometimes', 'boolean'],
            'financial_authorization_note' => ['nullable', 'string', 'max:500'],
        ]);
        $student = User::query()->whereKey($validated['user_id'])->where('status', User::STATUS_ACTIVE)->firstOrFail();
        $actor = $request->user();
        abort_unless($actor instanceof User, 401, 'Authentication required.');
        $result = $this->enrollmentHandoff->enrollMember(
            $centerModel, $courseModel, $student, $actor,
            isset($validated['cohort_id']) ? (int) $validated['cohort_id'] : null,
            (bool) ($validated['financial_confirmed'] ?? false), $validated['financial_authorization_note'] ?? null,
        );
        $enrollment = $result['enrollment'];

        return response()->json([
            'message' => $result['already_enrolled']
                ? 'Student is already actively enrolled in this course.'
                : 'Student enrolled successfully.',
            'already_enrolled' => $result['already_enrolled'],
            'enrollment' => ['id' => $enrollment->id, 'status' => $enrollment->status],
        ], 201);
    }

    public function assignCourseTeacher(Request $request, string $center, string $course): JsonResponse
    {
        $centerModel = $request->attributes->get('current_center');
        $courseModel = Course::query()->forCenter($centerModel->id)->where(fn ($query) => ctype_digit($course) ? $query->whereKey((int) $course) : $query->where('slug', $course))->firstOrFail();
        if ($request->isMethod('get')) {
            $centerDate = now($centerModel->timezone ?: config('app.timezone', 'UTC'))->toDateString();
            $teachers = TeachingAssignment::query()
                ->forCenter($centerModel->id)
                ->where('course_id', $courseModel->id)
                ->where('assignment_scope', TeachingAssignment::SCOPE_COURSE)
                ->effectiveOn($centerDate)
                ->with('teacher:id,name,email')
                ->get()
                ->filter(fn (TeachingAssignment $assignment) => $assignment->teacher !== null)
                ->map(fn (TeachingAssignment $assignment) => [
                    'id' => $assignment->teacher->id,
                    'name' => $assignment->teacher->name,
                    'email' => $assignment->teacher->email,
                    'assignment_id' => $assignment->id,
                    'role' => $assignment->role,
                ])
                ->sortBy('name')
                ->values();

            return response()->json(['teachers' => $teachers]);
        }
        $validated = $request->validate(['teacher_user_id' => ['required', 'integer', 'exists:users,id']]);
        $teacher = User::query()->whereKey($validated['teacher_user_id'])->firstOrFail();
        $actor = $request->user();
        abort_unless($actor instanceof User, 401, 'Authentication required.');

        $assignment = $this->runLegacyTeacherAction(
            fn () => $this->teachingAssignments->assignCourseTeacher($centerModel, $courseModel, $teacher, $actor)
        );

        return response()->json([
            'message' => 'Teacher assigned to course.',
            'assignment_id' => $assignment->id,
        ]);
    }

    public function updateEnrollment(Request $request, string $center, int $enrollment): JsonResponse
    {
        $centerModel = $request->attributes->get('current_center');
        $validated = $request->validate(['status' => ['required', Rule::in(Enrollment::STATUSES)], 'cohort_id' => ['sometimes', 'nullable', 'integer']]);
        $actor = $request->user();
        abort_unless($actor instanceof User, 401, 'Authentication required.');
        $row = $this->enrollmentHandoff->updateEnrollment(
            $centerModel,
            $enrollment,
            $actor,
            $validated['status'],
            array_key_exists('cohort_id', $validated) ? ($validated['cohort_id'] === null ? null : (int) $validated['cohort_id']) : null,
            array_key_exists('cohort_id', $validated),
        );

        return response()->json(['message' => 'Enrollment status updated.', 'enrollment' => ['id' => $row->id, 'status' => $row->status]]);
    }

    public function removeCourseTeacher(Request $request, string $center, string $course, int $teacher): JsonResponse
    {
        $centerModel = $request->attributes->get('current_center');
        $courseModel = Course::query()->forCenter($centerModel->id)->where(fn ($query) => ctype_digit($course) ? $query->whereKey((int) $course) : $query->where('slug', $course))->firstOrFail();
        $actor = $request->user();
        abort_unless($actor instanceof User, 401, 'Authentication required.');

        $activeAssignments = TeachingAssignment::query()
            ->forCenter($centerModel->id)
            ->where('course_id', $courseModel->id)
            ->where('teacher_user_id', $teacher)
            ->where('assignment_scope', TeachingAssignment::SCOPE_COURSE)
            ->whereIn('status', [TeachingAssignment::STATUS_SCHEDULED, TeachingAssignment::STATUS_ACTIVE])
            ->get();

        foreach ($activeAssignments as $assignment) {
            $this->teachingAssignments->endAssignment($centerModel, $assignment, $actor, 'Removed from course instructors');
        }

        return response()->json(['message' => 'Teacher removed from course.']);
    }

    public function createCohort(Request $request, string $center, string $course): JsonResponse
    {
        $centerModel = $request->attributes->get('current_center');
        $courseModel = Course::query()->forCenter($centerModel->id)->where(fn ($query) => ctype_digit($course) ? $query->whereKey((int) $course) : $query->where('slug', $course))->firstOrFail();
        abort_unless($courseModel->enrollment_mode === 'cohort_based', 422, 'This course uses individual enrollment.');
        $validated = $request->validate(['name' => ['required', 'string', 'max:150'], 'code' => ['nullable', 'string', 'max:50'], 'starts_at' => ['nullable', 'date'], 'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'], 'capacity' => ['required', 'integer', 'min:1', 'max:65535'], 'location_label' => ['nullable', 'string', 'max:150']]);
        $group = Cohort::query()->create($validated + ['center_id' => $centerModel->id, 'course_id' => $courseModel->id, 'status' => Cohort::STATUS_DRAFT]);

        return response()->json(['cohort' => $group], 201);
    }

    public function updateCohort(Request $request, string $center, int $cohort): JsonResponse
    {
        $centerModel = $request->attributes->get('current_center');
        Cohort::query()->forCenter($centerModel->id)->whereKey($cohort)->firstOrFail();
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'], 'code' => ['sometimes', 'nullable', 'string', 'max:50'],
            'starts_at' => ['sometimes', 'nullable', 'date'], 'ends_at' => ['sometimes', 'nullable', 'date', 'after_or_equal:starts_at'],
            'capacity' => ['sometimes', 'required', 'integer', 'min:1', 'max:65535'], 'location_label' => ['sometimes', 'nullable', 'string', 'max:150'],
            'status' => ['sometimes', 'required', Rule::in(Cohort::STATUSES)], 'teacher_user_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
        ]);

        $hasTeacherChange = array_key_exists('teacher_user_id', $validated);
        $teacherUserId = $validated['teacher_user_id'] ?? null;
        unset($validated['teacher_user_id']);

        $group = DB::transaction(function () use (
            $request,
            $centerModel,
            $cohort,
            $validated,
            $hasTeacherChange,
            $teacherUserId,
        ): Cohort {
            $group = $this->enrollmentHandoff->updateCohort($centerModel, $cohort, $validated);

            if ($hasTeacherChange) {
                $actor = $request->user();
                abort_unless($actor instanceof User, 401, 'Authentication required.');
                $teacher = $teacherUserId !== null
                    ? User::query()->findOrFail((int) $teacherUserId)
                    : null;
                $this->runLegacyTeacherAction(
                    fn () => $this->teachingAssignments->replaceCohortLead($centerModel, $group, $teacher, $actor)
                );
            }

            return $group->fresh();
        }, 3);

        return response()->json(['cohort' => $group]);
    }

    public function saveCohortSchedules(Request $request, string $center, int $cohort): JsonResponse
    {
        $centerModel = $request->attributes->get('current_center');
        abort_unless($centerModel instanceof Center, 404);
        $cohortModel = Cohort::query()->forCenter($centerModel->id)->whereKey($cohort)->firstOrFail();
        $actor = $request->user();
        abort_unless($actor instanceof User, 401, 'Authentication required.');

        $validated = $request->validate([
            'schedules' => ['present', 'array'],
            'schedules.*.id' => ['nullable', 'integer'],
            'schedules.*.slot_key' => ['nullable', 'uuid'],
            'schedules.*.day_of_week' => ['required', 'integer', 'between:1,7'],
            'schedules.*.start_time' => ['required', 'string'],
            'schedules.*.end_time' => ['required', 'string'],
            'schedules.*.location_label' => ['nullable', 'string', 'max:120'],
            'schedules.*.delivery_mode' => ['nullable', 'string', 'in:in_person,online'],
        ]);

        $version = $this->scheduleCompatibilityService->saveSchedules(
            center: $centerModel,
            cohort: $cohortModel,
            actor: $actor,
            rawSlots: $validated['schedules'],
        );

        return response()->json([
            'message' => 'Cohort schedules saved.',
            'schedule_version' => $this->scheduleVersionPayload($version),
            'schedules' => $version->schedules->map(fn (CohortSchedule $schedule): array => $this->scheduleSlotPayload($schedule))->values(),
        ]);
    }

    public function listScheduleVersions(Request $request, string $center, int $cohort): JsonResponse
    {
        $centerModel = $request->attributes->get('current_center');
        abort_unless($centerModel instanceof Center, 404);
        $cohortModel = Cohort::query()->forCenter($centerModel->id)->whereKey($cohort)->firstOrFail();

        $timeline = $this->scheduleResolver->resolveTimeline($centerModel, $cohortModel, now('UTC'));

        return response()->json([
            'cohort_id' => $cohortModel->id,
            'timeline' => $this->scheduleTimelinePayload($timeline),
        ]);
    }

    public function createScheduleVersionDraft(Request $request, string $center, int $cohort): JsonResponse
    {
        $centerModel = $request->attributes->get('current_center');
        abort_unless($centerModel instanceof Center, 404);
        $cohortModel = Cohort::query()->forCenter($centerModel->id)->whereKey($cohort)->firstOrFail();
        $actor = $request->user();
        abort_unless($actor instanceof User, 401, 'Authentication required.');

        $idempotencyKey = (string) $request->header('Idempotency-Key', '');
        $validated = $request->validate([
            'effective_from_date' => ['nullable', 'date_format:Y-m-d'],
            'base_version_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:500'],
            'slots' => ['sometimes', 'array'],
        ]);

        $draft = $this->scheduleVersionService->createDraft(
            center: $centerModel,
            cohort: $cohortModel,
            actor: $actor,
            idempotencyKey: $idempotencyKey,
            payload: $validated,
        );

        return response()->json([
            'schedule_version' => $this->scheduleVersionPayload($draft),
        ], $draft->wasRecentlyCreated ? 201 : 200);
    }

    public function updateScheduleVersionDraft(Request $request, string $center, int $cohort, int $version): JsonResponse
    {
        $centerModel = $request->attributes->get('current_center');
        abort_unless($centerModel instanceof Center, 404);
        $cohortModel = Cohort::query()->forCenter($centerModel->id)->whereKey($cohort)->firstOrFail();
        $versionModel = CohortScheduleVersion::query()
            ->where('center_id', $centerModel->id)
            ->where('cohort_id', $cohortModel->id)
            ->whereKey($version)
            ->firstOrFail();
        $actor = $request->user();
        abort_unless($actor instanceof User, 401, 'Authentication required.');

        $validated = $request->validate([
            'lock_version' => ['required', 'integer', 'min:1'],
            'effective_from_date' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:500'],
            'slots' => ['sometimes', 'array'],
        ]);

        $updated = $this->scheduleVersionService->updateDraft(
            center: $centerModel,
            cohort: $cohortModel,
            draft: $versionModel,
            actor: $actor,
            payload: $validated,
        );

        return response()->json([
            'schedule_version' => $this->scheduleVersionPayload($updated),
        ]);
    }

    public function publishScheduleVersion(Request $request, string $center, int $cohort, int $version): JsonResponse
    {
        $centerModel = $request->attributes->get('current_center');
        abort_unless($centerModel instanceof Center, 404);
        $cohortModel = Cohort::query()->forCenter($centerModel->id)->whereKey($cohort)->firstOrFail();
        $versionModel = CohortScheduleVersion::query()
            ->where('center_id', $centerModel->id)
            ->where('cohort_id', $cohortModel->id)
            ->whereKey($version)
            ->firstOrFail();
        $actor = $request->user();
        abort_unless($actor instanceof User, 401, 'Authentication required.');

        $validated = $request->validate([
            'lock_version' => ['sometimes', 'integer', 'min:1'],
            'effective_from_date' => ['sometimes', 'date_format:Y-m-d'],
            'expected_base_version_id' => ['sometimes', 'nullable', 'integer'],
        ]);

        $published = $this->publishScheduleService->publish(
            center: $centerModel,
            cohort: $cohortModel,
            version: $versionModel,
            actor: $actor,
            payload: $validated,
        );

        return response()->json([
            'schedule_version' => $this->scheduleVersionPayload($published),
        ]);
    }

    public function withdrawScheduleVersion(Request $request, string $center, int $cohort, int $version): JsonResponse
    {
        $centerModel = $request->attributes->get('current_center');
        abort_unless($centerModel instanceof Center, 404);
        $cohortModel = Cohort::query()->forCenter($centerModel->id)->whereKey($cohort)->firstOrFail();
        $versionModel = CohortScheduleVersion::query()
            ->where('center_id', $centerModel->id)
            ->where('cohort_id', $cohortModel->id)
            ->whereKey($version)
            ->firstOrFail();
        $actor = $request->user();
        abort_unless($actor instanceof User, 401, 'Authentication required.');

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $withdrawn = $this->withdrawScheduleService->withdraw(
            center: $centerModel,
            cohort: $cohortModel,
            version: $versionModel,
            actor: $actor,
            reason: $validated['reason'],
        );

        return response()->json([
            'schedule_version' => $this->scheduleVersionPayload($withdrawn),
        ]);
    }

    public function discardScheduleVersion(Request $request, string $center, int $cohort, int $version): JsonResponse
    {
        $centerModel = $request->attributes->get('current_center');
        abort_unless($centerModel instanceof Center, 404);
        $cohortModel = Cohort::query()->forCenter($centerModel->id)->whereKey($cohort)->firstOrFail();
        $versionModel = CohortScheduleVersion::query()
            ->where('center_id', $centerModel->id)
            ->where('cohort_id', $cohortModel->id)
            ->whereKey($version)
            ->firstOrFail();
        $actor = $request->user();
        abort_unless($actor instanceof User, 401, 'Authentication required.');

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $discarded = $this->discardScheduleService->discard(
            center: $centerModel,
            cohort: $cohortModel,
            version: $versionModel,
            actor: $actor,
            reason: $validated['reason'],
        );

        return response()->json([
            'schedule_version' => $this->scheduleVersionPayload($discarded),
        ]);
    }

    public function listSlotTeachingAssignments(
        Request $request,
        string $center,
        int $cohort,
        int $version,
        int $slot,
    ): JsonResponse {
        [$centerModel, $cohortModel, $versionModel, $slotModel] = $this->resolveCenterCohortVersionSlot(
            $request,
            $cohort,
            $version,
            $slot,
        );

        $assignments = TeachingAssignment::query()
            ->where('center_id', $centerModel->id)
            ->where('cohort_id', $cohortModel->id)
            ->where('cohort_schedule_id', $slotModel->id)
            ->where('assignment_scope', TeachingAssignment::SCOPE_SCHEDULE)
            ->with(['teacher:id,name,email', 'cohort:id,name,status'])
            ->orderBy('id')
            ->get()
            ->map(fn (TeachingAssignment $assignment): array => $this->teachingAssignmentPayload($assignment))
            ->values();

        return response()->json([
            'schedule_version_id' => $versionModel->id,
            'slot_id' => $slotModel->id,
            'teaching_assignments' => $assignments,
        ]);
    }

    public function storeSlotTeachingAssignment(
        Request $request,
        string $center,
        int $cohort,
        int $version,
        int $slot,
    ): JsonResponse {
        [$centerModel, $cohortModel, $versionModel, $slotModel] = $this->resolveCenterCohortVersionSlot(
            $request,
            $cohort,
            $version,
            $slot,
        );
        $actor = $request->user();
        abort_unless($actor instanceof User, 401, 'Authentication required.');

        $validated = $request->validate([
            'teacher_user_id' => ['required', 'integer', 'exists:users,id'],
            'role' => ['required', 'string', Rule::in([
                TeachingAssignment::ROLE_LEAD,
                TeachingAssignment::ROLE_CO_TEACHER,
                TeachingAssignment::ROLE_ASSISTANT,
            ])],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_until' => ['nullable', 'date_format:Y-m-d', 'after:effective_from'],
            'notes' => ['nullable', 'string', 'max:500'],
            'lock_version' => ['required', 'integer', 'min:1'],        ]);

        $teacher = User::query()->whereKey($validated['teacher_user_id'])->firstOrFail();

        $assignment = $this->teachingAssignments->assignScheduleTeacher(
            center: $centerModel,
            cohort: $cohortModel,
            version: $versionModel,
            slot: $slotModel,
            teacher: $teacher,
            actor: $actor,
            role: $validated['role'],
            attributes: $validated,
        );

        $freshVersion = $versionModel->fresh();

        return response()->json([
            'teaching_assignment' => $this->teachingAssignmentPayload(
                $assignment->loadMissing(['teacher:id,name,email', 'cohort:id,name,status'])
            ),
            'schedule_version' => [
                'id' => $freshVersion->id,
                'lock_version' => $freshVersion->lock_version,
                'status' => $freshVersion->status,
            ],
        ], 201);
    }

    public function endSlotTeachingAssignment(
        Request $request,
        string $center,
        int $cohort,
        int $version,
        int $slot,
        int $teachingAssignment,
    ): JsonResponse {
        [$centerModel, $cohortModel, $versionModel, $slotModel] = $this->resolveCenterCohortVersionSlot(
            $request,
            $cohort,
            $version,
            $slot,
        );
        $actor = $request->user();
        abort_unless($actor instanceof User, 401, 'Authentication required.');

        $assignmentModel = TeachingAssignment::query()
            ->where('center_id', $centerModel->id)
            ->where('cohort_id', $cohortModel->id)
            ->where('cohort_schedule_id', $slotModel->id)
            ->where('assignment_scope', TeachingAssignment::SCOPE_SCHEDULE)
            ->whereKey($teachingAssignment)
            ->firstOrFail();

        $validated = $request->validate([
            'end_reason' => ['nullable', 'string', 'max:500'],
            'lock_version' => ['required', 'integer', 'min:1'],
        ]);

        $updated = $this->teachingAssignments->endAssignment(
            center: $centerModel,
            assignment: $assignmentModel,
            actor: $actor,
            endReason: $validated['end_reason'] ?? null,
            expectedLockVersion: (int) $validated['lock_version'],
        );

        $freshVersion = $versionModel->fresh();

        return response()->json([
            'message' => 'Slot teaching assignment ended.',
            'teaching_assignment' => $this->teachingAssignmentPayload(
                $updated->loadMissing(['teacher:id,name,email', 'cohort:id,name,status'])
            ),
            'schedule_version' => [
                'id' => $freshVersion->id,
                'lock_version' => $freshVersion->lock_version,
                'status' => $freshVersion->status,
            ],
        ]);
    }

    public function cancelSlotTeachingAssignment(
        Request $request,
        string $center,
        int $cohort,
        int $version,
        int $slot,
        int $teachingAssignment,
    ): JsonResponse {
        [$centerModel, $cohortModel, $versionModel, $slotModel] = $this->resolveCenterCohortVersionSlot(
            $request,
            $cohort,
            $version,
            $slot,
        );
        $actor = $request->user();
        abort_unless($actor instanceof User, 401, 'Authentication required.');

        $assignmentModel = TeachingAssignment::query()
            ->where('center_id', $centerModel->id)
            ->where('cohort_id', $cohortModel->id)
            ->where('cohort_schedule_id', $slotModel->id)
            ->where('assignment_scope', TeachingAssignment::SCOPE_SCHEDULE)
            ->whereKey($teachingAssignment)
            ->firstOrFail();

        $validated = $request->validate([
            'end_reason' => ['nullable', 'string', 'max:500'],
            'lock_version' => ['required', 'integer', 'min:1'],
        ]);

        $updated = $this->teachingAssignments->cancelAssignment(
            center: $centerModel,
            assignment: $assignmentModel,
            actor: $actor,
            endReason: $validated['end_reason'] ?? null,
            expectedLockVersion: (int) $validated['lock_version'],
        );

        $freshVersion = $versionModel->fresh();

        return response()->json([
            'message' => 'Slot teaching assignment cancelled.',
            'teaching_assignment' => $this->teachingAssignmentPayload(
                $updated->loadMissing(['teacher:id,name,email', 'cohort:id,name,status'])
            ),
            'schedule_version' => [
                'id' => $freshVersion->id,
                'lock_version' => $freshVersion->lock_version,
                'status' => $freshVersion->status,
            ],
        ]);
    }

    /**
     * @return array{0: Center, 1: Cohort, 2: CohortScheduleVersion, 3: CohortSchedule}
     */
    private function resolveCenterCohortVersionSlot(
        Request $request,
        int $cohort,
        int $version,
        int $slot,
    ): array {
        $centerModel = $request->attributes->get('current_center');
        abort_unless($centerModel instanceof Center, 404);

        $cohortModel = Cohort::query()
            ->forCenter($centerModel->id)
            ->whereKey($cohort)
            ->firstOrFail();

        $versionModel = CohortScheduleVersion::query()
            ->where('center_id', $centerModel->id)
            ->where('cohort_id', $cohortModel->id)
            ->whereKey($version)
            ->firstOrFail();

        $slotModel = CohortSchedule::query()
            ->where('center_id', $centerModel->id)
            ->where('cohort_id', $cohortModel->id)
            ->where('schedule_version_id', $versionModel->id)
            ->whereKey($slot)
            ->firstOrFail();

        return [$centerModel, $cohortModel, $versionModel, $slotModel];
    }

    public function assignTeacher(Request $request, string $center, int $cohort): JsonResponse
    {
        $centerModel = $request->attributes->get('current_center');
        abort_unless($centerModel instanceof Center, 404);
        $group = Cohort::query()->forCenter($centerModel->id)->whereKey($cohort)->firstOrFail();
        abort_if(in_array($group->status, [Cohort::STATUS_COMPLETED, Cohort::STATUS_CANCELLED], true), 422, 'A teacher cannot be assigned to a completed or cancelled group.');

        $validated = $request->validate(['teacher_user_id' => ['required', 'integer', 'exists:users,id']]);
        $teacher = User::query()->whereKey($validated['teacher_user_id'])->firstOrFail();
        $actor = $request->user();
        abort_unless($actor instanceof User, 401, 'Authentication required.');

        $this->runLegacyTeacherAction(
            fn () => $this->teachingAssignments->replaceCohortLead($centerModel, $group, $teacher, $actor)
        );

        return response()->json([
            'message' => 'Teacher linked to the training group successfully.',
            'teacher' => ['id' => $teacher->id, 'name' => $teacher->name, 'email' => $teacher->email],
        ]);
    }

    public function listTeachingAssignments(Request $request, string $center, string $course): JsonResponse
    {
        $centerModel = $request->attributes->get('current_center');
        abort_unless($centerModel instanceof Center, 404);
        $courseModel = Course::query()
            ->forCenter($centerModel->id)
            ->where(fn ($query) => ctype_digit($course) ? $query->whereKey((int) $course) : $query->where('slug', $course))
            ->firstOrFail();

        $assignments = TeachingAssignment::query()
            ->forCenter($centerModel->id)
            ->where('course_id', $courseModel->id)
            ->with(['teacher:id,name,email', 'cohort:id,name,status'])
            ->orderByDesc('id')
            ->get()
            ->map(fn (TeachingAssignment $assignment): array => $this->teachingAssignmentPayload($assignment))
            ->values();

        return response()->json(['teaching_assignments' => $assignments]);
    }

    public function storeTeachingAssignment(Request $request, string $center, string $course): JsonResponse
    {
        $centerModel = $request->attributes->get('current_center');
        abort_unless($centerModel instanceof Center, 404);
        $courseModel = Course::query()
            ->forCenter($centerModel->id)
            ->where(fn ($query) => ctype_digit($course) ? $query->whereKey((int) $course) : $query->where('slug', $course))
            ->firstOrFail();

        $validated = $request->validate([
            'teacher_user_id' => ['required', 'integer', 'exists:users,id'],
            'assignment_scope' => ['required', 'string', Rule::in([TeachingAssignment::SCOPE_COURSE, TeachingAssignment::SCOPE_COHORT])],
            'role' => ['required', 'string', Rule::in(TeachingAssignment::ROLES)],
            'cohort_id' => ['nullable', 'integer'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'effective_until' => ['nullable', 'date_format:Y-m-d', 'after:effective_from'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $teacher = User::query()->whereKey($validated['teacher_user_id'])->firstOrFail();
        $cohortModel = isset($validated['cohort_id'])
            ? Cohort::query()->forCenter($centerModel->id)->whereKey((int) $validated['cohort_id'])->first()
            : null;
        if (isset($validated['cohort_id']) && ! $cohortModel) {
            throw ValidationException::withMessages(['cohort_id' => ['Selected class group does not belong to this center.']]);
        }

        $actor = $request->user();
        abort_unless($actor instanceof User, 401, 'Authentication required.');

        $assignment = $this->teachingAssignments->createAssignment(
            center: $centerModel,
            course: $courseModel,
            cohort: $cohortModel,
            teacher: $teacher,
            actor: $actor,
            scope: $validated['assignment_scope'],
            role: $validated['role'],
            attributes: [
                'effective_from' => $validated['effective_from'] ?? null,
                'effective_until' => $validated['effective_until'] ?? null,
                'notes' => $validated['notes'] ?? null,
            ],
        );

        return response()->json([
            'message' => 'Teaching assignment saved.',
            'teaching_assignment' => $this->teachingAssignmentPayload($assignment),
        ], 201);
    }

    public function endTeachingAssignment(Request $request, string $center, int $teachingAssignment): JsonResponse
    {
        $centerModel = $request->attributes->get('current_center');
        abort_unless($centerModel instanceof Center, 404);
        $assignment = TeachingAssignment::query()->forCenter($centerModel->id)->whereKey($teachingAssignment)->firstOrFail();
        $validated = $request->validate(['end_reason' => ['nullable', 'string', 'max:255']]);
        $actor = $request->user();
        abort_unless($actor instanceof User, 401, 'Authentication required.');

        $updated = $this->teachingAssignments->endAssignment($centerModel, $assignment, $actor, $validated['end_reason'] ?? null);

        return response()->json([
            'message' => 'Teaching assignment ended.',
            'teaching_assignment' => $this->teachingAssignmentPayload($updated->loadMissing(['teacher:id,name,email', 'cohort:id,name,status'])),
        ]);
    }

    public function cancelTeachingAssignment(Request $request, string $center, int $teachingAssignment): JsonResponse
    {
        $centerModel = $request->attributes->get('current_center');
        abort_unless($centerModel instanceof Center, 404);
        $assignment = TeachingAssignment::query()->forCenter($centerModel->id)->whereKey($teachingAssignment)->firstOrFail();
        $validated = $request->validate(['end_reason' => ['nullable', 'string', 'max:255']]);
        $actor = $request->user();
        abort_unless($actor instanceof User, 401, 'Authentication required.');

        $updated = $this->teachingAssignments->cancelAssignment($centerModel, $assignment, $actor, $validated['end_reason'] ?? null);

        return response()->json([
            'message' => 'Teaching assignment cancelled.',
            'teaching_assignment' => $this->teachingAssignmentPayload($updated->loadMissing(['teacher:id,name,email', 'cohort:id,name,status'])),
        ]);
    }

    /**
     * @param  array{
     *     current: ?CohortScheduleVersion,
     *     upcoming: Collection<int, CohortScheduleVersion>,
     *     draft: ?CohortScheduleVersion,
     *     historical: Collection<int, CohortScheduleVersion>
     * }  $timeline
     * @return array<string, mixed>
     */
    private function scheduleTimelinePayload(array $timeline): array
    {
        return [
            'current' => $timeline['current'] ? $this->scheduleVersionPayload($timeline['current']) : null,
            'upcoming' => $timeline['upcoming']->map(fn (CohortScheduleVersion $version): array => $this->scheduleVersionPayload($version))->values()->all(),
            'draft' => $timeline['draft'] ? $this->scheduleVersionPayload($timeline['draft']) : null,
            'historical' => $timeline['historical']->map(fn (CohortScheduleVersion $version): array => $this->scheduleVersionPayload($version))->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function scheduleVersionPayload(CohortScheduleVersion $version): array
    {
        $version->loadMissing('schedules');

        return [
            'id' => $version->id,
            'center_id' => $version->center_id,
            'cohort_id' => $version->cohort_id,
            'version_number' => $version->version_number,
            'status' => $version->status,
            'lock_version' => $version->lock_version,
            'timezone_snapshot' => $version->timezone_snapshot,
            'effective_from_date' => $version->effective_from_date?->format('Y-m-d'),
            'effective_until_date' => $version->effective_until_date?->format('Y-m-d'),
            'effective_from_at_utc' => $version->effective_from_at_utc?->copy()->setTimezone('UTC')->toIso8601String(),
            'effective_until_at_utc' => $version->effective_until_at_utc?->copy()->setTimezone('UTC')->toIso8601String(),
            'copied_from_version_id' => $version->copied_from_version_id,
            'published_at' => $version->published_at?->toIso8601String(),
            'published_by_user_id' => $version->published_by_user_id,
            'withdrawn_at' => $version->withdrawn_at?->toIso8601String(),
            'withdrawn_by_user_id' => $version->withdrawn_by_user_id,
            'withdraw_reason' => $version->withdraw_reason,
            'discarded_at' => $version->discarded_at?->toIso8601String(),
            'discarded_by_user_id' => $version->discarded_by_user_id,
            'discard_reason' => $version->discard_reason,
            'notes' => $version->notes,
            'is_baseline_backfill' => $version->is_baseline_backfill,
            'slots' => $version->schedules->map(fn (CohortSchedule $slot): array => $this->scheduleSlotPayload($slot))->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function scheduleSlotPayload(CohortSchedule $slot): array
    {
        return [
            'id' => $slot->id,
            'slot_key' => $slot->slot_key,
            'schedule_version_id' => $slot->schedule_version_id,
            'copied_from_schedule_id' => $slot->copied_from_schedule_id,
            'day_of_week' => $slot->day_of_week,
            'start_time' => $slot->start_time,
            'end_time' => $slot->end_time,
            'location_label' => $slot->location_label,
            'delivery_mode' => $slot->delivery_mode,
        ];
    }

    /** @return array<string, mixed> */
    private function teachingAssignmentPayload(TeachingAssignment $assignment): array
    {
        return [
            'id' => $assignment->id,
            'center_id' => $assignment->center_id,
            'teacher_user_id' => $assignment->teacher_user_id,
            'course_id' => $assignment->course_id,
            'cohort_id' => $assignment->cohort_id,
            'cohort_schedule_id' => $assignment->cohort_schedule_id,
            'copied_from_assignment_id' => $assignment->copied_from_assignment_id,
            'assignment_scope' => $assignment->assignment_scope,
            'role' => $assignment->role,
            'status' => $assignment->status,
            'effective_from' => $assignment->effective_from?->toDateString(),
            'effective_until' => $assignment->effective_until?->toDateString(),
            'ended_at' => $assignment->ended_at?->toIso8601String(),
            'end_reason' => $assignment->end_reason,
            'notes' => $assignment->notes,
            'teacher' => $assignment->teacher ? [
                'id' => $assignment->teacher->id,
                'name' => $assignment->teacher->name,
                'email' => $assignment->teacher->email,
            ] : null,
            'cohort' => $assignment->cohort ? [
                'id' => $assignment->cohort->id,
                'name' => $assignment->cohort->name,
                'status' => $assignment->cohort->status,
            ] : null,
        ];
    }

    private function runLegacyTeacherAction(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (ValidationException $exception) {
            $errors = $exception->errors();
            if (isset($errors['teacher_user_id']) && ! isset($errors['user_id'])) {
                $errors['user_id'] = $errors['teacher_user_id'];
                throw ValidationException::withMessages($errors);
            }

            throw $exception;
        }
    }
}
