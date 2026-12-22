<?php

namespace App\Models;

use Database\Factories\EnrollmentPaymentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EnrollmentPayment extends Model
{
    /** @use HasFactory<EnrollmentPaymentFactory> */
    use HasFactory;

    protected $fillable = [
        'center_id',
        'enrollment_id',
        'amount',
        'currency',
        'months_covered',
        'coverage_from',
        'coverage_until',
        'paid_at',
        'payment_method',
        'reference',
        'note',
        'recorded_by_user_id',
        'voided_at',
        'voided_by_user_id',
        'void_reason',
        'idempotency_key',
        'request_hash',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'months_covered' => 'integer',
            'coverage_from' => 'date',
            'coverage_until' => 'date',
            'paid_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by_user_id');
    }
}
