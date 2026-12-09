<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $invalidDateAssignment = DB::table('teaching_assignments')
            ->whereNotNull('effective_from')
            ->whereNotNull('effective_to')
            ->whereRaw('DATE(effective_to) <= DATE(effective_from)')
            ->value('id');
        if ($invalidDateAssignment !== null) {
            throw new RuntimeException("Teaching assignment {$invalidDateAssignment} has an end date that is not after its start date; repair it before migrating.");
        }

        $incompleteSourceAssignment = DB::table('teaching_assignments')
            ->where(function ($query): void {
                $query->where(function ($query): void {
                    $query->whereNull('source_type')->whereNotNull('source_id');
                })->orWhere(function ($query): void {
                    $query->whereNotNull('source_type')->whereNull('source_id');
                });
            })
            ->value('id');
        if ($incompleteSourceAssignment !== null) {
            throw new RuntimeException("Teaching assignment {$incompleteSourceAssignment} has an incomplete source pair; repair it before migrating.");
        }

        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS teaching_assignments_insert_check');
            DB::statement('DROP TRIGGER IF EXISTS teaching_assignments_update_check');
        } else {
            foreach ([
                'teaching_assignments_scope_check',
                'teaching_assignments_role_scope_check',
                'teaching_assignments_status_check',
                'teaching_assignments_dates_check',
            ] as $constraint) {
                DB::statement("ALTER TABLE teaching_assignments DROP CHECK {$constraint}");
            }
        }

        Schema::table('teaching_assignments', function (Blueprint $table): void {
            $table->renameColumn('effective_to', 'effective_until');
        });

        Schema::table('teaching_assignments', function (Blueprint $table): void {
            $table->date('effective_from')->nullable()->change();
            $table->date('effective_until')->nullable()->change();
            $table->timestamp('ended_at')->nullable();
            $table->string('end_reason', 255)->nullable();
        });

        DB::table('cohorts')
            ->select(['id', 'status'])
            ->whereNotNull('teacher_user_id')
            ->orderBy('id')
            ->chunkById(200, function ($cohorts): void {
                foreach ($cohorts as $cohort) {
                    $status = match ($cohort->status) {
                        'draft' => 'scheduled',
                        'open', 'in_progress' => 'active',
                        'completed' => 'ended',
                        'cancelled' => 'cancelled',
                        default => throw new RuntimeException("Unsupported cohort status: {$cohort->status}"),
                    };

                    DB::table('teaching_assignments')
                        ->where('source_type', 'cohorts')
                        ->where('source_id', $cohort->id)
                        ->update(['status' => $status]);
                }
            });

        $this->installIntegrityChecks();
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS teaching_assignments_insert_check');
            DB::statement('DROP TRIGGER IF EXISTS teaching_assignments_update_check');
        } else {
            foreach ([
                'teaching_assignments_scope_check',
                'teaching_assignments_role_scope_check',
                'teaching_assignments_status_check',
                'teaching_assignments_dates_check',
                'teaching_assignments_source_pair_check',
            ] as $constraint) {
                DB::statement("ALTER TABLE teaching_assignments DROP CHECK {$constraint}");
            }
        }

        Schema::table('teaching_assignments', function (Blueprint $table): void {
            $table->dropColumn(['ended_at', 'end_reason']);
            $table->renameColumn('effective_until', 'effective_to');
        });

        Schema::table('teaching_assignments', function (Blueprint $table): void {
            $table->timestamp('effective_from')->nullable()->change();
            $table->timestamp('effective_to')->nullable()->change();
        });

        $this->installIntegrityChecks(legacyDates: true, includeSourcePair: false);
    }

    private function installIntegrityChecks(bool $legacyDates = false, bool $includeSourcePair = true): void
    {
        $dateColumn = $legacyDates ? 'effective_to' : 'effective_until';
        $dateOperator = $legacyDates ? '>=' : '>';

        if (DB::connection()->getDriverName() === 'sqlite') {
            $sourceRule = $includeSourcePair
                ? ' AND ((NEW.source_type IS NULL AND NEW.source_id IS NULL) OR (NEW.source_type IS NOT NULL AND NEW.source_id IS NOT NULL))'
                : '';
            $rules = "(((NEW.assignment_scope = 'course' AND NEW.cohort_id IS NULL AND NEW.cohort_schedule_id IS NULL) OR (NEW.assignment_scope = 'cohort' AND NEW.cohort_id IS NOT NULL AND NEW.cohort_schedule_id IS NULL) OR (NEW.assignment_scope = 'schedule' AND NEW.cohort_id IS NOT NULL AND NEW.cohort_schedule_id IS NOT NULL)) AND ((NEW.assignment_scope = 'course' AND NEW.role = 'course_instructor') OR (NEW.assignment_scope IN ('cohort', 'schedule') AND NEW.role IN ('lead', 'co_teacher', 'assistant'))) AND (NEW.status IN ('scheduled', 'active', 'ended', 'cancelled')) AND (NEW.{$dateColumn} IS NULL OR NEW.effective_from IS NULL OR NEW.{$dateColumn} {$dateOperator} NEW.effective_from){$sourceRule})";
            DB::statement("CREATE TRIGGER teaching_assignments_insert_check BEFORE INSERT ON teaching_assignments WHEN NOT {$rules} BEGIN SELECT RAISE(ABORT, 'Invalid teaching assignment scope, role, status, dates, or source pair'); END");
            DB::statement("CREATE TRIGGER teaching_assignments_update_check BEFORE UPDATE ON teaching_assignments WHEN NOT {$rules} BEGIN SELECT RAISE(ABORT, 'Invalid teaching assignment scope, role, status, dates, or source pair'); END");

            return;
        }

        DB::statement("ALTER TABLE teaching_assignments ADD CONSTRAINT teaching_assignments_scope_check CHECK ((assignment_scope = 'course' AND cohort_id IS NULL AND cohort_schedule_id IS NULL) OR (assignment_scope = 'cohort' AND cohort_id IS NOT NULL AND cohort_schedule_id IS NULL) OR (assignment_scope = 'schedule' AND cohort_id IS NOT NULL AND cohort_schedule_id IS NOT NULL))");
        DB::statement("ALTER TABLE teaching_assignments ADD CONSTRAINT teaching_assignments_role_scope_check CHECK ((assignment_scope = 'course' AND role = 'course_instructor') OR (assignment_scope IN ('cohort', 'schedule') AND role IN ('lead', 'co_teacher', 'assistant')))");
        DB::statement("ALTER TABLE teaching_assignments ADD CONSTRAINT teaching_assignments_status_check CHECK (status IN ('scheduled', 'active', 'ended', 'cancelled'))");
        DB::statement("ALTER TABLE teaching_assignments ADD CONSTRAINT teaching_assignments_dates_check CHECK ({$dateColumn} IS NULL OR effective_from IS NULL OR {$dateColumn} {$dateOperator} effective_from)");

        if ($includeSourcePair) {
            DB::statement('ALTER TABLE teaching_assignments ADD CONSTRAINT teaching_assignments_source_pair_check CHECK ((source_type IS NULL AND source_id IS NULL) OR (source_type IS NOT NULL AND source_id IS NOT NULL))');
        }
    }
};
