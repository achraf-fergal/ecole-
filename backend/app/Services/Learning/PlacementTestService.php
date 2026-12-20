<?php

namespace App\Services\Learning;

use App\Models\Center;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Models\Level;
use App\Models\PlacementTest;
use App\Models\PlacementTestAssignment;
use App\Models\PlacementTestResult;
use App\Models\Question;
use App\Models\StudentProfile;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PlacementTestService
{
    public function __construct(
        private ExerciseAttemptService $attempts,
        private AdminExerciseService $authoring,
    ) {}

    /** @param array<string, mixed> $data */
    public function create(Center $center, User $actor, array $data): PlacementTest
    {
        abort_unless($center->languages()->whereKey($data['language_id'])->where('is_active', true)->exists(), 422, 'Language must be active and belong to this center.');
        $rules = $this->validateScoringRules($center, (int) $data['language_id'], $data['scoring_rules']);
        $blueprint = array_key_exists('blueprint', $data) && $data['blueprint'] !== null
            ? $this->validateBlueprint($data['blueprint'])
            : null;

        $test = DB::transaction(function () use ($center, $actor, $data, $rules, $blueprint): PlacementTest {
            $exercise = Exercise::query()->create([
                'center_id' => $center->id,
                'lesson_id' => null,
                'assessment_type' => Exercise::TYPE_PLACEMENT,
                'course_final_exam_course_id' => null,
                'enabled' => false,
                'title' => $data['title'],
                'instructions' => $data['instructions'] ?? null,
                'max_attempts' => $data['max_attempts'],
                'passing_score' => 0,
                'total_points' => 0,
                'show_correct_answers_after_submission' => false,
                'result_settings' => Exercise::defaultResultSettings(),
                'sort_order' => 0,
                'status' => Exercise::STATUS_DRAFT,
            ]);

            $created = PlacementTest::query()->create([
                'center_id' => $center->id,
                'language_id' => $data['language_id'],
                'exercise_id' => $exercise->id,
                'created_by_user_id' => $actor->id,
                'title' => $data['title'],
                'status' => PlacementTest::STATUS_DRAFT,
                'max_attempts' => $data['max_attempts'],
                'scoring_version' => 1,
                'scoring_rules_snapshot' => $rules,
                'blueprint_version' => 1,
                'blueprint_approved' => (bool) ($blueprint['approved'] ?? false),
                'blueprint_snapshot' => $blueprint,
            ]);

            if (array_key_exists('questions', $data)) {
                $this->authoring->syncQuestionsAndOptions($exercise, $data['questions']);
                $this->assertPlacementQuestionConfiguration($exercise->questions()->with('options')->get());
            }

            return $created;
        }, 3);

        return $test->fresh(['language', 'exercise.questions.options']);
    }

    /** @param array<string, mixed> $data */
    public function update(Center $center, PlacementTest $test, array $data): PlacementTest
    {
        return DB::transaction(function () use ($center, $test, $data): PlacementTest {
            $locked = PlacementTest::query()->forCenter((int) $center->id)->whereKey($test->id)->lockForUpdate()->firstOrFail();
            $nextLanguageId = (int) ($data['language_id'] ?? $locked->language_id);
            $rulesChanged = array_key_exists('scoring_rules', $data) && $data['scoring_rules'] !== $locked->scoring_rules_snapshot;
            $languageChanged = $nextLanguageId !== (int) $locked->language_id;
            $rules = $rulesChanged || $languageChanged
                ? $this->validateScoringRules($center, $nextLanguageId, $data['scoring_rules'] ?? $locked->scoring_rules_snapshot)
                : $locked->scoring_rules_snapshot;
            $hasBlueprint = array_key_exists('blueprint', $data);
            $nextBlueprint = $hasBlueprint
                ? ($data['blueprint'] !== null ? $this->validateBlueprint($data['blueprint']) : null)
                : $locked->blueprint_snapshot;
            $blueprintChanged = $hasBlueprint && $nextBlueprint !== $locked->blueprint_snapshot;

            if (array_key_exists('language_id', $data)) {
                abort_unless($center->languages()->whereKey($nextLanguageId)->where('is_active', true)->exists(), 422, 'Language must be active and belong to this center.');
                if ($nextLanguageId !== (int) $locked->language_id && $locked->assignments()->exists()) {
                    abort(409, 'Language cannot change after student assignments exist.');
                }
            }
            if (array_key_exists('max_attempts', $data) && (int) $data['max_attempts'] !== (int) $locked->max_attempts && $locked->assignments()->exists()) {
                abort(409, 'Attempt limit cannot change after student assignments exist.');
            }

            $updates = array_filter([
                'language_id' => $data['language_id'] ?? null,
                'title' => $data['title'] ?? null,
                'max_attempts' => $data['max_attempts'] ?? null,
                'scoring_rules_snapshot' => $rulesChanged ? $rules : null,
                'scoring_version' => $rulesChanged ? $locked->scoring_version + 1 : null,
            ], fn (mixed $value): bool => $value !== null);

            if ($blueprintChanged) {
                $updates['blueprint_version'] = $locked->blueprint_version + 1;
                $updates['blueprint_approved'] = (bool) ($nextBlueprint['approved'] ?? false);
                $updates['blueprint_snapshot'] = $nextBlueprint;
            }

            $requiresRepublish = $blueprintChanged || array_key_exists('questions', $data);
            if ($requiresRepublish) {
                $updates['status'] = PlacementTest::STATUS_DRAFT;
            }

            $locked->update($updates);
            $exerciseChanges = [];
            foreach (['title', 'max_attempts'] as $field) {
                if (array_key_exists($field, $data)) {
                    $exerciseChanges[$field] = $data[$field];
                }
            }
            if (array_key_exists('instructions', $data)) {
                $exerciseChanges['instructions'] = $data['instructions'];
            }
            if ($requiresRepublish) {
                $exerciseChanges['status'] = Exercise::STATUS_DRAFT;
                $exerciseChanges['enabled'] = false;
                $exerciseChanges['published_at'] = null;
            }
            if ($exerciseChanges !== []) {
                $locked->exercise()->update($exerciseChanges);
            }

            if (array_key_exists('questions', $data)) {
                $this->authoring->syncQuestionsAndOptions($locked->exercise, $data['questions']);
            }

            return $locked->fresh(['language', 'exercise.questions.options']);
        }, 3);
    }

    public function publish(Center $center, PlacementTest $test): PlacementTest
    {
        return DB::transaction(function () use ($center, $test): PlacementTest {
            $locked = PlacementTest::query()->forCenter((int) $center->id)->whereKey($test->id)->lockForUpdate()->firstOrFail();
            $this->validateScoringRules($center, (int) $locked->language_id, $locked->scoring_rules_snapshot);
            $exercise = $locked->exercise()->with('questions.options')->lockForUpdate()->firstOrFail();
            if ($exercise->questions->isEmpty()) {
                throw ValidationException::withMessages(['questions' => ['A placement test must contain at least one question.']]);
            }
            $this->assertPlacementQuestionConfiguration($exercise->questions);
            $this->assertPublishableBlueprint($locked, $exercise->questions);
            $exercise->update(['status' => Exercise::STATUS_PUBLISHED, 'enabled' => true, 'published_at' => now()]);
            $locked->update(['status' => PlacementTest::STATUS_PUBLISHED]);

            return $locked->fresh(['language', 'exercise.questions.options']);
        }, 3);
    }

    public function assign(Center $center, PlacementTest $test, StudentProfile $student, User $actor, ?int $sourceEnrollmentId): PlacementTestAssignment
    {
        return DB::transaction(function () use ($center, $test, $student, $actor, $sourceEnrollmentId): PlacementTestAssignment {
            $lockedTest = PlacementTest::query()->forCenter((int) $center->id)->whereKey($test->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedTest->status === PlacementTest::STATUS_PUBLISHED, 409, 'Only published placement tests can be assigned.');
            abort_unless($lockedTest->blueprint_approved && ($lockedTest->blueprint_snapshot['approved'] ?? false), 409, 'An approved assessment blueprint is required before assigning a placement test.');
            $lockedStudent = StudentProfile::query()->forCenter((int) $center->id)->whereKey($student->id)
                ->where('status', StudentProfile::STATUS_ACTIVE)->with('user')->lockForUpdate()->firstOrFail();
            abort_unless($lockedStudent->user?->isActive() && $lockedStudent->user->hasRoleInCenter($center, 'student'), 422, 'The student must have an active student membership in this center.');

            if ($sourceEnrollmentId !== null) {
                $sourceEnrollment = Enrollment::query()->forCenter((int) $center->id)->forStudentProfile($lockedStudent->id)
                    ->with('course:id,center_id,language_id')->whereKey($sourceEnrollmentId)->firstOrFail();
                if ((int) $sourceEnrollment->course?->language_id !== (int) $lockedTest->language_id) {
                    throw ValidationException::withMessages([
                        'source_enrollment_id' => ['Source enrollment course language must match the placement test language.'],
                    ]);
                }
            }

            return PlacementTestAssignment::query()->firstOrCreate(
                ['center_id' => $center->id, 'placement_test_id' => $lockedTest->id, 'student_profile_id' => $lockedStudent->id],
                [
                    'source_enrollment_id' => $sourceEnrollmentId,
                    'assigned_by_user_id' => $actor->id,
                    'assigned_at' => now(),
                ]
            );
        }, 3);
    }

    public function start(User $user, Center $center, PlacementTestAssignment $assignment): ExerciseAttempt
    {
        return DB::transaction(function () use ($user, $center, $assignment): ExerciseAttempt {
            $lockedAssignment = PlacementTestAssignment::query()->forCenter((int) $center->id)
                ->whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            $test = PlacementTest::query()->forCenter((int) $center->id)
                ->whereKey($lockedAssignment->placement_test_id)->lockForUpdate()->firstOrFail();
            $this->validateScoringRules($center, (int) $test->language_id, $test->scoring_rules_snapshot);

            return $this->attempts->startOrResumePlacementAttempt($user, $center, $lockedAssignment);
        }, 3);
    }

    /** @param array<int, array<string, mixed>> $answers */
    public function saveAnswers(User $user, Center $center, PlacementTestAssignment $assignment, int $attemptId, array $answers): ExerciseAttempt
    {
        $attempt = $this->ownedAttempt($user, $center, $assignment, $attemptId, true);

        return $this->attempts->saveAnswers($attempt, $answers);
    }

    /** @param array<int, array<string, mixed>> $answers */
    public function submit(User $user, Center $center, PlacementTestAssignment $assignment, int $attemptId, array $answers, bool $answersWereProvided = true): PlacementTestResult
    {
        $attempt = $this->ownedAttempt($user, $center, $assignment, $attemptId, false);
        $graded = $this->attempts->submitAttempt($attempt, $answers, $answersWereProvided);
        $graded = ExerciseAttempt::query()->forCenter((int) $center->id)->whereKey($graded->id)->with('answers')->firstOrFail();

        return DB::transaction(function () use ($center, $assignment, $graded): PlacementTestResult {
            $graded = ExerciseAttempt::query()->forCenter((int) $center->id)
                ->whereKey($graded->id)->lockForUpdate()->with('answers')->firstOrFail();
            $existing = PlacementTestResult::query()->forCenter((int) $center->id)->where('exercise_attempt_id', $graded->id)->first();
            if ($existing !== null) {
                return $existing;
            }
            $skillScores = $this->skillScores($graded);
            $rules = $graded->placement_scoring_rules_snapshot ?? [];
            $percentage = (float) $graded->percentage;
            $recommendedLevelId = $this->recommendedLevelId($rules, $percentage);

            return PlacementTestResult::query()->create([
                'center_id' => $center->id,
                'placement_test_assignment_id' => $assignment->id,
                'student_profile_id' => $graded->student_profile_id,
                'placement_test_id' => $graded->placement_test_id,
                'exercise_attempt_id' => $graded->id,
                'language_id' => $graded->placement_language_id,
                'total_score' => $graded->score,
                'skill_scores' => $skillScores,
                'recommended_level_id' => $recommendedLevelId,
                'confirmed_level_id' => null,
                'review_status' => $recommendedLevelId === null
                    ? PlacementTestResult::REVIEW_MANUAL_REQUIRED
                    : PlacementTestResult::REVIEW_PENDING,
                'scoring_rules_snapshot' => $rules,
                'scoring_version' => $graded->placement_scoring_version,
                'blueprint_version' => $graded->placement_blueprint_version,
                'blueprint_snapshot' => $graded->placement_blueprint_snapshot,
            ]);
        }, 3);
    }

    public function review(Center $center, PlacementTestResult $result, int $levelId, User $reviewer, ?string $note): PlacementTestResult
    {
        return DB::transaction(function () use ($center, $result, $levelId, $reviewer, $note): PlacementTestResult {
            $locked = PlacementTestResult::query()->forCenter((int) $center->id)->whereKey($result->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->reviewed_at === null, 409, 'This placement result has already been reviewed.');
            if (! Course::query()->forCenter((int) $center->id)->where('language_id', $locked->language_id)->where('level_id', $levelId)->exists()) {
                throw ValidationException::withMessages([
                    'confirmed_level_id' => ['Level must be used by a course in the placement test language.'],
                ]);
            }
            $overridden = (int) ($locked->recommended_level_id ?? 0) !== $levelId;
            if ($overridden && trim((string) $note) === '') {
                throw ValidationException::withMessages(['review_note' => ['A reason is required when overriding the recommended level.']]);
            }
            $locked->update([
                'confirmed_level_id' => $levelId,
                'review_status' => $overridden ? PlacementTestResult::REVIEW_OVERRIDDEN : PlacementTestResult::REVIEW_CONFIRMED,
                'reviewed_by_user_id' => $reviewer->id,
                'reviewed_at' => now(),
                'review_note' => $note,
            ]);

            return $locked->fresh(['recommendedLevel', 'confirmedLevel', 'exerciseAttempt.answers']);
        }, 3);
    }

    public function ownedAttempt(User $user, Center $center, PlacementTestAssignment $assignment, int $attemptId, bool $inProgressOnly = false): ExerciseAttempt
    {
        abort_unless($user->isActive() && $user->hasRoleInCenter($center, 'student'), 403, 'Student role required in this center.');
        abort_unless(StudentProfile::query()->forCenter((int) $center->id)->whereKey($assignment->student_profile_id)
            ->where('user_id', $user->id)->where('status', StudentProfile::STATUS_ACTIVE)->exists(), 404, 'Placement attempt not found.');
        $query = ExerciseAttempt::query()->forCenter((int) $center->id)
            ->where('placement_test_assignment_id', $assignment->id)->where('student_profile_id', $assignment->student_profile_id)
            ->whereKey($attemptId);
        if ($inProgressOnly) {
            $query->where('status', ExerciseAttempt::STATUS_IN_PROGRESS);
        }

        return $query->with('answers')->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $blueprint
     * @return array{approved: bool, skills: array<string, array{required: bool, min_questions: int}>}
     */
    private function validateBlueprint(array $blueprint): array
    {
        $approved = filter_var($blueprint['approved'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($approved === null) {
            throw ValidationException::withMessages(['blueprint.approved' => ['Blueprint approval flag must be a boolean.']]);
        }

        $rawSkills = $blueprint['skills'] ?? null;
        if (! is_array($rawSkills)) {
            throw ValidationException::withMessages(['blueprint.skills' => ['Blueprint skills configuration must be an object.']]);
        }

        $skills = [];
        foreach ($rawSkills as $skill => $config) {
            if (! in_array($skill, Question::ASSESSMENT_SKILLS, true) || ! is_array($config)) {
                throw ValidationException::withMessages(['blueprint.skills' => ["Unsupported assessment skill '{$skill}'."]]);
            }
            $required = (bool) ($config['required'] ?? false);
            $minQuestions = filter_var($config['min_questions'] ?? 0, FILTER_VALIDATE_INT);
            if ($minQuestions === false || $minQuestions < 0) {
                throw ValidationException::withMessages(["blueprint.skills.{$skill}.min_questions" => ['Minimum question count must be a non-negative integer.']]);
            }
            if ($required && $minQuestions < 1) {
                throw ValidationException::withMessages(["blueprint.skills.{$skill}.min_questions" => ['Required skills must specify at least 1 question.']]);
            }
            $skills[$skill] = [
                'required' => $required,
                'min_questions' => (int) $minQuestions,
            ];
        }

        return [
            'approved' => $approved,
            'skills' => $skills,
        ];
    }

    /** @param Collection<int, Question> $questions */
    private function assertPublishableBlueprint(PlacementTest $test, Collection $questions): void
    {
        $blueprint = $test->blueprint_snapshot;
        if (! $test->blueprint_approved || ! is_array($blueprint) || ! ($blueprint['approved'] ?? false)) {
            throw ValidationException::withMessages([
                'blueprint' => ['An approved assessment blueprint is required before publishing a placement test.'],
            ]);
        }

        $skills = $blueprint['skills'] ?? [];
        if (! is_array($skills) || $skills === []) {
            throw ValidationException::withMessages([
                'blueprint' => ['Assessment blueprint must configure at least one required skill.'],
            ]);
        }

        $counts = [];
        foreach ($questions as $question) {
            $skill = (string) $question->assessment_skill;
            $counts[$skill] = ($counts[$skill] ?? 0) + 1;
        }

        $hasCoverageRequirement = false;
        foreach ($skills as $skill => $config) {
            $required = (bool) ($config['required'] ?? false);
            $minQuestions = (int) ($config['min_questions'] ?? 0);
            if ($required || $minQuestions > 0) {
                $hasCoverageRequirement = true;
            }
            $minimum = $required ? max(1, $minQuestions) : $minQuestions;
            if (($counts[$skill] ?? 0) < $minimum) {
                throw ValidationException::withMessages([
                    'blueprint' => ["Placement test requires at least {$minimum} {$skill} question(s) before publication."],
                ]);
            }
        }

        if (! $hasCoverageRequirement) {
            throw ValidationException::withMessages([
                'blueprint' => ['Assessment blueprint must specify at least one required skill or minimum question count.'],
            ]);
        }
    }

    /** @param Collection<int, Question> $questions */
    private function assertPlacementQuestionConfiguration(Collection $questions): void
    {
        foreach ($questions as $question) {
            if (! in_array($question->assessment_skill, Question::ASSESSMENT_SKILLS, true)) {
                throw ValidationException::withMessages(['questions' => ["Question {$question->id} must have a valid assessment_skill."]]);
            }
            if ($question->optionConfigurationErrors() !== []) {
                throw ValidationException::withMessages(['questions' => ["Question {$question->id} is not configured correctly."]]);
            }
        }
    }

    /** @param array<string, mixed> $rules
     * @return array{bands: array<int, array{min_score: float, max_score: float, level_id: int}>}
     */
    private function validateScoringRules(Center $center, int $languageId, array $rules): array
    {
        $bands = $rules['bands'] ?? null;
        if (! is_array($bands) || $bands === []) {
            throw ValidationException::withMessages(['scoring_rules.bands' => ['At least one score band is required.']]);
        }
        $normalized = [];
        foreach ($bands as $index => $band) {
            $min = filter_var($band['min_score'] ?? null, FILTER_VALIDATE_FLOAT);
            $max = filter_var($band['max_score'] ?? null, FILTER_VALIDATE_FLOAT);
            $levelId = filter_var($band['level_id'] ?? null, FILTER_VALIDATE_INT);
            if ($min === false || $max === false || $levelId === false || $min < 0 || $max > 100 || $min > $max) {
                throw ValidationException::withMessages(["scoring_rules.bands.{$index}" => ['Score band range is invalid.']]);
            }
            if (! Level::query()->where('center_id', $center->id)->whereKey($levelId)->exists()) {
                throw ValidationException::withMessages(["scoring_rules.bands.{$index}.level_id" => ['Level must belong to this center.']]);
            }
            if (! Course::query()->forCenter((int) $center->id)->where('language_id', $languageId)->where('level_id', $levelId)->exists()) {
                throw ValidationException::withMessages(["scoring_rules.bands.{$index}.level_id" => ['Level must be used by a course in the placement test language.']]);
            }
            $normalized[] = ['min_score' => round((float) $min, 2), 'max_score' => round((float) $max, 2), 'level_id' => (int) $levelId];
        }
        usort($normalized, fn (array $left, array $right): int => $left['min_score'] <=> $right['min_score']);
        for ($index = 1, $count = count($normalized); $index < $count; $index++) {
            if ($normalized[$index]['min_score'] <= $normalized[$index - 1]['max_score']) {
                throw ValidationException::withMessages(['scoring_rules.bands' => ['Score bands must not overlap.']]);
            }
        }

        return ['bands' => $normalized];
    }

    /** @return array<string, array{score: float, max_score: float, percentage: float}> */
    private function skillScores(ExerciseAttempt $attempt): array
    {
        $scores = [];
        foreach ($attempt->answers as $answer) {
            $skill = $answer->assessment_skill_snapshot;
            if ($skill === null) {
                continue;
            }
            $scores[$skill] ??= ['score_minor' => 0, 'max_minor' => 0];
            $scores[$skill]['score_minor'] += (int) round((float) $answer->points_awarded * 100);
            $scores[$skill]['max_minor'] += (int) round((float) $answer->points_possible * 100);
        }

        $result = [];
        foreach ($scores as $skill => $scoresForSkill) {
            $result[$skill] = [
                'score' => round($scoresForSkill['score_minor'] / 100, 2),
                'max_score' => round($scoresForSkill['max_minor'] / 100, 2),
                'percentage' => $scoresForSkill['max_minor'] > 0 ? round($scoresForSkill['score_minor'] * 100 / $scoresForSkill['max_minor'], 2) : 0,
            ];
        }

        return $result;
    }

    /** @param array<string, mixed> $rules */
    private function recommendedLevelId(array $rules, float $percentage): ?int
    {
        foreach ($rules['bands'] ?? [] as $band) {
            if ($percentage >= $band['min_score'] && $percentage <= $band['max_score']) {
                return (int) $band['level_id'];
            }
        }

        return null;
    }
}
