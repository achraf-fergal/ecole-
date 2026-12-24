<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('video_playback_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('student_profile_id');
            $table->unsignedBigInteger('lesson_id');
            $table->unsignedBigInteger('lesson_revision_id');
            $table->unsignedBigInteger('lesson_revision_step_id');
            $table->unsignedBigInteger('lesson_asset_id');
            $table->string('provider', 50);
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->unsignedInteger('required_watch_seconds');
            $table->decimal('accumulated_watched_seconds', 10, 3)->default(0);
            $table->decimal('last_position_seconds', 10, 3)->default(0);
            $table->json('watched_ranges')->nullable();
            $table->boolean('last_playback_state')->default(false);
            $table->timestamp('last_heartbeat_at');
            $table->timestamp('expires_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(
                ['center_id', 'student_profile_id', 'lesson_id', 'expires_at'],
                'video_playback_sessions_owner_expiry_index'
            );
            $table->index(
                ['center_id', 'lesson_revision_step_id', 'completed_at'],
                'video_playback_sessions_step_state_index'
            );

            $table->foreign(['center_id', 'student_profile_id'], 'vps_student_fk')
                ->references(['center_id', 'id'])->on('student_profiles')->restrictOnDelete();
            $table->foreign(['center_id', 'lesson_id'], 'vps_lesson_fk')
                ->references(['center_id', 'id'])->on('lessons')->restrictOnDelete();
            $table->foreign(
                ['center_id', 'lesson_id', 'lesson_revision_id', 'lesson_revision_step_id'],
                'vps_step_fk'
            )->references(['center_id', 'lesson_id', 'lesson_revision_id', 'id'])
                ->on('lesson_revision_steps')->restrictOnDelete();
            $table->foreign(['center_id', 'lesson_asset_id'], 'vps_asset_fk')
                ->references(['center_id', 'id'])->on('lesson_assets')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('video_playback_sessions');
    }
};
