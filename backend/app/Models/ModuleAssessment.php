<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ModuleAssessment extends Model
{
    protected $fillable = ['center_id', 'course_id', 'course_module_id', 'status', 'draft_revision_id', 'published_revision_id'];

    public function module(): BelongsTo
    {
        return $this->belongsTo(CourseModule::class, 'course_module_id');
    }

    public function draftRevision(): BelongsTo
    {
        return $this->belongsTo(ModuleAssessmentRevision::class, 'draft_revision_id');
    }

    public function publishedRevision(): BelongsTo
    {
        return $this->belongsTo(ModuleAssessmentRevision::class, 'published_revision_id');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(ModuleAssessmentRevision::class, 'module_assessment_id');
    }
}
