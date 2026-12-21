<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PlacementTestRevision extends Model
{
    public const DRAFT = 'draft';
    public const PUBLISHED = 'published';
    public const SUPERSEDED = 'superseded';

    protected $fillable = [
        'center_id', 'placement_test_id', 'version_number', 'status', 'title', 'instructions', 'max_attempts',
        'scoring_version', 'scoring_rules_snapshot', 'blueprint_version', 'blueprint_snapshot',
        'questions_snapshot', 'approved_by_user_id', 'approved_at', 'published_at',
    ];

    protected $hidden = ['scoring_rules_snapshot', 'blueprint_snapshot', 'questions_snapshot'];

    protected function casts(): array
    {
        return [
            'version_number' => 'integer', 'max_attempts' => 'integer', 'scoring_version' => 'integer',
            'blueprint_version' => 'integer', 'scoring_rules_snapshot' => 'array', 'blueprint_snapshot' => 'array',
            'questions_snapshot' => 'array', 'approved_at' => 'datetime', 'published_at' => 'datetime',
        ];
    }

    public function placementTest(): BelongsTo { return $this->belongsTo(PlacementTest::class); }
    public function approver(): BelongsTo { return $this->belongsTo(User::class, 'approved_by_user_id'); }
    public function assignments(): HasMany { return $this->hasMany(PlacementTestAssignment::class); }
    public function attempts(): HasMany { return $this->hasMany(ExerciseAttempt::class); }
}
