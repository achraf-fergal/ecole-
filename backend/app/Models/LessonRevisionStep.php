<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LessonRevisionStep extends Model
{
    protected $fillable = [
        'center_id', 'course_id', 'lesson_id', 'lesson_revision_id',
        'lesson_block_id', 'step_type', 'node_index', 'sort_order', 'is_required',
    ];

    protected function casts(): array
    {
        return ['node_index' => 'integer', 'sort_order' => 'integer', 'is_required' => 'boolean'];
    }

    public function block(): BelongsTo
    {
        return $this->belongsTo(LessonBlock::class, 'lesson_block_id');
    }

    public function progress(): HasMany
    {
        return $this->hasMany(LessonStepProgress::class, 'lesson_revision_step_id');
    }
}
