<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class PlacementTestRevision extends Model
{
    public const DRAFT = 'draft';

    public const PUBLISHED = 'published';

    public const SUPERSEDED = 'superseded';

    protected $fillable = [
        'center_id', 'placement_test_id', 'created_by_user_id', 'version_number', 'status', 'title', 'instructions', 'max_attempts',
        'scoring_version', 'scoring_rules_snapshot', 'blueprint_version', 'blueprint_snapshot',
        'questions_snapshot', 'stimuli_snapshot', 'approved_by_user_id', 'approved_at', 'published_at',
    ];

    protected $hidden = ['scoring_rules_snapshot', 'blueprint_snapshot', 'questions_snapshot', 'stimuli_snapshot'];

    protected function casts(): array
    {
        return [
            'version_number' => 'integer', 'max_attempts' => 'integer', 'scoring_version' => 'integer',
            'blueprint_version' => 'integer', 'scoring_rules_snapshot' => 'array', 'blueprint_snapshot' => 'array',
            'questions_snapshot' => 'array', 'stimuli_snapshot' => 'array', 'approved_at' => 'datetime', 'published_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (PlacementTestRevision $revision): void {
            if ($revision->isDirty('created_by_user_id')) {
                throw new LogicException('Placement revision authorship is immutable.');
            }
            if (in_array($revision->getOriginal('status'), [self::PUBLISHED, self::SUPERSEDED], true)
                && $revision->isDirty(['title', 'instructions', 'max_attempts', 'scoring_version', 'scoring_rules_snapshot', 'blueprint_version', 'blueprint_snapshot', 'questions_snapshot', 'stimuli_snapshot'])) {
                throw new LogicException('Published Placement revision content is immutable.');
            }
        });
        static::deleting(function (PlacementTestRevision $revision): void {
            if (in_array($revision->status, [self::PUBLISHED, self::SUPERSEDED], true)) {
                throw new LogicException('Published Placement revisions are immutable.');
            }
        });
    }

    public function placementTest(): BelongsTo
    {
        return $this->belongsTo(PlacementTest::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(PlacementTestAssignment::class);
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(ExerciseAttempt::class);
    }
}
