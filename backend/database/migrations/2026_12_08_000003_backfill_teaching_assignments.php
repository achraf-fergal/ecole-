<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $effectiveUntilColumn = Schema::hasColumn('teaching_assignments', 'effective_until')
            ? 'effective_until'
            : 'effective_to';

        DB::table('course_teachers')
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($effectiveUntilColumn): void {
                $payload = [];
                foreach ($rows as $row) {
                    $assignment = [
                        'center_id' => $row->center_id,
                        'teacher_user_id' => $row->teacher_user_id,
                        'course_id' => $row->course_id,
                        'cohort_id' => null,
                        'cohort_schedule_id' => null,
                        'assignment_scope' => 'course',
                        'role' => 'course_instructor',
                        'status' => 'active',
                        'effective_from' => null,
                        'assigned_by_user_id' => $row->assigned_by_user_id,
                        'ended_by_user_id' => null,
                        'notes' => null,
                        'source_type' => 'course_teachers',
                        'source_id' => $row->id,
                        'created_at' => $row->created_at ?? now(),
                        'updated_at' => $row->updated_at ?? now(),
                    ];
                    $assignment[$effectiveUntilColumn] = null;
                    $payload[] = $assignment;
                }

                if ($payload !== []) {
                    DB::table('teaching_assignments')->insertOrIgnore($payload);
                }
            });

        DB::table('cohorts')
            ->whereNotNull('teacher_user_id')
            ->orderBy('id')
            ->chunkById(200, function ($cohorts) use ($effectiveUntilColumn): void {
                $payload = [];
                foreach ($cohorts as $cohort) {
                    $status = match ($cohort->status) {
                        'draft' => 'scheduled',
                        'open', 'in_progress' => 'active',
                        'completed' => 'ended',
                        'cancelled' => 'cancelled',
                        default => throw new RuntimeException("Unsupported cohort status: {$cohort->status}"),
                    };

                    $assignment = [
                        'center_id' => $cohort->center_id,
                        'teacher_user_id' => $cohort->teacher_user_id,
                        'course_id' => $cohort->course_id,
                        'cohort_id' => $cohort->id,
                        'cohort_schedule_id' => null,
                        'assignment_scope' => 'cohort',
                        'role' => 'lead',
                        'status' => $status,
                        'effective_from' => null,
                        'assigned_by_user_id' => null,
                        'ended_by_user_id' => null,
                        'notes' => null,
                        'source_type' => 'cohorts',
                        'source_id' => $cohort->id,
                        'created_at' => $cohort->created_at ?? now(),
                        'updated_at' => $cohort->updated_at ?? now(),
                    ];
                    $assignment[$effectiveUntilColumn] = null;
                    $payload[] = $assignment;
                }

                if ($payload !== []) {
                    DB::table('teaching_assignments')->insertOrIgnore($payload);
                }
            });
    }

    public function down(): void
    {
        DB::table('teaching_assignments')
            ->whereIn('source_type', ['course_teachers', 'cohorts'])
            ->delete();
    }
};
