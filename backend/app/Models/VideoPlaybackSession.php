<?php

namespace App\\Models;

use Illuminate\\Database\\Eloquent\\Model;

class VideoPlaybackSession extends Model
{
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
        'last_playback_state',
        'last_heartbeat_at',
        'expires_at',
        'completed_at',
    ];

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
