<?php

namespace App\Services\Learning;

use App\Models\Center;
use App\Models\Enrollment;
use App\Models\StudentProfile;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

class CenterActiveEnrollmentQuery
{
    /**
     * Apply the exact rules used by the dashboard active-enrollment KPI.
     * The result counts enrollment rows, not unique student profiles.
     */
    public function apply(Builder $query, Center $center, CarbonInterface $at): Builder
    {
        $model = $query->getModel();

        return $query
            ->where($model->qualifyColumn('center_id'), $center->id)
            ->where($model->qualifyColumn('status'), Enrollment::STATUS_ACTIVE)
            ->where($model->qualifyColumn('start_at'), '<=', $at)
            ->where(function (Builder $dates) use ($model, $at): void {
                $dates->whereNull($model->qualifyColumn('end_at'))
                    ->orWhere($model->qualifyColumn('end_at'), '>=', $at);
            })
            ->whereHas('studentProfile', function (Builder $profiles) use ($center): void {
                $profiles->where('center_id', $center->id)
                    ->where('status', StudentProfile::STATUS_ACTIVE)
                    ->whereHas('user', function (Builder $users) use ($center): void {
                        $users->where('status', User::STATUS_ACTIVE)
                            ->whereHas('centerMemberships', function (Builder $memberships) use ($center): void {
                                $memberships->where('center_id', $center->id)
                                    ->where('status', 'active')
                                    ->whereHas('roles', fn (Builder $roles) => $roles->where('key', 'student'));
                            });
                    });
            });
    }
}
