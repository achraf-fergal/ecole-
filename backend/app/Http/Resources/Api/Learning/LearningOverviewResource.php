<?php

namespace App\Http\Resources\Api\Learning;

use App\Models\CourseModule;
use App\Models\Lesson;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LearningOverviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $course = $this->resource['course'];
        $modules = $this->resource['modules'];
        $progressByLesson = $this->resource['progress_by_lesson'];

        return [
            'access_mode' => $this->resource['access_mode'],

            'course' => [
                'id' => $course->id,
                'title' => $course->title,
                'slug' => $course->slug,
                'short_description' => $course->short_description,
                'duration_hours' => $course->duration_hours,
                'cover_image_url' => $course->cover_image_url,
                'language' => $course->language?->name,
                'level' => $course->level?->name,
                'study_format' => $course->study_format,
                'status' => $course->status,
                'published_at' => $course->published_at?->toIso8601String(),
                'progression_mode' => $course->progression_mode ?? 'free',
            ],

            'progress_summary' => $this->resource['progress_summary'],
            'progress_available' => $this->resource['progress_available'],
            'continue_target' => $this->resource['continue_target'],
            'final_exam' => $this->resource['final_exam'] ?? null,

            'modules' => $modules->map(
                function (CourseModule $module) use ($progressByLesson) {
                    return [
                        'id' => $module->id,
                        'title' => $module->title,
                        'description' => $module->description,
                        'sort_order' => $module->sort_order,
                        'status' => $module->status,
                        'published_at' => $module->published_at?->toIso8601String(),
                        'assessment' => $this->resource['assessments_by_module'][$module->id] ?? null,

                        'lessons' => $module->lessons->map(
                            function (Lesson $lesson) use ($progressByLesson) {
                                $progress = $progressByLesson->get($lesson->id);

                                return [
                                    'id' => $lesson->id,
                                    'title' => $lesson->title,
                                    'description' => $lesson->description,
                                    'content_type' => $lesson->content_type,
                                    'duration_minutes' => $lesson->duration_minutes,
                                    'sort_order' => $lesson->sort_order,
                                    'status' => $lesson->status,
                                    'published_at' => $lesson->published_at?->toIso8601String(),

                                    'progress' => $this->resource['access_mode'] === 'teacher' ? null : [
                                        'status' => $progress?->status ?? 'not_started',
                                        'last_position_seconds' => $progress?->last_position_seconds ?? 0,
                                        'started_at' => $progress?->started_at?->toIso8601String(),
                                        'completed_at' => $progress?->completed_at?->toIso8601String(),
                                        'last_accessed_at' => $progress?->last_accessed_at?->toIso8601String(),
                                    ],
                                    'progression' => $this->resource['access_mode'] === 'teacher' ? null : ($this->resource['step_states_by_lesson'][$lesson->id] ?? [
                                        'status' => $progress?->status ?? 'not_started',
                                        'completed_steps' => 0,
                                        'total_steps' => 0,
                                    ]),
                                ];
                            }
                        )->values(),
                    ];
                }
            )->values(),
        ];
    }
}
