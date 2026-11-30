<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Cohort;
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
            ->with(['cohorts' => function ($query) {
                $query->whereIn('status', [Cohort::STATUS_OPEN, Cohort::STATUS_IN_PROGRESS])
                    ->with('teacher:id,name,email')
                    ->withCount(['enrollments as active_enrollment_count' => fn ($enrollments) => $enrollments->activeAt()]);
            }])
            ->orderBy('title')
            ->get(['id', 'center_id', 'title', 'slug'])
            ->map(fn (Course $course) => [
                'id' => $course->id,
                'title' => $course->title,
                'slug' => $course->slug,
                'cohorts' => $course->cohorts->map(fn (Cohort $cohort) => [
                    'id' => $cohort->id,
                    'name' => $cohort->name,
                    'status' => $cohort->status,
                    'capacity' => $cohort->capacity,
                    'active_enrollment_count' => $cohort->active_enrollment_count,
                    'teacher' => $cohort->teacher ? [
                        'id' => $cohort->teacher->id,
                        'name' => $cohort->teacher->name,
                        'email' => $cohort->teacher->email,
                    ] : null,
                ])->values(),
            ])->values();

        $members = User::query()
            ->where('status', User::STATUS_ACTIVE)
            ->whereHas('centerMemberships', function ($membership) use ($center) {
                $membership->where('center_id', $center->id)
                    ->where('status', 'active');
            })
            ->with(['centerMemberships' => function ($membership) use ($center) {
                $membership->where('center_id', $center->id)->where('status', 'active')->with('roles');
            }])
            ->orderBy('name')
            ->get(['id', 'name', 'email'])
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'roles' => $user->centerMemberships->flatMap(fn ($membership) => $membership->roles->pluck('key'))->unique()->values(),
            ])->values();

        return response()->json(['courses' => $courses, 'members' => $members]);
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
                'student_profile_id' => $profile->id,
                'cohort_id' => $group->id,
            ]);
            if ((! $enrollment->exists || ! $enrollment->isActiveAt()) && $group->enrollments()->activeAt()->count() >= $group->capacity) {
                throw ValidationException::withMessages(['cohort_id' => ['This group has reached its capacity.']]);
            }

            $enrollment->fill([
                'granted_by_user_id' => $request->user()?->id,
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
