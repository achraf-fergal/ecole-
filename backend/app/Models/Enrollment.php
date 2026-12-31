<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\EnrollmentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Enrollment extends Model
{
    /** @use HasFactory<EnrollmentFactory> */
    use HasFactory;

    /*
    |--------------------------------------------------------------------------
    | Enrollment Statuses
    |--------------------------------------------------------------------------
    */

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_SUSPENDED,
        self::STATUS_COMPLETED,
        self::STATUS_CANCELLED,
    ];

    /*
    |--------------------------------------------------------------------------
    | Mass Assignment
    |--------------------------------------------------------------------------
    */

    protected $fillable = [
        'center_id',
        'course_id',
        'student_profile_id',
        'cohort_id',
        'granted_by_user_id',
        'status',
        'start_at',
        'end_at',
        'financial_confirmed_at',
        'financial_confirmed_by_user_id',
        'financial_authorization_note',
        'monthly_billing_enabled_snapshot',
        'monthly_fee_amount_snapshot',
        'monthly_fee_currency_snapshot',
        'billing_anchor_date',
        'monthly_billing_activated_at',
        'monthly_billing_activated_by_user_id',
        'billing_origin_enrollment_id',
    ];

    /*
    |--------------------------------------------------------------------------
    | Attribute Casting
    |--------------------------------------------------------------------------
    */

    protected function casts(): array
    {
        return [
            'start_at' => 'datetime',
            'end_at' => 'datetime',
            'financial_confirmed_at' => 'datetime',
            'monthly_billing_enabled_snapshot' => 'boolean',
            'monthly_fee_amount_snapshot' => 'decimal:2',
            'billing_anchor_date' => 'date',
            'monthly_billing_activated_at' => 'datetime',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Relationships
    |--------------------------------------------------------------------------
    */

    /**
     * Center owning this enrollment.
     */
    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class);
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /**
     * Student receiving access.
     */
    public function studentProfile(): BelongsTo
    {
        return $this->belongsTo(
            StudentProfile::class
        );
    }

    /**
     * Teaching group associated with this enrollment.
     */
    public function cohort(): BelongsTo
    {
        return $this->belongsTo(Cohort::class);
    }

    /**
     * User who granted this enrollment.
     */
    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'granted_by_user_id'
        );
    }

    public function payments(): HasMany
    {
        return $this->hasMany(EnrollmentPayment::class)->orderBy('coverage_from')->orderBy('id');
    }

    /*
    |--------------------------------------------------------------------------
    | Query Scopes
    |--------------------------------------------------------------------------
    */

    /**
     * Restrict enrollments to one center.
     */
    public function scopeForCenter(
        Builder $query,
        int $centerId
    ): Builder {
        return $query->where(
            'center_id',
            $centerId
        );
    }

    /**
     * Filter enrollments belonging to a student profile.
     */
    public function scopeForStudentProfile(
        Builder $query,
        int $studentProfileId
    ): Builder {
        return $query->where(
            'student_profile_id',
            $studentProfileId
        );
    }

    public function scopeForCourseAccess(Builder $query, Course $course, int $centerId): Builder
    {
        $query->where('center_id', $centerId)->where('course_id', $course->id);

        if ($course->enrollment_mode === 'cohort_based') {
            return $query->whereHas('cohort', static function (Builder $cohorts) use ($course, $centerId): void {
                $cohorts->where('center_id', $centerId)
                    ->where('course_id', $course->id)
                    ->whereIn('status', [Cohort::STATUS_OPEN, Cohort::STATUS_IN_PROGRESS, Cohort::STATUS_COMPLETED]);
            });
        }

        return $query->whereNull('cohort_id');
    }

    /**
     * Return enrollments that grant access at a given time.
     */
    public function scopeActiveAt(
        Builder $query,
        ?CarbonInterface $at = null
    ): Builder {
        $at ??= now();

        return $query
            ->where('status', self::STATUS_ACTIVE)
            ->where('start_at', '<=', $at)
            ->where(function (Builder $dateQuery) use ($at) {
                $dateQuery
                    ->whereNull('end_at')
                    ->orWhere('end_at', '>=', $at);
            });
    }

    /*
    |--------------------------------------------------------------------------
    | State Helpers
    |--------------------------------------------------------------------------
    */

    /**
     * Check whether this enrollment grants access
     * at the provided date and time.
     */
    public function isActiveAt(
        ?CarbonInterface $at = null
    ): bool {
        $at ??= now();

        if ($this->status !== self::STATUS_ACTIVE) {
            return false;
        }

        if (
            $this->start_at === null
            || $this->start_at->greaterThan($at)
        ) {
            return false;
        }

        if (
            $this->end_at !== null
            && $this->end_at->lessThan($at)
        ) {
            return false;
        }

        return true;
    }

    public function isSuspended(): bool
    {
        return $this->status === self::STATUS_SUSPENDED;
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }
}
