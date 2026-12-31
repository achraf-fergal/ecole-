<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ModuleAssessmentAttemptAnswer extends Model
{
    protected $fillable = ['center_id', 'module_assessment_id', 'module_assessment_revision_id', 'module_assessment_attempt_id', 'question_id', 'question_type_snapshot', 'prompt_snapshot', 'points_possible', 'options_snapshot', 'selected_option_id', 'selected_option_ids', 'text_answer', 'correct_option_id_snapshot', 'correct_option_ids_snapshot', 'answer_config_snapshot', 'is_correct', 'points_awarded'];

    protected $hidden = ['correct_option_id_snapshot', 'correct_option_ids_snapshot', 'answer_config_snapshot', 'is_correct', 'points_awarded'];

    protected function casts(): array
    {
        return ['points_possible' => 'decimal:2', 'options_snapshot' => 'array', 'selected_option_ids' => 'array', 'correct_option_ids_snapshot' => 'array', 'answer_config_snapshot' => 'array', 'is_correct' => 'boolean', 'points_awarded' => 'decimal:2'];
    }
}
