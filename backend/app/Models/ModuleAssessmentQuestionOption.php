<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ModuleAssessmentQuestionOption extends Model
{
    protected $fillable = ['center_id', 'module_assessment_revision_id', 'question_id', 'option_text', 'is_correct', 'sort_order'];

    protected $hidden = ['is_correct'];

    protected function casts(): array
    {
        return ['is_correct' => 'boolean', 'sort_order' => 'integer'];
    }
}
