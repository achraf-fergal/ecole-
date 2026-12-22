<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PlacementStimulus extends Model
{
    public const READING = 'reading_passage';

    public const LISTENING = 'listening_audio';

    protected $fillable = [
        'center_id', 'exercise_id', 'kind', 'title', 'reading_content', 'transcript',
        'source_url', 'attribution', 'content_license', 'media_asset_id',
    ];

    protected $hidden = ['transcript'];

    protected function casts(): array
    {
        return ['reading_content' => 'array'];
    }

    public function exercise(): BelongsTo
    {
        return $this->belongsTo(Exercise::class);
    }

    public function mediaAsset(): BelongsTo
    {
        return $this->belongsTo(PlacementMediaAsset::class, 'media_asset_id');
    }

    public function questions(): HasMany
    {
        return $this->hasMany(Question::class, 'placement_stimulus_id');
    }

    public function scopeForCenter(Builder $query, int $centerId): Builder
    {
        return $query->where('center_id', $centerId);
    }
}
