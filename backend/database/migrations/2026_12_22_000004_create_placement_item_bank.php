<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('placement_item_bank_entries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('language_id');
            $table->unsignedBigInteger('created_by_user_id');
            $table->string('title', 255);
            $table->string('status', 20)->default('active');
            $table->timestamps();

            $table->unique(['center_id', 'id'], 'placement_item_bank_entries_center_id_unique');
            $table->index(['center_id', 'language_id', 'status'], 'placement_item_bank_entries_filter_idx');
            $table->foreign(['center_id', 'language_id'], 'placement_item_bank_entries_language_fk')
                ->references(['center_id', 'id'])->on('languages')->restrictOnDelete();
            $table->foreign(['center_id', 'created_by_user_id'], 'placement_item_bank_entries_creator_fk')
                ->references(['center_id', 'user_id'])->on('center_user')->restrictOnDelete();
        });

        Schema::create('placement_item_bank_revisions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('entry_id');
            $table->unsignedInteger('version_number');
            $table->string('status', 20)->default('draft');
            $table->string('assessment_skill', 20);
            $table->unsignedBigInteger('target_cefr_level_template_id');
            $table->string('question_type', 32);
            $table->string('task_type', 64);
            $table->string('learning_objective', 1000);
            $table->text('cefr_descriptor');
            $table->json('content_snapshot');
            $table->unsignedBigInteger('created_by_user_id');
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['center_id', 'id'], 'placement_item_bank_revisions_center_id_unique');
            $table->unique(['center_id', 'entry_id', 'version_number'], 'placement_item_bank_revisions_version_unique');
            $table->index(['center_id', 'assessment_skill', 'target_cefr_level_template_id', 'status'], 'placement_item_bank_revision_filters_idx');
            $table->foreign(['center_id', 'entry_id'], 'placement_item_bank_revisions_entry_fk')
                ->references(['center_id', 'id'])->on('placement_item_bank_entries')->restrictOnDelete();
            $table->foreign('target_cefr_level_template_id', 'placement_item_bank_revisions_cefr_fk')
                ->references('id')->on('level_templates')->restrictOnDelete();
            $table->foreign(['center_id', 'created_by_user_id'], 'placement_item_bank_revisions_creator_fk')
                ->references(['center_id', 'user_id'])->on('center_user')->restrictOnDelete();
        });

        Schema::create('placement_item_bank_reviews', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('placement_item_bank_revision_id');
            $table->unsignedBigInteger('reviewer_user_id');
            $table->unsignedSmallInteger('round');
            $table->json('checklist');
            $table->string('decision', 24);
            $table->text('note');
            $table->timestamp('reviewed_at');
            $table->timestamps();

            $table->unique(['center_id', 'id'], 'placement_item_bank_reviews_center_id_unique');
            $table->unique(['center_id', 'placement_item_bank_revision_id', 'reviewer_user_id', 'round'], 'placement_item_bank_review_round_unique');
            $table->index(['center_id', 'placement_item_bank_revision_id', 'reviewer_user_id'], 'placement_item_bank_review_lookup_idx');
            $table->foreign(['center_id', 'placement_item_bank_revision_id'], 'placement_item_bank_reviews_revision_fk')
                ->references(['center_id', 'id'])->on('placement_item_bank_revisions')->restrictOnDelete();
            $table->foreign(['center_id', 'reviewer_user_id'], 'placement_item_bank_reviews_reviewer_fk')
                ->references(['center_id', 'user_id'])->on('center_user')->restrictOnDelete();
        });

        Schema::table('questions', function (Blueprint $table): void {
            $table->unsignedBigInteger('source_placement_item_bank_revision_id')->nullable();
            $table->index(['center_id', 'source_placement_item_bank_revision_id'], 'questions_item_bank_provenance_idx');
            $table->foreign(['center_id', 'source_placement_item_bank_revision_id'], 'questions_item_bank_source_fk')
                ->references(['center_id', 'id'])->on('placement_item_bank_revisions')->restrictOnDelete();
        });

        $this->createReviewImmutabilityTriggers();
        $this->createRevisionImmutabilityTriggers();
    }

    public function down(): void
    {
        if (DB::table('questions')->whereNotNull('source_placement_item_bank_revision_id')->exists()) {
            throw new RuntimeException('Placement item bank provenance is referenced by assessment questions and cannot be dropped.');
        }
        if (DB::table('placement_item_bank_reviews')->exists()
            || DB::table('placement_item_bank_revisions')->exists()
            || DB::table('placement_item_bank_entries')->exists()) {
            throw new RuntimeException('Placement item bank contains historical or draft records; its schema cannot be rolled back destructively.');
        }

        $this->dropTriggers();
        Schema::table('questions', function (Blueprint $table): void {
            $table->dropForeign('questions_item_bank_source_fk');
            $table->dropIndex('questions_item_bank_provenance_idx');
            $table->dropColumn('source_placement_item_bank_revision_id');
        });
        Schema::dropIfExists('placement_item_bank_reviews');
        Schema::dropIfExists('placement_item_bank_revisions');
        Schema::dropIfExists('placement_item_bank_entries');
    }

    private function createReviewImmutabilityTriggers(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement("CREATE TRIGGER placement_item_bank_reviews_immutable_update BEFORE UPDATE ON placement_item_bank_reviews BEGIN SELECT RAISE(ABORT, 'Placement item bank reviews are append-only.'); END");
            DB::statement("CREATE TRIGGER placement_item_bank_reviews_immutable_delete BEFORE DELETE ON placement_item_bank_reviews BEGIN SELECT RAISE(ABORT, 'Placement item bank reviews are append-only.'); END");
            return;
        }

        DB::unprepared("CREATE TRIGGER placement_item_bank_reviews_immutable_update BEFORE UPDATE ON placement_item_bank_reviews FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Placement item bank reviews are append-only.'");
        DB::unprepared("CREATE TRIGGER placement_item_bank_reviews_immutable_delete BEFORE DELETE ON placement_item_bank_reviews FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Placement item bank reviews are append-only.'");
    }

    private function createRevisionImmutabilityTriggers(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement("CREATE TRIGGER placement_item_bank_revisions_immutable_update BEFORE UPDATE OF entry_id, version_number, assessment_skill, target_cefr_level_template_id, question_type, task_type, learning_objective, cefr_descriptor, content_snapshot, created_by_user_id ON placement_item_bank_revisions WHEN OLD.status IN ('approved', 'superseded', 'retired') BEGIN SELECT RAISE(ABORT, 'Approved placement item bank revision content is immutable.'); END");
            DB::statement("CREATE TRIGGER placement_item_bank_revisions_immutable_delete BEFORE DELETE ON placement_item_bank_revisions WHEN OLD.status IN ('approved', 'superseded', 'retired') BEGIN SELECT RAISE(ABORT, 'Approved placement item bank revisions are immutable.'); END");
            return;
        }

        DB::unprepared("CREATE TRIGGER placement_item_bank_revisions_immutable_update BEFORE UPDATE ON placement_item_bank_revisions FOR EACH ROW
            BEGIN
                IF OLD.status IN ('approved', 'superseded', 'retired') AND (
                    NOT (OLD.entry_id <=> NEW.entry_id) OR NOT (OLD.version_number <=> NEW.version_number)
                    OR NOT (OLD.assessment_skill <=> NEW.assessment_skill) OR NOT (OLD.target_cefr_level_template_id <=> NEW.target_cefr_level_template_id)
                    OR NOT (OLD.question_type <=> NEW.question_type) OR NOT (OLD.task_type <=> NEW.task_type)
                    OR NOT (OLD.learning_objective <=> NEW.learning_objective) OR NOT (OLD.cefr_descriptor <=> NEW.cefr_descriptor)
                    OR NOT (OLD.content_snapshot <=> NEW.content_snapshot) OR NOT (OLD.created_by_user_id <=> NEW.created_by_user_id)
                ) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Approved placement item bank revision content is immutable'; END IF;
            END");
        DB::unprepared("CREATE TRIGGER placement_item_bank_revisions_immutable_delete BEFORE DELETE ON placement_item_bank_revisions FOR EACH ROW
            BEGIN
                IF OLD.status IN ('approved', 'superseded', 'retired') THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Approved placement item bank revisions are immutable'; END IF;
            END");
    }

    private function dropTriggers(): void
    {
        foreach ([
            'placement_item_bank_reviews_immutable_update',
            'placement_item_bank_reviews_immutable_delete',
            'placement_item_bank_revisions_immutable_update',
            'placement_item_bank_revisions_immutable_delete',
        ] as $trigger) {
            if (DB::getDriverName() === 'sqlite') {
                DB::statement("DROP TRIGGER IF EXISTS {$trigger}");
            } else {
                DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
            }
        }
    }
};