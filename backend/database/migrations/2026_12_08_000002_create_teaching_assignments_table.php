<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cohort_schedules', function (Blueprint $table): void {
            $table->unique(
                ['center_id', 'cohort_id', 'id'],
                'cohort_schedules_center_cohort_id_unique'
            );
        });

        Schema::create('teaching_assignments', function (Blueprint $table): void {
            $table->id();

            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('teacher_user_id');
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('cohort_id')->nullable();
            $table->unsignedBigInteger('cohort_schedule_id')->nullable();

            $table->string('assignment_scope', 20);
            $table->string('role', 30);
            $table->string('status', 20)->default('active');

            $table->timestamp('effective_from')->nullable();
            $table->timestamp('effective_to')->nullable();

            $table->unsignedBigInteger('assigned_by_user_id')->nullable();
            $table->unsignedBigInteger('ended_by_user_id')->nullable();
            $table->string('notes', 500)->nullable();

            $table->string('source_type', 30)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();

            $table->timestamps();

            $table->unique(
                ['source_type', 'source_id'],
                'teaching_assignments_source_unique'
            );

            $table->index(
                ['center_id', 'teacher_user_id', 'status'],
                'teaching_assignments_teacher_status_idx'
            );

            $table->index(
                ['center_id', 'course_id', 'cohort_id', 'status'],
                'teaching_assignments_course_cohort_idx'
            );

            $table->index(
                ['center_id', 'cohort_schedule_id', 'status'],
                'teaching_assignments_schedule_idx'
            );

            $table->foreign('center_id', 'teaching_assignments_center_fk')
                ->references('id')
                ->on('centers')
                ->restrictOnDelete();

            $table->foreign(['center_id', 'teacher_user_id'], 'teaching_assignments_teacher_fk')
                ->references(['center_id', 'user_id'])
                ->on('center_user')
                ->restrictOnDelete();

            $table->foreign(['center_id', 'course_id'], 'teaching_assignments_course_fk')
                ->references(['center_id', 'id'])
                ->on('courses')
                ->restrictOnDelete();

            $table->foreign(['center_id', 'course_id', 'cohort_id'], 'teaching_assignments_cohort_fk')
                ->references(['center_id', 'course_id', 'id'])
                ->on('cohorts')
                ->restrictOnDelete();

            $table->foreign(['center_id', 'cohort_id', 'cohort_schedule_id'], 'teaching_assignments_schedule_fk')
                ->references(['center_id', 'cohort_id', 'id'])
                ->on('cohort_schedules')
                ->restrictOnDelete();

            $table->foreign('assigned_by_user_id', 'teaching_assignments_assigned_by_fk')
                ->references('id')
                ->on('users')
                ->nullOnDelete();

            $table->foreign('ended_by_user_id', 'teaching_assignments_ended_by_fk')
                ->references('id')
                ->on('users')
                ->nullOnDelete();
        });

        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement(
                "CREATE TRIGGER teaching_assignments_insert_check BEFORE INSERT ON teaching_assignments WHEN NOT (((NEW.assignment_scope = 'course' AND NEW.cohort_id IS NULL AND NEW.cohort_schedule_id IS NULL) OR (NEW.assignment_scope = 'cohort' AND NEW.cohort_id IS NOT NULL AND NEW.cohort_schedule_id IS NULL) OR (NEW.assignment_scope = 'schedule' AND NEW.cohort_id IS NOT NULL AND NEW.cohort_schedule_id IS NOT NULL)) AND ((NEW.assignment_scope = 'course' AND NEW.role = 'course_instructor') OR (NEW.assignment_scope IN ('cohort', 'schedule') AND NEW.role IN ('lead', 'co_teacher', 'assistant'))) AND (NEW.status IN ('scheduled', 'active', 'ended', 'cancelled')) AND (NEW.effective_to IS NULL OR NEW.effective_from IS NULL OR NEW.effective_to >= NEW.effective_from)) BEGIN SELECT RAISE(ABORT, 'Invalid teaching assignment scope, role, status, or dates'); END"
            );
            DB::statement(
                "CREATE TRIGGER teaching_assignments_update_check BEFORE UPDATE ON teaching_assignments WHEN NOT (((NEW.assignment_scope = 'course' AND NEW.cohort_id IS NULL AND NEW.cohort_schedule_id IS NULL) OR (NEW.assignment_scope = 'cohort' AND NEW.cohort_id IS NOT NULL AND NEW.cohort_schedule_id IS NULL) OR (NEW.assignment_scope = 'schedule' AND NEW.cohort_id IS NOT NULL AND NEW.cohort_schedule_id IS NOT NULL)) AND ((NEW.assignment_scope = 'course' AND NEW.role = 'course_instructor') OR (NEW.assignment_scope IN ('cohort', 'schedule') AND NEW.role IN ('lead', 'co_teacher', 'assistant'))) AND (NEW.status IN ('scheduled', 'active', 'ended', 'cancelled')) AND (NEW.effective_to IS NULL OR NEW.effective_from IS NULL OR NEW.effective_to >= NEW.effective_from)) BEGIN SELECT RAISE(ABORT, 'Invalid teaching assignment scope, role, status, or dates'); END"
            );
        } else {
            DB::statement(
                "ALTER TABLE teaching_assignments ADD CONSTRAINT teaching_assignments_scope_check CHECK ((assignment_scope = 'course' AND cohort_id IS NULL AND cohort_schedule_id IS NULL) OR (assignment_scope = 'cohort' AND cohort_id IS NOT NULL AND cohort_schedule_id IS NULL) OR (assignment_scope = 'schedule' AND cohort_id IS NOT NULL AND cohort_schedule_id IS NOT NULL))"
            );

            DB::statement(
                "ALTER TABLE teaching_assignments ADD CONSTRAINT teaching_assignments_role_scope_check CHECK ((assignment_scope = 'course' AND role = 'course_instructor') OR (assignment_scope IN ('cohort', 'schedule') AND role IN ('lead', 'co_teacher', 'assistant')))"
            );

            DB::statement(
                "ALTER TABLE teaching_assignments ADD CONSTRAINT teaching_assignments_status_check CHECK (status IN ('scheduled', 'active', 'ended', 'cancelled'))"
            );

            DB::statement(
                'ALTER TABLE teaching_assignments ADD CONSTRAINT teaching_assignments_dates_check CHECK (effective_to IS NULL OR effective_from IS NULL OR effective_to >= effective_from)'
            );
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS teaching_assignments_insert_check');
            DB::statement('DROP TRIGGER IF EXISTS teaching_assignments_update_check');
        }

        Schema::dropIfExists('teaching_assignments');

        Schema::table('cohort_schedules', function (Blueprint $table): void {
            $table->dropUnique('cohort_schedules_center_cohort_id_unique');
        });
    }
};
