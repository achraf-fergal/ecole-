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
        static::creating(function (PlacementPilotRun $run): void {
            if ($run->status !== self::DRAFT || $run->started_at !== null || $run->closed_at !== null) {
                throw new LogicException('Placement pilot runs must be created as drafts without lifecycle timestamps.');
            }
        });

        static::updating(function (PlacementPilotRun $run): void {
            if ($run->isDirty(['center_id', 'placement_test_id', 'placement_test_revision_id', 'created_by_user_id', 'name', 'purpose', 'target_population_notes'])) {
                throw new LogicException('Placement pilot identity and metadata are immutable after creation.');
            }

            $statusChanged = $run->isDirty('status');
            $timestampsChanged = $run->isDirty(['started_at', 'closed_at']);
            if (! $statusChanged) {
                if ($timestampsChanged) {
                    throw new LogicException('Placement pilot lifecycle timestamps can change only during a valid status transition.');
                }

                return;
            }

            $validOpening = $run->getOriginal('status') === self::DRAFT
                && $run->status === self::OPEN
                && $run->started_at !== null
                && $run->closed_at === null;
            $validClosing = $run->getOriginal('status') === self::OPEN
                && $run->status === self::CLOSED
                && $run->getOriginal('started_at') !== null
                && $run->started_at !== null
                && $run->closed_at !== null;

            if (! $validOpening && ! $validClosing) {
                throw new LogicException('Placement pilot runs may transition only from draft to open to closed with required timestamps.');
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
