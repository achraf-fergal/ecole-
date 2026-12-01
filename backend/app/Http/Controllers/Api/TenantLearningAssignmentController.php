<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Cohort;
use App\Models\CohortSchedule;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TenantLearningAssignmentController extends Controller
{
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
            ->get(['id', 'center_id', 'title', 'slug', 'study_format', 'enrollment_mode'])
            ->map(fn (Course $course) => [
                'id' => $course->id,
                'title' => $course->title,
                'slug' => $course->slug,
                'study_format' => $course->study_format,
                'enrollment_mode' => $course->enrollment_mode,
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

        return response()->json(['courses' => $courses]);
    }

    public function enrollStudent(Request $request, string $center, int $cohort): JsonResponse
    {
        $centerModel = $request->attributes->get('current_center');
        abort_unless($centerModel instanceof Center, 404);
        $group = Cohort::query()->forCenter($centerModel->id)->whereKey($cohort)->firstOrFail();
        abort_if(in_array($group->status, [Cohort::STATUS_DRAFT, Cohort::STATUS_COMPLETED, Cohort::STATUS_CANCELLED], true), 422, 'This group is not accepting student assignments.');

        $validated = $request->validate(['user_id' => ['required', 'integer', 'exists:users,id']]);
        $student = User::query()->whereKey($validated['user_id'])->where('status', User::STATUS_ACTIVE)->firstOrFail();

        $enrollment = DB::transaction(function () use ($centerModel, $group, $student, $request): Enrollment {
            $membership = CenterUser::query()
                ->where('center_id', $centerModel->id)
                ->where('user_id', $student->id)
                ->where('status', 'active')
                ->first();
            if (! $membership) {
                throw ValidationException::withMessages(['user_id' => ['Select an active member of this center.']]);
            }
            $studentRole = Role::query()->where('key', 'student')->firstOrFail();
            $membership->roles()->syncWithoutDetaching([$studentRole->id]);

            $profile = StudentProfile::query()->firstOrCreate(
                ['center_id' => $centerModel->id, 'user_id' => $student->id],
                ['student_code' => 'STU-'.Str::upper((string) Str::ulid()), 'status' => StudentProfile::STATUS_ACTIVE]
            );
            if (! $profile->isActive()) {
                throw ValidationException::withMessages(['user_id' => ['This user has an inactive student profile in this center.']]);
            }

            $enrollment = Enrollment::query()->firstOrNew([
                'center_id' => $centerModel->id,
                'course_id' => $group->course_id,
                'student_profile_id' => $profile->id,
                'cohort_id' => $group->id,
            ]);
            if ((! $enrollment->exists || ! $enrollment->isActiveAt()) && $group->enrollments()->activeAt()->count() >= $group->capacity) {
                throw ValidationException::withMessages(['cohort_id' => ['This group has reached its capacity.']]);
            }

            $enrollment->fill([
                'granted_by_user_id' => $this->grantorUserId($centerModel, $request),
                'status' => Enrollment::STATUS_ACTIVE,
                'start_at' => now(),
                'end_at' => null,
            ])->save();

            return $enrollment;
        });

        return response()->json([
            'message' => 'Student linked to the training group successfully.',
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
        $validated = $request->validate(['user_id' => ['required', 'integer', 'exists:users,id'], 'cohort_id' => ['nullable', 'integer']]);
        if ($courseModel->enrollment_mode === 'cohort_based' && empty($validated['cohort_id'])) {
            throw ValidationException::withMessages(['cohort_id' => ['Choose a class group for this course.']]);
        }
        if ($courseModel->enrollment_mode === 'individual' && ! empty($validated['cohort_id'])) {
            throw ValidationException::withMessages(['cohort_id' => ['This course uses individual enrollment.']]);
        }
        $student = User::query()->whereKey($validated['user_id'])->where('status', User::STATUS_ACTIVE)->firstOrFail();
        $enrollment = DB::transaction(function () use ($centerModel, $courseModel, $validated, $student, $request): Enrollment {
            $membership = CenterUser::query()->where('center_id', $centerModel->id)->where('user_id', $student->id)->where('status', 'active')->first();
            if (! $membership) {
                throw ValidationException::withMessages(['user_id' => ['Select an active member of this center.']]);
            }
            $membership->roles()->syncWithoutDetaching([Role::query()->where('key', 'student')->firstOrFail()->id]);
            $profile = StudentProfile::query()->firstOrCreate(
                ['center_id' => $centerModel->id, 'user_id' => $student->id],
                ['student_code' => 'STU-'.Str::upper((string) Str::ulid()), 'status' => StudentProfile::STATUS_ACTIVE]
            );
            if (! $profile->isActive()) {
                throw ValidationException::withMessages(['user_id' => ['This user has an inactive student profile in this center.']]);
            }
            $group = null;
            if (! empty($validated['cohort_id'])) {
                $group = Cohort::query()->forCenter($centerModel->id)->where('course_id', $courseModel->id)->whereKey($validated['cohort_id'])->lockForUpdate()->firstOrFail();
                abort_unless(in_array($group->status, [Cohort::STATUS_OPEN, Cohort::STATUS_IN_PROGRESS], true), 422, 'This class group is not accepting students.');
                if ($group->enrollments()->activeAt()->count() >= $group->capacity) {
                    throw ValidationException::withMessages(['cohort_id' => ['This group has reached its capacity.']]);
                }
            }
            $enrollment = Enrollment::query()->firstOrNew([
                'center_id' => $centerModel->id, 'course_id' => $courseModel->id,
                'student_profile_id' => $profile->id, 'cohort_id' => $group?->id,
            ]);
            $enrollment->fill(['granted_by_user_id' => $this->grantorUserId($centerModel, $request), 'status' => Enrollment::STATUS_ACTIVE, 'start_at' => now(), 'end_at' => null])->save();

            return $enrollment;
        });

        return response()->json(['message' => 'Student enrolled successfully.', 'enrollment' => ['id' => $enrollment->id, 'status' => $enrollment->status]], 201);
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
        $row = DB::transaction(function () use ($centerModel, $enrollment, $validated, $request): Enrollment {
            $row = Enrollment::query()->forCenter($centerModel->id)->whereKey($enrollment)->lockForUpdate()->firstOrFail();
            if (array_key_exists('cohort_id', $validated) && (int) $validated['cohort_id'] !== (int) $row->cohort_id) {
                abort_unless($validated['status'] === Enrollment::STATUS_ACTIVE, 422, 'A group move must keep the enrollment active.');
                $course = Course::query()->forCenter($centerModel->id)->whereKey($row->course_id)->firstOrFail();
                abort_unless($course->enrollment_mode === 'cohort_based' && $validated['cohort_id'] !== null, 422, 'This course requires a class group to move the student.');
                $targetGroup = Cohort::query()->forCenter($centerModel->id)->where('course_id', $course->id)->whereKey($validated['cohort_id'])->lockForUpdate()->firstOrFail();
                abort_unless(in_array($targetGroup->status, [Cohort::STATUS_OPEN, Cohort::STATUS_IN_PROGRESS], true), 422, 'The target class group is not accepting students.');
                $alreadyInTarget = Enrollment::query()->where('center_id', $centerModel->id)->where('course_id', $course->id)
                    ->where('student_profile_id', $row->student_profile_id)->where('cohort_id', $targetGroup->id)->activeAt()->exists();
                if ($alreadyInTarget) {
                    throw ValidationException::withMessages(['cohort_id' => ['The student already has an active enrollment in this class group.']]);
                }
                if ($targetGroup->enrollments()->activeAt()->count() >= $targetGroup->capacity) {
                    throw ValidationException::withMessages(['cohort_id' => ['The target class group has reached its capacity.']]);
                }
                if ($row->status === Enrollment::STATUS_ACTIVE) {
                    $row->update(['status' => Enrollment::STATUS_CANCELLED, 'end_at' => now()]);
                }
                $target = Enrollment::query()->firstOrNew([
                    'center_id' => $centerModel->id,
                    'course_id' => $course->id,
                    'student_profile_id' => $row->student_profile_id,
                    'cohort_id' => $targetGroup->id,
                ]);
                $target->fill([
                    'granted_by_user_id' => $this->grantorUserId($centerModel, $request),
                    'status' => Enrollment::STATUS_ACTIVE,
                    'start_at' => now(),
                    'end_at' => null,
                ])->save();

                return $target;
            }
            if ($validated['status'] === Enrollment::STATUS_ACTIVE && ! $row->isActiveAt() && $row->cohort_id !== null) {
                $group = Cohort::query()->forCenter($centerModel->id)->where('course_id', $row->course_id)->whereKey($row->cohort_id)->lockForUpdate()->firstOrFail();
                abort_unless(in_array($group->status, [Cohort::STATUS_OPEN, Cohort::STATUS_IN_PROGRESS], true), 422, 'This class group is not accepting reactivated enrollments.');
                if ($group->enrollments()->activeAt()->count() >= $group->capacity) {
                    throw ValidationException::withMessages(['status' => ['The class group has reached its capacity.']]);
                }
            }
            $changes = ['status' => $validated['status']];
            if ($validated['status'] === Enrollment::STATUS_ACTIVE && ! $row->isActiveAt()) {
                $changes['start_at'] = now();
                $changes['end_at'] = null;
            }
            $row->update($changes);

            return $row;
        });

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
        $group = Cohort::query()->forCenter($centerModel->id)->whereKey($cohort)->firstOrFail();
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
        if (isset($validated['status']) && $validated['status'] !== $group->status) {
            $allowed = [
                Cohort::STATUS_DRAFT => [Cohort::STATUS_OPEN, Cohort::STATUS_CANCELLED],
                Cohort::STATUS_OPEN => [Cohort::STATUS_IN_PROGRESS, Cohort::STATUS_COMPLETED, Cohort::STATUS_CANCELLED],
                Cohort::STATUS_IN_PROGRESS => [Cohort::STATUS_COMPLETED, Cohort::STATUS_CANCELLED],
                Cohort::STATUS_COMPLETED => [],
                Cohort::STATUS_CANCELLED => [],
            ];
            abort_unless(in_array($validated['status'], $allowed[$group->status] ?? [], true), 422, 'This class group status transition is not allowed.');
        }
        if (isset($validated['capacity']) && $validated['capacity'] < $group->enrollments()->activeAt()->count()) {
            throw ValidationException::withMessages(['capacity' => ['Capacity cannot be lower than the active roster.']]);
        }
        $group->update($validated);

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

    private function grantorUserId(Center $center, Request $request): ?int
    {
        $userId = $request->user()?->id;
        if ($userId === null) {
            return null;
        }

        $isCenterMember = CenterUser::query()
            ->where('center_id', $center->id)
            ->where('user_id', $userId)
            ->exists();

        return $isCenterMember ? (int) $userId : null;
    }
}
