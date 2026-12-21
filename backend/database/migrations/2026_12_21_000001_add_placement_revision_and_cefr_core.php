<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('placement_test_revisions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('placement_test_id');
            $table->unsignedInteger('version_number');
            $table->string('status', 20)->default('draft');
            $table->string('title');
            $table->text('instructions')->nullable();
            $table->unsignedSmallInteger('max_attempts');
            $table->unsignedInteger('scoring_version');
            $table->json('scoring_rules_snapshot');
            $table->unsignedInteger('blueprint_version');
            $table->json('blueprint_snapshot');
            $table->json('questions_snapshot');
            $table->unsignedBigInteger('approved_by_user_id')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->unique(['center_id', 'id']);
            $table->unique(['center_id', 'placement_test_id', 'id'], 'placement_revision_test_identity_unique');
            $table->unique(['center_id', 'placement_test_id', 'version_number'], 'placement_revision_version_unique');
            $table->foreign(['center_id', 'placement_test_id'])->references(['center_id', 'id'])->on('placement_tests')->restrictOnDelete();
            $table->foreign(['center_id', 'approved_by_user_id'])->references(['center_id', 'user_id'])->on('center_user')->restrictOnDelete();
        });

        Schema::table('placement_tests', function (Blueprint $table): void {
            $table->unsignedBigInteger('draft_revision_id')->nullable();
            $table->unsignedBigInteger('published_revision_id')->nullable();
            $table->foreign(['center_id', 'id', 'draft_revision_id'], 'placement_tests_draft_revision_fk')
                ->references(['center_id', 'placement_test_id', 'id'])->on('placement_test_revisions')->restrictOnDelete();
            $table->foreign(['center_id', 'id', 'published_revision_id'], 'placement_tests_published_revision_fk')
                ->references(['center_id', 'placement_test_id', 'id'])->on('placement_test_revisions')->restrictOnDelete();
        });
        Schema::table('placement_test_assignments', function (Blueprint $table): void {
            $table->unsignedBigInteger('placement_test_revision_id')->nullable();
            $table->dropUnique('placement_assignments_student_test_unique');
            $table->unique(['center_id', 'placement_test_id', 'student_profile_id', 'placement_test_revision_id'], 'placement_assignments_revision_unique');
            $table->foreign(['center_id', 'placement_test_id', 'placement_test_revision_id'], 'placement_assignments_revision_fk')
                ->references(['center_id', 'placement_test_id', 'id'])->on('placement_test_revisions')->restrictOnDelete();
        });
        Schema::table('exercise_attempts', function (Blueprint $table): void {
            $table->unsignedBigInteger('placement_test_revision_id')->nullable();
            $table->foreign(['center_id', 'placement_test_id', 'placement_test_revision_id'], 'exercise_attempts_placement_revision_fk')
                ->references(['center_id', 'placement_test_id', 'id'])->on('placement_test_revisions')->restrictOnDelete();
        });
        Schema::table('questions', function (Blueprint $table): void {
            $table->unsignedBigInteger('target_cefr_level_template_id')->nullable();
            $table->boolean('is_archived')->default(false);
            $table->foreign('target_cefr_level_template_id', 'questions_target_cefr_fk')->references('id')->on('level_templates')->restrictOnDelete();
        });
        Schema::table('question_options', function (Blueprint $table): void {
            $table->boolean('is_archived')->default(false);
        });
        Schema::table('exercise_attempt_answers', function (Blueprint $table): void {
            $table->string('target_cefr_code_snapshot', 16)->nullable();
            $table->unsignedBigInteger('target_cefr_level_template_id_snapshot')->nullable();
            $table->foreign('target_cefr_level_template_id_snapshot', 'exercise_answers_target_cefr_fk')->references('id')->on('level_templates')->restrictOnDelete();
        });
        Schema::table('placement_test_results', function (Blueprint $table): void {
            $table->unsignedBigInteger('recommended_cefr_level_template_id')->nullable();
            $table->unsignedBigInteger('confirmed_cefr_level_template_id')->nullable();
            $table->unsignedBigInteger('recommended_center_level_id')->nullable();
            $table->unsignedBigInteger('confirmed_center_level_id')->nullable();
            $table->foreign('recommended_cefr_level_template_id', 'placement_results_rec_cefr_fk')->references('id')->on('level_templates')->restrictOnDelete();
            $table->foreign('confirmed_cefr_level_template_id', 'placement_results_conf_cefr_fk')->references('id')->on('level_templates')->restrictOnDelete();
            $table->foreign(['center_id', 'recommended_center_level_id'], 'placement_results_rec_center_level_fk')->references(['center_id', 'id'])->on('levels')->restrictOnDelete();
            $table->foreign(['center_id', 'confirmed_center_level_id'], 'placement_results_conf_center_level_fk')->references(['center_id', 'id'])->on('levels')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('placement_test_revisions') && Schema::hasTable('placement_test_assignments')
            && (DB::table('placement_test_revisions')->exists()
                || DB::table('placement_test_assignments')->whereNotNull('placement_test_revision_id')->exists()
                || DB::table('exercise_attempts')->whereNotNull('placement_test_revision_id')->exists())) {
            throw new \RuntimeException('Placement revision history is immutable. Export/archive revision-pinned assignments and attempts before rolling back this migration.');
        }
        Schema::table('placement_test_results', function (Blueprint $table): void {
            $table->dropForeign('placement_results_rec_cefr_fk');
            $table->dropForeign('placement_results_conf_cefr_fk');
            $table->dropForeign('placement_results_rec_center_level_fk');
            $table->dropForeign('placement_results_conf_center_level_fk');
            $table->dropColumn(['recommended_cefr_level_template_id', 'confirmed_cefr_level_template_id', 'recommended_center_level_id', 'confirmed_center_level_id']);
        });
        Schema::table('exercise_attempt_answers', function (Blueprint $table): void {
            $table->dropForeign('exercise_answers_target_cefr_fk');
            $table->dropColumn(['target_cefr_code_snapshot', 'target_cefr_level_template_id_snapshot']);
        });
        Schema::table('questions', function (Blueprint $table): void {
            $table->dropForeign('questions_target_cefr_fk');
            $table->dropColumn(['target_cefr_level_template_id', 'is_archived']);
        });
        Schema::table('question_options', function (Blueprint $table): void {
            $table->dropColumn('is_archived');
        });
        Schema::table('exercise_attempts', function (Blueprint $table): void {
            $table->dropForeign('exercise_attempts_placement_revision_fk');
            $table->dropColumn('placement_test_revision_id');
        });
        Schema::table('placement_test_assignments', function (Blueprint $table): void {
            $table->dropUnique('placement_assignments_revision_unique');
            $table->unique(['center_id', 'placement_test_id', 'student_profile_id'], 'placement_assignments_student_test_unique');
            $table->dropForeign('placement_assignments_revision_fk');
            $table->dropColumn('placement_test_revision_id');
        });
        Schema::table('placement_tests', function (Blueprint $table): void {
            $table->dropForeign('placement_tests_draft_revision_fk');
            $table->dropForeign('placement_tests_published_revision_fk');
            $table->dropColumn(['draft_revision_id', 'published_revision_id']);
        });
        Schema::dropIfExists('placement_test_revisions');
    }
};
