<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlacementTestResult extends Model
{
    public const REVIEW_PENDING = 'pending';

    public const REVIEW_MANUAL_REQUIRED = 'manual_review_required';

    public const REVIEW_CONFIRMED = 'confirmed';

    public const REVIEW_OVERRIDDEN = 'overridden';

    protected $fillable = [
        'center_id', 'placement_test_assignment_id', 'student_profile_id', 'placement_test_id', 'exercise_attempt_id',
        'language_id', 'total_score', 'overall_percentage', 'skill_scores', 'recommended_level_id', 'confirmed_level_id', 'review_status',
        'reviewed_by_user_id', 'reviewed_at', 'review_note', 'scoring_rules_snapshot', 'scoring_version',
        'blueprint_version', 'blueprint_snapshot',
        'recommended_cefr_level_template_id', 'confirmed_cefr_level_template_id', 'recommended_center_level_id', 'confirmed_center_level_id',
    ];

    protected function casts(): array
    {
        return [
            'total_score' => 'decimal:2', 'overall_percentage' => 'decimal:2', 'skill_scores' => 'array', 'scoring_rules_snapshot' => 'array',
            'scoring_version' => 'integer', 'blueprint_version' => 'integer', 'blueprint_snapshot' => 'array',
            'reviewed_at' => 'datetime',
        ];
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(PlacementTestAssignment::class, 'placement_test_assignment_id');
    }

    public function placementTest(): BelongsTo
    {
        return $this->belongsTo(PlacementTest::class);
    }

    public function exerciseAttempt(): BelongsTo
    {
        return $this->belongsTo(ExerciseAttempt::class);
    }

    public function studentProfile(): BelongsTo
    {
        return $this->belongsTo(StudentProfile::class);
    }

    public function recommendedLevel(): BelongsTo
    {
        return $this->belongsTo(Level::class, 'recommended_level_id');
    }

    public function confirmedLevel(): BelongsTo
    {
        return $this->belongsTo(Level::class, 'confirmed_level_id');
    }

    public function recommendedCefrLevel(): BelongsTo { return $this->belongsTo(LevelTemplate::class, 'recommended_cefr_level_template_id'); }
    public function confirmedCefrLevel(): BelongsTo { return $this->belongsTo(LevelTemplate::class, 'confirmed_cefr_level_template_id'); }
    public function recommendedCenterLevel(): BelongsTo { return $this->belongsTo(Level::class, 'recommended_center_level_id'); }
    public function confirmedCenterLevel(): BelongsTo { return $this->belongsTo(Level::class, 'confirmed_center_level_id'); }

    public function scopeForCenter(Builder $query, int $centerId): Builder
    {
        return $query->where('center_id', $centerId);
    }
}
