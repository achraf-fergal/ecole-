<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('course_modules', function (Blueprint $table): void {
            $table->unique(['center_id', 'course_id', 'id'], 'course_modules_course_identity_unique');
        });

        Schema::create('module_assessments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('course_module_id');
            $table->string('status', 20)->default('draft');
            $table->unsignedBigInteger('draft_revision_id')->nullable();
            $table->unsignedBigInteger('published_revision_id')->nullable();
            $table->timestamps();
            $table->unique(['center_id', 'course_module_id'], 'module_assessments_module_unique');
            $table->unique(['center_id', 'course_id', 'course_module_id', 'id'], 'module_assessments_identity_unique');
            $table->foreign(['center_id', 'course_id', 'course_module_id'], 'ma_module_fk')->references(['center_id', 'course_id', 'id'])->on('course_modules')->restrictOnDelete();
        });

        Schema::create('module_assessment_revisions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('module_assessment_id');
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('course_module_id');
            $table->unsignedInteger('version_number');
            $table->string('status', 20)->default('draft');
            $table->string('title', 255);
            $table->text('instructions')->nullable();
            $table->decimal('total_points', 10, 2)->default(0);
            $table->decimal('passing_score', 5, 2)->default(70);
            $table->unsignedInteger('max_attempts')->nullable();
            $table->json('result_settings')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->unique(['center_id', 'module_assessment_id', 'version_number'], 'module_assessment_revisions_version_unique');
            $table->unique(['center_id', 'course_id', 'course_module_id', 'module_assessment_id', 'id'], 'module_assessment_revisions_identity_unique');
            $table->foreign(['center_id', 'course_id', 'course_module_id', 'module_assessment_id'], 'mar_assessment_fk')->references(['center_id', 'course_id', 'course_module_id', 'id'])->on('module_assessments')->restrictOnDelete();
        });

        Schema::table('module_assessments', function (Blueprint $table): void {
            $table->foreign(['center_id', 'course_id', 'course_module_id', 'id', 'draft_revision_id'], 'module_assessments_draft_revision_fk')
                ->references(['center_id', 'course_id', 'course_module_id', 'module_assessment_id', 'id'])->on('module_assessment_revisions')->restrictOnDelete();
            $table->foreign(['center_id', 'course_id', 'course_module_id', 'id', 'published_revision_id'], 'module_assessments_published_revision_fk')
                ->references(['center_id', 'course_id', 'course_module_id', 'module_assessment_id', 'id'])->on('module_assessment_revisions')->restrictOnDelete();
        });

        Schema::create('module_assessment_questions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('course_module_id');
            $table->unsignedBigInteger('module_assessment_id');
            $table->unsignedBigInteger('module_assessment_revision_id');
            $table->string('question_type', 32);
            $table->text('prompt');
            $table->text('explanation')->nullable();
            $table->json('answer_config')->nullable();
            $table->decimal('points', 10, 2)->default(1);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['center_id', 'module_assessment_revision_id', 'id'], 'module_assessment_questions_revision_identity_unique');
            $table->foreign(['center_id', 'course_id', 'course_module_id', 'module_assessment_id', 'module_assessment_revision_id'], 'maq_revision_fk')->references(['center_id', 'course_id', 'course_module_id', 'module_assessment_id', 'id'])->on('module_assessment_revisions')->restrictOnDelete();
        });

        Schema::create('module_assessment_question_options', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('module_assessment_revision_id');
            $table->unsignedBigInteger('question_id');
            $table->text('option_text');
            $table->boolean('is_correct')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['center_id', 'question_id', 'id'], 'module_assessment_options_question_identity_unique');
            $table->foreign(['center_id', 'module_assessment_revision_id', 'question_id'], 'maqo_question_fk')->references(['center_id', 'module_assessment_revision_id', 'id'])->on('module_assessment_questions')->restrictOnDelete();
        });

        Schema::create('module_assessment_attempts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('course_id');
            $table->unsignedBigInteger('course_module_id');
            $table->unsignedBigInteger('module_assessment_id');
            $table->unsignedBigInteger('module_assessment_revision_id');
            $table->unsignedBigInteger('student_profile_id');
            $table->unsignedInteger('attempt_number');
            $table->string('status', 20)->default('in_progress');
            $table->decimal('passing_score_snapshot', 5, 2);
            $table->unsignedInteger('max_attempts_snapshot')->nullable();
            $table->json('result_settings_snapshot')->nullable();
            $table->json('questions_snapshot');
            $table->decimal('score', 10, 2)->nullable();
            $table->decimal('max_score', 10, 2)->default(0);
            $table->decimal('percentage', 5, 2)->nullable();
            $table->boolean('passed')->nullable();
            $table->string('submission_fingerprint', 64)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('graded_at')->nullable();
            $table->timestamps();
            $table->unique(['center_id', 'student_profile_id', 'module_assessment_revision_id', 'attempt_number'], 'module_assessment_attempts_student_version_attempt_unique');
            $table->unique(['center_id', 'module_assessment_id', 'id'], 'module_assessment_attempts_assessment_identity_unique');
            $table->foreign(['center_id', 'student_profile_id'], 'maat_student_fk')->references(['center_id', 'id'])->on('student_profiles')->restrictOnDelete();
            $table->foreign(['center_id', 'course_id', 'course_module_id', 'module_assessment_id', 'module_assessment_revision_id'], 'maat_revision_fk')->references(['center_id', 'course_id', 'course_module_id', 'module_assessment_id', 'id'])->on('module_assessment_revisions')->restrictOnDelete();
        });

        Schema::create('module_assessment_attempt_answers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('module_assessment_id');
            $table->unsignedBigInteger('module_assessment_revision_id');
            $table->unsignedBigInteger('module_assessment_attempt_id');
            $table->unsignedBigInteger('question_id');
            $table->string('question_type_snapshot', 32);
            $table->text('prompt_snapshot');
            $table->decimal('points_possible', 10, 2);
            $table->json('options_snapshot')->nullable();
            $table->unsignedBigInteger('selected_option_id')->nullable();
            $table->json('selected_option_ids')->nullable();
            $table->text('text_answer')->nullable();
            $table->unsignedBigInteger('correct_option_id_snapshot')->nullable();
            $table->json('correct_option_ids_snapshot')->nullable();
            $table->json('answer_config_snapshot')->nullable();
            $table->boolean('is_correct')->nullable();
            $table->decimal('points_awarded', 10, 2)->nullable();
            $table->timestamps();
            $table->unique(['center_id', 'module_assessment_attempt_id', 'question_id'], 'module_assessment_answers_attempt_question_unique');
            $table->foreign(['center_id', 'module_assessment_id', 'module_assessment_attempt_id'], 'maaa_attempt_fk')->references(['center_id', 'module_assessment_id', 'id'])->on('module_assessment_attempts')->restrictOnDelete();
            $table->foreign(['center_id', 'module_assessment_revision_id', 'question_id'], 'maaa_question_fk')->references(['center_id', 'module_assessment_revision_id', 'id'])->on('module_assessment_questions')->restrictOnDelete();
            $table->foreign(['center_id', 'question_id', 'selected_option_id'], 'maaa_option_fk')->references(['center_id', 'question_id', 'id'])->on('module_assessment_question_options')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('module_assessment_attempt_answers');
        Schema::dropIfExists('module_assessment_attempts');
        Schema::dropIfExists('module_assessment_question_options');
        Schema::dropIfExists('module_assessment_questions');
        Schema::table('module_assessments', function (Blueprint $table): void {
            $table->dropForeign('module_assessments_draft_revision_fk');
            $table->dropForeign('module_assessments_published_revision_fk');
        });
        Schema::dropIfExists('module_assessment_revisions');
        Schema::dropIfExists('module_assessments');
        Schema::table('course_modules', function (Blueprint $table): void {
            $table->dropUnique('course_modules_course_identity_unique');
        });
    }
};
