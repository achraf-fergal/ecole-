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
     * Lock user rows in ascending ID order before center memberships.
     *
     * @param  array<int, int>  $userIds
     * @return Collection<int, User>
     */
    public function lockUsers(array $userIds): Collection
    {
        $userIds = $this->sortedIds($userIds);
        if ($userIds === []) {
            return collect();
        }

        return User::query()
            ->whereIn('id', $userIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    /**
     * Lock one center's membership rows in ascending user ID order.
     *
     * Call lockUsers() first so absent memberships are serialized by the user row.
     *
     * @param  array<int, int>  $userIds
     * @return Collection<int, CenterUser>
     */
    public function lockMemberships(Center $center, array $userIds): Collection
    {
        $userIds = $this->sortedIds($userIds);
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
     * Lock a user's membership rows across centers in ascending center ID order.
     *
     * @return Collection<int, CenterUser>
     */
    public function lockMembershipsForUser(int $userId): Collection
    {
        return CenterUser::query()
            ->where('user_id', $userId)
            ->orderBy('center_id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * Lock all known user rows before their center membership rows.
     *
     * @param  array<int, int>  $userIds
     * @return Collection<int, CenterUser>
     */
    public function lockTeacherRows(Center $center, array $userIds): Collection
    {
        $this->lockUsers($userIds);

        return $this->lockMemberships($center, $userIds);
    }

    /**
     * Validate teacher accounts and memberships after acquiring their locks.
     *
     * Lock order for schedule and assignment transactions is Course, Cohort,
     * Version when needed, User, CenterUser, TeachingAssignment, then Version
     * interval rows. Membership-only writers use User then CenterUser.
     *
     * @param  array<int, int>  $teacherIds
     */
    public function assertActiveTeachers(Center $center, array $teacherIds): void
    {
        $teacherIds = $this->sortedIds($teacherIds);
        if ($teacherIds === []) {
            return;
        }

        $users = $this->lockUsers($teacherIds);
        $memberships = $this->lockMemberships($center, $teacherIds);

        foreach ($teacherIds as $teacherId) {
            $user = $users->get($teacherId);
            $membership = $memberships->get($teacherId);
            $hasTeacherRole = $membership !== null
                && $membership->roles()
                    ->where('key', 'teacher')
                    ->lockForUpdate()
                    ->get(['roles.id'])
                    ->isNotEmpty();

            if (
                $user === null
                || $user->status !== User::STATUS_ACTIVE
                || $membership === null
                || $membership->status !== 'active'
                || ! $hasTeacherRole
            ) {
                throw ValidationException::withMessages([
                    'teacher_user_id' => ['All assigned slot teachers must have an active user account and active center membership with the teacher role.'],
                ]);
            }
        }
    }

    /**
     * @param  array<int, int>  $ids
     * @return array<int, int>
     */
    private function sortedIds(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids, SORT_NUMERIC);

        return $ids;
    }
}
