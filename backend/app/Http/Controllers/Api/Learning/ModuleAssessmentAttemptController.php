<?php

namespace App\Http\Controllers\Api\Learning;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\ExerciseAttemptAnswer;
use App\Models\ModuleAssessment;
use App\Models\ModuleAssessmentAttempt;
use App\Models\ModuleAssessmentAttemptAnswer;
use App\Models\ModuleAssessmentQuestion;
use App\Models\ModuleAssessmentQuestionOption;
use App\Models\ModuleAssessmentRevision;
use App\Models\Question;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\Learning\ExerciseAnswerGrader;
use App\Services\Learning\LearningAccessService;
use App\Services\Learning\LearningProgressionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ModuleAssessmentAttemptController extends Controller
{
    public function __construct(
        protected LearningAccessService $learningAccess,
        protected LearningProgressionService $progression,
        protected ExerciseAnswerGrader $grader
    ) {}

    public function show(Request $request): JsonResponse
    {
        [$center, $course, $module, $assessment, $revision, $student] = $this->context($request);
        $this->progression->assertModuleAssessmentUnlocked($course, $module, $student);
        return response()->json(['data' => [
            'assessment' => $this->studentAssessmentPayload($assessment, $revision),
            'progression' => ['status' => 'available'],
        ]]);
    }

    public function current(Request $request): JsonResponse
    {
        [, $course, $module, $assessment, $revision, $student] = $this->context($request);
        $this->progression->assertModuleAssessmentUnlocked($course, $module, $student);
        $attempt = $this->findActiveAttempt($assessment, $revision, $student);
        return response()->json(['data' => [
            'active_attempt' => $attempt ? $this->attemptPayload($attempt->load('answers'), false) : null,
            'attempts_remaining' => $this->attemptsRemaining($assessment, $revision, $student),
        ]]);
    }

    public function start(Request $request): JsonResponse
    {
        [$center, $course, $module, $assessment, $revision, $student] = $this->context($request);
        $this->progression->assertModuleAssessmentUnlocked($course, $module, $student);
        $attempt = DB::transaction(function () use ($center, $course, $module, $assessment, $revision, $student): ModuleAssessmentAttempt {
            ModuleAssessment::query()->whereKey($assessment->id)->lockForUpdate()->firstOrFail();
            $active = $this->findActiveAttempt($assessment, $revision, $student);
            if ($active) return $active;
            $completedCount = ModuleAssessmentAttempt::query()->where('center_id', $center->id)->where('student_profile_id', $student->id)
                ->where('module_assessment_revision_id', $revision->id)->whereIn('status', ['graded'])->count();
            abort_if($revision->max_attempts !== null && $completedCount >= $revision->max_attempts, 409, 'No attempts remain for this assessment version.');
            $number = (int) ModuleAssessmentAttempt::query()->where('center_id', $center->id)->where('student_profile_id', $student->id)->where('module_assessment_revision_id', $revision->id)->max('attempt_number') + 1;
            $questions = $revision->questions()->with('options')->get();
            $snapshot = $questions->map(fn ($question) => [
                'id' => $question->id, 'question_type' => $question->question_type, 'prompt' => $question->prompt,
                'points' => (string) $question->points, 'options' => $question->options->map(fn ($option) => ['id' => $option->id, 'option_text' => $option->option_text])->values()->all(),
                'blank_ids' => $question->question_type === Question::TYPE_FILL_IN_THE_BLANKS
                    ? collect($question->answer_config['blanks'] ?? [])->pluck('id')->filter()->values()->all() : [],
            ])->all();
            $attempt = ModuleAssessmentAttempt::query()->create([
                'center_id' => $center->id, 'course_id' => $course->id, 'course_module_id' => $module->id,
                'module_assessment_id' => $assessment->id, 'module_assessment_revision_id' => $revision->id,
                'student_profile_id' => $student->id, 'attempt_number' => $number, 'status' => 'in_progress',
                'passing_score_snapshot' => $revision->passing_score, 'max_attempts_snapshot' => $revision->max_attempts,
                'result_settings_snapshot' => $revision->result_settings, 'questions_snapshot' => $snapshot,
                'max_score' => $revision->total_points, 'started_at' => now(),
            ]);
            foreach ($questions as $question) {
                $options = $question->options;
                ModuleAssessmentAttemptAnswer::query()->create([
                    'center_id' => $center->id, 'module_assessment_id' => $assessment->id,
                    'module_assessment_revision_id' => $revision->id, 'module_assessment_attempt_id' => $attempt->id,
                    'question_id' => $question->id, 'question_type_snapshot' => $question->question_type,
                    'prompt_snapshot' => $question->prompt, 'points_possible' => $question->points,
                    'options_snapshot' => $options->map(fn ($option) => ['id' => $option->id, 'option_text' => $option->option_text])->all(),
                    'correct_option_id_snapshot' => $options->firstWhere('is_correct', true)?->id,
                    'correct_option_ids_snapshot' => $options->where('is_correct', true)->pluck('id')->values()->all(),
                    'answer_config_snapshot' => $question->answer_config,
                ]);
            }
            return $attempt->load('answers');
        }, 3);
        return response()->json(['data' => $this->attemptPayload($attempt, false)], 201);
    }

    public function save(Request $request): JsonResponse
    {
        [, $course, $module, $assessment, $revision, $student] = $this->context($request);
        $this->progression->assertModuleAssessmentUnlocked($course, $module, $student);
        $answers = $this->validateAnswers($request);
        $attempt = $this->findActiveAttempt($assessment, $revision, $student);
        abort_unless($attempt, 404, 'Active assessment attempt not found.');
        $attempt = DB::transaction(function () use ($attempt, $answers): ModuleAssessmentAttempt {
            $locked = ModuleAssessmentAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'in_progress', 409, 'Assessment attempt is already finished.');
            $this->persistAnswers($locked, $answers);
            return $locked->fresh('answers');
        }, 3);
        return response()->json(['data' => $this->attemptPayload($attempt, false)]);
    }

    public function submit(Request $request): JsonResponse
    {
        [$center, $course, $module, $assessment, $revision, $student] = $this->context($request);
        $this->progression->assertModuleAssessmentUnlocked($course, $module, $student);
        $answers = $this->validateAnswers($request, false);
        $attempt = $this->findActiveAttempt($assessment, $revision, $student);
        abort_unless($attempt, 409, 'Start an assessment attempt first.');
        $graded = DB::transaction(function () use ($attempt, $answers): ModuleAssessmentAttempt {
            $locked = ModuleAssessmentAttempt::query()->whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            $normalizedAnswers = $answers ?: $locked->answers->map(fn ($answer) => ['question_id' => $answer->question_id])->all();
            $fingerprint = hash('sha256', json_encode($normalizedAnswers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            if ($locked->status !== 'in_progress') {
                abort_unless($locked->submission_fingerprint && hash_equals($locked->submission_fingerprint, $fingerprint), 409, 'Assessment attempt was already submitted.');
                return $locked->fresh('answers');
            }
            if ($answers) $this->persistAnswers($locked, $answers);
            $scoreMinor = 0;
            $maxMinor = 0;
            foreach ($locked->answers()->get() as $stored) {
                $answer = new ExerciseAttemptAnswer();
                $answer->forceFill([
                    'question_type_snapshot' => $stored->question_type_snapshot,
                    'correct_option_id_snapshot' => $stored->correct_option_id_snapshot,
                    'correct_option_ids_snapshot' => $stored->correct_option_ids_snapshot,
                    'answer_config_snapshot' => $stored->answer_config_snapshot,
                    'selected_option_id' => $stored->selected_option_id,
                    'selected_option_ids' => $stored->selected_option_ids,
                    'text_answer' => $stored->text_answer,
                ]);
                $max = $this->grader->decimalToMinorUnits((string) $stored->points_possible);
                $maxMinor += $max;
                if ($stored->question_type_snapshot === Question::TYPE_FILL_IN_THE_BLANKS) {
                    $grade = $this->grader->gradeFillInTheBlanks($answer);
                    $awarded = min($max, max(0, $grade['points_awarded_minor_units']));
                    $correct = $grade['is_correct'];
                } else {
                    $correct = $this->grader->isCorrect($answer);
                    $awarded = $correct ? $max : 0;
                }
                $scoreMinor += $awarded;
                $stored->update(['is_correct' => $correct, 'points_awarded' => $this->grader->minorUnitsToDecimalString($awarded)]);
            }
            $percentageMinor = $maxMinor > 0 ? intdiv($scoreMinor * 10000, $maxMinor) : 0;
            $percentage = $this->grader->minorUnitsToDecimalString($percentageMinor);
            $locked->update([
                'status' => 'graded', 'score' => $this->grader->minorUnitsToDecimalString($scoreMinor),
                'max_score' => $this->grader->minorUnitsToDecimalString($maxMinor), 'percentage' => $percentage,
                'passed' => $percentageMinor >= $this->grader->decimalToMinorUnits((string) $locked->passing_score_snapshot),
                'submitted_at' => now(), 'graded_at' => now(), 'submission_fingerprint' => $fingerprint,
            ]);
            return $locked->fresh('answers');
        }, 3);
        return response()->json(['data' => $this->attemptPayload($graded, false)]);
    }

    public function history(Request $request): JsonResponse
    {
        [, $course, $module, $assessment, , $student] = $this->context($request);
        $this->progression->assertModuleAssessmentUnlocked($course, $module, $student);
        $attempts = ModuleAssessmentAttempt::query()->where('center_id', $assessment->center_id)->where('student_profile_id', $student->id)
            ->where('module_assessment_id', $assessment->id)
            ->where('status', 'graded')->orderByDesc('attempt_number')->limit(50)->get();
        return response()->json(['data' => $attempts->map(fn ($attempt) => $this->attemptPayload($attempt, false))->values()]);
    }

    private function persistAnswers(ModuleAssessmentAttempt $attempt, array $answers): void
    {
        DB::transaction(function () use ($attempt, $answers): void {
            foreach ($answers as $entry) {
                $stored = ModuleAssessmentAttemptAnswer::query()->where('center_id', $attempt->center_id)
                    ->where('module_assessment_attempt_id', $attempt->id)->where('question_id', $entry['question_id'])->firstOrFail();
                $selectedIds = $entry['selected_option_ids'] ?? [];
                $allowedIds = collect($stored->options_snapshot ?? [])->pluck('id')->map(fn ($id) => (int) $id)->all();
                abort_unless(array_diff($selectedIds, $allowedIds) === [], 422, 'An answer option does not belong to this assessment version.');
                if (isset($entry['selected_option_id'])) abort_unless(in_array((int) $entry['selected_option_id'], $allowedIds, true), 422, 'An answer option does not belong to this assessment version.');
                $stored->update([
                    'selected_option_id' => $entry['selected_option_id'] ?? null,
                    'selected_option_ids' => $selectedIds,
                    'text_answer' => $entry['text_answer'] ?? (isset($entry['blank_answers']) ? json_encode($entry['blank_answers'], JSON_UNESCAPED_UNICODE) : null),
                ]);
            }
        }, 3);
    }

    private function validateAnswers(Request $request, bool $required = true): array
    {
        $unknown = array_diff(array_keys($request->all()), ['answers']);
        if ($unknown) throw ValidationException::withMessages([(string) reset($unknown) => ['This field is not accepted.']]);
        return Validator::make($request->all(), [
            'answers' => [$required ? 'required' : 'sometimes', 'array'],
            'answers.*' => ['required', 'array:question_id,selected_option_id,selected_option_ids,text_answer,blank_answers'],
            'answers.*.question_id' => ['required', 'integer', 'min:1'],
            'answers.*.selected_option_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'answers.*.selected_option_ids' => ['sometimes', 'array', 'max:100'],
            'answers.*.selected_option_ids.*' => ['integer', 'min:1'],
            'answers.*.text_answer' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'answers.*.blank_answers' => ['sometimes', 'array'],
        ])->validate()['answers'] ?? [];
    }

    private function findActiveAttempt(ModuleAssessment $assessment, ModuleAssessmentRevision $revision, StudentProfile $student): ?ModuleAssessmentAttempt
    {
        return ModuleAssessmentAttempt::query()->where('center_id', $assessment->center_id)->where('module_assessment_id', $assessment->id)
            ->where('student_profile_id', $student->id)->where('status', 'in_progress')->with('answers')->orderByDesc('started_at')->first();
    }

    private function attemptsRemaining(ModuleAssessment $assessment, ModuleAssessmentRevision $revision, StudentProfile $student): ?int
    {
        if ($revision->max_attempts === null) return null;
        $count = ModuleAssessmentAttempt::query()->where('center_id', $assessment->center_id)->where('module_assessment_id', $assessment->id)
            ->where('module_assessment_revision_id', $revision->id)->where('student_profile_id', $student->id)->where('status', 'graded')->count();
        return max(0, $revision->max_attempts - $count);
    }

    private function attemptPayload(ModuleAssessmentAttempt $attempt, bool $includeAnswers): array
    {
        $settings = $attempt->result_settings_snapshot ?? [];
        $isFinished = $attempt->status === 'graded';
        $data = [
            'id' => $attempt->id, 'attempt_number' => $attempt->attempt_number, 'status' => $attempt->status,
            'started_at' => $attempt->started_at?->toIso8601String(), 'submitted_at' => $attempt->submitted_at?->toIso8601String(),
            'questions' => collect($attempt->questions_snapshot ?? [])->map(function ($question) use ($attempt, $includeAnswers, $isFinished, $settings) {
                $answer = $includeAnswers || ! $isFinished ? $attempt->answers->firstWhere('question_id', $question['id']) : null;
                return [
                    'id' => $question['id'], 'question_type' => $question['question_type'], 'prompt' => $question['prompt'], 'points' => $question['points'],
                    'options' => $question['options'],
                    'selected_option_id' => $answer?->selected_option_id,
                    'selected_option_ids' => $answer?->selected_option_ids,
                    'text_answer' => $answer?->text_answer,
                    'blank_answers' => $question['question_type'] === Question::TYPE_FILL_IN_THE_BLANKS && $answer?->text_answer
                        ? (json_decode($answer->text_answer, true) ?: []) : null,
                    'blank_ids' => $question['blank_ids'] ?? [],
                ];
            })->values(),
        ];
        if ($isFinished) {
            $data['result'] = [
                'score' => (bool) ($settings['show_score'] ?? true) ? $attempt->score : null,
                'max_score' => (bool) ($settings['show_score'] ?? true) ? $attempt->max_score : null,
                'percentage' => (bool) ($settings['show_percentage'] ?? true) ? $attempt->percentage : null,
                'passed' => (bool) ($settings['show_pass_fail'] ?? true) ? $attempt->passed : null,
                'attempts_remaining' => $attempt->max_attempts_snapshot === null ? null : $this->attemptsRemaining(
                    ModuleAssessment::query()->findOrFail($attempt->module_assessment_id),
                    ModuleAssessmentRevision::query()->findOrFail($attempt->module_assessment_revision_id),
                    StudentProfile::query()->findOrFail($attempt->student_profile_id)
                ),
            ];
        }
        return $data;
    }

    private function studentAssessmentPayload(ModuleAssessment $assessment, ModuleAssessmentRevision $revision): array
    {
        return [
            'id' => $assessment->id, 'status' => 'published',
            'revision' => ['id' => $revision->id, 'version_number' => $revision->version_number, 'title' => $revision->title,
                'instructions' => $revision->instructions, 'total_points' => (float) $revision->total_points,
                'passing_score' => (float) $revision->passing_score, 'max_attempts' => $revision->max_attempts,
                'questions' => $revision->questions->map(fn ($question) => [
                    'id' => $question->id, 'question_type' => $question->question_type, 'prompt' => $question->prompt,
                    'points' => (float) $question->points,
                    'blank_ids' => $question->question_type === Question::TYPE_FILL_IN_THE_BLANKS
                        ? collect($question->answer_config['blanks'] ?? [])->pluck('id')->filter()->values() : collect(),
                    'options' => $question->options->map(fn ($option) => ['id' => $option->id, 'option_text' => $option->option_text])->values(),
                ])->values()],
        ];
    }

    private function context(Request $request): array
    {
        $center = $request->attributes->get('current_center');
        abort_unless($center instanceof Center, 404, 'Center not found.');
        $user = $request->user();
        abort_unless($user instanceof User && $user->isActive(), 401, 'Unauthenticated.');
        abort_if($this->learningAccess->isAdministrativeViewer($user, $center), 403, 'Administrative previews do not use student assessment attempts.');
        $courseValue = (string) $request->route('course');
        $courseQuery = Course::query()->forCenter($center->id);
        ctype_digit($courseValue) ? $courseQuery->whereKey((int) $courseValue) : $courseQuery->where('slug', $courseValue);
        $course = $courseQuery->firstOrFail();
        Gate::authorize('viewLearning', [$course, $center]);
        $student = $this->learningAccess->findActiveStudentProfile($user, $center);
        abort_unless($student instanceof StudentProfile, 403, 'Active student profile required.');
        $moduleValue = (string) $request->route('module');
        abort_unless(ctype_digit($moduleValue), 404, 'Module not found.');
        $module = CourseModule::query()->forCenter($center->id)->where('course_id', $course->id)->published()->whereKey((int) $moduleValue)->firstOrFail();
        $assessment = ModuleAssessment::query()->where('center_id', $center->id)->where('course_id', $course->id)->where('course_module_id', $module->id)
            ->where('status', 'published')->with('publishedRevision.questions.options')->firstOrFail();
        $revision = $assessment->publishedRevision;
        abort_unless($revision instanceof ModuleAssessmentRevision && $revision->status === 'published' && $revision->published_at?->lte(now()), 404, 'Assessment not found.');
        return [$center, $course, $module, $assessment, $revision, $student];
    }
}
