<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('courses', function (Blueprint $table): void {
            $table->boolean('certificate_enabled')->default(false);
            $table->string('certificate_title', 255)->nullable();
            $table->text('certificate_statement')->nullable();
            $table->string('certificate_signatory_name', 255)->nullable();
            $table->string('certificate_signatory_title', 255)->nullable();
        });

        Schema::table('exercises', function (Blueprint $table): void {
            $table->unsignedBigInteger('lesson_id')->nullable()->change();
        });

        Schema::table('exercises', function (Blueprint $table): void {
            $table->string('assessment_type', 32)->default('lesson_exercise');
            $table->unsignedBigInteger('course_final_exam_course_id')->nullable();
            $table->boolean('enabled')->default(true);
        });

        Schema::table('exercises', function (Blueprint $table): void {
            $table->index(['center_id', 'course_final_exam_course_id'], 'exercises_course_final_exam_owner_index');
            $table->unique('course_final_exam_course_id', 'exercises_course_final_exam_course_unique');
            $table->foreign(['center_id', 'course_final_exam_course_id'], 'exercises_course_final_exam_course_fk')
                ->references(['center_id', 'id'])->on('courses')->restrictOnDelete();
        });

        $ownerConstraint = "((assessment_type = 'lesson_exercise' AND lesson_id IS NOT NULL AND course_final_exam_course_id IS NULL) OR (assessment_type = 'course_final_exam' AND lesson_id IS NULL AND course_final_exam_course_id IS NOT NULL))";
        if (DB::getDriverName() === 'sqlite') {
            $newOwnerConstraint = "((NEW.assessment_type = 'lesson_exercise' AND NEW.lesson_id IS NOT NULL AND NEW.course_final_exam_course_id IS NULL) OR (NEW.assessment_type = 'course_final_exam' AND NEW.lesson_id IS NULL AND NEW.course_final_exam_course_id IS NOT NULL))";
            DB::statement("CREATE TRIGGER exercises_owner_insert_check BEFORE INSERT ON exercises WHEN NOT {$newOwnerConstraint} BEGIN SELECT RAISE(ABORT, 'Invalid exercise owner.'); END");
            DB::statement("CREATE TRIGGER exercises_owner_update_check BEFORE UPDATE OF assessment_type, lesson_id, course_final_exam_course_id ON exercises WHEN NOT {$newOwnerConstraint} BEGIN SELECT RAISE(ABORT, 'Invalid exercise owner.'); END");
        } else {
            DB::statement("ALTER TABLE exercises ADD CONSTRAINT exercises_owner_xor_check CHECK {$ownerConstraint}");
        }

        Schema::create('certificates', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('student_profile_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('final_exam_attempt_id');
            $table->string('certificate_number', 40)->unique();
            $table->char('verification_token', 64)->unique();
            $table->string('student_name_snapshot', 255);
            $table->string('course_title_snapshot', 255);
            $table->string('center_name_snapshot', 255);
            $table->text('center_logo_url_snapshot')->nullable();
            $table->string('certificate_title_snapshot', 255);
            $table->text('completion_statement_snapshot')->nullable();
            $table->string('signatory_name_snapshot', 255)->nullable();
            $table->string('signatory_title_snapshot', 255)->nullable();
            $table->timestamp('issued_at');
            $table->string('status', 20)->default('issued');
            $table->timestamp('revoked_at')->nullable();
            $table->text('revocation_reason')->nullable();
            $table->timestamps();
            $table->unique('final_exam_attempt_id', 'certificates_attempt_unique');
            $table->unique(['center_id', 'course_id', 'student_profile_id'], 'certificates_course_student_unique');
            $table->index(['center_id', 'course_id', 'status'], 'certificates_course_status_index');
            $table->foreign(['center_id', 'course_id'], 'certificates_course_fk')
                ->references(['center_id', 'id'])->on('courses')->restrictOnDelete();
            $table->foreign(['center_id', 'student_profile_id'], 'certificates_student_fk')
                ->references(['center_id', 'id'])->on('student_profiles')->restrictOnDelete();
            $table->foreign(['center_id', 'user_id'], 'certificates_user_fk')
                ->references(['center_id', 'user_id'])->on('student_profiles')->restrictOnDelete();
            $table->foreign(['center_id', 'final_exam_attempt_id'], 'certificates_attempt_fk')
                ->references(['center_id', 'id'])->on('exercise_attempts')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('exercises')->where('assessment_type', 'course_final_exam')->exists()) {
            throw new RuntimeException('Course final exam records must be migrated before rolling back this migration.');
        }

        Schema::dropIfExists('certificates');

        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS exercises_owner_insert_check');
            DB::statement('DROP TRIGGER IF EXISTS exercises_owner_update_check');
        } else {
            DB::statement('ALTER TABLE exercises DROP CONSTRAINT exercises_owner_xor_check');
        }

        if (DB::getDriverName() !== 'sqlite') {
            Schema::table('exercises', function (Blueprint $table): void {
                $table->dropForeign('exercises_course_final_exam_course_fk');
            });
        }

        Schema::table('exercises', function (Blueprint $table): void {
            $table->dropUnique('exercises_course_final_exam_course_unique');
            $table->dropIndex('exercises_course_final_exam_owner_index');
            $table->dropColumn(['assessment_type', 'course_final_exam_course_id', 'enabled']);
            $table->unsignedBigInteger('lesson_id')->nullable(false)->change();
        });

        Schema::table('courses', function (Blueprint $table): void {
            $table->dropColumn([
                'certificate_enabled', 'certificate_title', 'certificate_statement',
                'certificate_signatory_name', 'certificate_signatory_title',
            ]);
        });
    }
};
