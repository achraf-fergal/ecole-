<?php

namespace Tests\Feature\Learning;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\LessonBlock;
use App\Models\LessonRevision;
use App\Models\LessonRevisionStep;
use App\Models\LessonStepProgress;
use App\Models\ModuleAssessment;
use App\Models\ModuleAssessmentAttempt;
use App\Models\ModuleAssessmentQuestion;
use App\Models\ModuleAssessmentQuestionOption;
use App\Models\ModuleAssessmentRevision;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/lessons/{$second->id}")
            ->assertStatus(409);

        $firstStep = LessonRevisionStep::query()->where('lesson_id', $first->id)->orderBy('sort_order')->firstOrFail();
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/lessons/{$first->id}/steps/{$firstStep->id}/complete")
            ->assertOk();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/lessons/{$first->id}")
            ->assertOk()
            ->assertJsonCount(2, 'data.blocks.0.content_json.content')
            ->assertJsonPath('data.blocks.0.steps.0.status', 'completed')
            ->assertJsonPath('data.blocks.0.steps.1.status', 'in_progress')
            ->assertJsonPath('data.blocks.0.steps.2.status', 'locked');

        $futureStep = LessonRevisionStep::query()->where('lesson_id', $first->id)->orderByDesc('sort_order')->firstOrFail();
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("{$base}/lessons/{$first->id}/steps/{$futureStep->id}/complete")
            ->assertStatus(409);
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

    private function context(): array
    {
        $center = Center::factory()->create();
        $user = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::query()->create(['center_id' => $center->id, 'user_id' => $user->id, 'status' => 'active']);
        $membership->roles()->attach(Role::query()->where('key', 'student')->firstOrFail()->id);
        $student = StudentProfile::factory()->forMembership($membership)->create();
        $course = Course::factory()->forCenter($center)->published()->create(['progression_mode' => 'sequential']);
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
