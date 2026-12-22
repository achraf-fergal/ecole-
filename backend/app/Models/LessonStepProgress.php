<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LessonStepProgress extends Model
{
    protected $table = 'lesson_step_progresses';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_COMPLETED = 'completed';

    protected $fillable = [
        'center_id', 'student_profile_id', 'lesson_id', 'lesson_revision_id',
        'lesson_revision_step_id', 'status', 'completion_source', 'exercise_attempt_id',
        'started_at', 'last_accessed_at', 'completed_at',
    ];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'last_accessed_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    public function step(): BelongsTo
    {
        return $this->belongsTo(LessonRevisionStep::class, 'lesson_revision_step_id');
    }

    public function studentProfile(): BelongsTo
    {
        return $this->belongsTo(StudentProfile::class);
    }
}
