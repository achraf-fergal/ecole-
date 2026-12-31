<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ModuleAssessmentQuestion extends Model
{
    protected $fillable = ['center_id', 'course_id', 'course_module_id', 'module_assessment_id', 'module_assessment_revision_id', 'question_type', 'prompt', 'explanation', 'answer_config', 'points', 'sort_order'];

    protected $hidden = ['explanation', 'answer_config'];

    protected function casts(): array
    {
        return ['answer_config' => 'array', 'points' => 'decimal:2', 'sort_order' => 'integer'];
    }

    public function options(): HasMany
    {
        return $this->hasMany(ModuleAssessmentQuestionOption::class, 'question_id')->orderBy('sort_order')->orderBy('id');
    }
}
