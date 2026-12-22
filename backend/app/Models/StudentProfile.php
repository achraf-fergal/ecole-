<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\StudentProfileFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StudentProfile extends Model
{
    /** @use HasFactory<StudentProfileFactory> */
    use HasFactory;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_ARCHIVED = 'archived';

    protected $fillable = [
        'center_id',
        'user_id',
        'student_code',
        'phone',
        'status',
    ];

    protected function casts(): array
    {
        return [];
    }

    /**
     * Center owning this student profile.
     */
    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class);
    }

    /**
     * Authentication account associated with this profile.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Assessment attempts belonging to this student.
     */
    public function exerciseAttempts(): HasMany
    {
        return $this->hasMany(ExerciseAttempt::class, 'student_profile_id');
    }

    public function placementTestAssignments(): HasMany
    {
        return $this->hasMany(PlacementTestAssignment::class);
    }

    public function certificates(): HasMany
    {
        return $this->hasMany(Certificate::class);
    }

    /**
     * Restrict profiles to a specific tenant.
     */
    public function scopeForCenter(Builder $query, int $centerId): Builder
    {
        return $query->where('center_id', $centerId);
    }

    /**
     * Retrieve active student profiles only.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopeActiveCenterStudent(Builder $query, int $centerId): Builder
    {
        return $query
            ->where('student_profiles.center_id', $centerId)
            ->where('student_profiles.status', self::STATUS_ACTIVE)
            ->whereHas('user', function (Builder $userQuery) use ($centerId): void {
                $userQuery->where('status', User::STATUS_ACTIVE)
                    ->whereHas('centerMemberships', function (Builder $membershipQuery) use ($centerId): void {
                        $membershipQuery->where('center_id', $centerId)
                            ->where('status', 'active')
                            ->whereHas('roles', fn (Builder $roleQuery) => $roleQuery->where('key', 'student'));
                    });
            });
    }

    public function scopeWithActiveEnrollmentAt(Builder $query, int $centerId, CarbonInterface $at): Builder
    {
        return $query->whereHas('enrollments', function (Builder $enrollmentQuery) use ($centerId, $at): void {
            $enrollmentQuery->forCenter($centerId)->activeAt($at);
        });
    }

    public function scopeWithoutRecentLearningActivity(Builder $query, int $centerId, CarbonInterface $cutoffUtc): Builder
    {
        $cutoff = $cutoffUtc->copy()->utc()->format('Y-m-d H:i:s');

        return $query
            ->whereNotExists(function ($activityQuery) use ($centerId, $cutoff): void {
                $activityQuery->selectRaw('1')->from('lesson_progresses as lp')
                    ->whereColumn('lp.student_profile_id', 'student_profiles.id')
                    ->whereColumn('lp.center_id', 'student_profiles.center_id')
                    ->where('lp.center_id', $centerId)->whereNotNull('lp.last_accessed_at')
                    ->where('lp.last_accessed_at', '>=', $cutoff);
            })
            ->whereNotExists(function ($activityQuery) use ($centerId, $cutoff): void {
                $activityQuery->selectRaw('1')->from('lesson_step_progresses as lsp')
                    ->whereColumn('lsp.student_profile_id', 'student_profiles.id')
                    ->whereColumn('lsp.center_id', 'student_profiles.center_id')
                    ->where('lsp.center_id', $centerId)->whereNotNull('lsp.last_accessed_at')
                    ->where('lsp.last_accessed_at', '>=', $cutoff);
            });
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /**
     * All course enrollments belonging to this student.
     */
    public function enrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class);
    }

    public function convertedLeads(): HasMany
    {
        return $this->hasMany(Lead::class, 'converted_student_profile_id')
            ->orderByDesc('converted_at')
            ->orderByDesc('id');
    }

    public function isArchived(): bool
    {
        return $this->status === self::STATUS_ARCHIVED;
    }
}
