<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class PlacementItemBankReview extends Model
{
    protected $fillable = [
        'center_id', 'placement_item_bank_revision_id', 'reviewer_user_id',
        'round', 'checklist', 'decision', 'note', 'reviewed_at',
    ];

    protected function casts(): array
    {
        return ['round' => 'integer', 'checklist' => 'array', 'reviewed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Placement item bank reviews are append-only.'));
        static::deleting(fn () => throw new LogicException('Placement item bank reviews are append-only.'));
    }

    public function revision(): BelongsTo
    {
        return $this->belongsTo(PlacementItemBankRevision::class, 'placement_item_bank_revision_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_user_id');
    }

    public function scopeForCenter(Builder $query, int $centerId): Builder
    {
        return $query->where('center_id', $centerId);
    }
}