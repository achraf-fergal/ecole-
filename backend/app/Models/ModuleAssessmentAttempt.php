<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ModuleAssessmentAttempt extends Model
{
    protected $fillable = ['center_id', 'course_id', 'course_module_id', 'module_assessment_id', 'module_assessment_revision_id', 'student_profile_id', 'attempt_number', 'status', 'passing_score_snapshot', 'max_attempts_snapshot', 'result_settings_snapshot', 'questions_snapshot', 'score', 'max_score', 'percentage', 'passed', 'submission_fingerprint', 'started_at', 'submitted_at', 'graded_at'];

    protected $hidden = ['questions_snapshot', 'submission_fingerprint'];

    protected function casts(): array
    {
        return ['attempt_number' => 'integer', 'passing_score_snapshot' => 'decimal:2', 'max_attempts_snapshot' => 'integer', 'result_settings_snapshot' => 'array', 'questions_snapshot' => 'array', 'score' => 'decimal:2', 'max_score' => 'decimal:2', 'percentage' => 'decimal:2', 'passed' => 'boolean', 'started_at' => 'datetime', 'submitted_at' => 'datetime', 'graded_at' => 'datetime'];
    }

    public function answers(): HasMany
    {
        return $this->hasMany(ModuleAssessmentAttemptAnswer::class, 'module_assessment_attempt_id')->orderBy('id');
    }
}
