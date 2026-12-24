<?php

namespace App\\Services\\Learning;

use Illuminate\\Support\\Facades\\Validator;
use Illuminate\\Validation\\ValidationException;

final class PlacementAssessmentTaxonomy
{
    private const SKILL_TASKS = [
        'grammar' => ['selected_response', 'true_false', 'gap_fill', 'open_gap_fill', 'short_answer', 'other'],
        'vocabulary' => ['selected_response', 'true_false', 'word_in_context', 'collocation_choice', 'gap_fill', 'open_gap_fill', 'short_answer', 'other'],
        'reading' => ['read_and_select', 'extended_reading', 'gap_fill', 'open_gap_fill', 'short_answer', 'other'],
        'listening' => ['listen_and_select', 'short_listening', 'extended_listening', 'gap_fill', 'open_gap_fill', 'short_answer', 'other'],
    ];

    private const TASK_RESPONSES = [
        'selected_response' => ['single_choice', 'multiple_select'],
        'true_false' => ['true_false'],
        'gap_fill' => ['fill_in_the_blanks'],
        'open_gap_fill' => ['fill_in_the_blanks', 'short_answer'],
        'word_in_context' => ['single_choice', 'multiple_select'],
        'collocation_choice' => ['single_choice', 'multiple_select'],
        'read_and_select' => ['single_choice', 'multiple_select'],
        'listen_and_select' => ['single_choice', 'multiple_select'],
        'extended_reading' => ['single_choice', 'multiple_select', 'short_answer', 'fill_in_the_blanks'],
        'short_listening' => ['single_choice', 'multiple_select', 'short_answer'],
        'extended_listening' => ['single_choice', 'multiple_select', 'short_answer', 'fill_in_the_blanks'],
        'short_answer' => ['short_answer'],
        'other' => ['single_choice', 'true_false', 'multiple_select', 'short_answer', 'fill_in_the_blanks'],
    ];

    public static function taskTypes(): array
    {
        return array_values(array_unique(array_merge(...array_values(self::SKILL_TASKS))));
    }

    public static function taskTypesBySkill(): array
    {
        return self::SKILL_TASKS;
    }

    public static function isCompatible(string $taskType, string $questionType): bool
    {
        return in_array($questionType, self::TASK_RESPONSES[$taskType] ?? [], true);
    }

    public static function assertCompatible(string $taskType, string $questionType, string $field = 'question_type'): void
    {
        if (! self::isCompatible($taskType, $questionType)) {
            throw ValidationException::withMessages([
                $field => ["Response type '{$questionType}' is not compatible with task type '{$taskType}'."],
            ]);
        }
    }

    public static function isTaskAllowedForSkill(string $skill, string $taskType): bool
    {
        return in_array($taskType, self::SKILL_TASKS[$skill] ?? [], true);
    }
}
