<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CenterWhatsAppChannel extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_PAUSED = 'paused';

    protected $table = 'center_whatsapp_channels';

    protected $fillable = [
        'center_id',
        'waba_id',
        'phone_number_id',
        'display_phone_number',
        'access_token',
        'status',
        'registered_at',
        'verified_at',
        'subscribed_at',
        'subscribed_app_id',
        'webhook_setup_confirmed_at',
    ];

    protected $hidden = [
        'access_token',
    ];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'registered_at' => 'datetime',
            'verified_at' => 'datetime',
            'subscribed_at' => 'datetime',
            'webhook_setup_confirmed_at' => 'datetime',
        ];
    }

    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class);
    }

    public function isActive(): bool
    {
        $appId = trim((string) config('services.whatsapp.app_id'));

        return $this->status === self::STATUS_ACTIVE
            && $this->registered_at !== null
            && $this->verified_at !== null
            && $this->subscribed_at !== null
            && $this->webhook_setup_confirmed_at !== null
            && $appId !== ''
            && is_string($this->subscribed_app_id)
            && hash_equals($appId, $this->subscribed_app_id);
    }
}
