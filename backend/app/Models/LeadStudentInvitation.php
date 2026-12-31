<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LeadStudentInvitation extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'center_id',
        'lead_id',
        'invited_by_user_id',
        'email',
        'token_hash',
        'expires_at',
        'accepted_at',
        'accepted_user_id',
        'cancelled_at',
        'email_sent_at',
        'email_error',
        'created_at',
    ];

    protected $hidden = [
        'token_hash',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'email_sent_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public static function generateRawToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function hashToken(string $rawToken): string
    {
        return hash('sha256', trim($rawToken));
    }

    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by_user_id');
    }

    public function acceptedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accepted_user_id');
    }

    public function scopeForCenter(Builder $query, int $centerId): Builder
    {
        return $query->where('center_id', $centerId);
    }

    public function isAccepted(): bool
    {
        return $this->accepted_at !== null;
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function isPending(): bool
    {
        return ! $this->isAccepted() && ! $this->isCancelled() && ! $this->isExpired();
    }

    public function computedStatus(): string
    {
        if ($this->isAccepted()) {
            return 'accepted';
        }
        if ($this->isCancelled()) {
            return 'cancelled';
        }
        if ($this->isExpired()) {
            return 'expired';
        }

        return 'pending';
    }
}
