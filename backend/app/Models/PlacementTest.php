<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PlacementTest extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_ARCHIVED = 'archived';

    protected $fillable = [
        'center_id', 'language_id', 'exercise_id', 'created_by_user_id', 'title', 'status',
        'max_attempts', 'time_limit_minutes', 'availability_mode', 'availability_date',
        'availability_start_date', 'availability_end_date', 'availability_starts_at', 'availability_duration_minutes',
        'scoring_version', 'scoring_rules_snapshot',
        'blueprint_version', 'blueprint_approved', 'blueprint_snapshot', 'draft_revision_id', 'published_revision_id',
    ];

    protected function casts(): array
    {
        return [
            'max_attempts' => 'integer',
            'time_limit_minutes' => 'integer',
            'availability_date' => 'date',
            'availability_start_date' => 'date',
            'availability_end_date' => 'date',
            'availability_starts_at' => 'datetime',
            'availability_duration_minutes' => 'integer',
            'scoring_version' => 'integer',
            'scoring_rules_snapshot' => 'array',
            'blueprint_version' => 'integer',
            'blueprint_approved' => 'boolean',
            'blueprint_snapshot' => 'array',
        ];
    }

    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class);
    }

    public function language(): BelongsTo
    {
        return $this->belongsTo(Language::class);
    }

    public function exercise(): BelongsTo
    {
        return $this->belongsTo(Exercise::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(PlacementTestAssignment::class);
    }

    public function results(): HasMany
    {
        return $this->hasMany(PlacementTestResult::class);
    }

    public function revisions(): HasMany { return $this->hasMany(PlacementTestRevision::class); }
    public function draftRevision(): BelongsTo { return $this->belongsTo(PlacementTestRevision::class, 'draft_revision_id'); }
    public function publishedRevision(): BelongsTo { return $this->belongsTo(PlacementTestRevision::class, 'published_revision_id'); }

    public function scopeForCenter(Builder $query, int $centerId): Builder
    {
        return $query->where('center_id', $centerId);
    }
}
