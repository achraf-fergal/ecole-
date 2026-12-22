<?php

namespace App\Services;

use App\Models\Center;
use App\Models\CenterUser;
use Illuminate\Validation\ValidationException;

class CenterAdminIntegrityService
{
    public function assertAnotherActiveCenterAdminRemains(
        Center $center,
        CenterUser $membership,
        string $field,
        bool $platformOverride = false,
    ): void {
        if (
            $platformOverride
            || $membership->status !== 'active'
            || ! $membership->roles()->where('key', 'center_admin')->lockForUpdate()->exists()
        ) {
            return;
        }

        $otherAdmins = CenterUser::query()
            ->where('center_id', $center->id)
            ->where('user_id', '!=', $membership->user_id)
            ->where('status', 'active')
            ->whereHas('roles', fn ($query) => $query->where('key', 'center_admin'))
            ->orderBy('user_id')
            ->lockForUpdate()
            ->get(['id', 'user_id']);

        if ($otherAdmins->isEmpty()) {
            throw ValidationException::withMessages([
                $field => ['Cannot remove the only remaining Center Admin for this center.'],
            ]);
        }
    }
}
