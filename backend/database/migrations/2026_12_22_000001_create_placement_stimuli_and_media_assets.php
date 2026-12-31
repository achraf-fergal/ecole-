<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('placement_media_assets', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('exercise_id');
            $table->string('storage_disk', 64);
            $table->string('storage_key', 512);
            $table->string('original_filename', 255);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size_bytes');
            $table->char('checksum_sha256', 64);
            $table->string('status', 20)->default('active');
            $table->unsignedBigInteger('uploaded_by_user_id');
            $table->timestamps();
            $table->unique(['center_id', 'exercise_id', 'id'], 'placement_media_exercise_identity_unique');
            $table->unique(['storage_disk', 'storage_key'], 'placement_media_storage_key_unique');
            $table->foreign(['center_id', 'exercise_id'], 'placement_media_exercise_fk')
                ->references(['center_id', 'id'])->on('exercises')->restrictOnDelete();
            $table->foreign(['center_id', 'uploaded_by_user_id'], 'placement_media_uploader_fk')
                ->references(['center_id', 'user_id'])->on('center_user')->restrictOnDelete();
        });

        Schema::create('placement_stimuli', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('exercise_id');
            $table->string('kind', 32);
            $table->string('title', 255);
            $table->json('reading_content')->nullable();
            $table->longText('transcript')->nullable();
            $table->string('source_url', 2048)->nullable();
            $table->string('attribution', 1000);
            $table->string('content_license', 255);
            $table->unsignedBigInteger('media_asset_id')->nullable();
            $table->timestamps();
            $table->unique(['center_id', 'exercise_id', 'id'], 'placement_stimulus_exercise_identity_unique');
            $table->index(['center_id', 'exercise_id', 'kind'], 'placement_stimulus_kind_idx');
            $table->foreign(['center_id', 'exercise_id'], 'placement_stimulus_exercise_fk')
                ->references(['center_id', 'id'])->on('exercises')->restrictOnDelete();
            $table->foreign(['center_id', 'exercise_id', 'media_asset_id'], 'placement_stimulus_media_fk')
                ->references(['center_id', 'exercise_id', 'id'])->on('placement_media_assets')->restrictOnDelete();
        });

        Schema::table('questions', function (Blueprint $table): void {
            $table->unsignedBigInteger('placement_stimulus_id')->nullable();
            $table->foreign(['center_id', 'exercise_id', 'placement_stimulus_id'], 'questions_placement_stimulus_fk')
                ->references(['center_id', 'exercise_id', 'id'])->on('placement_stimuli')->restrictOnDelete();
        });

        Schema::table('placement_test_revisions', function (Blueprint $table): void {
            $table->json('stimuli_snapshot')->nullable()->after('questions_snapshot');
        });
        DB::table('placement_test_revisions')->whereNull('stimuli_snapshot')->update(['stimuli_snapshot' => json_encode([])]);
        $this->createRevisionImmutabilityTriggers();
    }

    public function down(): void
    {
        if (Schema::hasTable('placement_test_revisions') && DB::table('placement_test_revisions')->whereNotNull('stimuli_snapshot')->where('stimuli_snapshot', '<>', '[]')->exists()) {
            throw new RuntimeException('Published Placement stimulus snapshots are historical assessment records and cannot be dropped.');
        }
        $this->dropRevisionImmutabilityTriggers();
        Schema::table('placement_test_revisions', function (Blueprint $table): void {
            $table->dropColumn('stimuli_snapshot');
        });
        Schema::table('questions', function (Blueprint $table): void {
            $table->dropForeign('questions_placement_stimulus_fk');
            $table->dropColumn('placement_stimulus_id');
        });
        Schema::dropIfExists('placement_stimuli');
        Schema::dropIfExists('placement_media_assets');
    }

    private function createRevisionImmutabilityTriggers(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement("CREATE TRIGGER placement_revision_content_update BEFORE UPDATE OF title, instructions, max_attempts, scoring_version, scoring_rules_snapshot, blueprint_version, blueprint_snapshot, questions_snapshot, stimuli_snapshot ON placement_test_revisions WHEN OLD.status IN ('published', 'superseded') BEGIN SELECT RAISE(ABORT, 'Published placement revision content is immutable'); END");
            DB::statement("CREATE TRIGGER placement_revision_delete BEFORE DELETE ON placement_test_revisions WHEN OLD.status IN ('published', 'superseded') BEGIN SELECT RAISE(ABORT, 'Published placement revisions are immutable'); END");

            return;
        }

        DB::unprepared("CREATE TRIGGER placement_revision_content_update BEFORE UPDATE ON placement_test_revisions FOR EACH ROW
            BEGIN
                IF OLD.status IN ('published', 'superseded') AND (
                    NOT (OLD.title <=> NEW.title) OR NOT (OLD.instructions <=> NEW.instructions)
                    OR NOT (OLD.max_attempts <=> NEW.max_attempts) OR NOT (OLD.scoring_version <=> NEW.scoring_version)
                    OR NOT (OLD.scoring_rules_snapshot <=> NEW.scoring_rules_snapshot)
                    OR NOT (OLD.blueprint_version <=> NEW.blueprint_version) OR NOT (OLD.blueprint_snapshot <=> NEW.blueprint_snapshot)
                    OR NOT (OLD.questions_snapshot <=> NEW.questions_snapshot) OR NOT (OLD.stimuli_snapshot <=> NEW.stimuli_snapshot)
                ) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Published placement revision content is immutable'; END IF;
            END");
        DB::unprepared("CREATE TRIGGER placement_revision_delete BEFORE DELETE ON placement_test_revisions FOR EACH ROW
            BEGIN
                IF OLD.status IN ('published', 'superseded') THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Published placement revisions are immutable'; END IF;
            END");
    }

    private function dropRevisionImmutabilityTriggers(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS placement_revision_content_update');
        DB::statement('DROP TRIGGER IF EXISTS placement_revision_delete');
    }
};
