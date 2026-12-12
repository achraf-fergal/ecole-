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

class DiscardCohortScheduleVersionService
{
    /**
     * Discard a Draft schedule version while retaining its complete parent and child snapshot.
     */
    public function discard(
        Center $center,
        Cohort $cohort,
        CohortScheduleVersion $version,
        User $actor,
        string $reason,
    ): CohortScheduleVersion {
        $trimmedReason = trim($reason);
        if ($trimmedReason === '' || mb_strlen($trimmedReason) > 500) {
            throw ValidationException::withMessages([
                'reason' => ['A discard reason (1-500 characters) is required.'],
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

            if ($lockedVersion->status !== CohortScheduleVersion::STATUS_DRAFT) {
                throw new ScheduleVersionConflictException(
                    'invalid_lifecycle_state',
                    'Only a draft schedule version can be discarded.',
                    409
                );
            }

            $lockedVersion->update([
                'status' => CohortScheduleVersion::STATUS_DISCARDED,
                'discarded_at' => Carbon::now('UTC')->format('Y-m-d H:i:s'),
                'discarded_by_user_id' => $actor->id,
                'discard_reason' => $trimmedReason,
                'lock_version' => ((int) $lockedVersion->lock_version) + 1,
            ]);

            return $lockedVersion->fresh(['schedules']);
        }, 3);
    }
}
