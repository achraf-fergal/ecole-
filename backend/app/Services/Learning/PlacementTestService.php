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
use App\Models\StudentProfile;
use App\Models\User;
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

        $test = DB::transaction(function () use ($center, $actor, $data, $rules): PlacementTest {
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

            return PlacementTest::query()->create([
                'center_id' => $center->id,
                'language_id' => $data['language_id'],
                'exercise_id' => $exercise->id,
                'created_by_user_id' => $actor->id,
                'title' => $data['title'],
                'status' => PlacementTest::STATUS_DRAFT,
                'max_attempts' => $data['max_attempts'],
                'scoring_version' => 1,
                'scoring_rules_snapshot' => $rules,
            ]);
        }, 3);

        if (array_key_exists('questions', $data)) {
            $this->authoring->syncQuestionsAndOptions($test->exercise, $data['questions']);
        }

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

            if (array_key_exists('language_id', $data)) {
                abort_unless($center->languages()->whereKey($nextLanguageId)->where('is_active', true)->exists(), 422, 'Language must be active and belong to this center.');
                if ($nextLanguageId !== (int) $locked->language_id && $locked->assignments()->exists()) {
                    abort(409, 'Language cannot change after student assignments exist.');
                }
            }
            if (array_key_exists('max_attempts', $data) && (int) $data['max_attempts'] !== (int) $locked->max_attempts && $locked->assignments()->exists()) {
                abort(409, 'Attempt limit cannot change after student assignments exist.');
            }

            $locked->update(array_filter([
                'language_id' => $data['language_id'] ?? null,
                'title' => $data['title'] ?? null,
                'max_attempts' => $data['max_attempts'] ?? null,
                'scoring_rules_snapshot' => $rulesChanged ? $rules : null,
                'scoring_version' => $rulesChanged ? $locked->scoring_version + 1 : null,
            ], fn (mixed $value): bool => $value !== null));
            $exerciseChanges = [];
            foreach (['title', 'max_attempts'] as $field) {
                if (array_key_exists($field, $data)) {
                    $exerciseChanges[$field] = $data[$field];
                }
            }
            if (array_key_exists('instructions', $data)) {
                $exerciseChanges['instructions'] = $data['instructions'];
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
            foreach ($exercise->questions as $question) {
                if ($question->optionConfigurationErrors() !== []) {
                    throw ValidationException::withMessages(['questions' => ["Question {$question->id} is not configured correctly."]]);
                }
            }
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
            $lockedStudent = StudentProfile::query()->forCenter((int) $center->id)->whereKey($student->id)
                ->where('status', StudentProfile::STATUS_ACTIVE)->with('user')->lockForUpdate()->firstOrFail();
            abort_unless($lockedStudent->user?->isActive() && $lockedStudent->user->hasRoleInCenter($center, 'student'), 422, 'The student must have an active student membership in this center.');

            if ($sourceEnrollmentId !== null) {
                Enrollment::query()->forCenter((int) $center->id)->forStudentProfile($lockedStudent->id)
                    ->whereKey($sourceEnrollmentId)->firstOrFail();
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
    public function submit(User $user, Center $center, PlacementTestAssignment $assignment, int $attemptId, array $answers): PlacementTestResult
    {
        $attempt = $this->ownedAttempt($user, $center, $assignment, $attemptId, true);
        $graded = $this->attempts->submitAttempt($attempt, $answers, true);
        $graded = ExerciseAttempt::query()->forCenter((int) $center->id)->whereKey($graded->id)->with('answers')->firstOrFail();

        return DB::transaction(function () use ($center, $assignment, $graded): PlacementTestResult {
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
                'review_status' => PlacementTestResult::REVIEW_PENDING,
                'scoring_rules_snapshot' => $rules,
                'scoring_version' => $graded->placement_scoring_version,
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
