<?php

namespace App\Console\Commands;

use App\Models\Center;
use App\Services\Learning\TeachingAssignmentService;
use Illuminate\Console\Command;

class ReconcileLegacyTeachingAssignmentsCommand extends Command
{
    protected $signature = 'teaching-assignments:reconcile-legacy {--center= : Optional center slug}';

    protected $description = 'Reconcile course_teachers and cohorts.teacher_user_id mirrors from effective teaching_assignments';

    public function handle(TeachingAssignmentService $service): int
    {
        $centerSlug = $this->option('center');

        $centers = Center::query()
            ->when(is_string($centerSlug) && $centerSlug !== '', fn ($q) => $q->where('slug', $centerSlug))
            ->orderBy('id')
            ->get();

        foreach ($centers as $center) {
            $service->reconcileLegacyCompatibility($center);
        }

        $this->info("Reconciled legacy teaching assignment mirrors for {$centers->count()} center(s).");

        return self::SUCCESS;
    }
}
