<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class PlacementItemBankRevision extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_SUPERSEDED = 'superseded';
    public const STATUS_RETIRED = 'retired';

    protected $fillable = [
        'center_id', 'entry_id', 'version_number', 'status', 'assessment_skill',
        'target_cefr_level_template_id', 'question_type', 'task_type', 'learning_objective',
        'cefr_descriptor', 'content_snapshot', 'created_by_user_id', 'approved_at',
    ];

    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'content_snapshot' => 'array',
            'approved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (PlacementItemBankRevision $revision): void {
            if (in_array($revision->getOriginal('status'), [self::STATUS_APPROVED, self::STATUS_SUPERSEDED, self::STATUS_RETIRED], true)
                && $revision->isDirty([
                    'entry_id', 'version_number', 'assessment_skill', 'target_cefr_level_template_id',
                    'question_type', 'task_type', 'learning_objective', 'cefr_descriptor',
                    'content_snapshot', 'created_by_user_id',
                ])) {
                throw new LogicException('Approved placement item bank revision content is immutable.');
            }
        });
        static::deleting(function (PlacementItemBankRevision $revision): void {
            if (in_array($revision->status, [self::STATUS_APPROVED, self::STATUS_SUPERSEDED, self::STATUS_RETIRED], true)) {
                throw new LogicException('Approved placement item bank revisions are immutable.');
            }
        });
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(PlacementItemBankEntry::class, 'entry_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function targetCefrLevel(): BelongsTo
    {
        return $this->belongsTo(LevelTemplate::class, 'target_cefr_level_template_id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(PlacementItemBankReview::class, 'placement_item_bank_revision_id');
    }

    public function questions(): HasMany
    {
        return $this->hasMany(Question::class, 'source_placement_item_bank_revision_id');
    }

    public function scopeForCenter(Builder $query, int $centerId): Builder
    {
        return $query->where('center_id', $centerId);
    }
}