<?php

namespace Tests\Feature\Learning;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\CourseFinalExamRevision;
use App\Models\CourseModule;
use App\Models\Enrollment;
use App\Models\Exercise;
use App\Models\Lesson;
use App\Models\LessonAsset;
use App\Models\LessonBlock;
use App\Models\LessonProgress;
use App\Models\LessonRevision;
use App\Models\LessonRevisionStep;
use App\Models\LessonStepProgress;
use App\Models\ModuleAssessment;
use App\Models\ModuleAssessmentAttempt;
use App\Models\ModuleAssessmentQuestion;
use App\Models\ModuleAssessmentQuestionOption;
use App\Models\ModuleAssessmentRevision;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\VideoPlaybackSession;
use App\Models\User;
use App\Services\Learning\LearningProgressionService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPOpenSourceSaver\JWTAuth\JWTGuard;
use Tests\TestCase;

class LearningProgressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_sequential_course_exposes_only_current_text_node_and_blocks_future_lesson(): void
    {
        [$center, $course, $student, $first, $second, $token] = $this->context();
        $base = "/api/centers/{$center->slug}/courses/{$course->slug}/learn";

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/lessons/{$first->id}")
            ->assertOk()
            ->assertJsonPath('data.progression.mode', 'sequential')
            ->assertJsonPath('data.blocks.0.content_json.content.0.content.0.text', 'Paragraph 1')
            ->assertJsonCount(1, 'data.blocks.0.content_json.content')
            ->assertJsonPath('data.blocks.0.steps.0.status', 'in_progress')
            ->assertJsonPath('data.blocks.0.steps.1.status', 'locked')
            ->assertJsonPath('data.blocks.0.steps.2.status', 'locked');

        $response->assertJsonMissing(['text' => 'Paragraph 2']);
        $this->assertDatabaseMissing('lesson_step_progresses', [
            'student_profile_id' => $student->id,
            'lesson_revision_step_id' => LessonRevisionStep::query()->where('lesson_id', $first->id)->orderBy('sort_order')->firstOrFail()->id,
            'status' => 'completed',
        ]);
        $this->withHeader('Authorization', "Bearer {$token}")
            ->patchJson("{$base}/lessons/{$first->id}/progress", ['completed' => true])
            ->assertUnprocessable();
        $this->assertDatabaseMissing('lesson_progresses', [
            'student_profile_id' => $student->id,
            'lesson_id' => $first->id,
            'status' => 'completed',
        ]);
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/lessons/{$second->id}")
            ->assertStatus(409);

        $firstStep = LessonRevisionStep::query()->where('lesson_id', $first->id)->orderBy('sort_order')->firstOrFail();
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/lessons/{$first->id}/steps/{$firstStep->id}/complete")
            ->assertUnprocessable();
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/lessons/{$first->id}/steps/{$firstStep->id}/complete", ['event' => 'text_viewed'])
            ->assertOk();
        $completedAt = LessonStepProgress::query()->where('lesson_revision_step_id', $firstStep->id)->firstOrFail()->completed_at->toIso8601String();
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/lessons/{$first->id}/steps/{$firstStep->id}/complete", ['event' => 'text_viewed'])
            ->assertOk();
        $this->assertSame(1, LessonStepProgress::query()->where('student_profile_id', $student->id)->where('lesson_revision_step_id', $firstStep->id)->count());
        $this->assertSame('text_viewed', LessonStepProgress::query()->where('lesson_revision_step_id', $firstStep->id)->value('completion_source'));
        $this->assertSame($completedAt, LessonStepProgress::query()->where('lesson_revision_step_id', $firstStep->id)->firstOrFail()->completed_at->toIso8601String());

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/lessons/{$first->id}")
            ->assertOk()
            ->assertJsonCount(2, 'data.blocks.0.content_json.content')
            ->assertJsonPath('data.blocks.0.steps.0.status', 'completed')
            ->assertJsonPath('data.blocks.0.steps.1.status', 'in_progress')
            ->assertJsonPath('data.blocks.0.steps.2.status', 'locked');

        $futureStep = LessonRevisionStep::query()->where('lesson_id', $first->id)->orderByDesc('sort_order')->firstOrFail();
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/lessons/{$first->id}/steps/{$futureStep->id}/complete", ['event' => 'text_viewed'])
            ->assertStatus(409);
    }

    public function test_required_published_lesson_without_steps_fails_closed_with_a_repair_reason(): void
    {
        [, $course, $student, $lesson] = $this->context();
        LessonRevisionStep::query()->where('lesson_id', $lesson->id)->delete();

        $requirements = app(LearningProgressionService::class)
            ->courseCompletionRequirements($course, $student);

        $this->assertFalse($requirements['eligible']);
        $this->assertContains(
            "Required lesson {$lesson->title} has no published learning steps; an administrator must republish or repair it.",
            $requirements['reasons']
        );
    }

    public function test_lessons_with_only_optional_steps_do_not_block_final_exam_eligibility(): void
    {
        [, $course, $student] = $this->context();
        LessonRevisionStep::query()->whereIn('lesson_id', $course->modules()->firstOrFail()->lessons()->pluck('lessons.id'))
            ->update(['is_required' => false]);

        $requirements = app(LearningProgressionService::class)->courseCompletionRequirements($course, $student);

        $this->assertTrue($requirements['eligible']);
        $this->assertSame([], $requirements['reasons']);
    }

    public function test_pr03_optional_step_does_not_block_later_required_step_or_final_exam(): void
    {
        [$center, $course, $student, $firstLesson, $secondLesson, $token] = $this->context();
        $steps = LessonRevisionStep::query()
            ->where('lesson_id', $firstLesson->id)
            ->orderBy('sort_order')
            ->get();
        $steps[1]->update(['is_required' => false]);
        $base = "/api/centers/{$center->slug}/courses/{$course->slug}/learn";

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/lessons/{$firstLesson->id}/steps/{$steps[2]->id}/complete", ['event' => 'text_viewed'])
            ->assertStatus(409);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/lessons/{$firstLesson->id}/steps/{$steps[0]->id}/complete", ['event' => 'text_viewed'])
            ->assertOk();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/lessons/{$firstLesson->id}")
            ->assertOk()
            ->assertJsonPath('data.blocks.0.steps.1.status', 'in_progress')
            ->assertJsonPath('data.blocks.0.steps.2.status', 'not_started');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/lessons/{$firstLesson->id}/steps/{$steps[2]->id}/complete", ['event' => 'text_viewed'])
            ->assertOk();

        $progression = app(LearningProgressionService::class);
        $this->assertTrue($progression->lessonCompleted($firstLesson, $student));
        $this->assertDatabaseMissing('lesson_step_progresses', [
            'student_profile_id' => $student->id,
            'lesson_revision_step_id' => $steps[1]->id,
            'status' => 'completed',
        ]);

        $secondStep = LessonRevisionStep::query()->where('lesson_id', $secondLesson->id)->firstOrFail();
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/lessons/{$secondLesson->id}/steps/{$secondStep->id}/complete", ['event' => 'text_viewed'])
            ->assertOk();

        $requirements = $progression->courseCompletionRequirements($course, $student);
        $this->assertTrue($requirements['eligible']);
        $this->assertSame([], $requirements['reasons']);

        $exam = $this->createCourseFinalExam($center, $course);
        $this->assertSame('available', $progression->courseFinalExamState($course, $student, $exam)['status']);
    }

    public function test_pr03_legacy_published_empty_module_blocks_course_completion_and_final_exam(): void
    {
        [$center, $course, $student, $firstLesson, $secondLesson] = $this->context();
        $this->completeLessonSteps($center, $student, [$firstLesson, $secondLesson]);

        $emptyModule = CourseModule::factory()->forCourse($course)->published()->create([
            'title' => 'Legacy empty module',
            'sort_order' => 2,
        ]);
        $progression = app(LearningProgressionService::class);

        $requirements = $progression->courseCompletionRequirements($course, $student);
        $this->assertFalse($requirements['eligible']);
        $this->assertTrue(collect($requirements['reasons'])->contains(
            fn (string $reason): bool => str_contains($reason, $emptyModule->title)
                && str_contains($reason, 'administrator')
        ));

        $exam = $this->createCourseFinalExam($center, $course);
        $state = $progression->courseFinalExamState($course, $student, $exam);
        $this->assertSame('locked', $state['status']);
        $this->assertTrue(collect($state['reasons'])->contains(
            fn (string $reason): bool => str_contains($reason, $emptyModule->title)
        ));
    }

    public function test_free_course_keeps_all_text_steps_available_and_records_nonsequential_viewing(): void
    {
        [$center, $course, $student, $lesson, , $token] = $this->context('free');
        $base = "/api/centers/{$center->slug}/courses/{$course->slug}/learn";
        $steps = LessonRevisionStep::query()->where('lesson_id', $lesson->id)->orderBy('sort_order')->get();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/lessons/{$lesson->id}")
            ->assertOk()
            ->assertJsonPath('data.progression.mode', 'free')
            ->assertJsonCount(3, 'data.blocks.0.content_json.content')
            ->assertJsonPath('data.blocks.0.steps.2.status', 'not_started');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/lessons/{$lesson->id}/steps/{$steps[2]->id}/complete", ['event' => 'text_viewed'])
            ->assertOk();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/lessons/{$lesson->id}")
            ->assertOk()
            ->assertJsonCount(3, 'data.blocks.0.content_json.content')
            ->assertJsonPath('data.blocks.0.steps.2.status', 'completed')
            ->assertJsonPath('data.blocks.0.steps.0.status', 'not_started');
    }

    public function test_image_view_event_must_match_the_media_asset_type(): void
    {
        [$center, $course, $student, $lesson, , $token] = $this->context('free');
        $asset = LessonAsset::factory()->forLesson($lesson)->image()->create();
        $block = LessonBlock::query()->create([
            'center_id' => $center->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $lesson->published_revision_id,
            'block_type' => LessonBlock::TYPE_MEDIA,
            'sort_order' => 1,
            'lesson_asset_id' => $asset->id,
        ]);
        $step = LessonRevisionStep::query()->create([
            'center_id' => $center->id,
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $lesson->published_revision_id,
            'lesson_block_id' => $block->id,
            'step_type' => 'media',
            'node_index' => null,
            'sort_order' => 3,
            'is_required' => true,
        ]);
        $base = "/api/centers/{$center->slug}/courses/{$course->slug}/learn";

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/lessons/{$lesson->id}/steps/{$step->id}/complete", ['event' => 'video_watched'])
            ->assertUnprocessable();
        $this->assertDatabaseMissing('lesson_step_progresses', ['lesson_revision_step_id' => $step->id]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/lessons/{$lesson->id}/steps/{$step->id}/complete", ['event' => 'image_viewed'])
            ->assertOk();
        $this->assertDatabaseHas('lesson_step_progresses', [
            'student_profile_id' => $student->id,
            'lesson_revision_step_id' => $step->id,
            'completion_source' => 'image_viewed',
        ]);
    }

    public function test_required_viewed_steps_synchronize_lesson_completion_once_all_are_complete(): void
    {
        [$center, $course, $student, $lesson, , $token] = $this->context();
        $base = "/api/centers/{$center->slug}/courses/{$course->slug}/learn";
        $steps = LessonRevisionStep::query()->where('lesson_id', $lesson->id)->orderBy('sort_order')->get();

        foreach ($steps as $step) {
            $this->withHeader('Authorization', "Bearer {$token}")
                ->postJson("{$base}/lessons/{$lesson->id}/steps/{$step->id}/complete", ['event' => 'text_viewed'])
                ->assertOk();
        }

        $progress = LessonProgress::query()->where('student_profile_id', $student->id)->where('lesson_id', $lesson->id)->firstOrFail();
        $completedAt = $progress->completed_at->toIso8601String();
        $this->assertSame(LessonProgress::STATUS_COMPLETED, $progress->status);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/lessons/{$lesson->id}/steps/{$steps->last()->id}/complete", ['event' => 'text_viewed'])
            ->assertOk();

        $this->assertSame($completedAt, $progress->fresh()->completed_at->toIso8601String());
    }

    public function test_free_course_completes_exercise_step_after_a_graded_attempt_even_when_failed(): void
    {
        [$center, $course, $student, $lesson, , $token] = $this->context('free');
        $exercise = Exercise::factory()->forLesson($lesson)->published()->create(['total_points' => 1, 'passing_score' => 100]);
        $question = Question::query()->create([
            'center_id' => $center->id,
            'exercise_id' => $exercise->id,
            'question_type' => Question::TYPE_SINGLE_CHOICE,
            'prompt' => 'Choose the correct answer.',
            'points' => 1,
            'sort_order' => 0,
        ]);
        QuestionOption::query()->create([
            'center_id' => $center->id,
            'question_id' => $question->id,
            'option_text' => 'Correct',
            'is_correct' => true,
            'sort_order' => 0,
        ]);
        $wrongOption = QuestionOption::query()->create([
            'center_id' => $center->id,
            'question_id' => $question->id,
            'option_text' => 'Incorrect',
            'is_correct' => false,
            'sort_order' => 1,
        ]);
        $block = LessonBlock::query()->create([
            'center_id' => $center->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $lesson->published_revision_id,
            'block_type' => LessonBlock::TYPE_EXERCISE,
            'sort_order' => 1,
            'exercise_id' => $exercise->id,
        ]);
        $step = LessonRevisionStep::query()->create([
            'center_id' => $center->id,
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $lesson->published_revision_id,
            'lesson_block_id' => $block->id,
            'step_type' => 'exercise',
            'node_index' => null,
            'sort_order' => 3,
            'is_required' => true,
        ]);
        $base = "/api/centers/{$center->slug}/courses/{$course->slug}/learn";
        $attempt = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/lessons/{$lesson->id}/exercises/{$exercise->id}/attempts")
            ->assertCreated()
            ->json('data');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/lessons/{$lesson->id}/exercises/{$exercise->id}/attempts/{$attempt['id']}/submit", [
                'answers' => [['question_id' => $question->id, 'selected_option_id' => $wrongOption->id]],
            ])
            ->assertOk()
            ->assertJsonPath('data.passed', false);

        $this->assertDatabaseHas('lesson_step_progresses', [
            'student_profile_id' => $student->id,
            'lesson_revision_step_id' => $step->id,
            'completion_source' => 'exercise_submitted',
            'exercise_attempt_id' => $attempt['id'],
        ]);
    }

    public function test_failed_sequential_exercise_does_not_unlock_the_next_step(): void
    {
        [$center, $course, $student, $lesson, , $token] = $this->context();
        $exercise = Exercise::factory()->forLesson($lesson)->published()->create(['total_points' => 1, 'passing_score' => 100]);
        $question = Question::query()->create([
            'center_id' => $center->id,
            'exercise_id' => $exercise->id,
            'question_type' => Question::TYPE_SINGLE_CHOICE,
            'prompt' => 'Choose the correct answer.',
            'points' => 1,
            'sort_order' => 0,
        ]);
        QuestionOption::query()->create([
            'center_id' => $center->id,
            'question_id' => $question->id,
            'option_text' => 'Correct',
            'is_correct' => true,
            'sort_order' => 0,
        ]);
        $wrongOption = QuestionOption::query()->create([
            'center_id' => $center->id,
            'question_id' => $question->id,
            'option_text' => 'Incorrect',
            'is_correct' => false,
            'sort_order' => 1,
        ]);
        $exerciseBlock = LessonBlock::query()->create([
            'center_id' => $center->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $lesson->published_revision_id,
            'block_type' => LessonBlock::TYPE_EXERCISE,
            'sort_order' => 1,
            'exercise_id' => $exercise->id,
        ]);
        $exerciseStep = LessonRevisionStep::query()->create([
            'center_id' => $center->id,
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $lesson->published_revision_id,
            'lesson_block_id' => $exerciseBlock->id,
            'step_type' => 'exercise',
            'node_index' => null,
            'sort_order' => 3,
            'is_required' => true,
        ]);
        $nextBlock = LessonBlock::query()->create([
            'center_id' => $center->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $lesson->published_revision_id,
            'block_type' => LessonBlock::TYPE_TEXT,
            'sort_order' => 2,
            'content_json' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Next step']]]]],
        ]);
        LessonRevisionStep::query()->create([
            'center_id' => $center->id,
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $lesson->published_revision_id,
            'lesson_block_id' => $nextBlock->id,
            'step_type' => 'text',
            'node_index' => 0,
            'sort_order' => 4,
            'is_required' => true,
        ]);
        $base = "/api/centers/{$center->slug}/courses/{$course->slug}/learn";
        $textSteps = LessonRevisionStep::query()->where('lesson_id', $lesson->id)->where('step_type', 'text')->orderBy('sort_order')->limit(3)->get();
        foreach ($textSteps as $step) {
            $this->withHeader('Authorization', "Bearer {$token}")
                ->postJson("{$base}/lessons/{$lesson->id}/steps/{$step->id}/complete", ['event' => 'text_viewed'])
                ->assertOk();
        }
        $attempt = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/lessons/{$lesson->id}/exercises/{$exercise->id}/attempts")
            ->assertCreated()
            ->json('data');
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/lessons/{$lesson->id}/exercises/{$exercise->id}/attempts/{$attempt['id']}/submit", [
                'answers' => [['question_id' => $question->id, 'selected_option_id' => $wrongOption->id]],
            ])
            ->assertOk()
            ->assertJsonPath('data.passed', false);

        $this->assertDatabaseMissing('lesson_step_progresses', ['student_profile_id' => $student->id, 'lesson_revision_step_id' => $exerciseStep->id]);
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/lessons/{$lesson->id}")
            ->assertOk()
            ->assertJsonPath('data.progression.steps.3.status', 'in_progress')
            ->assertJsonPath('data.progression.steps.4.status', 'locked');
    }

    public function test_module_assessment_pass_unlocks_next_module_only_for_current_published_revision(): void
    {
        [$center, $course, $student, $firstLesson, $secondLesson, $token] = $this->context();
        $moduleOne = $firstLesson->courseModule;
        $moduleTwo = CourseModule::factory()->forCourse($course)->published()->create(['sort_order' => 2]);
        $nextLesson = $this->makeLesson($center, $course, $moduleTwo, ['Next module']);
        $base = "/api/centers/{$center->slug}/courses/{$course->slug}/learn";

        $assessment = ModuleAssessment::query()->create([
            'center_id' => $center->id, 'course_id' => $course->id, 'course_module_id' => $moduleOne->id, 'status' => 'published',
        ]);
        $revision = ModuleAssessmentRevision::query()->create([
            'center_id' => $center->id, 'module_assessment_id' => $assessment->id, 'course_id' => $course->id,
            'course_module_id' => $moduleOne->id, 'version_number' => 1, 'status' => 'published', 'title' => 'Module exam',
            'total_points' => 1, 'passing_score' => 60, 'result_settings' => ['show_score' => true, 'show_percentage' => true, 'show_pass_fail' => true], 'published_at' => now(),
        ]);
        $assessment->update(['published_revision_id' => $revision->id]);
        $question = ModuleAssessmentQuestion::query()->create([
            'center_id' => $center->id, 'course_id' => $course->id, 'course_module_id' => $moduleOne->id,
            'module_assessment_id' => $assessment->id, 'module_assessment_revision_id' => $revision->id,
            'question_type' => 'single_choice', 'prompt' => 'Correct answer?', 'points' => 1, 'sort_order' => 0,
        ]);
        $correctOption = ModuleAssessmentQuestionOption::query()->create([
            'center_id' => $center->id, 'module_assessment_revision_id' => $revision->id, 'question_id' => $question->id,
            'option_text' => 'Yes', 'is_correct' => true, 'sort_order' => 0,
        ]);
        ModuleAssessmentQuestionOption::query()->create([
            'center_id' => $center->id, 'module_assessment_revision_id' => $revision->id, 'question_id' => $question->id,
            'option_text' => 'No', 'is_correct' => false, 'sort_order' => 1,
        ]);

        $this->withHeader('Authorization', "Bearer {$token}")->getJson("{$base}/modules/{$moduleOne->id}/assessment")->assertStatus(409);
        foreach ([$firstLesson, $secondLesson] as $lesson) {
            foreach (LessonRevisionStep::query()->where('lesson_id', $lesson->id)->get() as $step) {
                LessonStepProgress::query()->create([
                    'center_id' => $center->id, 'student_profile_id' => $student->id, 'lesson_id' => $lesson->id,
                    'lesson_revision_id' => $step->lesson_revision_id, 'lesson_revision_step_id' => $step->id,
                    'status' => 'completed', 'completion_source' => 'manual', 'started_at' => now(), 'last_accessed_at' => now(), 'completed_at' => now(),
                ]);
            }
        }

        $this->withHeader('Authorization', "Bearer {$token}")->getJson("{$base}/modules/{$moduleOne->id}/assessment")
            ->assertOk()->assertJsonMissingPath('data.assessment.revision.questions.0.options.0.is_correct');
        $this->withHeader('Authorization', "Bearer {$token}")->getJson("{$base}/lessons/{$nextLesson->id}")->assertStatus(409);
        $attempt = $this->withHeader('Authorization', "Bearer {$token}")->postJson("{$base}/modules/{$moduleOne->id}/assessment/attempts")
            ->assertCreated()->assertJsonPath('data.questions.0.prompt', 'Correct answer?')->assertJsonMissingPath('data.questions.0.options.0.is_correct');
        $this->withHeader('Authorization', "Bearer {$token}")->postJson("{$base}/modules/{$moduleOne->id}/assessment/attempts/current/submit", [
            'answers' => [['question_id' => $question->id, 'selected_option_id' => $correctOption->id]],
        ])->assertOk()->assertJsonPath('data.result.passed', true);
        $this->withHeader('Authorization', "Bearer {$token}")->getJson("{$base}/lessons/{$nextLesson->id}")->assertOk();

        $newRevision = ModuleAssessmentRevision::query()->create([
            'center_id' => $center->id, 'module_assessment_id' => $assessment->id, 'course_id' => $course->id,
            'course_module_id' => $moduleOne->id, 'version_number' => 2, 'status' => 'published', 'title' => 'Module exam v2',
            'total_points' => 1, 'passing_score' => 60, 'published_at' => now(),
        ]);
        $assessment->update(['published_revision_id' => $newRevision->id]);
        $this->assertSame(1, ModuleAssessmentAttempt::query()->where('module_assessment_revision_id', $revision->id)->count());
        $this->withHeader('Authorization', "Bearer {$token}")->getJson("{$base}/lessons/{$nextLesson->id}")->assertStatus(409);
    }

    public function test_completed_free_and_sequential_courses_expose_final_exam_as_available_in_overview_and_status(): void
    {
        foreach (['free', 'sequential'] as $mode) {
            [$center, $course, $student, $firstLesson, $secondLesson, $token] = $this->context($mode);
            $this->createCourseFinalExam($center, $course);
            $base = "/api/centers/{$center->slug}/courses/{$course->slug}/learn";

            $this->completeLessonSteps($center, $student, [$firstLesson, $secondLesson]);

            $this->withHeader('Authorization', "Bearer {$token}")
                ->getJson($base)
                ->assertOk()
                ->assertJsonPath('data.progress_summary.completion_percentage', 100)
                ->assertJsonPath('data.final_exam.status', 'available')
                ->assertJsonPath('data.continue_target.type', 'final_exam');

            $this->withHeader('Authorization', "Bearer {$token}")
                ->getJson("{$base}/final-exam")
                ->assertOk()
                ->assertJsonPath('data.status', 'available')
                ->assertJsonPath('data.eligible', true);
        }
    }

    public function test_incomplete_required_step_keeps_final_exam_locked_and_continue_target_not_completed(): void
    {
        [$center, $course, $student, $firstLesson, $secondLesson, $token] = $this->context('free');
        $this->createCourseFinalExam($center, $course);
        $base = "/api/centers/{$center->slug}/courses/{$course->slug}/learn";

        $this->completeLessonSteps($center, $student, [$firstLesson]);
        LessonProgress::query()->create([
            'center_id' => $center->id,
            'student_profile_id' => $student->id,
            'lesson_id' => $secondLesson->id,
            'status' => LessonProgress::STATUS_COMPLETED,
            'started_at' => now()->subMinutes(10),
            'completed_at' => now()->subMinutes(5),
            'last_accessed_at' => now()->subMinutes(5),
        ]);
        // Second lesson was published AFTER legacy LessonProgress, so it must not be reconciled.
        $secondLesson->publishedRevision->update(['published_at' => now()]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson($base)
            ->assertOk()
            ->assertJsonPath('data.progress_summary.completion_percentage', 50)
            ->assertJsonPath('data.final_exam.status', 'locked')
            ->assertJsonPath('data.continue_target.type', 'lesson')
            ->assertJsonPath('data.continue_target.lesson_id', $secondLesson->id);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/final-exam")
            ->assertOk()
            ->assertJsonPath('data.status', 'locked')
            ->assertJsonPath('data.eligible', false);
    }

    public function test_legacy_completed_lesson_progress_reconciles_when_same_revision_and_blocks_republished_revision(): void
    {
        [$center, $course, $student, $firstLesson, $secondLesson, $token] = $this->context('free');
        $this->createCourseFinalExam($center, $course);
        $base = "/api/centers/{$center->slug}/courses/{$course->slug}/learn";

        foreach ([$firstLesson, $secondLesson] as $lesson) {
            $lesson->publishedRevision->update(['published_at' => now()->subDays(2)]);
            LessonRevisionStep::query()->where('lesson_id', $lesson->id)->update(['created_at' => now()->subDays(2)]);
            LessonProgress::query()->create([
                'center_id' => $center->id,
                'student_profile_id' => $student->id,
                'lesson_id' => $lesson->id,
                'status' => LessonProgress::STATUS_COMPLETED,
                'started_at' => now()->subDay(),
                'completed_at' => now()->subDay(),
                'last_accessed_at' => now()->subDay(),
            ]);
        }

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/final-exam")
            ->assertOk()
            ->assertJsonPath('data.status', 'available')
            ->assertJsonPath('data.eligible', true);

        // Republish second lesson with a newly required step.
        $newRevision = LessonRevision::query()->create([
            'center_id' => $center->id, 'lesson_id' => $secondLesson->id, 'version_number' => 2,
            'status' => LessonRevision::STATUS_PUBLISHED, 'title' => $secondLesson->title,
            'content_locale' => 'en', 'published_at' => now(),
        ]);
        $newBlock = LessonBlock::query()->create([
            'center_id' => $center->id, 'lesson_id' => $secondLesson->id, 'lesson_revision_id' => $newRevision->id,
            'block_type' => LessonBlock::TYPE_TEXT, 'sort_order' => 0,
            'content_json' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Updated']]]]],
        ]);
        $secondLesson->forceFill(['published_revision_id' => $newRevision->id])->save();
        $newStep = LessonRevisionStep::query()->create([
            'center_id' => $center->id, 'course_id' => $course->id, 'lesson_id' => $secondLesson->id,
            'lesson_revision_id' => $newRevision->id, 'lesson_block_id' => $newBlock->id,
            'step_type' => 'text', 'node_index' => 0, 'sort_order' => 0, 'is_required' => true,
        ]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/final-exam")
            ->assertOk()
            ->assertJsonPath('data.status', 'locked')
            ->assertJsonPath('data.reasons.0', "Lesson {$secondLesson->title} was updated after your previous completion; complete the required learning steps.");

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/lessons/{$secondLesson->id}/steps/{$newStep->id}/complete", ['event' => 'text_viewed'])
            ->assertOk();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/final-exam")
            ->assertOk()
            ->assertJsonPath('data.status', 'available');
    }

    public function test_module_assessment_current_revision_is_required_before_final_exam(): void
    {
        [$center, $course, $student, $firstLesson, $secondLesson, $token] = $this->context('free');
        $module = $firstLesson->courseModule;
        $this->createCourseFinalExam($center, $course);
        $this->completeLessonSteps($center, $student, [$firstLesson, $secondLesson]);
        $base = "/api/centers/{$center->slug}/courses/{$course->slug}/learn";

        $assessment = ModuleAssessment::query()->create([
            'center_id' => $center->id, 'course_id' => $course->id, 'course_module_id' => $module->id, 'status' => 'published',
        ]);
        $rev1 = ModuleAssessmentRevision::query()->create([
            'center_id' => $center->id, 'module_assessment_id' => $assessment->id, 'course_id' => $course->id,
            'course_module_id' => $module->id, 'version_number' => 1, 'status' => 'published', 'title' => 'Module exam v1',
            'total_points' => 1, 'passing_score' => 60, 'published_at' => now(),
        ]);
        $assessment->update(['published_revision_id' => $rev1->id]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson($base)
            ->assertOk()
            ->assertJsonPath('data.final_exam.status', 'locked')
            ->assertJsonPath('data.continue_target.type', 'assessment');

        ModuleAssessmentAttempt::query()->create([
            'center_id' => $center->id, 'course_id' => $course->id, 'course_module_id' => $module->id,
            'module_assessment_id' => $assessment->id, 'module_assessment_revision_id' => $rev1->id,
            'student_profile_id' => $student->id, 'attempt_number' => 1, 'status' => 'graded', 'score' => 1, 'max_score' => 1,
            'percentage' => 100, 'passing_score_snapshot' => 60, 'questions_snapshot' => [], 'passed' => true, 'started_at' => now(), 'submitted_at' => now(), 'graded_at' => now(),
        ]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/final-exam")
            ->assertOk()
            ->assertJsonPath('data.status', 'available');

        $rev2 = ModuleAssessmentRevision::query()->create([
            'center_id' => $center->id, 'module_assessment_id' => $assessment->id, 'course_id' => $course->id,
            'course_module_id' => $module->id, 'version_number' => 2, 'status' => 'published', 'title' => 'Module exam v2',
            'total_points' => 1, 'passing_score' => 60, 'published_at' => now(),
        ]);
        $assessment->update(['published_revision_id' => $rev2->id]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/final-exam")
            ->assertOk()
            ->assertJsonPath('data.status', 'locked');
    }

    public function test_disabled_or_unpublished_final_exam_is_unavailable_and_enabled_published_is_available(): void
    {
        [$center, $course, $student, $firstLesson, $secondLesson, $token] = $this->context('free');
        $exam = $this->createCourseFinalExam($center, $course, enabled: false, published: true);
        $this->completeLessonSteps($center, $student, [$firstLesson, $secondLesson]);
        $base = "/api/centers/{$center->slug}/courses/{$course->slug}/learn";

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/final-exam")
            ->assertOk()
            ->assertJsonPath('data.status', 'unavailable')
            ->assertJsonPath('data.reason_code', 'disabled');

        $exam->update(['enabled' => true, 'status' => Exercise::STATUS_DRAFT]);
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/final-exam")
            ->assertOk()
            ->assertJsonPath('data.status', 'unavailable')
            ->assertJsonPath('data.reason_code', 'unpublished');

        $exam->update(['enabled' => true, 'status' => Exercise::STATUS_PUBLISHED]);
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/final-exam")
            ->assertOk()
            ->assertJsonPath('data.status', 'available');
    }

    public function test_student_cannot_bypass_video_tracking_with_forged_video_watched_event_for_unsupported_provider(): void
    {
        [$center, $course, $student, $lesson, , $token] = $this->context('free');
        $driveAsset = LessonAsset::factory()->forLesson($lesson)->create([
            'asset_type' => LessonAsset::TYPE_VIDEO,
            'video_provider' => LessonAsset::VIDEO_PROVIDER_GOOGLE_DRIVE,
            'provider_asset_id' => '1AbCDefGhIjKlMnOpQrStUvWxYz',
        ]);
        $driveBlock = LessonBlock::query()->create([
            'center_id' => $center->id, 'lesson_id' => $lesson->id, 'lesson_revision_id' => $lesson->published_revision_id,
            'block_type' => LessonBlock::TYPE_MEDIA, 'sort_order' => 1, 'lesson_asset_id' => $driveAsset->id,
        ]);
        $driveStep = LessonRevisionStep::query()->create([
            'center_id' => $center->id, 'course_id' => $course->id, 'lesson_id' => $lesson->id,
            'lesson_revision_id' => $lesson->published_revision_id, 'lesson_block_id' => $driveBlock->id,
            'step_type' => 'media', 'node_index' => null, 'sort_order' => 3, 'is_required' => true,
        ]);

        $youtubeAsset = LessonAsset::factory()->forLesson($lesson)->create([
            'asset_type' => LessonAsset::TYPE_VIDEO,
            'video_provider' => LessonAsset::VIDEO_PROVIDER_YOUTUBE,
            'provider_asset_id' => 'dQw4w9WgXcQ',
        ]);
        $youtubeBlock = LessonBlock::query()->create([
            'center_id' => $center->id, 'lesson_id' => $lesson->id, 'lesson_revision_id' => $lesson->published_revision_id,
            'block_type' => LessonBlock::TYPE_MEDIA, 'sort_order' => 2, 'lesson_asset_id' => $youtubeAsset->id,
        ]);
        $youtubeStep = LessonRevisionStep::query()->create([
            'center_id' => $center->id, 'course_id' => $course->id, 'lesson_id' => $lesson->id,
            'lesson_revision_id' => $lesson->published_revision_id, 'lesson_block_id' => $youtubeBlock->id,
            'step_type' => 'media', 'node_index' => null, 'sort_order' => 4, 'is_required' => true,
        ]);

        $base = "/api/centers/{$center->slug}/courses/{$course->slug}/learn";

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/lessons/{$lesson->id}/steps/{$driveStep->id}/complete", ['event' => 'video_watched'])
            ->assertUnprocessable();
        $this->assertDatabaseMissing('lesson_step_progresses', ['lesson_revision_step_id' => $driveStep->id]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/lessons/{$lesson->id}/steps/{$driveStep->id}/complete", ['event' => 'video_self_attested'])
            ->assertOk();
        $this->assertDatabaseHas('lesson_step_progresses', [
            'student_profile_id' => $student->id,
            'lesson_revision_step_id' => $driveStep->id,
            'completion_source' => 'video_self_attested',
        ]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/lessons/{$lesson->id}/steps/{$youtubeStep->id}/complete", ['event' => 'video_self_attested'])
            ->assertUnprocessable();
    }

    public function test_pr03_student_cannot_complete_supported_video_with_forged_event_without_tracking_session(): void
    {
        [$center, $course, $student, $lesson, , $token] = $this->context('free');
        $asset = LessonAsset::factory()->forLesson($lesson)->create([
            'asset_type' => LessonAsset::TYPE_VIDEO,
            'video_provider' => LessonAsset::VIDEO_PROVIDER_YOUTUBE,
            'provider_asset_id' => 'dQw4w9WgXcQ',
            'external_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'duration_seconds' => 120,
            'status' => LessonAsset::STATUS_ACTIVE,
        ]);
        $block = LessonBlock::query()->create([
            'center_id' => $center->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $lesson->published_revision_id,
            'block_type' => LessonBlock::TYPE_MEDIA,
            'sort_order' => 1,
            'lesson_asset_id' => $asset->id,
        ]);
        $step = LessonRevisionStep::query()->create([
            'center_id' => $center->id,
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $lesson->published_revision_id,
            'lesson_block_id' => $block->id,
            'step_type' => 'media',
            'node_index' => null,
            'sort_order' => 3,
            'is_required' => true,
        ]);
        $base = "/api/centers/{$center->slug}/courses/{$course->slug}/learn";

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/lessons/{$lesson->id}/steps/{$step->id}/complete", ['event' => 'video_watched'])
            ->assertUnprocessable();

        $this->assertDatabaseMissing('lesson_step_progresses', [
            'student_profile_id' => $student->id,
            'lesson_revision_step_id' => $step->id,
        ]);
    }

    public function test_supported_video_completion_requires_server_heartbeats_and_consumes_session_idempotently(): void
    {
        [$center, $course, $student, $lesson, , $token] = $this->context('free');
        $asset = LessonAsset::factory()->forLesson($lesson)->create([
            'asset_type' => LessonAsset::TYPE_VIDEO,
            'video_provider' => LessonAsset::VIDEO_PROVIDER_YOUTUBE,
            'provider_asset_id' => 'dQw4w9WgXcQ',
            'external_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'duration_seconds' => 120,
            'status' => LessonAsset::STATUS_ACTIVE,
        ]);
        $block = LessonBlock::query()->create([
            'center_id' => $center->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $lesson->published_revision_id,
            'block_type' => LessonBlock::TYPE_MEDIA,
            'sort_order' => 1,
            'lesson_asset_id' => $asset->id,
        ]);
        $step = LessonRevisionStep::query()->create([
            'center_id' => $center->id,
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $lesson->published_revision_id,
            'lesson_block_id' => $block->id,
            'step_type' => 'media',
            'node_index' => null,
            'sort_order' => 3,
            'is_required' => true,
        ]);
        $base = "/api/centers/{$center->slug}/courses/{$course->slug}/learn";
        $headers = ['Authorization' => "Bearer {$token}"];
        $access = $this->withHeaders($headers)
            ->getJson("{$base}/lessons/{$lesson->id}/assets/{$asset->id}/access?step_id={$step->id}")
            ->assertOk();
        $trackingToken = $access->json('data.tracking_token');
        $this->assertIsString($trackingToken);
        $this->assertNotEmpty($trackingToken);
        $this->assertDatabaseHas('video_playback_sessions', [
            'id' => $trackingToken,
            'center_id' => $center->id,
            'student_profile_id' => $student->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_step_id' => $step->id,
            'lesson_asset_id' => $asset->id,
        ]);

        $completionUrl = "{$base}/lessons/{$lesson->id}/steps/{$step->id}/complete";
        $heartbeatUrl = "{$base}/lessons/{$lesson->id}/steps/{$step->id}/video-heartbeats";

        // Elapsed wall-clock time alone must not complete the video step.
        $this->travel(60)->seconds();
        $this->withHeaders($headers)
            ->postJson($completionUrl, [
                'event' => 'video_watched',
                'tracking_token' => $trackingToken,
            ])
            ->assertUnprocessable();
        $this->assertDatabaseMissing('lesson_step_progresses', [
            'center_id' => $center->id,
            'student_profile_id' => $student->id,
            'lesson_revision_step_id' => $step->id,
        ]);

        // The first heartbeat after the long gap resets the server baseline.
        $this->withHeaders($headers)
            ->postJson($heartbeatUrl, [
                'tracking_token' => $trackingToken,
                'current_time_seconds' => 5,
                'is_playing' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.eligible', false);

        // Plausible forward progress at five-second intervals earns server-side watch time.
        for ($position = 10; $position <= 65; $position += 5) {
            $this->travel(5)->seconds();
            $heartbeat = $this->withHeaders($headers)->postJson($heartbeatUrl, [
                'tracking_token' => $trackingToken,
                'current_time_seconds' => $position,
                'is_playing' => true,
            ]);
            $heartbeat->assertOk();
            if ($position < 65) {
                $heartbeat->assertJsonPath('data.eligible', false);
            } else {
                $heartbeat->assertJsonPath('data.eligible', true);
                $this->assertEqualsWithDelta(60.0, (float) $heartbeat->json('data.accumulated_watched_seconds'), 0.01);
            }
        }

        $this->withHeaders($headers)
            ->postJson($completionUrl, [
                'event' => 'video_watched',
                'tracking_token' => $trackingToken,
            ])
            ->assertOk();

        // A retry after a lost response is idempotent for the same completed step.
        $this->withHeaders($headers)
            ->postJson($completionUrl, [
                'event' => 'video_watched',
                'tracking_token' => $trackingToken,
            ])
            ->assertOk();

        $this->assertDatabaseHas('lesson_step_progresses', [
            'center_id' => $center->id,
            'student_profile_id' => $student->id,
            'lesson_revision_step_id' => $step->id,
            'status' => LessonStepProgress::STATUS_COMPLETED,
            'completion_source' => 'video_watched',
        ]);
        $this->assertDatabaseMissing('video_playback_sessions', [
            'id' => $trackingToken,
            'completed_at' => null,
        ]);
    }

    public function test_video_playback_heartbeat_deduplicates_replayed_content_ranges(): void
    {
        [$center, $course, $student, $lesson, , $token] = $this->context('free');
        $asset = LessonAsset::factory()->forLesson($lesson)->create([
            'asset_type' => LessonAsset::TYPE_VIDEO,
            'video_provider' => LessonAsset::VIDEO_PROVIDER_YOUTUBE,
            'provider_asset_id' => 'dQw4w9WgXcQ',
            'external_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'duration_seconds' => 120,
            'status' => LessonAsset::STATUS_ACTIVE,
        ]);
        $block = LessonBlock::query()->create([
            'center_id' => $center->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $lesson->published_revision_id,
            'block_type' => LessonBlock::TYPE_MEDIA,
            'sort_order' => 1,
            'lesson_asset_id' => $asset->id,
        ]);
        $step = LessonRevisionStep::query()->create([
            'center_id' => $center->id,
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $lesson->published_revision_id,
            'lesson_block_id' => $block->id,
            'step_type' => 'media',
            'node_index' => null,
            'sort_order' => 3,
            'is_required' => true,
        ]);
        $base = "/api/centers/{$center->slug}/courses/{$course->slug}/learn";
        $headers = ['Authorization' => "Bearer {$token}"];
        $access = $this->withHeaders($headers)
            ->getJson("{$base}/lessons/{$lesson->id}/assets/{$asset->id}/access?step_id={$step->id}")
            ->assertOk();
        $trackingToken = $access->json('data.tracking_token');

        $heartbeatUrl = "{$base}/lessons/{$lesson->id}/steps/{$step->id}/video-heartbeats";
        $sendHeartbeat = function (float $position, bool $playing) use ($headers, $heartbeatUrl, $trackingToken) {
            return $this->withHeaders($headers)->postJson($heartbeatUrl, [
                'tracking_token' => $trackingToken,
                'current_time_seconds' => $position,
                'is_playing' => $playing,
            ])->assertOk();
        };

        $sendHeartbeat(0, true);
        $this->travel(5)->seconds();
        $sendHeartbeat(5, true)->assertJsonPath('data.accumulated_watched_seconds', 5);
        $this->travel(5)->seconds();
        $sendHeartbeat(10, true)->assertJsonPath('data.accumulated_watched_seconds', 10);

        // A backward seek and a replay of the same five-second range add no new coverage.
        $sendHeartbeat(5, false)->assertJsonPath('data.accumulated_watched_seconds', 10);
        $sendHeartbeat(5, true)->assertJsonPath('data.accumulated_watched_seconds', 10);
        $this->travel(5)->seconds();
        $replayed = $sendHeartbeat(10, true);
        $replayed->assertJsonPath('data.accumulated_watched_seconds', 10);
        $replayed->assertJsonPath('data.eligible', false);

        $this->withHeaders($headers)
            ->postJson("{$base}/lessons/{$lesson->id}/steps/{$step->id}/complete", [
                'event' => 'video_watched',
                'tracking_token' => $trackingToken,
            ])
            ->assertUnprocessable();

        $this->assertDatabaseMissing('lesson_step_progresses', [
            'center_id' => $center->id,
            'student_profile_id' => $student->id,
            'lesson_revision_step_id' => $step->id,
        ]);
    }

    public function test_video_playback_session_cannot_be_reused_by_another_student(): void
    {
        [$center, $course, $student, $lesson, , $ownerToken] = $this->context('free');
        $asset = LessonAsset::factory()->forLesson($lesson)->create([
            'asset_type' => LessonAsset::TYPE_VIDEO,
            'video_provider' => LessonAsset::VIDEO_PROVIDER_YOUTUBE,
            'provider_asset_id' => 'dQw4w9WgXcQ',
            'external_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'duration_seconds' => 120,
            'status' => LessonAsset::STATUS_ACTIVE,
        ]);
        $block = LessonBlock::query()->create([
            'center_id' => $center->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $lesson->published_revision_id,
            'block_type' => LessonBlock::TYPE_MEDIA,
            'sort_order' => 1,
            'lesson_asset_id' => $asset->id,
        ]);
        $step = LessonRevisionStep::query()->create([
            'center_id' => $center->id,
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $lesson->published_revision_id,
            'lesson_block_id' => $block->id,
            'step_type' => 'media',
            'node_index' => null,
            'sort_order' => 3,
            'is_required' => true,
        ]);
        $base = "/api/centers/{$center->slug}/courses/{$course->slug}/learn";
        $access = $this->withHeader('Authorization', "Bearer {$ownerToken}")
            ->getJson("{$base}/lessons/{$lesson->id}/assets/{$asset->id}/access?step_id={$step->id}")
            ->assertOk();
        $trackingToken = $access->json('data.tracking_token');

        $otherUser = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::query()->create([
            'center_id' => $center->id,
            'user_id' => $otherUser->id,
            'status' => 'active',
        ]);
        $membership->roles()->attach(Role::query()->where('key', 'student')->firstOrFail()->id);
        $otherStudent = StudentProfile::factory()->forMembership($membership)->create();
        $cohort = Cohort::factory()->forCourse($course)->inProgress()->create([
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
        ]);
        Enrollment::factory()->forStudentProfile($otherStudent)->forCohort($cohort)->create([
            'start_at' => now()->subDay(),
            'end_at' => now()->addMonth(),
        ]);
        $otherToken = auth('api')->login($otherUser);

        $heartbeatUrl = "{$base}/lessons/{$lesson->id}/steps/{$step->id}/video-heartbeats";
        $this->withHeader('Authorization', "Bearer {$otherToken}")
            ->postJson($heartbeatUrl, [
                'tracking_token' => $trackingToken,
                'current_time_seconds' => 5,
                'is_playing' => true,
            ])
            ->assertNotFound();

        $this->assertDatabaseHas('video_playback_sessions', [
            'id' => $trackingToken,
            'student_profile_id' => $student->id,
            'accumulated_watched_seconds' => 0,
        ]);
        $this->assertDatabaseMissing('lesson_step_progresses', [
            'center_id' => $center->id,
            'student_profile_id' => $otherStudent->id,
            'lesson_revision_step_id' => $step->id,
        ]);
    }

    public function test_expired_video_playback_sessions_are_retained_for_seven_days_then_pruned(): void
    {
        [$center, $course, $student, $lesson] = $this->context('free');
        $asset = LessonAsset::factory()->forLesson($lesson)->create([
            'asset_type' => LessonAsset::TYPE_VIDEO,
            'video_provider' => LessonAsset::VIDEO_PROVIDER_YOUTUBE,
            'provider_asset_id' => 'dQw4w9WgXcQ',
            'external_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'duration_seconds' => 120,
            'status' => LessonAsset::STATUS_ACTIVE,
        ]);
        $block = LessonBlock::query()->create([
            'center_id' => $center->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $lesson->published_revision_id,
            'block_type' => LessonBlock::TYPE_MEDIA,
            'sort_order' => 1,
            'lesson_asset_id' => $asset->id,
        ]);
        $step = LessonRevisionStep::query()->create([
            'center_id' => $center->id,
            'course_id' => $course->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $lesson->published_revision_id,
            'lesson_block_id' => $block->id,
            'step_type' => 'media',
            'node_index' => null,
            'sort_order' => 3,
            'is_required' => true,
        ]);

        $makeSession = fn (string $id, $expiresAt) => VideoPlaybackSession::query()->create([
            'id' => $id,
            'center_id' => $center->id,
            'student_profile_id' => $student->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $lesson->published_revision_id,
            'lesson_revision_step_id' => $step->id,
            'lesson_asset_id' => $asset->id,
            'provider' => LessonAsset::VIDEO_PROVIDER_YOUTUBE,
            'duration_seconds' => 120,
            'required_watch_seconds' => 60,
            'accumulated_watched_seconds' => 0,
            'last_position_seconds' => 0,
            'watched_ranges' => [],
            'last_playback_state' => false,
            'last_heartbeat_at' => now(),
            'expires_at' => $expiresAt,
        ]);

        $expiredBeyondRetention = $makeSession((string) Str::uuid(), now()->subDays(8));
        $expiredWithinRetention = $makeSession((string) Str::uuid(), now()->subDay());
        $prunableIds = (new VideoPlaybackSession())->prunable()->pluck('id')->all();

        $this->assertContains($expiredBeyondRetention->id, $prunableIds);
        $this->assertNotContains($expiredWithinRetention->id, $prunableIds);
    }

    private function completeLessonSteps(Center $center, StudentProfile $student, array $lessons): void
    {
        foreach ($lessons as $lesson) {
            foreach (LessonRevisionStep::query()->where('lesson_id', $lesson->id)->where('lesson_revision_id', $lesson->published_revision_id)->get() as $step) {
                LessonStepProgress::query()->create([
                    'center_id' => $center->id, 'student_profile_id' => $student->id, 'lesson_id' => $lesson->id,
                    'lesson_revision_id' => $step->lesson_revision_id, 'lesson_revision_step_id' => $step->id,
                    'status' => 'completed', 'completion_source' => 'text_viewed', 'started_at' => now(),
                    'last_accessed_at' => now(), 'completed_at' => now(),
                ]);
            }
        }
    }

    private function createCourseFinalExam(Center $center, Course $course, bool $enabled = true, bool $published = true): Exercise
    {
        $exam = Exercise::query()->create([
            'center_id' => $center->id,
            'course_final_exam_course_id' => $course->id,
            'assessment_type' => Exercise::TYPE_COURSE_FINAL,
            'title' => 'Final Exam',
            'passing_score' => 60,
            'total_points' => 1,
            'enabled' => $enabled,
            'status' => $published ? Exercise::STATUS_PUBLISHED : Exercise::STATUS_DRAFT,
            'published_at' => $published ? now() : null,
        ]);
        $revision = CourseFinalExamRevision::query()->create([
            'center_id' => $center->id,
            'course_id' => $course->id,
            'exercise_id' => $exam->id,
            'version_number' => 1,
            'title' => 'Final Exam',
            'total_points' => 1,
            'passing_score' => 60,
            'questions_snapshot' => [],
            'result_settings' => [],
            'published_at' => $published ? now() : null,
        ]);
        $exam->forceFill(['published_final_exam_revision_id' => $revision->id])->save();

        return $exam->fresh();
    }

    private function context(string $progressionMode = 'sequential'): array
    {
        $center = Center::factory()->create();
        $user = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::query()->create(['center_id' => $center->id, 'user_id' => $user->id, 'status' => 'active']);
        $membership->roles()->attach(Role::query()->where('key', 'student')->firstOrFail()->id);
        $student = StudentProfile::factory()->forMembership($membership)->create();
        $course = Course::factory()->forCenter($center)->published()->create(['progression_mode' => $progressionMode]);
        $cohort = Cohort::factory()->forCourse($course)->inProgress()->create(['starts_at' => now()->subDay(), 'ends_at' => now()->addMonth()]);
        Enrollment::factory()->forStudentProfile($student)->forCohort($cohort)->create(['start_at' => now()->subDay(), 'end_at' => now()->addMonth()]);
        $module = CourseModule::factory()->forCourse($course)->published()->create();
        $first = $this->makeLesson($center, $course, $module, ['Paragraph 1', 'Paragraph 2', 'Paragraph 3']);
        $second = $this->makeLesson($center, $course, $module, ['Second lesson']);
        /** @var JWTGuard $guard */
        $guard = auth('api');

        return [$center, $course, $student, $first, $second, $guard->login($user)];
    }

    private function makeLesson(Center $center, Course $course, CourseModule $module, array $paragraphs): Lesson
    {
        $lesson = Lesson::factory()->forModule($module)->published()->create();
        $revision = LessonRevision::query()->create([
            'center_id' => $center->id, 'lesson_id' => $lesson->id, 'version_number' => 1,
            'status' => LessonRevision::STATUS_PUBLISHED, 'title' => $lesson->title,
            'description' => null, 'content_locale' => 'en', 'duration_minutes' => null,
            'published_at' => now(),
        ]);
        $block = LessonBlock::query()->create([
            'center_id' => $center->id, 'lesson_id' => $lesson->id, 'lesson_revision_id' => $revision->id,
            'block_type' => LessonBlock::TYPE_TEXT, 'sort_order' => 0,
            'content_json' => ['type' => 'doc', 'content' => array_map(fn (string $text): array => [
                'type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]],
            ], $paragraphs)],
        ]);
        $lesson->forceFill(['published_revision_id' => $revision->id])->save();
        foreach ($paragraphs as $index => $unused) {
            LessonRevisionStep::query()->create([
                'center_id' => $center->id, 'course_id' => $course->id, 'lesson_id' => $lesson->id,
                'lesson_revision_id' => $revision->id, 'lesson_block_id' => $block->id,
                'step_type' => 'text', 'node_index' => $index, 'sort_order' => $index, 'is_required' => true,
            ]);
        }

        return $lesson;
    }
}
