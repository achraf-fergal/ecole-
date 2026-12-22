<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class PlacementItemBankEntry extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_RETIRED = 'retired';

    protected $fillable = ['center_id', 'language_id', 'created_by_user_id', 'title', 'status'];

    public function language(): BelongsTo
    {
        return $this->belongsTo(Language::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(PlacementItemBankRevision::class, 'entry_id');
    }

    public function latestRevision(): HasOne
    {
        return $this->hasOne(PlacementItemBankRevision::class, 'entry_id')->latestOfMany('version_number');
    }

    public function latestApprovedRevision(): HasOne
    {
        return $this->hasOne(PlacementItemBankRevision::class, 'entry_id')->ofMany(
            ['version_number' => 'max', 'id' => 'max'],
            fn (Builder $query) => $query->where('status', PlacementItemBankRevision::STATUS_APPROVED)
        );
    }

    public function scopeForCenter(Builder $query, int $centerId): Builder
    {
        return $query->where('center_id', $centerId);
    }
}