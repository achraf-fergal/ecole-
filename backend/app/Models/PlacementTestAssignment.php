<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class PlacementTestAssignment extends Model
{
    protected $fillable = [
        'center_id', 'placement_test_id', 'student_profile_id', 'source_enrollment_id', 'assigned_by_user_id', 'assigned_at', 'placement_test_revision_id', 'placement_pilot_run_id',
        'max_attempts', 'access_starts_at', 'access_ends_at', 'revoked_at', 'revoked_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'assigned_at' => 'datetime',
            'max_attempts' => 'integer',
            'access_starts_at' => 'datetime',
            'access_ends_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function placementTest(): BelongsTo
    {
        return $this->belongsTo(PlacementTest::class);
    }

    public function revision(): BelongsTo
    {
        return $this->belongsTo(PlacementTestRevision::class, 'placement_test_revision_id');
    }

    public function pilotRun(): BelongsTo
    {
        return $this->belongsTo(PlacementPilotRun::class, 'placement_pilot_run_id');
    }

    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by_user_id');
    }

    public function studentProfile(): BelongsTo
    {
        return $this->belongsTo(StudentProfile::class);
    }

    public function sourceEnrollment(): BelongsTo
    {
        return $this->belongsTo(Enrollment::class, 'source_enrollment_id');
    }

    public function results(): HasMany
    {
        return $this->hasMany(PlacementTestResult::class);
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(ExerciseAttempt::class, 'placement_test_assignment_id');
    }

    public function latestAttempt(): HasOne
    {
        return $this->hasOne(ExerciseAttempt::class, 'placement_test_assignment_id')->latestOfMany('attempt_number');
    }

    public function scopeForCenter(Builder $query, int $centerId): Builder
    {
        return $query->where('center_id', $centerId);
    }
}
