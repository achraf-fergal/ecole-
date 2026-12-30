<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AssistantConversation extends Model
{
    public const CHANNEL_WEBSITE = 'website';

    public const CHANNEL_WHATSAPP = 'whatsapp';

    public const STATUS_BOT = 'bot';

    public const STATUS_HUMAN_HANDOFF = 'human_handoff';

    public const STATUS_CLOSED = 'closed';

    protected $fillable = [
        'center_id',
        'channel',
        'public_id',
        'public_token_hash',
        'external_user_hash',
        'external_user_id',
        'locale',
        'status',
        'last_user_message_at',
        'service_window_expires_at',
        'last_activity_at',
        'structured_state',
        'memory_updated_at',
    ];

    protected $hidden = ['external_user_hash', 'public_token_hash'];

    protected function casts(): array
    {
        return [
            'external_user_id' => 'encrypted',
            'last_user_message_at' => 'datetime',
            'service_window_expires_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'structured_state' => 'array',
            'memory_updated_at' => 'datetime',
        ];
    }

    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(AssistantMessage::class, 'conversation_id')
            ->orderBy('created_at')
            ->orderBy('id');
    }

    public function serviceWindowIsOpen(): bool
    {
        return $this->service_window_expires_at !== null
            && $this->service_window_expires_at->isFuture();
    }
}
