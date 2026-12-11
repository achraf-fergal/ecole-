<?php

namespace App\Models;

use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class CohortScheduleVersion extends Model
{
    protected static function booted(): void
    {
        static::creating(function (self $version): void {
            $timezone = $version->timezone_snapshot;
            if (! is_string($timezone) || trim($timezone) === '') {
                $timezone = DB::table('centers')
                    ->where('id', $version->center_id)
                    ->value('timezone');
            }

            if (! is_string($timezone) || trim($timezone) === '') {
                throw new RuntimeException("Cannot create schedule version: center {$version->center_id} has no timezone.");
            }

            $timezone = trim($timezone);
            if (! in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
                throw new RuntimeException("Cannot create schedule version with invalid timezone '{$timezone}'.");
            }

            $version->timezone_snapshot = $timezone;
        });
    }

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_WITHDRAWN = 'withdrawn';

    public const STATUS_DISCARDED = 'discarded';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PUBLISHED,
        self::STATUS_WITHDRAWN,
        self::STATUS_DISCARDED,
    ];

    protected $fillable = [
        'center_id',
        'cohort_id',
        'version_number',
        'status',
        'lock_version',
        'timezone_snapshot',
        'effective_from_date',
        'effective_until_date',
        'effective_from_at_utc',
        'effective_until_at_utc',
        'copied_from_version_id',
        'create_request_key',
        'create_request_hash',
        'published_at',
        'published_by_user_id',
        'withdrawn_at',
        'withdrawn_by_user_id',
        'withdraw_reason',
        'discarded_at',
        'discarded_by_user_id',
        'discard_reason',
        'notes',
        'created_by_user_id',
        'is_baseline_backfill',
    ];

    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'lock_version' => 'integer',
            'effective_from_date' => 'date:Y-m-d',
            'effective_until_date' => 'date:Y-m-d',
            'effective_from_at_utc' => 'datetime:Y-m-d H:i:s.u',
            'effective_until_at_utc' => 'datetime:Y-m-d H:i:s.u',
            'published_at' => 'datetime',
            'withdrawn_at' => 'datetime',
            'discarded_at' => 'datetime',
            'is_baseline_backfill' => 'boolean',
        ];
    }

    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class);
    }

    public function cohort(): BelongsTo
    {
        return $this->belongsTo(Cohort::class);
    }

    public function copiedFromVersion(): BelongsTo
    {
        return $this->belongsTo(self::class, 'copied_from_version_id');
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(CohortSchedule::class, 'schedule_version_id')
            ->orderBy('day_of_week')
            ->orderBy('start_time')
            ->orderBy('id');
    }

    public function publishedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by_user_id');
    }

    public function withdrawnBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'withdrawn_by_user_id');
    }

    public function discardedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'discarded_by_user_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function scopeForCenter(Builder $query, int $centerId): Builder
    {
        return $query->where('center_id', $centerId);
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PUBLISHED);
    }
}
