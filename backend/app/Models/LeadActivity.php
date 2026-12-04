<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class LeadActivity extends Model
{
    public const UPDATED_AT = null;

    public const TYPE_NOTE = 'note';

    public const TYPE_STATUS_CHANGED = 'status_changed';

    public const TYPE_ASSIGNED = 'assigned';

    public const TYPE_FOLLOW_UP_SCHEDULED = 'follow_up_scheduled';

    public const TYPE_FOLLOW_UP_CANCELLED = 'follow_up_cancelled';

    public const TYPE_EMAIL_UPDATED = 'email_updated';

    public const TYPE_STUDENT_INVITED = 'student_invited';

    public const TYPE_INVITATION_CANCELLED = 'invitation_cancelled';

    public const TYPE_STUDENT_CONVERTED = 'student_converted';

    public const TYPE_ENROLLMENT_ACTIVATED = 'enrollment_activated';

    public const TYPES = [
        self::TYPE_NOTE,
        self::TYPE_STATUS_CHANGED,
        self::TYPE_ASSIGNED,
        self::TYPE_FOLLOW_UP_SCHEDULED,
        self::TYPE_FOLLOW_UP_CANCELLED,
        self::TYPE_EMAIL_UPDATED,
        self::TYPE_STUDENT_INVITED,
        self::TYPE_INVITATION_CANCELLED,
        self::TYPE_STUDENT_CONVERTED,
        self::TYPE_ENROLLMENT_ACTIVATED,
    ];

    protected $fillable = [
        'center_id',
        'lead_id',
        'actor_user_id',
        'type',
        'body',
        'metadata',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('Lead activity timeline records are append-only.');
        });

        static::deleting(function (): void {
            throw new LogicException('Lead activity timeline records cannot be deleted.');
        });
    }

    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    public function scopeForCenter(Builder $query, int $centerId): Builder
    {
        return $query->where('center_id', $centerId);
    }
}
