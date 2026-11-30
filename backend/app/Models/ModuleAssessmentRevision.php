<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ModuleAssessmentRevision extends Model
{
    protected $fillable = ['center_id', 'module_assessment_id', 'course_id', 'course_module_id', 'version_number', 'status', 'title', 'instructions', 'total_points', 'passing_score', 'max_attempts', 'result_settings', 'published_at'];

    protected $hidden = ['result_settings'];

    protected function casts(): array
    {
        return ['version_number' => 'integer', 'total_points' => 'decimal:2', 'passing_score' => 'decimal:2', 'max_attempts' => 'integer', 'result_settings' => 'array', 'published_at' => 'datetime'];
    }

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(ModuleAssessment::class, 'module_assessment_id');
    }

    public function questions(): HasMany
    {
        return $this->hasMany(ModuleAssessmentQuestion::class, 'module_assessment_revision_id')->orderBy('sort_order')->orderBy('id');
    }
}
