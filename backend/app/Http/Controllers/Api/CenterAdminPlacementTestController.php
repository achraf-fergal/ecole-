<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Models\LevelTemplate;
use App\Models\PlacementStimulus;
use App\Models\PlacementTest;
use App\Models\PlacementTestAssignment;
use App\Models\PlacementTestResult;
use App\Models\PlacementTestRevision;
use App\Models\Question;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\Learning\ExerciseAttemptService;
use App\Services\Learning\PlacementItemBankService;
use App\Services\Learning\PlacementTestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CenterAdminPlacementTestController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $center = $this->center($request);
        $tests = PlacementTest::query()->forCenter((int) $center->id)->with('language:id,center_id,code,name')
            ->withCount(['assignments', 'results'])->orderByDesc('updated_at')->orderByDesc('id')->get()
            ->map(fn (PlacementTest $test): array => $this->testPayload($test));

        return response()->json(['data' => $tests]);
    }

    public function levelTemplates(Request $request): JsonResponse
    {
        $this->center($request);

        return response()->json(['data' => LevelTemplate::query()->where('is_active', true)->orderBy('sort_order')->get(['id', 'code', 'name'])]);
    }

    public function store(Request $request, PlacementTestService $placements): JsonResponse
    {
        $center = $this->center($request);
        $data = $this->validateDefinition($request, $center, true);
        $test = $placements->create($center, $request->user(), $data);

        return response()->json(['data' => $this->testPayload($test)], 201);
    }

    public function show(Request $request, string $centerSlug, string $placementTest): JsonResponse
    {
        $center = $this->center($request);
        $test = $this->findTest($center, (int) $placementTest)->load('language:id,center_id,code,name', 'exercise.questions.options');

        return response()->json(['data' => $this->testPayload($test, true)]);
    }

    public function update(Request $request, string $centerSlug, string $placementTest, PlacementTestService $placements): JsonResponse
    {
        $center = $this->center($request);
        $test = $this->findTest($center, (int) $placementTest);
        $data = $this->validateDefinition($request, $center, false);
        $updated = $placements->update($center, $test, $data, $request->user());

        return response()->json(['data' => $this->testPayload($updated, true)]);
    }

    public function publish(Request $request, string $centerSlug, string $placementTest, PlacementTestService $placements): JsonResponse
    {
        $center = $this->center($request);
        $test = $placements->publish($center, $this->findTest($center, (int) $placementTest));

        return response()->json(['data' => $this->testPayload($test, true)]);
    }

    public function assignments(Request $request, string $centerSlug, string $placementTest): JsonResponse
    {
        $center = $this->center($request);
        $test = $this->findTest($center, (int) $placementTest);
        $timezone = $center->timezone ?: 'UTC';
        $test->loadMissing('language', 'publishedRevision');
        $assignments = PlacementTestAssignment::query()->forCenter((int) $center->id)
            ->where('placement_test_id', $test->id)
            ->with([
                'studentProfile.user',
                'sourceEnrollment',
                'placementTest.language',
                'revision',
                'latestAttempt:id,placement_test_assignment_id,attempt_number,status,started_at,submitted_at,deadline_at',
            ])
            ->withCount(['results', 'attempts as attempts_used_count'])
            ->orderByDesc('assigned_at')->orderByDesc('id')->get()
            ->map(fn (PlacementTestAssignment $assignment): array => $this->assignmentPayload($assignment, $timezone));

        return response()->json([
            'data' => $assignments,
            'meta' => [
                'center_timezone' => $timezone,
                'test_policy' => $this->assignmentTestPolicyPayload($test, $timezone),
            ],
        ]);
    }

    public function assign(Request $request, string $centerSlug, string $placementTest, PlacementTestService $placements): JsonResponse
    {
        $center = $this->center($request);
        $policyKeys = ['max_attempts', 'access_starts_at', 'access_ends_at'];
        $providedPolicyKeys = array_filter($policyKeys, fn (string $key): bool => $request->exists($key));
        if ($providedPolicyKeys !== [] && count($providedPolicyKeys) !== count($policyKeys)) {
            throw ValidationException::withMessages([
                'access_policy' => ['Maximum attempts, access start and access end must be supplied together.'],
            ]);
        }
        $data = $request->validate([
            'student_profile_id' => ['required', 'integer', 'min:1'],
            'source_enrollment_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'max_attempts' => ['sometimes', 'required', 'integer', 'min:1', 'max:20'],
            'access_starts_at' => ['sometimes', 'required', 'date_format:Y-m-d\\TH:i'],
            'access_ends_at' => ['sometimes', 'required', 'date_format:Y-m-d\\TH:i', 'after:access_starts_at'],
        ]);
        $test = $this->findTest($center, (int) $placementTest);
        $student = StudentProfile::query()->forCenter((int) $center->id)->whereKey($data['student_profile_id'])->firstOrFail();
        $accessPolicy = array_key_exists('max_attempts', $data) ? array_intersect_key($data, array_flip($policyKeys)) : null;
        $assignment = $placements->assign($center, $test, $student, $request->user(), $data['source_enrollment_id'] ?? null, $accessPolicy);

        $assignment->load('studentProfile.user', 'sourceEnrollment', 'placementTest.language', 'revision', 'latestAttempt')
            ->loadCount(['results', 'attempts as attempts_used_count']);

        return response()->json(['data' => $this->assignmentPayload($assignment, $center->timezone ?: 'UTC')], 201);
    }

    public function bulkAssign(Request $request, string $centerSlug, string $placementTest, PlacementTestService $placements): JsonResponse
    {
        $center = $this->center($request);
        $data = $request->validate([
            'student_profile_ids' => ['required', 'array', 'min:1', 'max:100'],
            'student_profile_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'max_attempts' => ['required', 'integer', 'min:1', 'max:20'],
            'access_starts_at' => ['required', 'date_format:Y-m-d\\TH:i'],
            'access_ends_at' => ['required', 'date_format:Y-m-d\\TH:i', 'after:access_starts_at'],
        ]);
        $test = $this->findTest($center, (int) $placementTest);
        $entries = $placements->assignMany(
            $center,
            $test,
            array_map('intval', $data['student_profile_ids']),
            $request->user(),
            array_intersect_key($data, array_flip(['max_attempts', 'access_starts_at', 'access_ends_at']))
        );

        $createdCount = collect($entries)->where('created', true)->count();
        $assignments = collect($entries)->map(function (array $entry) use ($center): array {
            /** @var PlacementTestAssignment $assignment */
            $assignment = $entry['assignment'];
            $assignment->load('studentProfile.user', 'sourceEnrollment', 'placementTest.language', 'revision', 'latestAttempt')
                ->loadCount(['results', 'attempts as attempts_used_count']);

            return $this->assignmentPayload($assignment, $center->timezone ?: 'UTC');
        })->values();

        return response()->json([
            'data' => [
                'assignments' => $assignments,
                'created_count' => $createdCount,
                'already_assigned_count' => count($entries) - $createdCount,
            ],
        ]);
    }

    public function updateAssignment(Request $request, string $centerSlug, string $placementTest, string $assignment, PlacementTestService $placements): JsonResponse
    {
        $center = $this->center($request);
        $test = $this->findTest($center, (int) $placementTest);
        $data = $request->validate([
            'max_attempts' => ['required', 'integer', 'min:1', 'max:20'],
            'access_starts_at' => ['required', 'date_format:Y-m-d\\TH:i'],
            'access_ends_at' => ['required', 'date_format:Y-m-d\\TH:i', 'after:access_starts_at'],
        ]);
        $record = PlacementTestAssignment::query()->forCenter((int) $center->id)
            ->where('placement_test_id', $test->id)
            ->whereKey((int) $assignment)
            ->firstOrFail();
        $updated = $placements->updateAssignmentAccess($center, $test, $record, $data);
        $updated->load('studentProfile.user', 'sourceEnrollment', 'placementTest.language', 'revision', 'latestAttempt')
            ->loadCount(['results', 'attempts as attempts_used_count']);

        return response()->json(['data' => $this->assignmentPayload($updated, $center->timezone ?: 'UTC')]);
    }

    public function revokeAssignment(Request $request, string $centerSlug, string $placementTest, string $assignment, PlacementTestService $placements): JsonResponse
    {
        $center = $this->center($request);
        $test = $this->findTest($center, (int) $placementTest);
        $record = PlacementTestAssignment::query()->forCenter((int) $center->id)
            ->where('placement_test_id', $test->id)
            ->whereKey((int) $assignment)
            ->firstOrFail();
        $revoked = $placements->revokeAssignment($center, $test, $record, $request->user());
        $revoked->load('studentProfile.user', 'sourceEnrollment', 'placementTest.language', 'revision', 'latestAttempt')
            ->loadCount(['results', 'attempts as attempts_used_count']);

        return response()->json(['data' => $this->assignmentPayload($revoked, $center->timezone ?: 'UTC')]);
    }

    public function results(Request $request, string $centerSlug, string $placementTest, ExerciseAttemptService $attempts): JsonResponse
    {
        $center = $this->center($request);
        $test = $this->findTest($center, (int) $placementTest);
        $results = PlacementTestResult::query()->forCenter((int) $center->id)->where('placement_test_id', $test->id)
            ->with(['studentProfile.user', 'recommendedCefrLevel', 'confirmedCefrLevel', 'recommendedLevel.template', 'confirmedLevel.template', 'recommendedCenterLevel', 'confirmedCenterLevel', 'exerciseAttempt.answers'])
            ->orderByDesc('created_at')->orderByDesc('id')->get()
            ->map(fn (PlacementTestResult $result): array => $this->resultPayload($result, $attempts));

        return response()->json(['data' => $results]);
    }

    public function review(Request $request, string $centerSlug, string $placementTest, string $result, PlacementTestService $placements, ExerciseAttemptService $attempts): JsonResponse
    {
        $center = $this->center($request);
        $test = $this->findTest($center, (int) $placementTest);
        $record = PlacementTestResult::query()->forCenter((int) $center->id)->where('placement_test_id', $test->id)->whereKey((int) $result)->firstOrFail();
        $data = $request->validate([
            'confirmed_cefr_level_template_id' => ['required', 'integer', 'exists:level_templates,id'],
            'confirmed_center_level_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'review_note' => ['nullable', 'string', 'max:5000'],
        ]);
        $reviewed = $placements->review($center, $record, (int) $data['confirmed_cefr_level_template_id'], $request->user(), $data['review_note'] ?? null,
            isset($data['confirmed_center_level_id']) ? (int) $data['confirmed_center_level_id'] : null);

        return response()->json(['data' => $this->resultPayload($reviewed, $attempts)]);
    }

    public function approveRevision(Request $request, string $centerSlug, string $placementTest, string $revision, PlacementTestService $placements): JsonResponse
    {
        $center = $this->center($request);
        $approved = $placements->approveRevision($center, $this->findTest($center, (int) $placementTest), (int) $revision, $request->user());

        return response()->json(['data' => ['id' => $approved->id, 'version_number' => $approved->version_number, 'approved_at' => $approved->approved_at?->toIso8601String(), 'approved_by_user_id' => $approved->approved_by_user_id]]);
    }

    public function studentAssignments(Request $request): JsonResponse
    {
        [$center, $user, $student] = $this->studentContext($request);
        $assignments = PlacementTestAssignment::query()->forCenter((int) $center->id)
            ->where('student_profile_id', $student->id)->with('placementTest.language')
            ->withCount('results')->orderByDesc('assigned_at')->get()
            ->map(fn (PlacementTestAssignment $assignment): array => $this->assignmentPayload($assignment));

        return response()->json(['data' => $assignments]);
    }

    public function studentAssignment(Request $request, string $centerSlug, string $assignment): JsonResponse
    {
        [$center, $user, $student] = $this->studentContext($request);
        $record = PlacementTestAssignment::query()->forCenter((int) $center->id)->where('student_profile_id', $student->id)
            ->whereKey((int) $assignment)->with('placementTest.language', 'placementTest.exercise.questions.options', 'revision')->firstOrFail();
        $latestResult = PlacementTestResult::query()->forCenter((int) $center->id)
            ->where('placement_test_assignment_id', $record->id)
            ->with(['exerciseAttempt:id,submitted_at', 'confirmedCefrLevel:id,code,name', 'confirmedLevel.template', 'confirmedCenterLevel:id,code,name'])
            ->latest('id')->first();

        $activeAttempt = ExerciseAttempt::query()->forCenter((int) $center->id)
            ->where('placement_test_assignment_id', $record->id)
            ->where('status', ExerciseAttempt::STATUS_IN_PROGRESS)
            ->first();

        return response()->json([
            'data' => $this->assignmentPayload($record),
            'test' => $this->testPayload($record->placementTest, $record->revision !== null, false, false, $record->revision, false),
            'active_attempt' => $activeAttempt ? [
                'id' => $activeAttempt->id,
                'started_at' => $activeAttempt->started_at?->toIso8601String(),
                'deadline_at' => $activeAttempt->deadline_at?->toIso8601String(),
            ] : null,
            'latest_result' => $latestResult ? $this->studentResultSummary($latestResult) : null,
        ]);
    }

    public function startAttempt(Request $request, string $centerSlug, string $assignment, PlacementTestService $placements, ExerciseAttemptService $attempts): JsonResponse
    {
        [$center, $user] = $this->studentContext($request);
        $record = $this->studentAssignmentRecord($center, $user, (int) $assignment);
        $attempt = $placements->start($user, $center, $record);

        return response()->json(['data' => $this->studentAttemptPayload($attempt, $attempts, $center)], $attempt->wasRecentlyCreated ? 201 : 200);
    }

    public function studentAttempts(Request $request, string $centerSlug, string $assignment, ExerciseAttemptService $attempts): JsonResponse
    {
        [$center, $user] = $this->studentContext($request);
        $record = $this->studentAssignmentRecord($center, $user, (int) $assignment);
        $history = ExerciseAttempt::query()->forCenter((int) $center->id)
            ->where('placement_test_assignment_id', $record->id)->with('answers')
            ->orderByDesc('attempt_number')->get()
            ->map(fn (ExerciseAttempt $attempt): array => $attempts->formatAttemptPayload($attempt));

        return response()->json(['data' => $history]);
    }

    public function studentAttempt(Request $request, string $centerSlug, string $assignment, string $attempt, PlacementTestService $placements, ExerciseAttemptService $attempts): JsonResponse
    {
        [$center, $user] = $this->studentContext($request);
        $record = $this->studentAssignmentRecord($center, $user, (int) $assignment);
        $owned = $placements->ownedAttempt($user, $center, $record, (int) $attempt);

        return response()->json(['data' => $this->studentAttemptPayload($owned, $attempts, $center)]);
    }

    public function saveAnswers(Request $request, string $centerSlug, string $assignment, string $attempt, PlacementTestService $placements, ExerciseAttemptService $attempts): JsonResponse
    {
        [$center, $user] = $this->studentContext($request);
        $record = $this->studentAssignmentRecord($center, $user, (int) $assignment);
        $validated = $this->validateAnswers($request, true);
        $saved = $placements->saveAnswers($user, $center, $record, (int) $attempt, $validated['answers']);

        return response()->json(['data' => $this->studentAttemptPayload($saved, $attempts, $center)]);
    }

    public function submitAttempt(Request $request, string $centerSlug, string $assignment, string $attempt, PlacementTestService $placements, ExerciseAttemptService $attempts): JsonResponse
    {
        [$center, $user] = $this->studentContext($request);
        $record = $this->studentAssignmentRecord($center, $user, (int) $assignment);
        $validated = $this->validateAnswers($request, false);
        $answersWereProvided = array_key_exists('answers', $validated);
        $result = $placements->submit($user, $center, $record, (int) $attempt, $validated['answers'] ?? [], $answersWereProvided);
        $result->load(['recommendedLevel', 'confirmedLevel', 'exerciseAttempt.answers']);

        return response()->json([
            'data' => $this->studentResultSummary($result),
            'attempt' => $this->studentAttemptPayload($result->exerciseAttempt, $attempts, $center),
            'notice' => 'This placement result is a recommendation, not an official CEFR certificate.',
        ]);
    }

    private function center(Request $request): Center
    {
        $center = $request->attributes->get('current_center');
        abort_unless($center instanceof Center, 404, 'Center not found.');

        return $center;
    }

    private function findTest(Center $center, int $id): PlacementTest
    {
        return PlacementTest::query()->forCenter((int) $center->id)->whereKey($id)->firstOrFail();
    }

    /** @return array{0: Center, 1: User, 2: StudentProfile} */
    private function studentContext(Request $request): array
    {
        $center = $this->center($request);
        $user = $request->user();
        abort_unless($user instanceof User && $user->isActive() && $center->isActive(), 403, 'User or center is inactive.');
        abort_unless($user->hasRoleInCenter($center, 'student'), 403, 'Student role required in this center.');
        $student = StudentProfile::query()->forCenter((int) $center->id)->where('user_id', $user->id)
            ->where('status', StudentProfile::STATUS_ACTIVE)->firstOrFail();

        return [$center, $user, $student];
    }

    private function studentAssignmentRecord(Center $center, User $user, int $id): PlacementTestAssignment
    {
        $student = StudentProfile::query()->forCenter((int) $center->id)->where('user_id', $user->id)
            ->where('status', StudentProfile::STATUS_ACTIVE)->firstOrFail();

        $assignment = PlacementTestAssignment::query()->forCenter((int) $center->id)->where('student_profile_id', $student->id)
            ->whereKey($id)->with('studentProfile')->firstOrFail();

        if ($assignment->revoked_at !== null) {
            $hasActiveAttempt = ExerciseAttempt::query()->forCenter((int) $center->id)
                ->where('placement_test_assignment_id', $assignment->id)
                ->where('status', ExerciseAttempt::STATUS_IN_PROGRESS)
                ->exists();
            abort_unless($hasActiveAttempt, 403, 'Access to this placement test has been revoked.');
        }

        return $assignment;
    }

    /** @return array<string, mixed> */
    private function validateDefinition(Request $request, Center $center, bool $create): array
    {
        $rules = [
            'language_id' => [$create ? 'required' : 'sometimes', 'integer', Rule::exists('languages', 'id')->where(fn ($query) => $query->where('center_id', $center->id)->where('is_active', true))],
            'title' => [$create ? 'required' : 'sometimes', 'string', 'max:255'],
            'instructions' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'max_attempts' => [$create ? 'required' : 'sometimes', 'integer', 'min:1', 'max:20'],
            'time_limit_minutes' => ['sometimes', 'integer', 'min:1', 'max:1440'],
            'availability_mode' => ['sometimes', 'string', Rule::in(['always', 'single_date', 'date_range', 'duration'])],
            'availability_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'availability_start_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'availability_end_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'availability_starts_at' => ['sometimes', 'nullable', 'date'],
            'availability_duration_minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:43200'],
            'scoring_rules' => [$create ? 'required' : 'sometimes', 'array:bands'],
            'scoring_rules.bands' => [$create ? 'required' : 'required_with:scoring_rules', 'array', 'min:1', 'max:100'],
            'scoring_rules.bands.*' => ['required', 'array:min_score,max_score,level_template_id'],
            'scoring_rules.bands.*.min_score' => ['required', 'numeric', 'min:0', 'max:100'],
            'scoring_rules.bands.*.max_score' => ['required', 'numeric', 'min:0', 'max:100'],
            'scoring_rules.bands.*.level_template_id' => ['required', 'integer', 'exists:level_templates,id'],
            'blueprint' => [$create ? 'required' : 'sometimes', 'array:version,skills,cells'],
            'blueprint.skills' => ['required_with:blueprint', 'array'],
            'blueprint.skills.*' => ['required', 'array:required,min_questions'],
            'blueprint.skills.*.required' => ['required', 'accepted'],
            'blueprint.skills.*.min_questions' => ['required', 'integer', 'min:1', 'max:100'],
            'blueprint.version' => ['sometimes', 'integer', Rule::in([1, 2])],
            'blueprint.cells' => ['sometimes', 'array', 'max:100'],
            'blueprint.cells.*' => ['required', 'array:skill,cefr_code,task_type,question_type,stimulus_policy,target_count'],
            'blueprint.cells.*.skill' => ['required', Rule::in(Question::ASSESSMENT_SKILLS)],
            'blueprint.cells.*.cefr_code' => ['required', 'string', 'max:16'],
            'blueprint.cells.*.task_type' => ['required', Rule::in(PlacementItemBankService::taskTypes())],
            'blueprint.cells.*.question_type' => ['required', Rule::in(Question::TYPES)],
            'blueprint.cells.*.stimulus_policy' => ['required', Rule::in(["none", PlacementStimulus::READING, PlacementStimulus::LISTENING])],
            'blueprint.cells.*.target_count' => ['required', 'integer', 'min:1', 'max:100'],
            'questions' => ['sometimes', 'array', 'max:100'],
            'questions.*' => ['required', 'array:id,prompt,question_type,assessment_skill,placement_task_type,target_cefr_level_template_id,placement_stimulus_id,answer_config,explanation,points,sort_order,options'],
            'questions.*.id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'questions.*.prompt' => ['required', 'string', 'max:10000'],
            'questions.*.question_type' => ['required', Rule::in(Question::TYPES)],
            'questions.*.assessment_skill' => ['required', Rule::in(Question::ASSESSMENT_SKILLS)],
            'questions.*.placement_task_type' => ['sometimes', 'nullable', Rule::in(PlacementItemBankService::taskTypes())],
            'questions.*.target_cefr_level_template_id' => ['sometimes', 'nullable', 'integer', 'exists:level_templates,id'],
            'questions.*.placement_stimulus_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'questions.*.answer_config' => ['sometimes', 'nullable', 'array:accepted_answers,normalization,blanks'],
            'questions.*.explanation' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'questions.*.points' => ['required', 'numeric', 'gt:0', 'max:99999999.99'],
            'questions.*.sort_order' => ['sometimes', 'integer', 'min:0'],
            'questions.*.options' => ['sometimes', 'array', 'max:100'],
            'questions.*.options.*' => ['required', 'array:id,option_text,is_correct,sort_order'],
            'questions.*.options.*.id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'questions.*.options.*.option_text' => ['required', 'string', 'max:2000'],
            'questions.*.options.*.is_correct' => ['sometimes', 'boolean'],
            'questions.*.options.*.sort_order' => ['sometimes', 'integer', 'min:0'],
        ];
        $validator = Validator::make($request->all(), $rules);
        $validator->after(function ($validator) use ($request): void {
            if ($request->exists('blueprint') && $request->input('blueprint') !== null) {
                $skills = $request->input('blueprint.skills');
                if (! is_array($skills) || array_diff(Question::ASSESSMENT_SKILLS, array_keys($skills)) !== []
                    || array_diff(array_keys($skills), Question::ASSESSMENT_SKILLS) !== []) {
                    $validator->errors()->add('blueprint.skills', 'Blueprint must contain exactly grammar, vocabulary, reading and listening.');
                }
            }

            $mode = $request->input('availability_mode', 'always');
            if ($mode === 'single_date' && ! $request->filled('availability_date')) {
                $validator->errors()->add('availability_date', 'Choose the date on which the exam is available.');
            }
            if ($mode === 'date_range') {
                if (! $request->filled('availability_start_date') || ! $request->filled('availability_end_date')) {
                    $validator->errors()->add('availability_start_date', 'Choose both the first and last available dates.');
                } elseif ($request->input('availability_end_date') < $request->input('availability_start_date')) {
                    $validator->errors()->add('availability_end_date', 'The last available date must be on or after the first date.');
                }
            }
            if ($mode === 'duration') {
                if (! $request->filled('availability_starts_at')) {
                    $validator->errors()->add('availability_starts_at', 'Choose when the availability window begins.');
                }
                if (! $request->filled('availability_duration_minutes')) {
                    $validator->errors()->add('availability_duration_minutes', 'Choose how long the exam remains available.');
                }
            }
        });
        $validated = $validator->validate();

        return $validated;
    }

    /** @return array{answers?: array<int, array<string, mixed>>} */
    private function validateAnswers(Request $request, bool $required): array
    {
        $unknown = array_diff(array_keys($request->all()), ['answers']);
        abort_unless($unknown === [], 422, 'Unexpected answer payload field.');

        return $request->validate([
            'answers' => [$required ? 'required' : 'sometimes', 'array'],
            'answers.*' => ['required', 'array:question_id,selected_option_id,selected_option_ids,text_answer,blank_answers'],
            'answers.*.question_id' => ['required', 'integer', 'min:1'],
            'answers.*.selected_option_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'answers.*.selected_option_ids' => ['sometimes', 'array', 'max:100'],
            'answers.*.selected_option_ids.*' => ['integer', 'min:1'],
            'answers.*.text_answer' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'answers.*.blank_answers' => ['sometimes', 'nullable', 'array'],
        ]);
    }

    /** @return array<string, mixed> */
    private function testPayload(
        PlacementTest $test,
        bool $includeQuestions = false,
        bool $includeKeys = true,
        bool $includeScoringRules = true,
        ?PlacementTestRevision $revisionOverride = null,
        bool $useDraftRevision = true
    ): array {
        $revision = $revisionOverride ?? ($useDraftRevision ? $test->draftRevision : null);
        $exercise = $test->relationLoaded('exercise') ? $test->exercise : null;
        $centerTimezone = $test->center()->value('timezone') ?: 'UTC';
        $availabilityMode = $revision ? $revision->availability_mode : ($test->availability_mode ?? 'always');
        $availabilityDate = $revision ? $revision->availability_date : $test->availability_date;
        $availabilityStartDate = $revision ? $revision->availability_start_date : $test->availability_start_date;
        $availabilityEndDate = $revision ? $revision->availability_end_date : $test->availability_end_date;
        $availabilityStartsAt = $revision ? $revision->availability_starts_at : $test->availability_starts_at;
        $availabilityDurationMinutes = $revision ? $revision->availability_duration_minutes : $test->availability_duration_minutes;
        $payload = [
            'id' => $test->id, 'center_id' => $test->center_id, 'language_id' => $test->language_id,
            'language' => $test->language ? ['id' => $test->language->id, 'code' => $test->language->code, 'name' => $test->language->name] : null,
            'exercise_id' => $test->exercise_id, 'title' => $revision?->title ?? $test->title,
            'status' => $revisionOverride ? PlacementTest::STATUS_PUBLISHED : $test->status,
            'max_attempts' => $revision?->max_attempts ?? $test->max_attempts,
            'time_limit_minutes' => $revision?->time_limit_minutes ?? $test->time_limit_minutes ?? 60,
            'availability_mode' => $availabilityMode,
            'availability_date' => $availabilityDate?->format('Y-m-d'),
            'availability_start_date' => $availabilityStartDate?->format('Y-m-d'),
            'availability_end_date' => $availabilityEndDate?->format('Y-m-d'),
            'availability_starts_at' => $availabilityStartsAt?->copy()->timezone($centerTimezone)->format('Y-m-d\\TH:i'),
            'availability_duration_minutes' => $availabilityDurationMinutes,
            'availability_timezone' => $centerTimezone,
            'availability_status' => $revision ? $revision->availabilityStatusAt(now(), $centerTimezone) : 'available',
            'draft_revision' => $revision && $revisionOverride === null ? [
                'id' => $revision->id, 'version_number' => $revision->version_number,
                'status' => $revision->status, 'approved_at' => $revision->approved_at?->toIso8601String(),
                'approved_by_user_id' => $revision->approved_by_user_id,
            ] : null,
        ];
        if ($includeScoringRules) {
            $payload['scoring_version'] = $revision?->scoring_version ?? $test->scoring_version;
            $payload['blueprint_version'] = $revision?->blueprint_version ?? $test->blueprint_version;
            $payload['scoring_rules'] = $revision?->scoring_rules_snapshot ?? $test->scoring_rules_snapshot;
            $payload['scoring_rules_snapshot'] = $payload['scoring_rules'];
            $payload['blueprint'] = $revision?->blueprint_snapshot ?? $test->blueprint_snapshot;
            $payload['blueprint_approved'] = (bool) ($revision?->approved_at);
            $payload['published_revision'] = $test->publishedRevision ? ['id' => $test->publishedRevision->id, 'version_number' => $test->publishedRevision->version_number] : null;
        } else {
            unset($payload['draft_revision']);
        }
        if ($includeQuestions && $exercise instanceof Exercise) {
            $revisionQuestions = $revision?->questions_snapshot;
            $payload['instructions'] = $revision?->instructions ?? $exercise->instructions;
            $payload['questions'] = is_array($revisionQuestions) ? collect($revisionQuestions)->map(fn ($question): array => [
                'id' => $question['id'], 'question_type' => $question['question_type'],
                'assessment_skill' => $question['assessment_skill'],
                'placement_task_type' => $question['placement_task_type'] ?? null,
                'placement_stimulus_id' => $question['placement_stimulus_id'] ?? null,
                ...($includeKeys ? ['target_cefr_level_template_id' => $question['target_cefr_level_template_id'] ?? null, 'target_cefr_level' => $question['target_cefr_code'] ?? null] : []),
                'prompt' => $question['prompt'],
                ...($includeKeys ? ['points' => (float) $question['points']] : []),
                ...($includeKeys ? ['answer_config' => $question['answer_config'], 'explanation' => $question['explanation']] : []),
                'options' => collect($question['options'] ?? [])->map(fn ($option): array => array_filter([
                    'id' => $option['id'], 'option_text' => $option['option_text'], 'sort_order' => $option['sort_order'],
                    'is_correct' => $includeKeys ? (bool) $option['is_correct'] : null,
                ], fn ($value): bool => $value !== null))->values(),
            ])->values() : $exercise->questions->map(fn ($question): array => [
                'id' => $question->id, 'question_type' => $question->question_type,
                'assessment_skill' => $question->assessment_skill, 'prompt' => $question->prompt,
                'placement_stimulus_id' => $question->placement_stimulus_id,
                ...($includeKeys ? ['points' => (float) $question->points] : []),
                ...($includeKeys ? ['answer_config' => $question->answer_config, 'explanation' => $question->explanation] : []),
                'options' => $question->options->map(fn ($option): array => array_filter([
                    'id' => $option->id, 'option_text' => $option->option_text, 'sort_order' => $option->sort_order,
                    'is_correct' => $includeKeys ? (bool) $option->is_correct : null,
                ], fn ($value): bool => $value !== null))->values(),
            ])->values();
            $stimulusSnapshots = $revision?->stimuli_snapshot ?? [];
            $payload['stimuli'] = collect(is_array($stimulusSnapshots) ? $stimulusSnapshots : [])->map(function (array $stimulus) use ($includeKeys): array {
                $safe = [
                    'id' => $stimulus['id'], 'kind' => $stimulus['kind'], 'title' => $stimulus['title'],
                    'reading_content' => $stimulus['reading_content'] ?? null,
                    'attribution' => $stimulus['attribution'] ?? null,
                    'content_license' => $stimulus['content_license'] ?? null,
                ];
                if ($includeKeys) {
                    $safe['transcript'] = $stimulus['transcript'] ?? null;
                    $safe['source_url'] = $stimulus['source_url'] ?? null;
                    $safe['media'] = isset($stimulus['media']) ? array_intersect_key($stimulus['media'], array_flip(['id', 'mime_type', 'size_bytes', 'checksum_sha256'])) : null;
                } else {
                    $safe['has_audio'] = is_array($stimulus['media'] ?? null);
                }

                return $safe;
            })->values();
        }

        return $payload;
    }

    /** @return array<string, mixed> */
    private function assignmentPayload(PlacementTestAssignment $assignment, ?string $timezone = null): array
    {
        $test = $assignment->placementTest;
        $revision = $assignment->relationLoaded('revision') ? $assignment->getRelation('revision') : null;
        $timezone = $timezone ?: 'UTC';
        $maxAttempts = (int) ($assignment->max_attempts ?? $revision?->max_attempts ?? $test?->max_attempts ?? 1);
        $timeLimitMinutes = (int) ($revision?->time_limit_minutes ?? $test?->time_limit_minutes ?? 60);
        $attemptsUsed = isset($assignment->attempts_used_count)
            ? (int) $assignment->attempts_used_count
            : (int) $assignment->attempts()->count();
        $attemptsRemaining = max(0, $maxAttempts - $attemptsUsed);
        $latestAttempt = $assignment->relationLoaded('latestAttempt')
            ? $assignment->getRelation('latestAttempt')
            : null;
        $availabilityMode = $revision?->availability_mode ?? $test?->availability_mode ?? 'always';
        $availabilityDate = $revision?->availability_date ?? $test?->availability_date;
        $availabilityStartDate = $revision?->availability_start_date ?? $test?->availability_start_date;
        $availabilityEndDate = $revision?->availability_end_date ?? $test?->availability_end_date;
        $availabilityStartsAt = $revision?->availability_starts_at ?? $test?->availability_starts_at;
        $availabilityDurationMinutes = $revision?->availability_duration_minutes ?? $test?->availability_duration_minutes;
        if ($assignment->revoked_at !== null) {
            $availabilityStatus = 'revoked';
        } elseif ($assignment->access_starts_at !== null && now()->lessThan($assignment->access_starts_at)) {
            $availabilityStatus = 'scheduled';
        } elseif ($assignment->access_ends_at !== null && now()->greaterThanOrEqualTo($assignment->access_ends_at)) {
            $availabilityStatus = 'expired';
        } elseif ($assignment->access_starts_at !== null && $assignment->access_ends_at !== null) {
            $availabilityStatus = 'available';
        } else {
            $availabilityStatus = $revision?->availabilityStatusAt(now(), $timezone) ?? 'available';
        }

        if ($assignment->revoked_at !== null) {
            $assignmentStatus = 'revoked';
        } elseif ($latestAttempt?->status === ExerciseAttempt::STATUS_IN_PROGRESS) {
            $assignmentStatus = $latestAttempt->deadline_at !== null && now()->greaterThanOrEqualTo($latestAttempt->deadline_at)
                ? 'time_expired'
                : 'in_progress';
        } elseif ($attemptsUsed === 0 && $availabilityStatus === 'scheduled') {
            $assignmentStatus = 'scheduled';
        } elseif ($attemptsUsed === 0 && $availabilityStatus === 'expired') {
            $assignmentStatus = 'availability_expired';
        } elseif ($attemptsUsed === 0) {
            $assignmentStatus = 'not_started';
        } elseif ($attemptsRemaining === 0) {
            $assignmentStatus = 'attempts_exhausted';
        } elseif ($availabilityStatus === 'scheduled') {
            $assignmentStatus = 'scheduled';
        } elseif ($availabilityStatus === 'expired') {
            $assignmentStatus = 'availability_expired';
        } else {
            $assignmentStatus = 'retake_available';
        }

        return [
            'id' => $assignment->id, 'placement_test_id' => $assignment->placement_test_id,
            'student_profile_id' => $assignment->student_profile_id,
            'revision_id' => $assignment->placement_test_revision_id,
            'revision_version' => $revision?->version_number,
            'pilot_run_id' => $assignment->placement_pilot_run_id,
            'student_name' => $assignment->studentProfile?->user?->name,
            'source_enrollment_id' => $assignment->source_enrollment_id,
            'assigned_by_user_id' => $assignment->assigned_by_user_id,
            'assigned_at' => $assignment->assigned_at?->toIso8601String(),
            'revision_state' => $assignment->placement_test_revision_id === null ? 'legacy_unversioned' : 'pinned',
            'is_legacy_unversioned' => $assignment->placement_test_revision_id === null,
            'results_count' => $assignment->results_count ?? $assignment->results()->count(),
            'attempts_used' => $attemptsUsed,
            'attempts_remaining' => $attemptsRemaining,
            'max_attempts' => $maxAttempts,
            'time_limit_minutes' => $timeLimitMinutes,
            'access_starts_at' => $assignment->access_starts_at?->copy()->timezone($timezone)->toIso8601String(),
            'access_ends_at' => $assignment->access_ends_at?->copy()->timezone($timezone)->toIso8601String(),
            'access_starts_at_local' => $assignment->access_starts_at?->copy()->timezone($timezone)->format('Y-m-d\\TH:i'),
            'access_ends_at_local' => $assignment->access_ends_at?->copy()->timezone($timezone)->format('Y-m-d\\TH:i'),
            'access_timezone' => $timezone,
            'access_status' => $availabilityStatus,
            'revoked_at' => $assignment->revoked_at?->toIso8601String(),
            'assignment_status' => $assignmentStatus,
            'latest_attempt' => $latestAttempt ? [
                'id' => $latestAttempt->id,
                'attempt_number' => $latestAttempt->attempt_number,
                'status' => $latestAttempt->status,
                'started_at' => $latestAttempt->started_at?->toIso8601String(),
                'submitted_at' => $latestAttempt->submitted_at?->toIso8601String(),
                'deadline_at' => $latestAttempt->deadline_at?->toIso8601String(),
            ] : null,
            'placement_test' => $test ? [
                'id' => $test->id, 'title' => $revision?->title ?? $test->title,
                'status' => $test->status,
                'language' => $test->language?->only(['id', 'code', 'name']),
            ] : null,
        ];
    }

    /** @return array<string, mixed> */
    private function assignmentTestPolicyPayload(PlacementTest $test, string $timezone): array
    {
        $revision = $test->publishedRevision;

        return [
            'id' => $test->id,
            'revision_id' => $revision?->id,
            'revision_version' => $revision?->version_number,
            'title' => $revision?->title ?? $test->title,
            'time_limit_minutes' => (int) ($revision?->time_limit_minutes ?? $test->time_limit_minutes ?? 60),
            'timezone' => $timezone,
        ];
    }

    /** @return array<string, mixed> */
    private function resultPayload(PlacementTestResult $result, ExerciseAttemptService $attempts): array
    {
        return $this->resultSummary($result) + [
            'student_profile_id' => $result->student_profile_id,
            'student_name' => $result->studentProfile?->user?->name,
            'placement_test_id' => $result->placement_test_id,
            'exercise_attempt' => $result->exerciseAttempt ? $attempts->formatAttemptPayload($result->exerciseAttempt, true) : null,
            'scoring_rules_snapshot' => $result->scoring_rules_snapshot,
            'scoring_version' => $result->scoring_version,
            'blueprint_snapshot' => $result->blueprint_snapshot,
            'blueprint_version' => $result->blueprint_version,
            'reviewed_by_user_id' => $result->reviewed_by_user_id,
            'reviewed_at' => $result->reviewed_at?->toIso8601String(),
            'review_note' => $result->review_note,
        ];
    }

    /** @return array<string, mixed> */
    private function resultSummary(PlacementTestResult $result): array
    {
        return [
            'id' => $result->id, 'placement_test_assignment_id' => $result->placement_test_assignment_id,
            'exercise_attempt_id' => $result->exercise_attempt_id, 'language_id' => $result->language_id,
            'total_score' => (float) $result->total_score,
            'overall_percentage' => $result->overall_percentage === null ? null : (float) $result->overall_percentage,
            'skill_scores' => $result->skill_scores,
            'skill_score_spread_percentage_points' => $this->skillScoreSpread($result->skill_scores),
            'scoring_version' => $result->scoring_version,
            'blueprint_version' => $result->blueprint_version,
            'recommended_level' => $result->recommendedCefrLevel?->only(['id', 'code', 'name'])
                ?? $result->recommendedLevel?->template?->only(['id', 'code', 'name']),
            'confirmed_level' => $result->reviewed_at !== null
                ? ($result->confirmedCefrLevel?->only(['id', 'code', 'name']) ?? $result->confirmedLevel?->template?->only(['id', 'code', 'name']))
                : null,
            'review_status' => $result->review_status,
            'manual_review_required' => $result->recommended_cefr_level_template_id === null && $result->recommended_level_id === null,
            'recommended_center_level' => ($result->recommendedCenterLevel ?? $result->recommendedLevel)?->only(['id', 'code', 'name']),
            'confirmed_center_level' => ($result->confirmedCenterLevel ?? $result->confirmedLevel)?->only(['id', 'code', 'name']),
            'notice' => 'This placement result is a recommendation, not an official CEFR certificate.',
        ];
    }

    private function skillScoreSpread(?array $skillScores): ?float
    {
        $percentages = collect($skillScores ?? [])->pluck('percentage')
            ->filter(fn ($value): bool => $value !== null)->map(fn ($value): float => (float) $value)->values();

        if ($percentages->count() !== count(Question::ASSESSMENT_SKILLS)) {
            return null;
        }

        return round((float) $percentages->max() - (float) $percentages->min(), 2);
    }

    /** @return array<string, mixed> */
    private function studentResultSummary(PlacementTestResult $result): array
    {
        $confirmedLevel = $result->reviewed_at !== null
            ? ($result->confirmedCefrLevel?->only(['id', 'code', 'name'])
                ?? $result->confirmedLevel?->template?->only(['id', 'code', 'name']))
            : null;
        $performanceSummary = null;

        // Candidate-facing performance is withheld until an authorised centre
        // reviewer has confirmed a placement level. Never expose staff scoring
        // weights, score bands, recommendations, answer keys or review notes.
        if ($confirmedLevel !== null) {
            $skillScores = is_array($result->skill_scores) ? $result->skill_scores : [];
            $skills = [];

            foreach (Question::ASSESSMENT_SKILLS as $skill) {
                $score = $skillScores[$skill] ?? null;
                $maxScore = is_array($score) && is_numeric($score['max_score'] ?? null)
                    ? (float) $score['max_score']
                    : 0.0;

                if (! is_array($score) || $maxScore <= 0) {
                    $skills[$skill] = null;

                    continue;
                }

                $skills[$skill] = [
                    'points_earned' => round((float) ($score['score'] ?? 0), 2),
                    'points_available' => round($maxScore, 2),
                    'percentage' => is_numeric($score['percentage'] ?? null)
                        ? round((float) $score['percentage'], 2)
                        : null,
                ];
            }

            $performanceSummary = [
                'overall_percentage' => $result->overall_percentage !== null
                    ? (float) $result->overall_percentage
                    : null,
                'skills' => $skills,
            ];
        }

        return [
            'id' => $result->id,
            'exercise_attempt_id' => $result->exercise_attempt_id,
            'submitted_at' => $result->exerciseAttempt?->submitted_at?->toIso8601String(),
            'review_status' => $result->review_status,
            'confirmed_level' => $confirmedLevel,
            'confirmed_center_level' => $result->reviewed_at !== null
                ? $result->confirmedCenterLevel?->only(['id', 'code', 'name'])
                : null,
            'performance_summary' => $performanceSummary,
        ];
    }

    /** Return only revision-pinned, student-safe stimulus content with an authorized media route. */
    private function studentAttemptPayload(ExerciseAttempt $attempt, ExerciseAttemptService $attempts, Center $center): array
    {
        $payload = $attempts->formatAttemptPayload($attempt);
        if ($attempt->placement_test_revision_id === null) {
            return $payload;
        }
        $revision = PlacementTestRevision::query()->where('center_id', (int) $center->id)
            ->where('placement_test_id', $attempt->placement_test_id)
            ->whereKey($attempt->placement_test_revision_id)->firstOrFail();
        $revisionQuestions = collect($revision->questions_snapshot ?? []);
        $referencedStimulusIds = $revisionQuestions
            ->filter(fn (array $question): bool => in_array($question['assessment_skill'] ?? null, ['reading', 'listening'], true))
            ->pluck('placement_stimulus_id')->filter()->map(fn ($id): int => (int) $id)->unique();
        $stimuli = collect($revision->stimuli_snapshot ?? [])->filter(fn (array $stimulus): bool => $referencedStimulusIds->contains((int) ($stimulus['id'] ?? 0))
        )->map(function (array $stimulus) use ($center, $attempt): array {
            $item = [
                'id' => (int) $stimulus['id'], 'kind' => $stimulus['kind'], 'title' => $stimulus['title'],
                'reading_content' => $stimulus['kind'] === PlacementStimulus::READING ? ($stimulus['reading_content'] ?? null) : null,
                'attribution' => $stimulus['attribution'] ?? null,
                'content_license' => $stimulus['content_license'] ?? null,
            ];
            if ($stimulus['kind'] === PlacementStimulus::LISTENING && is_array($stimulus['media'] ?? null)) {
                $item['access_route'] = '/api/centers/'.rawurlencode((string) $center->slug)
                    .'/placement-tests/assignments/'.$attempt->placement_test_assignment_id.'/attempts/'.$attempt->id
                    .'/stimuli/'.(int) $stimulus['id'].'/access';
            }

            return $item;
        })->values()->all();
        $stimulusByQuestion = $revisionQuestions->mapWithKeys(fn (array $question): array => [
            (int) $question['id'] => $question['placement_stimulus_id'] ?? null,
        ]);
        $payload['questions'] = array_map(function (array $question) use ($stimulusByQuestion): array {
            $question['placement_stimulus_id'] = $stimulusByQuestion[(int) $question['id']] ?? null;

            return $question;
        }, $payload['questions'] ?? []);
        $payload['stimuli'] = $stimuli;

        return $payload;
    }
}
