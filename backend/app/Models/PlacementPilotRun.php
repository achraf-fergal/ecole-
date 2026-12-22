<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class PlacementPilotRun extends Model
{
    public const DRAFT = 'draft';

    public const OPEN = 'open';

    public const CLOSED = 'closed';

    protected $fillable = [
        'center_id', 'placement_test_id', 'placement_test_revision_id', 'created_by_user_id',
        'name', 'purpose', 'target_population_notes', 'status', 'started_at', 'closed_at',
    ];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (PlacementPilotRun $run): void {
            if ($run->isDirty(['center_id', 'placement_test_id', 'placement_test_revision_id', 'created_by_user_id', 'name', 'purpose', 'target_population_notes'])) {
                throw new LogicException('Placement pilot identity and metadata are immutable after creation.');
            }
        });
    }

    public function placementTest(): BelongsTo
    {
        return $this->belongsTo(PlacementTest::class);
    }

    public function revision(): BelongsTo
    {
        return $this->belongsTo(PlacementTestRevision::class, 'placement_test_revision_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(PlacementTestAssignment::class, 'placement_pilot_run_id');
    }

    public function scopeForCenter(Builder $query, int $centerId): Builder
    {
        return $query->where('center_id', $centerId);
    }
}
