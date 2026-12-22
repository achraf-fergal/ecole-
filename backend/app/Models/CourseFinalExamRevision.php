<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CourseFinalExamRevision extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_SUPERSEDED = 'superseded';

    protected $fillable = [
        'center_id', 'course_id', 'exercise_id', 'version_number', 'status', 'title', 'instructions',
        'passing_score', 'max_attempts', 'result_settings', 'total_points', 'questions_snapshot', 'published_at',
    ];

    protected $hidden = ['questions_snapshot', 'result_settings'];

    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'passing_score' => 'decimal:2',
            'max_attempts' => 'integer',
            'result_settings' => 'array',
            'total_points' => 'decimal:2',
            'questions_snapshot' => 'array',
            'published_at' => 'datetime',
        ];
    }

    public function exercise(): BelongsTo
    {
        return $this->belongsTo(Exercise::class);
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function questions(): HasMany
    {
        return $this->hasMany(Question::class, 'course_final_exam_revision_id')
            ->orderBy('sort_order')->orderBy('id');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(ExerciseAttempt::class, 'course_final_exam_revision_id');
    }
}
