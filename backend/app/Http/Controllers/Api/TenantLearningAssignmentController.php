<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Cohort;
use App\Models\CohortSchedule;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\Admissions\StudentEnrollmentHandoffService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TenantLearningAssignmentController extends Controller
{
    public function __construct(private StudentEnrollmentHandoffService $enrollmentHandoff) {}

    public function index(Request $request): JsonResponse
    {
        /** @var Center $center */
        $center = $request->attributes->get('current_center');

        $courses = Course::query()
            ->forCenter($center->id)
            ->published()
            ->with(['teachers:id,name,email', 'cohorts' => function ($query) {
                $query->with(['teacher:id,name,email', 'schedules'])
                    ->withCount(['enrollments as active_enrollment_count' => fn ($enrollments) => $enrollments->activeAt()]);
            }])
            ->withCount(['enrollments as active_student_count' => fn ($enrollments) => $enrollments->activeAt()])
            ->orderBy('title')
            ->get(['id', 'center_id', 'title', 'slug', 'study_format', 'enrollment_mode', 'pricing_mode'])
            ->map(fn (Course $course) => [
                'id' => $course->id,
                'title' => $course->title,
                'slug' => $course->slug,
                'study_format' => $course->study_format,
                'enrollment_mode' => $course->enrollment_mode,
                'pricing_mode' => $course->pricing_mode ?? Course::PRICING_UPON_REQUEST,
                'active_student_count' => $course->active_student_count,
                'teachers' => $course->teachers->map(fn (User $teacher) => ['id' => $teacher->id, 'name' => $teacher->name, 'email' => $teacher->email])->values(),
                'cohorts' => $course->cohorts->map(fn (Cohort $cohort) => [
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
                    'teacher' => $cohort->teacher ? [
                        'id' => $cohort->teacher->id,
                        'name' => $cohort->teacher->name,
                        'email' => $cohort->teacher->email,
                    ] : null,
                ])->values(),
            ])->values();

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
            return response()->json(['teachers' => $courseModel->teachers()->orderBy('name')->get(['users.id', 'name', 'email'])]);
        }
        $validated = $request->validate(['teacher_user_id' => ['required', 'integer', 'exists:users,id']]);
        $teacher = User::query()->whereKey($validated['teacher_user_id'])->where('status', User::STATUS_ACTIVE)->firstOrFail();
        $this->assertCenterRole($centerModel, $teacher, 'teacher');
        $courseModel->teachers()->syncWithoutDetaching([$teacher->id => ['center_id' => $centerModel->id, 'assigned_by_user_id' => $request->user()?->id]]);

        return response()->json(['message' => 'Teacher assigned to course.']);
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
        $courseModel->teachers()->wherePivot('center_id', $centerModel->id)->detach($teacher);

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
        if (isset($validated['teacher_user_id'])) {
            $teacher = User::query()->whereKey($validated['teacher_user_id'])->where('status', User::STATUS_ACTIVE)->firstOrFail();
            $this->assertCenterRole($centerModel, $teacher, 'teacher');
        }
        $group = $this->enrollmentHandoff->updateCohort($centerModel, $cohort, $validated);

        return response()->json(['cohort' => $group->fresh()]);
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
        $teacher = User::query()->whereKey($validated['teacher_user_id'])->where('status', User::STATUS_ACTIVE)->firstOrFail();
        $this->assertCenterRole($centerModel, $teacher, 'teacher');
        $group->update(['teacher_user_id' => $teacher->id]);

        return response()->json([
            'message' => 'Teacher linked to the training group successfully.',
            'teacher' => ['id' => $teacher->id, 'name' => $teacher->name, 'email' => $teacher->email],
        ]);
    }

    private function assertCenterRole(Center $center, User $user, string $role): void
    {
        $hasRole = CenterUser::query()
            ->where('center_id', $center->id)
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->whereHas('roles', fn ($roles) => $roles->where('key', $role))
            ->exists();

        if (! $hasRole) {
            throw ValidationException::withMessages(['user_id' => ["Select an active center member with the {$role} role."]]);
        }
    }

}
