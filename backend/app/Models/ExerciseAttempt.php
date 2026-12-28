<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExerciseAttempt extends Model
{
    use HasFactory;

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_GRADED = 'graded';

    protected $fillable = [
        'center_id',
        'exercise_id',
        'course_final_exam_revision_id',
        'placement_test_assignment_id',
        'placement_test_id',
        'placement_test_revision_id',
        'placement_language_id',
        'placement_scoring_version',
        'placement_scoring_rules_snapshot',
        'placement_blueprint_version',
        'placement_blueprint_snapshot',
        'student_profile_id',
        'attempt_number',
        'status',
        'passing_score_snapshot',
        'max_attempts_snapshot',
        'time_limit_minutes_snapshot',
        'deadline_at',
        'show_correct_answers_after_submission_snapshot',
        'result_settings_snapshot',
        'score',
        'max_score',
        'percentage',
        'passed',
        'started_at',
        'submitted_at',
        'graded_at',
        'submission_fingerprint',
    ];

    protected function casts(): array
    {
        return [
            'attempt_number' => 'integer',
            'course_final_exam_revision_id' => 'integer',
            'placement_test_assignment_id' => 'integer',
            'placement_test_id' => 'integer',
            'placement_test_revision_id' => 'integer',
            'placement_language_id' => 'integer',
            'placement_scoring_version' => 'integer',
            'placement_scoring_rules_snapshot' => 'array',
            'placement_blueprint_version' => 'integer',
            'placement_blueprint_snapshot' => 'array',
            'passing_score_snapshot' => 'decimal:2',
            'max_attempts_snapshot' => 'integer',
            'time_limit_minutes_snapshot' => 'integer',
            'deadline_at' => 'datetime',
            'show_correct_answers_after_submission_snapshot' => 'boolean',
            'result_settings_snapshot' => 'array',
            'score' => 'decimal:2',
            'max_score' => 'decimal:2',
            'percentage' => 'decimal:2',
            'passed' => 'boolean',
            'started_at' => 'datetime',
            'submitted_at' => 'datetime',
            'graded_at' => 'datetime',
        ];
    }

    /**
     * Center that owns this attempt.
     */
    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class);
    }

    /**
     * Exercise associated with this attempt.
     */
    public function exercise(): BelongsTo
    {
        return $this->belongsTo(Exercise::class);
    }

    public function courseFinalExamRevision(): BelongsTo
    {
        return $this->belongsTo(CourseFinalExamRevision::class, 'course_final_exam_revision_id');
    }

    public function placementTestAssignment(): BelongsTo
    {
        return $this->belongsTo(PlacementTestAssignment::class);
    }

    public function placementTestRevision(): BelongsTo
    {
        return $this->belongsTo(PlacementTestRevision::class, 'placement_test_revision_id');
    }

    /**
     * Student profile that owns this attempt.
     */
    public function studentProfile(): BelongsTo
    {
        return $this->belongsTo(StudentProfile::class);
    }

    /**
     * Answer records created for this attempt.
     */
    public function answers(): HasMany
    {
        return $this->hasMany(
            ExerciseAttemptAnswer::class,
            'exercise_attempt_id'
        )->orderBy('id');
    }

    /**
     * Restrict queries to a specific center.
     */
    public function scopeForCenter(
        Builder $query,
        int $centerId
    ): Builder {
        return $query->where('center_id', $centerId);
    }

    /**
     * Restrict queries to a specific student profile.
     */
    public function scopeForStudent(
        Builder $query,
        int $studentProfileId
    ): Builder {
        return $query->where('student_profile_id', $studentProfileId);
    }

    /**
     * Restrict queries to a specific exercise.
     */
    public function scopeForExercise(
        Builder $query,
        int $exerciseId
    ): Builder {
        return $query->where('exercise_id', $exerciseId);
    }

    /**
     * Only in-progress attempts.
     */
    public function scopeInProgress(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_IN_PROGRESS);
    }

    /**
     * Only completed/graded attempts.
     */
    public function scopeCompleted(Builder $query): Builder
    {
        return $query->whereIn('status', [
            self::STATUS_SUBMITTED,
            self::STATUS_GRADED,
        ]);
    }

    public function isInProgress(): bool
    {
        return $this->status === self::STATUS_IN_PROGRESS;
    }

    public function isSubmitted(): bool
    {
        return $this->status === self::STATUS_SUBMITTED;
    }

    public function isGraded(): bool
    {
        return $this->status === self::STATUS_GRADED;
    }

    public function isFinished(): bool
    {
        return in_array($this->status, [
            self::STATUS_SUBMITTED,
            self::STATUS_GRADED,
        ], true);
    }

    /**
     * Resolve effective result visibility settings from the immutable attempt snapshot.
     *
     * @return array<string, bool|string>
     */
    public function resolvedResultSettings(): array
    {
        return Exercise::normalizeResultSettings(
            is_array($this->result_settings_snapshot) ? $this->result_settings_snapshot : null,
            (bool) $this->show_correct_answers_after_submission_snapshot
        );
    }
}
