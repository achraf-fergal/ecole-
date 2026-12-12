<?php

namespace App\Services\Learning;

use App\Exceptions\ScheduleVersionConflictException;
use App\Models\Center;
use App\Models\Cohort;
use App\Models\CohortScheduleVersion;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WithdrawCohortScheduleVersionService
{
    /**
     * Withdraw a future published schedule version, preserving all slots and assignments.
     */
    public function withdraw(
        Center $center,
        Cohort $cohort,
        CohortScheduleVersion $version,
        User $actor,
        string $reason,
    ): CohortScheduleVersion {
        $trimmedReason = trim($reason);
        if ($trimmedReason === '' || mb_strlen($trimmedReason) > 500) {
            throw ValidationException::withMessages([
                'reason' => ['A withdrawal reason (1-500 characters) is required.'],
            ]);
        }

        if ((int) $cohort->center_id !== (int) $center->id) {
            throw ValidationException::withMessages([
                'cohort_id' => ['Cohort does not belong to this center.'],
            ]);
        }

        return DB::transaction(function () use ($center, $cohort, $version, $actor, $trimmedReason): CohortScheduleVersion {
            Cohort::query()
                ->forCenter($center->id)
                ->whereKey($cohort->id)
                ->lockForUpdate()
                ->firstOrFail();

            /** @var CohortScheduleVersion $lockedVersion */
            $lockedVersion = CohortScheduleVersion::query()
                ->where('center_id', $center->id)
                ->where('cohort_id', $cohort->id)
                ->whereKey($version->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedVersion->status !== CohortScheduleVersion::STATUS_PUBLISHED) {
                throw new ScheduleVersionConflictException(
                    'invalid_lifecycle_state',
                    'Only a future published schedule version can be withdrawn.',
                    409
                );
            }

            $nowUtc = Carbon::now('UTC');
            if (
                $lockedVersion->effective_from_at_utc === null
                || $lockedVersion->effective_from_at_utc->copy()->setTimezone('UTC')->lessThanOrEqualTo($nowUtc)
            ) {
                throw new ScheduleVersionConflictException(
                    'cannot_withdraw_active_or_past_version',
                    'Active or past published schedule versions cannot be withdrawn.',
                    409
                );
            }

            $lockedVersion->update([
                'status' => CohortScheduleVersion::STATUS_WITHDRAWN,
                'withdrawn_at' => $nowUtc->format('Y-m-d H:i:s'),
                'withdrawn_by_user_id' => $actor->id,
                'withdraw_reason' => $trimmedReason,
            ]);

            return $lockedVersion->fresh(['schedules']);
        }, 3);
    }
}
