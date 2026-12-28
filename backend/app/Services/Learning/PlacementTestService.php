<?php

namespace App\Services\Learning;

use App\Models\Center;
use App\Models\Enrollment;
use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Models\Level;
use App\Models\LevelTemplate;
use App\Models\PlacementItemBankRevision;
use App\Models\PlacementMediaAsset;
use App\Models\PlacementStimulus;
use App\Models\PlacementTest;
use App\Models\PlacementTestAssignment;
use App\Models\PlacementTestResult;
use App\Models\PlacementTestRevision;
use App\Models\Question;
use App\Models\StudentProfile;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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
        $data = $this->normalizeAvailabilityInput($data, $center);
        if (! isset($data['blueprint']) || ! is_array($data['blueprint'])) {
            throw ValidationException::withMessages(['blueprint' => ['Configure all four mandatory assessment domains before creating a placement test.']]);
        }
        abort_unless($center->languages()->whereKey($data['language_id'])->where('is_active', true)->exists(), 422, 'Language must be active and belong to this center.');
        $rules = $this->validateScoringRules($center, (int) $data['language_id'], $data['scoring_rules']);
        $blueprint = $this->validateBlueprint($data['blueprint']);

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
                'time_limit_minutes' => $data['time_limit_minutes'] ?? 60,
                'availability_mode' => $data['availability_mode'] ?? 'always',
                'availability_date' => $data['availability_date'] ?? null,
                'availability_start_date' => $data['availability_start_date'] ?? null,
                'availability_end_date' => $data['availability_end_date'] ?? null,
                'availability_starts_at' => $data['availability_starts_at'] ?? null,
                'availability_duration_minutes' => $data['availability_duration_minutes'] ?? null,
                'scoring_version' => 1,
                'scoring_rules_snapshot' => $rules,
                'blueprint_version' => 1,
                'blueprint_approved' => false,
                'blueprint_snapshot' => $blueprint,
            ]);

            if (array_key_exists('questions', $data)) {
                $this->authoring->syncQuestionsAndOptions($exercise, $data['questions']);
                $this->assertPlacementQuestionConfiguration($exercise->questions()->with('options')->get());
            }

            $this->createDraftRevision($created, $exercise, $actor);

            return $created;
        }, 3);

        return $test->fresh(['language', 'exercise.questions.options']);
    }

    /** @param array<string, mixed> $data */
    public function update(Center $center, PlacementTest $test, array $data, User $actor): PlacementTest
    {
        $data = $this->normalizeAvailabilityInput($data, $center);
        return DB::transaction(function () use ($center, $test, $data, $actor): PlacementTest {
            $locked = PlacementTest::query()->forCenter((int) $center->id)->whereKey($test->id)->lockForUpdate()->firstOrFail();
            $nextLanguageId = (int) ($data['language_id'] ?? $locked->language_id);
            $rulesChanged = array_key_exists('scoring_rules', $data) && $data['scoring_rules'] !== $locked->scoring_rules_snapshot;
            $languageChanged = $nextLanguageId !== (int) $locked->language_id;
            $rules = $rulesChanged || $languageChanged
                ? $this->validateScoringRules($center, $nextLanguageId, $data['scoring_rules'] ?? $locked->scoring_rules_snapshot)
                : $locked->scoring_rules_snapshot;
            $hasBlueprint = array_key_exists('blueprint', $data);
            if ($hasBlueprint && ! is_array($data['blueprint'])) {
                throw ValidationException::withMessages(['blueprint' => ['Configure all four mandatory assessment domains.']]);
            }
            $nextBlueprint = $hasBlueprint
                ? $this->validateBlueprint($data['blueprint'])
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
            $deliveryFields = [
                'time_limit_minutes', 'availability_mode', 'availability_date',
                'availability_start_date', 'availability_end_date', 'availability_starts_at',
                'availability_duration_minutes',
            ];
            foreach ($deliveryFields as $field) {
                if (array_key_exists($field, $data)) {
                    $updates[$field] = $data[$field];
                }
            }

            if ($blueprintChanged) {
                $updates['blueprint_version'] = $locked->blueprint_version + 1;
                $updates['blueprint_approved'] = false;
                $updates['blueprint_snapshot'] = $nextBlueprint;
            }

            $requiresRepublish = $blueprintChanged || array_key_exists('questions', $data)
                || $rulesChanged || $languageChanged || array_key_exists('title', $data)
                || array_key_exists('instructions', $data) || array_key_exists('max_attempts', $data)
                || array_intersect($deliveryFields, array_keys($data)) !== [];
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

            if ($requiresRepublish) {
                $this->createDraftRevision($locked, $locked->exercise()->firstOrFail(), $actor);
            }

            return $locked->fresh(['language', 'exercise.questions.options']);
        }, 3);
    }

    public function publish(Center $center, PlacementTest $test): PlacementTest
    {
        return DB::transaction(function () use ($center, $test): PlacementTest {
            $locked = PlacementTest::query()->forCenter((int) $center->id)->whereKey($test->id)->lockForUpdate()->firstOrFail();
            $draft = $locked->draftRevision()->lockForUpdate()->firstOrFail();
            $this->validateScoringRules($center, (int) $locked->language_id, $draft->scoring_rules_snapshot);
            $exercise = $locked->exercise()->with(['questions.options', 'questions.placementStimulus.mediaAsset'])->lockForUpdate()->firstOrFail();
            if ($exercise->questions->isEmpty()) {
                throw ValidationException::withMessages(['questions' => ['A placement test must contain at least one question.']]);
            }
            $this->assertPlacementQuestionConfiguration($exercise->questions);
            $this->assertPublishableBlueprint($draft, $exercise->questions);
            abort_unless($draft->approved_at !== null && $draft->approved_by_user_id !== null, 409, 'This exact revision requires assessment reviewer approval before publication.');
            $draft->update(['status' => PlacementTestRevision::PUBLISHED, 'published_at' => now()]);
            if ($locked->published_revision_id) {
                PlacementTestRevision::query()->whereKey($locked->published_revision_id)->update(['status' => PlacementTestRevision::SUPERSEDED]);
            }
            $exercise->update(['status' => Exercise::STATUS_PUBLISHED, 'enabled' => true, 'published_at' => now()]);
            $locked->update(['status' => PlacementTest::STATUS_PUBLISHED, 'published_revision_id' => $draft->id, 'blueprint_approved' => false]);

            return $locked->fresh(['language', 'exercise.questions.options']);
        }, 3);
    }

    /** Save a new immutable draft revision after stimulus content has changed. */
    public function contentChanged(Center $center, PlacementTest $test, User $actor): PlacementTestRevision
    {
        return DB::transaction(function () use ($center, $test, $actor): PlacementTestRevision {
            $locked = PlacementTest::query()->forCenter((int) $center->id)->whereKey($test->id)->lockForUpdate()->firstOrFail();
            $exercise = $locked->exercise()->with('questions.options')->lockForUpdate()->firstOrFail();
            $locked->update(['status' => PlacementTest::STATUS_DRAFT]);
            $exercise->update(['status' => Exercise::STATUS_DRAFT, 'enabled' => false, 'published_at' => null]);

            return $this->createDraftRevision($locked, $exercise, $actor);
        }, 3);
    }

    public function assign(Center $center, PlacementTest $test, StudentProfile $student, User $actor, ?int $sourceEnrollmentId, ?array $accessPolicy = null): PlacementTestAssignment
    {
        return DB::transaction(function () use ($center, $test, $student, $actor, $sourceEnrollmentId, $accessPolicy): PlacementTestAssignment {
            $lockedTest = PlacementTest::query()->forCenter((int) $center->id)->whereKey($test->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedTest->status === PlacementTest::STATUS_PUBLISHED, 409, 'Only published placement tests can be assigned.');
            $revision = $lockedTest->publishedRevision()->first();
            abort_unless($revision && $revision->status === PlacementTestRevision::PUBLISHED && $revision->approved_at, 409, 'An approved published revision is required before assigning a placement test.');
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

            $attributes = [
                'source_enrollment_id' => $sourceEnrollmentId,
                'assigned_by_user_id' => $actor->id,
                'assigned_at' => now(),
            ];
            if ($accessPolicy !== null) {
                $attributes = array_merge($attributes, $this->normalizeAssignmentAccessPolicy($accessPolicy, $center));
            }

            $assignment = PlacementTestAssignment::query()->firstOrCreate(
                ['center_id' => $center->id, 'placement_test_id' => $lockedTest->id, 'student_profile_id' => $lockedStudent->id, 'placement_test_revision_id' => $revision->id],
                $attributes
            );

            if ($accessPolicy !== null && $assignment->revoked_at !== null) {
                $assignment->update([
                    ...$this->normalizeAssignmentAccessPolicy($accessPolicy, $center),
                    'revoked_at' => null,
                    'revoked_by_user_id' => null,
                ]);
            }

            return $assignment->fresh();
        }, 3);
    }

    /**
     * Assign one published revision to multiple active students atomically.
     *
     * @param array<int, int> $studentProfileIds
     * @return array<int, array{assignment: PlacementTestAssignment, created: bool}>
     */
    public function assignMany(Center $center, PlacementTest $test, array $studentProfileIds, User $actor, array $accessPolicy): array
    {
        return DB::transaction(function () use ($center, $test, $studentProfileIds, $actor, $accessPolicy): array {
            $ids = array_values(array_unique(array_map('intval', $studentProfileIds)));
            if ($ids === [] || count($ids) !== count($studentProfileIds)) {
                throw ValidationException::withMessages([
                    'student_profile_ids' => ['Select between one and one hundred distinct students.'],
                ]);
            }

            $students = StudentProfile::query()->forCenter((int) $center->id)
                ->whereIn('id', $ids)
                ->where('status', StudentProfile::STATUS_ACTIVE)
                ->with('user')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($students->count() !== count($ids)) {
                throw ValidationException::withMessages([
                    'student_profile_ids' => ['Every selected student must be active and belong to this centre.'],
                ]);
            }

            foreach ($students as $student) {
                if (! $student->user?->isActive() || ! $student->user->hasRoleInCenter($center, 'student')) {
                    throw ValidationException::withMessages([
                        'student_profile_ids' => ['Every selected student must have an active student membership in this centre.'],
                    ]);
                }
            }

            $entries = [];
            foreach ($students as $student) {
                $assignment = $this->assign($center, $test, $student, $actor, null, $accessPolicy);
                $entries[] = [
                    'assignment' => $assignment,
                    'created' => (bool) $assignment->wasRecentlyCreated,
                ];
            }

            return $entries;
        }, 3);
    }

    private function normalizeAssignmentAccessPolicy(array $policy, Center $center): array
    {
        $maxAttempts = filter_var($policy['max_attempts'] ?? null, FILTER_VALIDATE_INT);
        if ($maxAttempts === false || $maxAttempts < 1 || $maxAttempts > 20) {
            throw ValidationException::withMessages([
                'max_attempts' => ['Choose between 1 and 20 attempts for this assignment.'],
            ]);
        }

        $timezone = $center->timezone ?: 'UTC';
        try {
            $startsAt = Carbon::createFromFormat('Y-m-d\\TH:i', (string) ($policy['access_starts_at'] ?? ''), $timezone);
            $endsAt = Carbon::createFromFormat('Y-m-d\\TH:i', (string) ($policy['access_ends_at'] ?? ''), $timezone);
        } catch (\\Throwable $exception) {
            $startsAt = false;
            $endsAt = false;
        }

        if (! $startsAt || ! $endsAt || ! $endsAt->greaterThan($startsAt)) {
            throw ValidationException::withMessages([
                'access_ends_at' => ['The access end date and time must be later than the start date and time.'],
            ]);
        }

        return [
            'max_attempts' => $maxAttempts,
            'access_starts_at' => $startsAt->utc(),
            'access_ends_at' => $endsAt->utc(),
        ];
    }

    public function updateAssignmentAccess(
        Center $center,
        PlacementTest $test,
        PlacementTestAssignment $assignment,
        array $accessPolicy
    ): PlacementTestAssignment {
        $normalized = $this->normalizeAssignmentAccessPolicy($accessPolicy, $center);

        return DB::transaction(function () use ($center, $test, $assignment, $normalized): PlacementTestAssignment {
            $locked = PlacementTestAssignment::query()->forCenter((int) $center->id)
                ->where('placement_test_id', $test->id)
                ->whereKey($assignment->id)
                ->lockForUpdate()
                ->firstOrFail();

            $locked->update([
                ...$normalized,
                'revoked_at' => null,
                'revoked_by_user_id' => null,
            ]);

            return $locked->fresh();
        }, 3);
    }

    public function revokeAssignment(
        Center $center,
        PlacementTest $test,
        PlacementTestAssignment $assignment,
        User $actor
    ): PlacementTestAssignment {
        return DB::transaction(function () use ($center, $test, $assignment, $actor): PlacementTestAssignment {
            $locked = PlacementTestAssignment::query()->forCenter((int) $center->id)
                ->where('placement_test_id', $test->id)
                ->whereKey($assignment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->revoked_at === null) {
                $locked->update([
                    'revoked_at' => now(),
                    'revoked_by_user_id' => $actor->id,
                ]);
            }

            return $locked->fresh();
        }, 3);
    }

    public function start(User $user, Center $center, PlacementTestAssignment $assignment): ExerciseAttempt
    {
        return DB::transaction(function () use ($user, $center, $assignment): ExerciseAttempt {
            $lockedAssignment = PlacementTestAssignment::query()->forCenter((int) $center->id)
                ->whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            $test = PlacementTest::query()->forCenter((int) $center->id)
                ->whereKey($lockedAssignment->placement_test_id)->lockForUpdate()->firstOrFail();
            $attempt = $this->attempts->startOrResumePlacementAttempt($user, $center, $lockedAssignment);

            if ($attempt->isInProgress() && $attempt->deadline_at !== null && now()->greaterThanOrEqualTo($attempt->deadline_at)) {
                $this->submit($user, $center, $lockedAssignment, (int) $attempt->id, [], false);

                return ExerciseAttempt::query()->forCenter((int) $center->id)
                    ->whereKey($attempt->id)->with('answers')->firstOrFail();
            }

            return $attempt;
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
        return DB::transaction(function () use ($user, $center, $assignment, $attemptId, $answers, $answersWereProvided): PlacementTestResult {
            $attempt = $this->ownedAttempt($user, $center, $assignment, $attemptId, false);
            $graded = $this->attempts->submitAttempt($attempt, $answers, $answersWereProvided);
            $graded = ExerciseAttempt::query()->forCenter((int) $center->id)
                ->whereKey($graded->id)->lockForUpdate()->with('answers')->firstOrFail();
            $existing = PlacementTestResult::query()->forCenter((int) $center->id)->where('exercise_attempt_id', $graded->id)->first();
            if ($existing !== null) {
                return $existing;
            }
            $skillScores = $this->skillScores($graded);
            $rules = $graded->placement_scoring_rules_snapshot ?? [];
            $percentage = $this->weightedOverallPercentage($skillScores, $rules);
            $recommendedLevelId = $percentage === null ? null : $this->recommendedLevelId($rules, $percentage);

            return PlacementTestResult::query()->create([
                'center_id' => $center->id,
                'placement_test_assignment_id' => $assignment->id,
                'student_profile_id' => $graded->student_profile_id,
                'placement_test_id' => $graded->placement_test_id,
                'exercise_attempt_id' => $graded->id,
                'language_id' => $graded->placement_language_id,
                'total_score' => $graded->score,
                'overall_percentage' => $percentage,
                'skill_scores' => $skillScores,
                'recommended_level_id' => null,
                'confirmed_level_id' => null,
                'recommended_cefr_level_template_id' => $recommendedLevelId,
                'confirmed_cefr_level_template_id' => null,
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

    public function review(Center $center, PlacementTestResult $result, int $levelId, User $reviewer, ?string $note, ?int $centerLevelId = null): PlacementTestResult
    {
        abort_unless($reviewer->isActive()
            && $reviewer->hasRoleInCenter($center, 'center_admin')
            && $reviewer->hasRoleInCenter($center, 'assessment_reviewer'), 403, 'Active center admin assessment reviewer role required in this center.');

        return DB::transaction(function () use ($center, $result, $levelId, $reviewer, $note, $centerLevelId): PlacementTestResult {
            $locked = PlacementTestResult::query()->forCenter((int) $center->id)->whereKey($result->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->reviewed_at === null, 409, 'This placement result has already been reviewed.');
            if (! LevelTemplate::query()->whereKey($levelId)->where('is_active', true)->exists()) {
                throw ValidationException::withMessages([
                    'confirmed_cefr_level_template_id' => ['Choose an active global CEFR Level template.'],
                ]);
            }
            $overridden = (int) ($locked->recommended_cefr_level_template_id ?? 0) !== $levelId;
            if ($overridden && trim((string) $note) === '') {
                throw ValidationException::withMessages(['review_note' => ['A reason is required when overriding the recommended level.']]);
            }
            $centerLevel = null;
            if ($centerLevelId !== null) {
                $centerLevel = Level::query()->where('center_id', $center->id)->whereKey($centerLevelId)->first();
                if ($centerLevel === null || (int) $centerLevel->level_template_id !== $levelId) {
                    throw ValidationException::withMessages(['confirmed_center_level_id' => ['Center Level must belong to this center and map to the confirmed CEFR template.']]);
                }
            }
            $locked->update([
                'confirmed_cefr_level_template_id' => $levelId,
                'confirmed_center_level_id' => $centerLevel?->id,
                'review_status' => $overridden ? PlacementTestResult::REVIEW_OVERRIDDEN : PlacementTestResult::REVIEW_CONFIRMED,
                'reviewed_by_user_id' => $reviewer->id,
                'reviewed_at' => now(),
                'review_note' => $note,
            ]);

            return $locked->fresh(['recommendedCefrLevel', 'confirmedCefrLevel', 'recommendedCenterLevel', 'confirmedCenterLevel', 'exerciseAttempt.answers']);
        }, 3);
    }

    public function approveRevision(Center $center, PlacementTest $test, int $revisionId, User $reviewer): PlacementTestRevision
    {
        abort_unless($reviewer->isActive()
            && $reviewer->hasRoleInCenter($center, 'center_admin')
            && $reviewer->hasRoleInCenter($center, 'assessment_reviewer'), 403, 'Active center admin assessment reviewer role required.');

        return DB::transaction(function () use ($center, $test, $revisionId, $reviewer): PlacementTestRevision {
            $lockedTest = PlacementTest::query()->forCenter((int) $center->id)->whereKey($test->id)->lockForUpdate()->firstOrFail();
            $revision = PlacementTestRevision::query()->where('center_id', $center->id)->where('placement_test_id', $lockedTest->id)
                ->whereKey($revisionId)->lockForUpdate()->firstOrFail();
            abort_unless($revision->status === PlacementTestRevision::DRAFT && (int) $lockedTest->draft_revision_id === (int) $revision->id, 409, 'Only the current draft revision can be approved.');
            abort_unless($revision->created_by_user_id !== null, 409, 'This draft predates revision authorship tracking. Save a new draft revision before approval.');
            abort_unless((int) $revision->created_by_user_id !== (int) $reviewer->id, 403, 'The author of this placement revision cannot approve it.');
            $questions = $lockedTest->exercise()->with(['questions.options', 'questions.placementStimulus.mediaAsset'])->firstOrFail()->questions;
            $this->assertPlacementQuestionConfiguration($questions);
            $this->assertPublishableBlueprint($revision, $questions);
            $revision->update(['approved_by_user_id' => $reviewer->id, 'approved_at' => now()]);

            return $revision->fresh();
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
     * @return array{
     *     version: 1|2,
     *     skills: array<string, array{required: bool, min_questions: int}>,
     *     cells?: list<array{skill: string, cefr_code: string, task_type: string, question_type: string, stimulus_policy: string, target_count: int}>
     * }
     */
    private function validateBlueprint(array $blueprint): array
    {
        if (array_key_exists('approved', $blueprint)) {
            throw ValidationException::withMessages(['blueprint.approved' => ['Approval is recorded by an authorized reviewer, not by the client.']]);
        }

        $version = filter_var($blueprint['version'] ?? 1, FILTER_VALIDATE_INT);
        if (! in_array($version, [1, 2], true)) {
            throw ValidationException::withMessages(['blueprint.version' => ['Supported blueprint versions are 1 and 2.']]);
        }

        $rawSkills = $blueprint['skills'] ?? null;
        if (! is_array($rawSkills)) {
            throw ValidationException::withMessages(['blueprint.skills' => ['Blueprint skills configuration must be an object.']]);
        }
        if (array_diff(array_keys($rawSkills), Question::ASSESSMENT_SKILLS) !== []
            || array_diff(Question::ASSESSMENT_SKILLS, array_keys($rawSkills)) !== []) {
            throw ValidationException::withMessages(['blueprint.skills' => ['Blueprint must contain exactly grammar, vocabulary, reading and listening.']]);
        }

        $skills = [];
        foreach ($rawSkills as $skill => $config) {
            if (! in_array($skill, Question::ASSESSMENT_SKILLS, true) || ! is_array($config)) {
                throw ValidationException::withMessages(['blueprint.skills' => ["Unsupported assessment skill '{$skill}'."]]);
            }
            $required = $config['required'] ?? null;
            $minQuestions = filter_var($config['min_questions'] ?? null, FILTER_VALIDATE_INT);
            if ($required !== true) {
                throw ValidationException::withMessages(["blueprint.skills.{$skill}.required" => ['All four assessment domains must be mandatory.']]);
            }
            if ($minQuestions === false || $minQuestions < 1 || $minQuestions > 100) {
                throw ValidationException::withMessages(["blueprint.skills.{$skill}.min_questions" => ['Each mandatory domain must specify a positive question count no greater than 100.']]);
            }
            $skills[$skill] = ['required' => true, 'min_questions' => (int) $minQuestions];
        }

        if ($version === 1) {
            return ['version' => 1, 'skills' => $skills];
        }

        $taskTypesBySkill = PlacementAssessmentTaxonomy::taskTypesBySkill();
        // Drafts may be saved before the assessment specialist finalizes the matrix.
        // Publication below requires at least one complete cell and exact coverage.
        $rawCells = $blueprint['cells'] ?? [];
        if (! is_array($rawCells) || count($rawCells) > 100) {
            throw ValidationException::withMessages(['blueprint.cells' => ['Blueprint v2 supports at most 100 explicit distribution cells.']]);
        }

        $cells = [];
        $seen = [];
        $targetTotal = 0;
        foreach ($rawCells as $index => $cell) {
            if (! is_array($cell)) {
                throw ValidationException::withMessages(["blueprint.cells.{$index}" => ['Each blueprint cell must be an object.']]);
            }
            $skill = $cell['skill'] ?? null;
            $cefrCode = trim((string) ($cell['cefr_code'] ?? ''));
            $taskType = $cell['task_type'] ?? null;
            $questionType = $cell['question_type'] ?? null;
            $stimulusPolicy = $cell['stimulus_policy'] ?? null;
            $targetCount = filter_var($cell['target_count'] ?? null, FILTER_VALIDATE_INT);

            if (! in_array($skill, Question::ASSESSMENT_SKILLS, true)) {
                throw ValidationException::withMessages(["blueprint.cells.{$index}.skill" => ['Cell skill must be one of the four supported domains.']]);
            }
            if ($cefrCode === '' || ! LevelTemplate::query()->where('is_active', true)->whereRaw('UPPER(code) = ?', [strtoupper($cefrCode)])->exists()) {
                throw ValidationException::withMessages(["blueprint.cells.{$index}.cefr_code" => ['Cell CEFR code must match an active CEFR level template.']]);
            }
            if (! in_array($taskType, $taskTypesBySkill[$skill], true)) {
                throw ValidationException::withMessages(["blueprint.cells.{$index}.task_type" => ["Task type is not supported for the {$skill} domain."]]);
            }
            if (! in_array($questionType, Question::TYPES, true)) {
                throw ValidationException::withMessages(["blueprint.cells.{$index}.question_type" => ['Cell response type is unsupported.']]);
            }
            if (! PlacementAssessmentTaxonomy::isCompatible((string) $taskType, (string) $questionType)) {
                throw ValidationException::withMessages(["blueprint.cells.{$index}.question_type" => ["Response type '{$questionType}' is not compatible with task type '{$taskType}'."]]);
            }
            $expectedStimulus = match ($skill) {
                'grammar', 'vocabulary' => 'none',
                'reading' => PlacementStimulus::READING,
                'listening' => PlacementStimulus::LISTENING,
            };
            if ($stimulusPolicy !== $expectedStimulus) {
                throw ValidationException::withMessages(["blueprint.cells.{$index}.stimulus_policy" => ["The {$skill} domain requires stimulus policy '{$expectedStimulus}'."]]);
            }
            if ($targetCount === false || $targetCount < 1 || $targetCount > 100) {
                throw ValidationException::withMessages(["blueprint.cells.{$index}.target_count" => ['Cell target count must be an integer between 1 and 100.']]);
            }

            $normalized = [
                'skill' => $skill,
                'cefr_code' => strtoupper($cefrCode),
                'task_type' => $taskType,
                'question_type' => $questionType,
                'stimulus_policy' => $stimulusPolicy,
                'target_count' => (int) $targetCount,
            ];
            $key = $this->placementBlueprintCellKey($normalized);
            if (isset($seen[$key])) {
                throw ValidationException::withMessages(["blueprint.cells.{$index}" => ['Duplicate distribution cells are not allowed.']]);
            }
            $seen[$key] = true;
            $targetTotal += (int) $targetCount;
            $cells[] = $normalized;
        }

        if ($targetTotal > 100) {
            throw ValidationException::withMessages(['blueprint.cells' => ['The sum of target counts cannot exceed 100 questions.']]);
        }

        return ['version' => 2, 'skills' => $skills, 'cells' => $cells];
    }

    private function placementBlueprintCellKey(array $cell): string
    {
        return implode("\x1F", [
            (string) ($cell['skill'] ?? ''),
            strtoupper((string) ($cell['cefr_code'] ?? '')),
            (string) ($cell['task_type'] ?? ''),
            (string) ($cell['question_type'] ?? ''),
            (string) ($cell['stimulus_policy'] ?? ''),
        ]);
    }

    /** @param Collection<int, Question> $questions */
    private function assertPublishableBlueprint(PlacementTestRevision $revision, Collection $questions): void
    {
        $blueprint = $revision->blueprint_snapshot;
        $skills = $blueprint['skills'] ?? [];
        if (! is_array($skills) || array_diff(Question::ASSESSMENT_SKILLS, array_keys($skills)) !== [] || array_diff(array_keys($skills), Question::ASSESSMENT_SKILLS) !== []) {
            throw ValidationException::withMessages([
                'blueprint' => ['Blueprint must configure exactly the four supported assessment domains.'],
            ]);
        }

        foreach (Question::ASSESSMENT_SKILLS as $skill) {
            $config = $skills[$skill] ?? null;
            $minimum = is_array($config) ? filter_var($config['min_questions'] ?? null, FILTER_VALIDATE_INT) : false;
            if (! is_array($config) || ($config['required'] ?? null) !== true || $minimum === false || $minimum < 1) {
                throw ValidationException::withMessages(['blueprint' => ["The {$skill} domain must be required and have a positive minimum question count."]]);
            }
        }

        $counts = [];
        $version = (int) ($blueprint['version'] ?? 1);
        $expectedCells = [];
        $actualCells = [];
        if ($version === 2) {
            if (! is_array($blueprint['cells'] ?? null) || ($blueprint['cells'] ?? []) === []) {
                throw ValidationException::withMessages(['blueprint.cells' => ['Blueprint v2 needs at least one finalized distribution cell before approval or publication.']]);
            }
            foreach ($blueprint['cells'] ?? [] as $cell) {
                $expectedCells[$this->placementBlueprintCellKey($cell)] = (int) $cell['target_count'];
            }
        }
        $revisionQuestions = collect($revision->questions_snapshot ?? [])->keyBy(fn (array $question): int => (int) ($question['id'] ?? 0));
        $revisionStimuli = collect($revision->stimuli_snapshot ?? [])->keyBy(fn (array $stimulus): int => (int) ($stimulus['id'] ?? 0));
        foreach ($questions as $question) {
            $skill = (string) $question->assessment_skill;
            $targetLevel = $question->target_cefr_level_template_id === null
                ? null
                : LevelTemplate::query()->whereKey($question->target_cefr_level_template_id)->where('is_active', true)->first();
            if ($targetLevel === null) {
                throw ValidationException::withMessages([
                    'questions' => ["Question {$question->id} must target an active CEFR level before the revision can be approved or published."],
                ]);
            }
            $counts[$skill] = ($counts[$skill] ?? 0) + 1;
            if ($version === 2) {
                $questionSnapshot = $revisionQuestions->get((int) $question->id);
                $stimulusId = $questionSnapshot['placement_stimulus_id'] ?? null;
                $stimulusSnapshot = $stimulusId === null ? null : $revisionStimuli->get((int) $stimulusId);
                $actualCell = [
                    'skill' => $skill,
                    'cefr_code' => strtoupper((string) $targetLevel->code),
                    'task_type' => (string) ($question->placement_task_type ?? ''),
                    'question_type' => (string) $question->question_type,
                    'stimulus_policy' => $stimulusId === null ? 'none' : (string) ($stimulusSnapshot['kind'] ?? 'missing'),
                ];
                $cellKey = $this->placementBlueprintCellKey($actualCell);
                if (! isset($expectedCells[$cellKey])) {
                    throw ValidationException::withMessages(['blueprint.cells' => ["Question {$question->id} does not match any declared Blueprint v2 cell (skill, CEFR, task, response type and stimulus policy)."]]);
                }
                $actualCells[$cellKey] = ($actualCells[$cellKey] ?? 0) + 1;
            }
            $this->assertQuestionStimulusReady(
                $question,
                $revision,
                $revisionQuestions->get((int) $question->id),
                $revisionStimuli
            );
        }

        foreach ($skills as $skill => $config) {
            $minimum = (int) $config['min_questions'];
            if (($counts[$skill] ?? 0) < $minimum) {
                throw ValidationException::withMessages([
                    'blueprint' => ["Placement test requires at least {$minimum} {$skill} question(s) before publication."],
                ]);
            }
        }
        foreach (Question::ASSESSMENT_SKILLS as $skill) {
            if (($counts[$skill] ?? 0) < 1) {
                throw ValidationException::withMessages(['blueprint' => ["At least one {$skill} question is required before publication."]]);
            }
        }
        if ($version === 2) {
            foreach ($expectedCells as $cellKey => $targetCount) {
                $actualCount = (int) ($actualCells[$cellKey] ?? 0);
                if ($actualCount !== $targetCount) {
                    throw ValidationException::withMessages(['blueprint.cells' => ["Blueprint cell target is {$targetCount}, but {$actualCount} matching question(s) were found."]]);
                }
            }
            if (array_sum($expectedCells) !== $questions->count()) {
                throw ValidationException::withMessages(['blueprint.cells' => ['Blueprint v2 target counts must equal the complete number of questions in the test.']]);
            }
        }
    }

    /** @param array<string, mixed>|null $questionSnapshot
     * @param  Collection<int, array<string, mixed>>  $revisionStimuli
     */
    private function assertQuestionStimulusReady(
        Question $question,
        PlacementTestRevision $revision,
        ?array $questionSnapshot,
        Collection $revisionStimuli
    ): void {
        $stimulusId = $question->placement_stimulus_id === null ? null : (int) $question->placement_stimulus_id;
        $snapshotStimulusId = isset($questionSnapshot['placement_stimulus_id'])
            ? (int) $questionSnapshot['placement_stimulus_id']
            : null;
        if ($questionSnapshot === null || $stimulusId !== $snapshotStimulusId) {
            throw ValidationException::withMessages(['questions' => ['Question stimulus references must match the assessment revision snapshot.']]);
        }

        if (in_array($question->assessment_skill, ['grammar', 'vocabulary'], true)) {
            if ($stimulusId !== null) {
                throw ValidationException::withMessages(['questions' => ['Grammar and Vocabulary questions cannot reference Reading or Listening stimuli.']]);
            }

            return;
        }

        $expectedKind = match ($question->assessment_skill) {
            'reading' => PlacementStimulus::READING,
            'listening' => PlacementStimulus::LISTENING,
            default => null,
        };
        if ($expectedKind === null || $stimulusId === null) {
            throw ValidationException::withMessages(['questions' => ["Every {$question->assessment_skill} question must reference a matching stimulus."]]);
        }

        $stimulus = $question->placementStimulus;
        $snapshot = $revisionStimuli->get($stimulusId);
        if ($stimulus === null || $snapshot === null
            || (int) $stimulus->center_id !== (int) $revision->center_id
            || (int) $stimulus->exercise_id !== (int) $question->exercise_id
            || $stimulus->kind !== $expectedKind
            || ($snapshot['kind'] ?? null) !== $expectedKind) {
            throw ValidationException::withMessages(['questions' => ['Every Reading and Listening question must reference a valid stimulus of its matching type in this test.']]);
        }

        if ($expectedKind === PlacementStimulus::READING) {
            if ($stimulus->reading_content !== ($snapshot['reading_content'] ?? null)
                || ! $this->hasValidReadingBlocks($snapshot['reading_content'] ?? null)) {
                throw ValidationException::withMessages(['questions' => ['Every Reading question must reference a passage with non-empty valid content blocks in this revision.']]);
            }

            return;
        }

        $asset = $stimulus->mediaAsset;
        $mediaSnapshot = $snapshot['media'] ?? null;
        $allowedDisks = config('learning.media.allowed_disks', []);
        if ($asset === null || ! is_array($mediaSnapshot)
            || $asset->status !== PlacementMediaAsset::STATUS_ACTIVE
            || (int) $asset->center_id !== (int) $revision->center_id
            || (int) $asset->exercise_id !== (int) $question->exercise_id
            || (int) ($mediaSnapshot['id'] ?? 0) !== (int) $asset->id
            || ($mediaSnapshot['storage_disk'] ?? null) !== $asset->storage_disk
            || ($mediaSnapshot['storage_key'] ?? null) !== $asset->storage_key
            || ($mediaSnapshot['checksum_sha256'] ?? null) !== $asset->checksum_sha256
            || ! is_array($allowedDisks)
            || ! in_array($asset->storage_disk, ['private', 's3'], true)
            || ! in_array($asset->storage_disk, $allowedDisks, true)
            || ! $this->privateAudioExists($asset->storage_disk, $asset->storage_key)) {
            throw ValidationException::withMessages(['questions' => ['Every Listening question must reference active audio on an available allowed private disk in this revision.']]);
        }
    }

    private function hasValidReadingBlocks(mixed $content): bool
    {
        $blocks = is_array($content) ? ($content['blocks'] ?? null) : null;
        if (! is_array($blocks) || $blocks === []) {
            return false;
        }

        foreach ($blocks as $block) {
            if (! is_array($block)) {
                return false;
            }
            if (in_array($block['type'] ?? null, ['paragraph', 'heading'], true)) {
                $text = $block['text'] ?? null;
                if (! is_string($text) || trim($text) === '' || strip_tags($text) !== $text) {
                    return false;
                }

                continue;
            }
            if (($block['type'] ?? null) !== 'list' || ! is_array($block['items'] ?? null) || $block['items'] === []) {
                return false;
            }
            foreach ($block['items'] as $item) {
                if (! is_string($item) || trim($item) === '' || strip_tags($item) !== $item) {
                    return false;
                }
            }
        }

        return true;
    }

    private function privateAudioExists(string $diskName, string $storageKey): bool
    {
        try {
            return Storage::disk($diskName)->exists($storageKey);
        } catch (\Throwable) {
            return false;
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
     * @return array{bands: array<int, array{min_score: float, max_score: float, level_template_id: int}>, skill_weights: array<string, float>}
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
            $levelId = filter_var($band['level_template_id'] ?? null, FILTER_VALIDATE_INT);
            if ($min === false || $max === false || $levelId === false || $min < 0 || $max > 100 || $min > $max) {
                throw ValidationException::withMessages(["scoring_rules.bands.{$index}" => ['Score band range is invalid.']]);
            }
            if (! LevelTemplate::query()->whereKey($levelId)->where('is_active', true)->exists()) {
                throw ValidationException::withMessages(["scoring_rules.bands.{$index}.level_template_id" => ['Level must be an active global CEFR template.']]);
            }
            $normalized[] = [
                'min_score' => round((float) $min, 2),
                'max_score' => round((float) $max, 2),
                'level_template_id' => (int) $levelId,
            ];
        }

        usort($normalized, fn (array $left, array $right): int => $left['min_score'] <=> $right['min_score']);
        $levelOrder = LevelTemplate::query()
            ->whereIn('id', array_column($normalized, 'level_template_id'))
            ->get(['id', 'sort_order'])
            ->keyBy('id');

        for ($index = 0, $count = count($normalized); $index < $count; $index++) {
            $band = $normalized[$index];
            $template = $levelOrder->get($band['level_template_id']);
            if ($template === null) {
                throw ValidationException::withMessages(["scoring_rules.bands.{$index}.level_template_id" => ['Level must be an active global CEFR template.']]);
            }
            if ($index > 0) {
                $previous = $normalized[$index - 1];
                if ($band['min_score'] <= $previous['max_score']) {
                    throw ValidationException::withMessages(['scoring_rules.bands' => ['Score bands must not overlap.']]);
                }
                $previousTemplate = $levelOrder->get($previous['level_template_id']);
                if ($previousTemplate === null || (int) $template->sort_order <= (int) $previousTemplate->sort_order) {
                    throw ValidationException::withMessages(['scoring_rules.bands' => ['CEFR levels must increase strictly as score bands increase.']]);
                }
            }
        }

        return [
            'bands' => $normalized,
            'skill_weights' => array_fill_keys(Question::ASSESSMENT_SKILLS, 25.0),
        ];
    }
    /** @return array<string, array{score: float, max_score: float, percentage: float|null, weight_percentage: float}> */
    private function skillScores(ExerciseAttempt $attempt): array
    {
        $scores = [];
        foreach (Question::ASSESSMENT_SKILLS as $skill) {
            $scores[$skill] = ['score_minor' => 0, 'max_minor' => 0];
        }

        foreach ($attempt->answers as $answer) {
            $skill = $answer->assessment_skill_snapshot;
            if (! in_array($skill, Question::ASSESSMENT_SKILLS, true)) {
                continue;
            }
            $scores[$skill]['score_minor'] += (int) round((float) $answer->points_awarded * 100);
            $scores[$skill]['max_minor'] += (int) round((float) $answer->points_possible * 100);
        }

        $result = [];
        foreach ($scores as $skill => $scoresForSkill) {
            $maxMinor = $scoresForSkill['max_minor'];
            $result[$skill] = [
                'score' => round($scoresForSkill['score_minor'] / 100, 2),
                'max_score' => round($maxMinor / 100, 2),
                'percentage' => $maxMinor > 0 ? round($scoresForSkill['score_minor'] * 100 / $maxMinor, 2) : null,
                'weight_percentage' => 25.0,
            ];
        }

        return $result;
    }

    /** @param array<string, array{percentage: float|null}> $skillScores
     * @param array<string, mixed> $rules
     */
    private function weightedOverallPercentage(array $skillScores, array $rules): ?float
    {
        $weights = $rules['skill_weights'] ?? array_fill_keys(Question::ASSESSMENT_SKILLS, 25.0);
        $weightedScore = 0.0;
        $totalWeight = 0.0;

        foreach (Question::ASSESSMENT_SKILLS as $skill) {
            $weight = (float) ($weights[$skill] ?? 0);
            $score = $skillScores[$skill]['percentage'] ?? null;
            if ($weight <= 0 || $score === null) {
                return null;
            }
            $weightedScore += max(0.0, min(100.0, (float) $score)) * $weight;
            $totalWeight += $weight;
        }

        return $totalWeight > 0 ? round($weightedScore / $totalWeight, 2) : null;
    }

    private function recommendedLevelId(array $rules, float $percentage): ?int
    {
        foreach ($rules['bands'] ?? [] as $band) {
            if ($percentage >= $band['min_score'] && $percentage <= $band['max_score']) {
                return (int) $band['level_template_id'];
            }
        }

        return null;
    }

    private function createDraftRevision(PlacementTest $test, Exercise $exercise, User $actor): PlacementTestRevision
    {
        $questions = $exercise->questions()->with(['options', 'targetCefrLevelTemplate', 'placementStimulus'])->orderBy('sort_order')->orderBy('id')->get();
        $referencedStimulusIds = $questions->pluck('placement_stimulus_id')->filter()->map(fn ($id): int => (int) $id)->unique()->values();
        $stimuli = PlacementStimulus::query()->forCenter((int) $test->center_id)
            ->where('exercise_id', $exercise->id)->whereIn('id', $referencedStimulusIds)
            ->with('mediaAsset')->orderBy('id')->get();
        $stimuliSnapshot = $stimuli->map(fn (PlacementStimulus $stimulus): array => [
            'id' => (int) $stimulus->id,
            'kind' => $stimulus->kind,
            'title' => $stimulus->title,
            'reading_content' => $stimulus->reading_content,
            'transcript' => $stimulus->transcript,
            'source_url' => $stimulus->source_url,
            'attribution' => $stimulus->attribution,
            'content_license' => $stimulus->content_license,
            'media' => $stimulus->mediaAsset ? [
                'id' => (int) $stimulus->mediaAsset->id,
                'storage_disk' => $stimulus->mediaAsset->storage_disk,
                'storage_key' => $stimulus->mediaAsset->storage_key,
                'mime_type' => $stimulus->mediaAsset->mime_type,
                'size_bytes' => (int) $stimulus->mediaAsset->size_bytes,
                'checksum_sha256' => $stimulus->mediaAsset->checksum_sha256,
            ] : null,
        ])->values()->all();
        $sourceRevisionIds = $questions->pluck('source_placement_item_bank_revision_id')
            ->filter()->map(fn ($id): int => (int) $id)->unique()->values();
        $sourceAuthors = $sourceRevisionIds->isEmpty()
            ? collect()
            : PlacementItemBankRevision::query()->forCenter((int) $test->center_id)
                ->whereIn('id', $sourceRevisionIds)->pluck('created_by_user_id', 'id');
        $testCreatorId = (int) $test->created_by_user_id;
        $snapshot = $questions->map(function (Question $question) use ($sourceAuthors, $testCreatorId): array {
            $sourceRevisionId = $question->source_placement_item_bank_revision_id === null
                ? null : (int) $question->source_placement_item_bank_revision_id;
            $itemAuthorId = $sourceRevisionId === null ? null : $sourceAuthors->get($sourceRevisionId);

            return [
                'id' => (int) $question->id,
                'question_type' => $question->question_type,
                'assessment_skill' => $question->assessment_skill,
                'placement_task_type' => $question->placement_task_type,
                'target_cefr_level_template_id' => $question->target_cefr_level_template_id,
                'target_cefr_code' => $question->targetCefrLevelTemplate?->code,
                'prompt' => $question->prompt,
                'explanation' => $question->explanation,
                'answer_config' => $question->answer_config,
                'points' => $question->points,
                'sort_order' => $question->sort_order,
                'placement_stimulus_id' => $question->placement_stimulus_id === null ? null : (int) $question->placement_stimulus_id,
                'source_placement_item_bank_revision_id' => $sourceRevisionId,
                'item_author_user_id' => (int) ($itemAuthorId ?? $testCreatorId),
                'options' => $question->options->map(fn ($option): array => [
                    'id' => (int) $option->id, 'option_text' => $option->option_text,
                    'is_correct' => (bool) $option->is_correct, 'sort_order' => (int) $option->sort_order,
                ])->values()->all(),
            ];
        })->values()->all();
        $version = (int) $test->revisions()->max('version_number') + 1;
        $scoringRules = $this->scoringRulesForCurrentDefinition($test);
        if ($test->scoring_rules_snapshot !== $scoringRules) {
            // This is the mutable current definition. Attempt and result snapshots
            // remain untouched and continue to represent the original scoring.
            $test->update(['scoring_rules_snapshot' => $scoringRules]);
        }
        $revision = $test->revisions()->create([
            'center_id' => $test->center_id, 'version_number' => $version, 'status' => PlacementTestRevision::DRAFT,
            'created_by_user_id' => $actor->id,
            'title' => $test->title, 'instructions' => $exercise->instructions, 'max_attempts' => $test->max_attempts,
            'time_limit_minutes' => $test->time_limit_minutes ?? 60,
            'availability_mode' => $test->availability_mode ?? 'always',
            'availability_date' => $test->availability_date,
            'availability_start_date' => $test->availability_start_date,
            'availability_end_date' => $test->availability_end_date,
            'availability_starts_at' => $test->availability_starts_at,
            'availability_duration_minutes' => $test->availability_duration_minutes,
            'scoring_version' => $test->scoring_version, 'scoring_rules_snapshot' => $scoringRules,
            'blueprint_version' => $test->blueprint_version, 'blueprint_snapshot' => $test->blueprint_snapshot ?? ['skills' => []],
            'questions_snapshot' => $snapshot,
            'stimuli_snapshot' => $stimuliSnapshot,
        ]);
        $test->update(['draft_revision_id' => $revision->id]);

        return $revision;
    }

    /** Normalize administrator wall-clock input using the owning center timezone before UTC persistence. */
    private function normalizeAvailabilityInput(array $data, Center $center): array
    {
        if (array_key_exists('availability_starts_at', $data) && filled($data['availability_starts_at'])) {
            $data['availability_starts_at'] = Carbon::parse(
                (string) $data['availability_starts_at'],
                $center->timezone ?: 'UTC'
            )->utc();
        }

        return $data;
    }

    /** Convert legacy current-definition level_id bands only when every mapping is unambiguous. */
    private function scoringRulesForCurrentDefinition(PlacementTest $test): array
    {
        $rules = $test->scoring_rules_snapshot ?? [];
        $bands = $rules['bands'] ?? null;
        if (! is_array($bands)) {
            throw ValidationException::withMessages(['scoring_rules' => ['Reconfigure the current scoring bands before creating a revision.']]);
        }

        $legacy = collect($bands)->contains(fn (mixed $band): bool => is_array($band) && ! array_key_exists('level_template_id', $band) && array_key_exists('level_id', $band));
        if (! $legacy) {
            return $this->validateScoringRules(Center::query()->findOrFail($test->center_id), (int) $test->language_id, $rules);
        }

        $mapped = [];
        foreach ($bands as $index => $band) {
            $centerLevelId = $band['level_id'] ?? null;
            $centerLevel = is_numeric($centerLevelId)
                ? Level::query()->where('center_id', $test->center_id)->whereKey((int) $centerLevelId)->first()
                : null;
            $templateId = $centerLevel?->level_template_id;
            if ($templateId === null || ! LevelTemplate::query()->whereKey($templateId)->where('is_active', true)->exists()) {
                throw ValidationException::withMessages([
                    "scoring_rules.bands.{$index}.level_id" => ['This legacy level cannot be safely mapped. Reconfigure the scoring bands explicitly before creating a revision.'],
                ]);
            }
            $mapped[] = [
                'min_score' => $band['min_score'] ?? null,
                'max_score' => $band['max_score'] ?? null,
                'level_template_id' => (int) $templateId,
            ];
        }

        return $this->validateScoringRules(Center::query()->findOrFail($test->center_id), (int) $test->language_id, ['bands' => $mapped]);
    }
}
