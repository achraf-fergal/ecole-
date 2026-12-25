<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;

class VideoPlaybackSession extends Model
{
    use Prunable;

    protected $table = 'video_playback_sessions';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'center_id',
        'student_profile_id',
        'lesson_id',
        'lesson_revision_id',
        'lesson_revision_step_id',
        'lesson_asset_id',
        'provider',
        'duration_seconds',
        'required_watch_seconds',
        'accumulated_watched_seconds',
        'last_position_seconds',
        'watched_ranges',
        'last_playback_state',
        'last_heartbeat_at',
        'expires_at',
        'completed_at',
    ];

    /**
     * Retain completed and expired sessions for seven days for troubleshooting,
     * then remove them to keep the telemetry table bounded.
     */
    public function prunable(): Builder
    {
        return static::query()
            ->where('expires_at', '<', now()->subDays(7));
    }

    protected function casts(): array
    {
        return [
            'duration_seconds' => 'integer',
            'required_watch_seconds' => 'integer',
            'accumulated_watched_seconds' => 'float',
            'last_position_seconds' => 'float',
            'watched_ranges' => 'array',
            'last_playback_state' => 'boolean',
            'last_heartbeat_at' => 'datetime',
            'expires_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
