<?php

namespace App\Services\Learning;

use App\Models\Center;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class StudentLearningActivityService
{
    public function cutoffFor(Center $center, int $inactiveDays): Carbon
    {
        $timezone = $center->timezone ?: config('app.timezone', 'UTC');

        return Carbon::now($timezone)->subDays($inactiveDays)->utc();
    }

    /**
     * Exclude profiles with recent lesson-level OR step-level activity.
     * The cutoff is a UTC instant derived from the Center timezone.
     */
    public function applyInactiveFilter(
        Builder $profiles,
        Center $center,
        CarbonInterface $cutoffUtc
    ): Builder {
        return $profiles
            ->whereNotExists(function ($query) use ($center, $cutoffUtc): void {
                $query->selectRaw('1')
                    ->from('lesson_progresses as lp')
                    ->whereColumn('lp.student_profile_id', 'student_profiles.id')
                    ->where('lp.center_id', $center->id)
                    ->whereNotNull('lp.last_accessed_at')
                    ->where('lp.last_accessed_at', '>=', $cutoffUtc);
            })
            ->whereNotExists(function ($query) use ($center, $cutoffUtc): void {
                $query->selectRaw('1')
                    ->from('lesson_step_progresses as lsp')
                    ->whereColumn('lsp.student_profile_id', 'student_profiles.id')
                    ->where('lsp.center_id', $center->id)
                    ->whereNotNull('lsp.last_accessed_at')
                    ->where('lsp.last_accessed_at', '>=', $cutoffUtc);
            });
    }
}
