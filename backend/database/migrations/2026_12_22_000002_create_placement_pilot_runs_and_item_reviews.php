<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('placement_pilot_runs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('placement_test_id');
            $table->unsignedBigInteger('placement_test_revision_id');
            $table->unsignedBigInteger('created_by_user_id');
            $table->string('name', 255);
            $table->text('purpose');
            $table->text('target_population_notes')->nullable();
            $table->string('status', 20)->default('draft');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->unique(['center_id', 'id'], 'placement_pilot_center_id_unique');
            $table->unique(['center_id', 'placement_test_id', 'placement_test_revision_id', 'id'], 'placement_pilot_revision_identity_unique');
            $table->index(['center_id', 'placement_test_id', 'status'], 'placement_pilot_test_status_idx');
            $table->foreign(['center_id', 'placement_test_id', 'placement_test_revision_id'], 'placement_pilot_revision_fk')
                ->references(['center_id', 'placement_test_id', 'id'])->on('placement_test_revisions')->restrictOnDelete();
            $table->foreign(['center_id', 'created_by_user_id'], 'placement_pilot_creator_fk')
                ->references(['center_id', 'user_id'])->on('center_user')->restrictOnDelete();
        });

        Schema::table('placement_test_assignments', function (Blueprint $table): void {
            $table->unsignedBigInteger('placement_pilot_run_id')->nullable();
            $table->index(['center_id', 'placement_pilot_run_id'], 'placement_assignments_pilot_run_idx');
            $table->foreign(['center_id', 'placement_test_id', 'placement_test_revision_id', 'placement_pilot_run_id'], 'placement_assignments_pilot_run_fk')
                ->references(['center_id', 'placement_test_id', 'placement_test_revision_id', 'id'])->on('placement_pilot_runs')->restrictOnDelete();
        });

        Schema::create('placement_item_reviews', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('placement_test_revision_id');
            $table->unsignedBigInteger('question_id');
            $table->unsignedBigInteger('reviewer_user_id');
            $table->string('stage', 20);
            $table->unsignedSmallInteger('round')->default(1);
            $table->json('checklist');
            $table->string('decision', 32);
            $table->text('note')->nullable();
            $table->timestamp('reviewed_at');
            $table->timestamps();
            $table->unique(['center_id', 'id'], 'placement_item_review_center_id_unique');
            $table->unique(['center_id', 'placement_test_revision_id', 'question_id', 'stage', 'round', 'reviewer_user_id'], 'placement_item_review_reviewer_round_unique');
            $table->index(['center_id', 'placement_test_revision_id', 'question_id', 'stage'], 'placement_item_review_lookup_idx');
            $table->foreign(['center_id', 'placement_test_revision_id'], 'placement_item_review_revision_fk')
                ->references(['center_id', 'id'])->on('placement_test_revisions')->restrictOnDelete();
            $table->foreign(['center_id', 'reviewer_user_id'], 'placement_item_review_reviewer_fk')
                ->references(['center_id', 'user_id'])->on('center_user')->restrictOnDelete();
        });

        if (DB::getDriverName() === 'sqlite') {
            DB::statement("CREATE TRIGGER placement_pilot_status_insert BEFORE INSERT ON placement_pilot_runs WHEN NEW.status NOT IN ('draft', 'open', 'closed') BEGIN SELECT RAISE(ABORT, 'Invalid Placement pilot status.'); END");
            DB::statement("CREATE TRIGGER placement_pilot_status_update BEFORE UPDATE OF status ON placement_pilot_runs WHEN NEW.status NOT IN ('draft', 'open', 'closed') BEGIN SELECT RAISE(ABORT, 'Invalid Placement pilot status.'); END");
            DB::statement("CREATE TRIGGER placement_item_review_decision_insert BEFORE INSERT ON placement_item_reviews WHEN NOT ((NEW.stage = 'pre_pilot' AND NEW.decision IN ('approved_for_pilot', 'needs_revision', 'rejected')) OR (NEW.stage = 'post_pilot' AND NEW.decision IN ('retain', 'revise', 'retire', 'insufficient_evidence'))) BEGIN SELECT RAISE(ABORT, 'Invalid Placement item review decision for stage.'); END");
            DB::statement("CREATE TRIGGER placement_item_reviews_immutable_update BEFORE UPDATE ON placement_item_reviews BEGIN SELECT RAISE(ABORT, 'Placement item reviews are append-only.'); END");
            DB::statement("CREATE TRIGGER placement_item_reviews_immutable_delete BEFORE DELETE ON placement_item_reviews BEGIN SELECT RAISE(ABORT, 'Placement item reviews are append-only.'); END");
        } else {
            DB::unprepared("CREATE TRIGGER placement_pilot_status_insert BEFORE INSERT ON placement_pilot_runs FOR EACH ROW BEGIN IF NEW.status NOT IN ('draft', 'open', 'closed') THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid Placement pilot status.'; END IF; END");
            DB::unprepared("CREATE TRIGGER placement_pilot_status_update BEFORE UPDATE ON placement_pilot_runs FOR EACH ROW BEGIN IF NEW.status NOT IN ('draft', 'open', 'closed') THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid Placement pilot status.'; END IF; END");
            DB::unprepared("CREATE TRIGGER placement_item_review_decision_insert BEFORE INSERT ON placement_item_reviews FOR EACH ROW BEGIN IF NOT ((NEW.stage = 'pre_pilot' AND NEW.decision IN ('approved_for_pilot', 'needs_revision', 'rejected')) OR (NEW.stage = 'post_pilot' AND NEW.decision IN ('retain', 'revise', 'retire', 'insufficient_evidence'))) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid Placement item review decision for stage.'; END IF; END");
            DB::unprepared("CREATE TRIGGER placement_item_reviews_immutable_update BEFORE UPDATE ON placement_item_reviews FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Placement item reviews are append-only.'");
            DB::unprepared("CREATE TRIGGER placement_item_reviews_immutable_delete BEFORE DELETE ON placement_item_reviews FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Placement item reviews are append-only.'");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS placement_pilot_status_insert');
            DB::statement('DROP TRIGGER IF EXISTS placement_pilot_status_update');
            DB::statement('DROP TRIGGER IF EXISTS placement_item_review_decision_insert');
            DB::statement('DROP TRIGGER IF EXISTS placement_item_reviews_immutable_update');
            DB::statement('DROP TRIGGER IF EXISTS placement_item_reviews_immutable_delete');
        } else {
            DB::unprepared('DROP TRIGGER IF EXISTS placement_pilot_status_insert');
            DB::unprepared('DROP TRIGGER IF EXISTS placement_pilot_status_update');
            DB::unprepared('DROP TRIGGER IF EXISTS placement_item_review_decision_insert');
            DB::unprepared('DROP TRIGGER IF EXISTS placement_item_reviews_immutable_update');
            DB::unprepared('DROP TRIGGER IF EXISTS placement_item_reviews_immutable_delete');
        }
        Schema::dropIfExists('placement_item_reviews');
        Schema::table('placement_test_assignments', function (Blueprint $table): void {
            $table->dropForeign('placement_assignments_pilot_run_fk');
            $table->dropIndex('placement_assignments_pilot_run_idx');
            $table->dropColumn('placement_pilot_run_id');
        });
        Schema::dropIfExists('placement_pilot_runs');
    }
};
