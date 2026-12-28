<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssistantMessage extends Model
{
    public const DIRECTION_INBOUND = 'inbound';
    public const DIRECTION_OUTBOUND = 'outbound';

    public const STATUS_RECEIVED = 'received';
    public const STATUS_QUEUED = 'queued';
    public const STATUS_SENDING = 'sending';
    public const STATUS_SENT = 'sent';
    public const STATUS_DELIVERED = 'delivered';
    public const STATUS_READ = 'read';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SUPPRESSED = 'suppressed';
    public const STATUS_UNKNOWN = 'unknown';

    public const PROCESSING_PENDING = 'pending';
    public const PROCESSING = 'processing';
    public const PROCESSING_PROCESSED = 'processed';
    public const PROCESSING_FAILED = 'failed';

    protected $fillable = [
        'center_id',
        'conversation_id',
        'reply_to_message_id',
        'direction',
        'message_type',
        'text',
        'provider_message_id',
        'status',
        'processing_status',
        'metadata',
        'failure_code',
        'failure_reason',
        'processing_started_at',
        'sent_at',
        'delivered_at',
        'read_at',
        'failed_at',
    ];

    protected function casts(): array
    {
        return [
            'text' => 'encrypted',
            'metadata' => 'array',
            'processing_started_at' => 'datetime',
            'sent_at' => 'datetime',
            'delivered_at' => 'datetime',
            'read_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AssistantConversation::class, 'conversation_id');
    }

    public function replyTo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reply_to_message_id');
    }
}
