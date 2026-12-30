<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One row per metered AI usage unit (see AssistantQuotaManager).
 * Append-only in practice: the quota manager inserts, nothing updates.
 */
class AssistantUsageEvent extends Model
{
    protected $table = 'assistant_usage_events';

    protected $fillable = [
        'center_id',
        'kind',
        'model',
        'units',
    ];
}
