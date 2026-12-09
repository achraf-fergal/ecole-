<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\Cohort;
use App\Models\CohortSchedule;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Services\Admissions\StudentEnrollmentHandoffService;
use App\Services\Learning\TeachingAssignmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TenantLearningAssignmentController extends Controller
{
    public function __construct(
        private StudentEnrollmentHandoffService $enrollmentHandoff,
        private TeachingAssignmentService $teachingAssignments,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var Center $center */
        $center = $request->attributes->get('current_center');
        $centerDate = now($center->timezone ?: config('app.timezone', 'UTC'))->toDateString();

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
                        'schedules',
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
            ->map(function (Course $course): array {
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
                    'cohorts' => $course->cohorts->map(function (Cohort $cohort): array {
                        $cohortTeachers = $cohort->teachingAssignments
                            ->where('assignment_scope', TeachingAssignment::SCOPE_COHORT)
                            ->filter(fn (TeachingAssignment $assignment) => $assignment->teacher !== null)
                            ->values();
                        $lead = $cohortTeachers->firstWhere('role', TeachingAssignment::ROLE_LEAD)
                            ?? $cohortTeachers->first();

                        return [
                            'id' => $cohort->id,
                            'name' => $cohort->name,
                            'code' => $cohort->code,
                            'status' => $cohort->status,
                            'capacity' => $cohort->capacity,
                            'starts_at' => $cohort->starts_at?->toIso8601String(),
                            'ends_at' => $cohort->ends_at?->toIso8601String(),
                            'location_label' => $cohort->location_label,
                            'schedules' => $cohort->schedules->map(fn (CohortSchedule $schedule) => ['day_of_week' => $schedule->day_of_week, 'start_time' => $schedule->start_time, 'end_time' => $schedule->end_time, 'location_label' => $schedule->location_label])->values(),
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
        $group = Cohort::query()->forCenter($centerModel->id)->whereKey($cohort)->firstOrFail();
        $validated = $request->validate(['schedules' => ['required', 'array', 'max:21'], 'schedules.*.day_of_week' => ['required', 'integer', 'between:1,7'], 'schedules.*.start_time' => ['required', 'date_format:H:i'], 'schedules.*.end_time' => ['required', 'date_format:H:i', 'after:schedules.*.start_time'], 'schedules.*.location_label' => ['nullable', 'string', 'max:150']]);
        $slots = collect($validated['schedules']);
        if ($slots->map(fn ($slot) => $slot['day_of_week'].'-'.$slot['start_time'])->unique()->count() !== $slots->count()) {
            throw ValidationException::withMessages(['schedules' => ['Duplicate weekly slots are not allowed.']]);
        }
        DB::transaction(function () use ($slots, $group, $centerModel): void {
            CohortSchedule::query()->where('center_id', $centerModel->id)->where('cohort_id', $group->id)->delete();
            foreach ($slots as $slot) {
                $group->schedules()->create($slot + ['center_id' => $centerModel->id]);
            }
        });

        return response()->json(['schedules' => $group->schedules()->get()]);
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

    /** @return array<string, mixed> */
    private function teachingAssignmentPayload(TeachingAssignment $assignment): array
    {
        return [
            'id' => $assignment->id,
            'center_id' => $assignment->center_id,
            'teacher_user_id' => $assignment->teacher_user_id,
            'course_id' => $assignment->course_id,
            'cohort_id' => $assignment->cohort_id,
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
