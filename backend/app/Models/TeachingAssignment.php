<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TeachingAssignment extends Model
{
    public const SCOPE_COURSE = 'course';

    public const SCOPE_COHORT = 'cohort';

    public const SCOPE_SCHEDULE = 'schedule';

    public const SCOPES = [
        self::SCOPE_COURSE,
        self::SCOPE_COHORT,
        self::SCOPE_SCHEDULE,
    ];

    public const ROLE_COURSE_INSTRUCTOR = 'course_instructor';

    public const ROLE_LEAD = 'lead';

    public const ROLE_CO_TEACHER = 'co_teacher';

    public const ROLE_ASSISTANT = 'assistant';

    public const ROLES = [
        self::ROLE_COURSE_INSTRUCTOR,
        self::ROLE_LEAD,
        self::ROLE_CO_TEACHER,
        self::ROLE_ASSISTANT,
    ];

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ENDED = 'ended';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_SCHEDULED,
        self::STATUS_ACTIVE,
        self::STATUS_ENDED,
        self::STATUS_CANCELLED,
    ];

    protected $fillable = [
        'center_id',
        'teacher_user_id',
        'course_id',
        'cohort_id',
        'cohort_schedule_id',
        'copied_from_assignment_id',
        'assignment_scope',
        'role',
        'status',
        'effective_from',
        'effective_until',
        'ended_at',
        'end_reason',
        'assigned_by_user_id',
        'ended_by_user_id',
        'notes',
        'source_type',
        'source_id',
    ];

    protected function casts(): array
    {
        return [
            'effective_from' => 'date:Y-m-d',
            'effective_until' => 'date:Y-m-d',
            'ended_at' => 'datetime',
        ];
    }

    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class);
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'teacher_user_id');
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function cohort(): BelongsTo
    {
        return $this->belongsTo(Cohort::class);
    }

    public function cohortSchedule(): BelongsTo
    {
        return $this->belongsTo(CohortSchedule::class);
    }

    public function copiedFromAssignment(): BelongsTo
    {
        return $this->belongsTo(self::class, 'copied_from_assignment_id');
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by_user_id');
    }

    public function endedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ended_by_user_id');
    }

    public function scopeForCenter(Builder $query, int $centerId): Builder
    {
        return $query->where('center_id', $centerId);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopeForTeacher(Builder $query, int $teacherUserId): Builder
    {
        return $query->where('teacher_user_id', $teacherUserId);
    }

    public function scopeEffectiveOn(Builder $query, ?string $date = null): Builder
    {
        $targetDate = $date ?? now()->toDateString();

        return $query
            ->whereIn('status', [self::STATUS_ACTIVE, self::STATUS_SCHEDULED])
            ->where(function (Builder $q) use ($targetDate): void {
                $q->whereNull('effective_from')
                    ->orWhereDate('effective_from', '<=', $targetDate);
            })
            ->where(function (Builder $q) use ($targetDate): void {
                $q->whereNull('effective_until')
                    ->orWhereDate('effective_until', '>', $targetDate);
            });
    }
}
