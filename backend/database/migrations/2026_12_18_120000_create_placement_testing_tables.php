<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS exercises_owner_insert_check');
            DB::statement('DROP TRIGGER IF EXISTS exercises_owner_update_check');
            $condition = "((NEW.assessment_type = 'lesson_exercise' AND NEW.lesson_id IS NOT NULL AND NEW.course_final_exam_course_id IS NULL) OR (NEW.assessment_type = 'course_final_exam' AND NEW.lesson_id IS NULL AND NEW.course_final_exam_course_id IS NOT NULL) OR (NEW.assessment_type = 'placement_test' AND NEW.lesson_id IS NULL AND NEW.course_final_exam_course_id IS NULL))";
            DB::statement("CREATE TRIGGER exercises_owner_insert_check BEFORE INSERT ON exercises WHEN NOT {$condition} BEGIN SELECT RAISE(ABORT, 'Invalid exercise owner.'); END");
            DB::statement("CREATE TRIGGER exercises_owner_update_check BEFORE UPDATE OF assessment_type, lesson_id, course_final_exam_course_id ON exercises WHEN NOT {$condition} BEGIN SELECT RAISE(ABORT, 'Invalid exercise owner.'); END");
        } else {
            DB::statement('ALTER TABLE exercises DROP CHECK exercises_owner_xor_check');
            DB::statement("ALTER TABLE exercises ADD CONSTRAINT exercises_owner_xor_check CHECK ((assessment_type = 'lesson_exercise' AND lesson_id IS NOT NULL AND course_final_exam_course_id IS NULL) OR (assessment_type = 'course_final_exam' AND lesson_id IS NULL AND course_final_exam_course_id IS NOT NULL) OR (assessment_type = 'placement_test' AND lesson_id IS NULL AND course_final_exam_course_id IS NULL))");
        }

        Schema::table('questions', function (Blueprint $table): void {
            $table->string('assessment_skill', 20)->nullable()->after('question_type');
        });

        Schema::table('exercise_attempt_answers', function (Blueprint $table): void {
            $table->string('assessment_skill_snapshot', 20)->nullable()->after('question_type_snapshot');
        });

        Schema::create('placement_tests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('language_id');
            $table->unsignedBigInteger('exercise_id');
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->string('title', 255);
            $table->string('status', 20)->default('draft');
            $table->unsignedSmallInteger('max_attempts')->default(1);
            $table->unsignedInteger('scoring_version')->default(1);
            $table->json('scoring_rules_snapshot');
            $table->timestamps();

            $table->unique(['center_id', 'id'], 'placement_tests_center_id_unique');
            $table->unique(['center_id', 'exercise_id'], 'placement_tests_center_exercise_unique');
            $table->index(['center_id', 'language_id', 'status'], 'placement_tests_center_language_status_index');
            $table->foreign(['center_id', 'language_id'], 'placement_tests_language_fk')
                ->references(['center_id', 'id'])->on('languages')->restrictOnDelete();
            $table->foreign(['center_id', 'exercise_id'], 'placement_tests_exercise_fk')
                ->references(['center_id', 'id'])->on('exercises')->restrictOnDelete();
            $table->foreign(['center_id', 'created_by_user_id'], 'placement_tests_creator_membership_fk')
                ->references(['center_id', 'user_id'])->on('center_user')->restrictOnDelete();
        });

        Schema::create('placement_test_assignments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('placement_test_id');
            $table->unsignedBigInteger('student_profile_id');
            $table->unsignedBigInteger('source_enrollment_id')->nullable();
            $table->unsignedBigInteger('assigned_by_user_id');
            $table->timestamp('assigned_at');
            $table->timestamps();

            $table->unique(['center_id', 'id'], 'placement_assignments_center_id_unique');
            $table->unique(['center_id', 'placement_test_id', 'student_profile_id'], 'placement_assignments_student_test_unique');
            $table->index(['center_id', 'student_profile_id', 'assigned_at'], 'placement_assignments_student_index');
            $table->foreign(['center_id', 'placement_test_id'], 'placement_assignments_test_fk')
                ->references(['center_id', 'id'])->on('placement_tests')->restrictOnDelete();
            $table->foreign(['center_id', 'student_profile_id'], 'placement_assignments_student_fk')
                ->references(['center_id', 'id'])->on('student_profiles')->restrictOnDelete();
            $table->foreign(['center_id', 'source_enrollment_id'], 'placement_assignments_enrollment_fk')
                ->references(['center_id', 'id'])->on('enrollments')->restrictOnDelete();
            $table->foreign(['center_id', 'assigned_by_user_id'], 'placement_assignments_assigner_membership_fk')
                ->references(['center_id', 'user_id'])->on('center_user')->restrictOnDelete();
        });

        Schema::create('placement_test_results', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('placement_test_assignment_id');
            $table->unsignedBigInteger('student_profile_id');
            $table->unsignedBigInteger('placement_test_id');
            $table->unsignedBigInteger('exercise_attempt_id');
            $table->unsignedBigInteger('language_id');
            $table->decimal('total_score', 10, 2);
            $table->json('skill_scores');
            $table->unsignedBigInteger('recommended_level_id')->nullable();
            $table->unsignedBigInteger('confirmed_level_id')->nullable();
            $table->string('review_status', 20)->default('pending');
            $table->unsignedBigInteger('reviewed_by_user_id')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $table->json('scoring_rules_snapshot');
            $table->unsignedInteger('scoring_version');
            $table->timestamps();

            $table->unique(['center_id', 'id'], 'placement_results_center_id_unique');
            $table->unique(['center_id', 'exercise_attempt_id'], 'placement_results_attempt_unique');
            $table->index(['center_id', 'placement_test_id', 'review_status'], 'placement_results_review_index');
            $table->foreign(['center_id', 'placement_test_assignment_id'], 'placement_results_assignment_fk')
                ->references(['center_id', 'id'])->on('placement_test_assignments')->restrictOnDelete();
            $table->foreign(['center_id', 'student_profile_id'], 'placement_results_student_fk')
                ->references(['center_id', 'id'])->on('student_profiles')->restrictOnDelete();
            $table->foreign(['center_id', 'placement_test_id'], 'placement_results_test_fk')
                ->references(['center_id', 'id'])->on('placement_tests')->restrictOnDelete();
            $table->foreign(['center_id', 'exercise_attempt_id'], 'placement_results_attempt_fk')
                ->references(['center_id', 'id'])->on('exercise_attempts')->restrictOnDelete();
            $table->foreign(['center_id', 'language_id'], 'placement_results_language_fk')
                ->references(['center_id', 'id'])->on('languages')->restrictOnDelete();
            $table->foreign(['center_id', 'recommended_level_id'], 'placement_results_recommended_level_fk')
                ->references(['center_id', 'id'])->on('levels')->restrictOnDelete();
            $table->foreign(['center_id', 'confirmed_level_id'], 'placement_results_confirmed_level_fk')
                ->references(['center_id', 'id'])->on('levels')->restrictOnDelete();
            $table->foreign(['center_id', 'reviewed_by_user_id'], 'placement_results_reviewer_membership_fk')
                ->references(['center_id', 'user_id'])->on('center_user')->restrictOnDelete();
        });

        Schema::table('exercise_attempts', function (Blueprint $table): void {
            $table->unsignedBigInteger('placement_test_assignment_id')->nullable();
            $table->unsignedBigInteger('placement_test_id')->nullable();
            $table->unsignedBigInteger('placement_language_id')->nullable();
            $table->unsignedInteger('placement_scoring_version')->nullable();
            $table->json('placement_scoring_rules_snapshot')->nullable();
            $table->unique(['center_id', 'placement_test_assignment_id', 'id'], 'exercise_attempts_placement_identity_unique');
            $table->foreign(['center_id', 'placement_test_assignment_id'], 'exercise_attempts_placement_assignment_fk')
                ->references(['center_id', 'id'])->on('placement_test_assignments')->restrictOnDelete();
            $table->foreign(['center_id', 'placement_test_id'], 'exercise_attempts_placement_test_fk')
                ->references(['center_id', 'id'])->on('placement_tests')->restrictOnDelete();
            $table->foreign(['center_id', 'placement_language_id'], 'exercise_attempts_placement_language_fk')
                ->references(['center_id', 'id'])->on('languages')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('placement_tests')->exists()) {
            throw new RuntimeException('Placement test definitions must be archived or removed before rolling back this migration.');
        }

        Schema::dropIfExists('placement_test_results');
        Schema::table('exercise_attempts', function (Blueprint $table): void {
            $table->dropForeign('exercise_attempts_placement_assignment_fk');
            $table->dropForeign('exercise_attempts_placement_test_fk');
            $table->dropForeign('exercise_attempts_placement_language_fk');
            $table->dropUnique('exercise_attempts_placement_identity_unique');
            $table->dropColumn([
                'placement_test_assignment_id', 'placement_test_id', 'placement_language_id',
                'placement_scoring_version', 'placement_scoring_rules_snapshot',
            ]);
        });
        Schema::dropIfExists('placement_test_assignments');
        Schema::dropIfExists('placement_tests');

        Schema::table('exercise_attempt_answers', function (Blueprint $table): void {
            $table->dropColumn('assessment_skill_snapshot');
        });
        Schema::table('questions', function (Blueprint $table): void {
            $table->dropColumn('assessment_skill');
        });

        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS exercises_owner_insert_check');
            DB::statement('DROP TRIGGER IF EXISTS exercises_owner_update_check');
            $condition = "((NEW.assessment_type = 'lesson_exercise' AND NEW.lesson_id IS NOT NULL AND NEW.course_final_exam_course_id IS NULL) OR (NEW.assessment_type = 'course_final_exam' AND NEW.lesson_id IS NULL AND NEW.course_final_exam_course_id IS NOT NULL))";
            DB::statement("CREATE TRIGGER exercises_owner_insert_check BEFORE INSERT ON exercises WHEN NOT {$condition} BEGIN SELECT RAISE(ABORT, 'Invalid exercise owner.'); END");
            DB::statement("CREATE TRIGGER exercises_owner_update_check BEFORE UPDATE OF assessment_type, lesson_id, course_final_exam_course_id ON exercises WHEN NOT {$condition} BEGIN SELECT RAISE(ABORT, 'Invalid exercise owner.'); END");
        } else {
            DB::statement('ALTER TABLE exercises DROP CHECK exercises_owner_xor_check');
            DB::statement("ALTER TABLE exercises ADD CONSTRAINT exercises_owner_xor_check CHECK ((assessment_type = 'lesson_exercise' AND lesson_id IS NOT NULL AND course_final_exam_course_id IS NULL) OR (assessment_type = 'course_final_exam' AND lesson_id IS NULL AND course_final_exam_course_id IS NOT NULL))");
        }

    }
};
