<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('courses', function (Blueprint $table): void {
            $table->string('enrollment_mode', 20)->default('cohort_based');
        });

        DB::table('courses')->where('study_format', 'online')->update(['enrollment_mode' => 'individual']);
        DB::table('courses')->whereIn('id', DB::table('cohorts')->select('course_id'))
            ->update(['enrollment_mode' => 'cohort_based']);

        Schema::table('cohorts', function (Blueprint $table): void {
            $table->unique(['center_id', 'course_id', 'id'], 'cohorts_center_course_id_unique');
        });

        Schema::table('enrollments', function (Blueprint $table): void {
            $table->unsignedBigInteger('course_id')->nullable()->after('center_id');
        });

        DB::table('enrollments')->select(['id', 'center_id', 'cohort_id'])->orderBy('id')->chunkById(200, function ($enrollments): void {
            foreach ($enrollments as $enrollment) {
                $courseId = DB::table('cohorts')
                    ->where('center_id', $enrollment->center_id)
                    ->where('id', $enrollment->cohort_id)
                    ->value('course_id');
                if ($courseId !== null) {
                    DB::table('enrollments')->where('id', $enrollment->id)->update(['course_id' => $courseId]);
                }
            }
        });

        if (DB::table('enrollments')->whereNull('course_id')->exists()) {
            throw new RuntimeException('Enrollment migration stopped: one or more existing enrollments could not be mapped to a course.');
        }

        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        Schema::table('enrollments', function (Blueprint $table) use ($sqlite): void {
            if (! $sqlite) {
                $table->dropForeign('enrollments_cohort_fk');
                $table->dropUnique('enrollments_student_cohort_unique');
            }
            $table->dropIndex('enrollments_cohort_status_index');
            $table->unsignedBigInteger('cohort_id')->nullable()->change();
            $table->unsignedBigInteger('course_id')->nullable(false)->change();
            $table->index(['center_id', 'course_id', 'status'], 'enr_course_status_idx');
            $table->index(['center_id', 'course_id', 'cohort_id'], 'enr_course_cohort_idx');
            $table->index(['center_id', 'cohort_id', 'status'], 'enrollments_cohort_status_index');
            $table->unique(['center_id', 'course_id', 'student_profile_id', 'cohort_id'], 'enr_group_student_unique');
            if (! $sqlite) {
                $table->foreign(['center_id', 'course_id'], 'enr_center_course_fk')
                    ->references(['center_id', 'id'])->on('courses')->restrictOnDelete();
                $table->foreign(['center_id', 'course_id', 'cohort_id'], 'enr_center_course_cohort_fk')
                    ->references(['center_id', 'course_id', 'id'])->on('cohorts')->restrictOnDelete();
            }
        });

        if ($sqlite) {
            DB::statement("CREATE TRIGGER enr_course_tenant_insert BEFORE INSERT ON enrollments WHEN NOT EXISTS (SELECT 1 FROM courses WHERE courses.center_id = NEW.center_id AND courses.id = NEW.course_id) BEGIN SELECT RAISE(ABORT, 'enrollment course must belong to the same center'); END");
            DB::statement("CREATE TRIGGER enr_cohort_course_insert BEFORE INSERT ON enrollments WHEN NEW.cohort_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM cohorts WHERE cohorts.center_id = NEW.center_id AND cohorts.course_id = NEW.course_id AND cohorts.id = NEW.cohort_id) BEGIN SELECT RAISE(ABORT, 'enrollment cohort must belong to the same course and center'); END");
            DB::statement("CREATE TRIGGER enr_course_tenant_update BEFORE UPDATE OF center_id, course_id ON enrollments WHEN NOT EXISTS (SELECT 1 FROM courses WHERE courses.center_id = NEW.center_id AND courses.id = NEW.course_id) BEGIN SELECT RAISE(ABORT, 'enrollment course must belong to the same center'); END");
            DB::statement("CREATE TRIGGER enr_cohort_course_update BEFORE UPDATE OF center_id, course_id, cohort_id ON enrollments WHEN NEW.cohort_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM cohorts WHERE cohorts.center_id = NEW.center_id AND cohorts.course_id = NEW.course_id AND cohorts.id = NEW.cohort_id) BEGIN SELECT RAISE(ABORT, 'enrollment cohort must belong to the same course and center'); END");
        }

        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        if ($sqlite) {
            DB::statement('DROP TRIGGER IF EXISTS enr_course_tenant_insert');
            DB::statement('DROP TRIGGER IF EXISTS enr_cohort_course_insert');
            DB::statement('DROP TRIGGER IF EXISTS enr_course_tenant_update');
            DB::statement('DROP TRIGGER IF EXISTS enr_cohort_course_update');
        }
        Schema::table('enrollments', function (Blueprint $table): void {
            $table->unsignedBigInteger('individual_student_profile_id')
                ->nullable()
                ->virtualAs('CASE WHEN cohort_id IS NULL THEN student_profile_id ELSE NULL END');
            $table->unique(['center_id', 'course_id', 'individual_student_profile_id'], 'enr_individual_student_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('enrollments')->whereNull('cohort_id')->exists()) {
            throw new RuntimeException('Rollback blocked: individual enrollments exist and cannot be represented by the legacy schema.');
        }

        Schema::table('enrollments', function (Blueprint $table): void {
            $table->dropUnique('enr_individual_student_unique');
            $table->dropColumn('individual_student_profile_id');
            if (! $sqlite) {
                $table->dropForeign('enr_center_course_cohort_fk');
                $table->dropForeign('enr_center_course_fk');
                $table->dropUnique('enr_group_student_unique');
            }
            $table->dropIndex('enr_course_status_idx');
            $table->dropIndex('enr_course_cohort_idx');
            $table->dropIndex('enrollments_cohort_status_index');
            $table->unsignedBigInteger('cohort_id')->nullable(false)->change();
            $table->dropColumn('course_id');
            if (! $sqlite) {
                $table->unique(['center_id', 'student_profile_id', 'cohort_id'], 'enrollments_student_cohort_unique');
            }
            $table->index(['center_id', 'cohort_id', 'status'], 'enrollments_cohort_status_index');
            if (! $sqlite) {
                $table->foreign(['center_id', 'cohort_id'], 'enrollments_cohort_fk')
                    ->references(['center_id', 'id'])->on('cohorts')->restrictOnDelete();
            }
        });

        Schema::table('cohorts', function (Blueprint $table): void {
            $table->dropUnique('cohorts_center_course_id_unique');
        });

        Schema::table('courses', function (Blueprint $table): void {
            $table->dropColumn('enrollment_mode');
        });
    }
};
