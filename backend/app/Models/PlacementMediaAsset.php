<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlacementMediaAsset extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_RETAINED = 'retained';

    protected $fillable = [
        'center_id', 'exercise_id', 'storage_disk', 'storage_key', 'original_filename',
        'mime_type', 'size_bytes', 'checksum_sha256', 'status', 'uploaded_by_user_id',
    ];

    protected $hidden = ['storage_disk', 'storage_key'];

    protected function casts(): array
    {
        return ['size_bytes' => 'integer'];
    }

    public function exercise(): BelongsTo
    {
        return $this->belongsTo(Exercise::class);
    }

    public function scopeForCenter(Builder $query, int $centerId): Builder
    {
        return $query->where('center_id', $centerId);
    }
}
