<?php

namespace App\Services\Learning;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class TeacherMembershipLockService
{
    /**
     * Lock center membership rows in ascending user ID order.
     *
     * @param  array<int, int>  $userIds
     * @return Collection<int, CenterUser>
     */
    public function lockMemberships(Center $center, array $userIds): Collection
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        sort($userIds, SORT_NUMERIC);

        if ($userIds === []) {
            return collect();
        }

        return CenterUser::query()
            ->where('center_id', $center->id)
            ->whereIn('user_id', $userIds)
            ->orderBy('user_id')
            ->lockForUpdate()
            ->get()
            ->keyBy('user_id');
    }

    /**
     * Validate teacher accounts and memberships after their membership rows are locked.
     *
     * @param  array<int, int>  $teacherIds
     */
    public function assertActiveTeachers(Center $center, array $teacherIds): void
    {
        $teacherIds = array_values(array_unique(array_map('intval', $teacherIds)));
        sort($teacherIds, SORT_NUMERIC);

        if ($teacherIds === []) {
            return;
        }

        $users = User::query()
            ->whereIn('id', $teacherIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $memberships = CenterUser::query()
            ->where('center_id', $center->id)
            ->whereIn('user_id', $teacherIds)
            ->orderBy('user_id')
            ->get()
            ->keyBy('user_id');

        foreach ($teacherIds as $teacherId) {
            $user = $users->get($teacherId);
            $membership = $memberships->get($teacherId);

            if (
                $user === null
                || $user->status !== 'active'
                || $membership === null
                || $membership->status !== 'active'
                || ! $membership->roles()->where('key', 'teacher')->exists()
            ) {
                throw ValidationException::withMessages([
                    'teacher_user_id' => ['All assigned slot teachers must have an active user account and active center membership with the teacher role.'],
                ]);
            }
        }
    }
}
