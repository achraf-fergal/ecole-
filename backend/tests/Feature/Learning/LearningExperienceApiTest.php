<?php

namespace Tests\Feature\Learning;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\Enrollment;
use App\Models\Exercise;
use App\Models\Lesson;
use App\Models\LessonBlock;
use App\Models\LessonRevision;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\TeachingAssignment;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LearningExperienceApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    private function member(Center $center, string $role): array
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::query()->create([
            'center_id' => $center->id,
            'user_id' => $user->id,
            'status' => 'active',
        ]);
        $membership->roles()->attach(Role::query()->where('key', $role)->value('id'));

        return [$user, $membership];
    }

    private function createCourseInstructorAssignment(Course $course, int $teacherUserId): TeachingAssignment
    {
        return TeachingAssignment::query()->create([
            'center_id' => $course->center_id,
            'teacher_user_id' => $teacherUserId,
            'course_id' => $course->id,
            'assignment_scope' => TeachingAssignment::SCOPE_COURSE,
            'role' => TeachingAssignment::ROLE_COURSE_INSTRUCTOR,
            'status' => TeachingAssignment::STATUS_ACTIVE,
        ]);
    }

    private function createCohortLeadAssignment(Cohort $cohort, int $teacherUserId): TeachingAssignment
    {
        return TeachingAssignment::query()->create([
            'center_id' => $cohort->center_id,
            'teacher_user_id' => $teacherUserId,
            'course_id' => $cohort->course_id,
            'cohort_id' => $cohort->id,
            'assignment_scope' => TeachingAssignment::SCOPE_COHORT,
            'role' => TeachingAssignment::ROLE_LEAD,
            'status' => TeachingAssignment::STATUS_ACTIVE,
        ]);
    }

    public function test_my_learning_returns_only_active_enrollments_for_the_students_centers(): void
    {
        $center = Center::factory()->create();
        [$student, $membership] = $this->member($center, 'student');
        $profile = StudentProfile::factory()->forMembership($membership)->create();
        $course = Course::factory()->forCenter($center)->published()->create([
            'study_format' => 'online',
            'enrollment_mode' => 'individual',
        ]);
        $suspended = Course::factory()->forCenter($center)->withLanguage($course->language)->withLevel($course->level)->published()->create([
            'study_format' => 'online',
            'enrollment_mode' => 'individual',
        ]);
        Enrollment::factory()->forStudentProfile($profile)->forCourse($course)->create(['start_at' => now()->subDay()]);
        Enrollment::factory()->forStudentProfile($profile)->forCourse($suspended)->suspended()->create(['start_at' => now()->subDay()]);

        $this->withHeader('Authorization', 'Bearer '.auth('api')->login($student))
            ->getJson('/api/my-learning')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.center.slug', $center->slug)
            ->assertJsonPath('data.0.course.id', $course->id)
            ->assertJsonMissing(['id' => $suspended->id]);

        $this->withHeader('Authorization', 'Bearer '.auth('api')->login($student))
            ->getJson("/api/centers/{$center->slug}/courses/{$course->slug}/learn")
            ->assertOk();
    }

    public function test_teacher_can_read_only_a_course_assigned_directly_or_through_a_valid_cohort(): void
    {
        $center = Center::factory()->create();
        [$teacher, $membership] = $this->member($center, 'teacher');
        $assigned = Course::factory()->forCenter($center)->published()->create();
        $byCohort = Course::factory()->forCenter($center)->withLanguage($assigned->language)->withLevel($assigned->level)->published()->create();
        $unassigned = Course::factory()->forCenter($center)->withLanguage($assigned->language)->withLevel($assigned->level)->published()->create();
        $this->createCourseInstructorAssignment($assigned, $teacher->id);
        $byCohortGroup = Cohort::factory()->forCourse($byCohort)->taughtBy($membership)->inProgress()->create();
        $this->createCohortLeadAssignment($byCohortGroup, $teacher->id);
        $module = CourseModule::factory()->forCourse($assigned)->published()->create();
        $lesson = Lesson::factory()->forModule($module)->published()->create();
        $revision = LessonRevision::query()->create([
            'center_id' => $center->id,
            'lesson_id' => $lesson->id,
            'version_number' => 1,
            'status' => LessonRevision::STATUS_PUBLISHED,
            'title' => $lesson->title,
            'description' => $lesson->description,
            'content_locale' => $lesson->content_locale,
            'duration_minutes' => $lesson->duration_minutes,
            'published_at' => now(),
        ]);
        $lesson->forceFill(['published_revision_id' => $revision->id])->save();
        $exercise = Exercise::factory()->forLesson($lesson)->published()->create([
            'total_points' => 5,
            'max_attempts' => 2,
            'passing_score' => 80,
        ]);
        $question = Question::query()->create([
            'center_id' => $center->id,
            'exercise_id' => $exercise->id,
            'question_type' => Question::TYPE_SINGLE_CHOICE,
            'prompt' => 'Which option is correct?',
            'explanation' => 'Private explanation.',
            'points' => 5,
            'sort_order' => 0,
        ]);
        QuestionOption::query()->create([
            'center_id' => $center->id,
            'question_id' => $question->id,
            'option_text' => 'Public choice label',
            'is_correct' => true,
            'sort_order' => 0,
        ]);
        LessonBlock::query()->create([
            'center_id' => $center->id,
            'lesson_id' => $lesson->id,
            'lesson_revision_id' => $revision->id,
            'block_type' => LessonBlock::TYPE_EXERCISE,
            'sort_order' => 0,
            'exercise_id' => $exercise->id,
        ]);
        $token = auth('api')->login($teacher);
        $base = "/api/centers/{$center->slug}/teacher";

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/courses")
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/courses/{$byCohort->slug}")
            ->assertOk()
            ->assertJsonCount(1, 'data.cohorts')
            ->assertJsonPath('data.cohorts.0.course.slug', $byCohort->slug);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/courses/{$assigned->slug}/overview")
            ->assertOk()
            ->assertJsonPath('data.access_mode', 'teacher')
            ->assertJsonPath('data.progress_available', false)
            ->assertJsonPath('data.progress_summary.total_lessons', 1);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/courses/{$assigned->slug}/lessons/{$lesson->id}")
            ->assertOk()
            ->assertJsonPath('data.access_mode', 'teacher')
            ->assertJsonPath('data.progress_available', false)
            ->assertJsonPath('data.progress', null)
            ->assertJsonPath('data.blocks.0.exercise.questions.0.prompt', 'Which option is correct?')
            ->assertJsonPath('data.blocks.0.exercise.questions.0.options.0.option_text', 'Public choice label')
            ->assertJsonPath('data.blocks.0.exercise.questions.0.points', null)
            ->assertJsonPath('data.blocks.0.exercise.total_points', null)
            ->assertJsonMissingPath('data.blocks.0.exercise.questions.0.options.0.is_correct')
            ->assertJsonMissingPath('data.blocks.0.exercise.questions.0.explanation');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("{$base}/courses/{$unassigned->slug}/overview")
            ->assertForbidden();
    }

    public function test_non_student_cannot_receive_an_empty_my_learning_success_response(): void
    {
        $center = Center::factory()->create();
        [$teacher] = $this->member($center, 'teacher');

        $this->withHeader('Authorization', 'Bearer '.auth('api')->login($teacher))
            ->getJson('/api/my-learning')
            ->assertForbidden()
            ->assertJsonPath('message', 'An active Student membership and profile are required.');
    }

    public function test_teacher_cohorts_endpoint_returns_only_their_assigned_valid_cohorts(): void
    {
        $center = Center::factory()->create();
        [$teacher, $membership] = $this->member($center, 'teacher');
        $course = Course::factory()->forCenter($center)->published()->create();
        $cohort = Cohort::factory()->forCourse($course)->taughtBy($membership)->openForEnrollment()->create();
        $this->createCohortLeadAssignment($cohort, $teacher->id);
        Cohort::factory()->forCourse($course)->create();
        $token = auth('api')->login($teacher);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson("/api/centers/{$center->slug}/teacher/cohorts")
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }
}
