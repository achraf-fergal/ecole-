<?php

namespace App\Http\Controllers\Api\Learning;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\Cohort;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\ModuleAssessment;
use App\Models\ModuleAssessmentQuestion;
use App\Models\ModuleAssessmentQuestionOption;
use App\Models\ModuleAssessmentRevision;
use App\Models\Question;
use App\Models\User;
use App\Services\Learning\ExerciseAnswerGrader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ModuleAssessmentManagementController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        [$center, $course, $module] = $this->resolveModule($request);
        $assessment = ModuleAssessment::query()->where('center_id', $center->id)->where('course_module_id', $module->id)
            ->with(['draftRevision.questions.options', 'publishedRevision.questions.options'])->first();

        return response()->json(['data' => $assessment ? $this->assessmentPayload($assessment) : null]);
    }

    public function save(Request $request): JsonResponse
    {
        [$center, $course, $module] = $this->resolveModule($request);
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'instructions' => ['nullable', 'string', 'max:10000'],
            'passing_score' => ['required', 'numeric', 'min:0', 'max:100'],
            'max_attempts' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'questions' => ['required', 'array', 'min:1', 'max:100'],
            'questions.*.question_type' => ['required', 'string', Rule::in(Question::TYPES)],
            'questions.*.prompt' => ['required', 'string', 'max:10000'],
            'questions.*.explanation' => ['nullable', 'string', 'max:10000'],
            'questions.*.points' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'questions.*.answer_config' => ['nullable', 'array'],
            'questions.*.options' => ['sometimes', 'array', 'max:100'],
            'questions.*.options.*.option_text' => ['required_with:questions.*.options', 'string', 'max:2000'],
            'questions.*.options.*.is_correct' => ['sometimes', 'boolean'],
        ]);

        return DB::transaction(function () use ($validated, $center, $course, $module): JsonResponse {
            $assessment = ModuleAssessment::query()
                ->where('center_id', $center->id)->where('course_id', $course->id)->where('course_module_id', $module->id)
                ->lockForUpdate()->first();
            if (! $assessment) {
                $assessment = ModuleAssessment::query()->create([
                    'center_id' => $center->id, 'course_id' => $course->id, 'course_module_id' => $module->id, 'status' => 'draft',
                ]);
            }
            $draft = $assessment->draft_revision_id
                ? ModuleAssessmentRevision::query()->whereKey($assessment->draft_revision_id)->lockForUpdate()->firstOrFail()
                : $this->createDraftRevision($assessment, $validated);
            $draft->fill([
                'title' => $validated['title'],
                'instructions' => $validated['instructions'] ?? null,
                'passing_score' => $validated['passing_score'],
                'max_attempts' => $validated['max_attempts'] ?? null,
                'total_points' => collect($validated['questions'])->sum(fn ($question) => (float) $question['points']),
                'result_settings' => ['release_timing' => 'immediately', 'show_score' => true, 'show_percentage' => true, 'show_pass_fail' => true, 'show_question_results' => false, 'show_student_answers' => true, 'show_correct_answers' => false, 'show_explanations' => false, 'show_points_per_question' => false],
            ])->save();

            $draftQuestionIds = $draft->questions()->pluck('id');
            if ($draftQuestionIds->isNotEmpty()) {
                ModuleAssessmentQuestionOption::query()->where('center_id', $center->id)->whereIn('question_id', $draftQuestionIds)->delete();
                $draft->questions()->delete();
            }
            foreach ($validated['questions'] as $index => $questionData) {
                $this->validateQuestion($questionData, $index);
                $question = ModuleAssessmentQuestion::query()->create([
                    'center_id' => $center->id, 'course_id' => $course->id, 'course_module_id' => $module->id,
                    'module_assessment_id' => $assessment->id, 'module_assessment_revision_id' => $draft->id,
                    'question_type' => $questionData['question_type'], 'prompt' => $questionData['prompt'],
                    'explanation' => $questionData['explanation'] ?? null, 'answer_config' => $questionData['answer_config'] ?? null,
                    'points' => $questionData['points'], 'sort_order' => $index,
                ]);
                foreach ($questionData['options'] ?? [] as $optionIndex => $optionData) {
                    ModuleAssessmentQuestionOption::query()->create([
                        'center_id' => $center->id, 'module_assessment_revision_id' => $draft->id,
                        'question_id' => $question->id, 'option_text' => $optionData['option_text'],
                        'is_correct' => (bool) ($optionData['is_correct'] ?? false), 'sort_order' => $optionIndex,
                    ]);
                }
            }
            $assessment->forceFill(['status' => $assessment->status === 'archived' ? 'draft' : $assessment->status, 'draft_revision_id' => $draft->id])->save();

            return response()->json(['data' => $this->assessmentPayload($assessment->fresh(['draftRevision.questions.options', 'publishedRevision.questions.options']))]);
        }, 3);
    }

    public function publish(Request $request): JsonResponse
    {
        [$center, , $module] = $this->resolveModule($request);
        $assessment = DB::transaction(function () use ($center, $module): ModuleAssessment {
            $assessment = ModuleAssessment::query()->where('center_id', $center->id)->where('course_module_id', $module->id)->lockForUpdate()->firstOrFail();
            abort_unless($assessment->draft_revision_id, 422, 'Save an assessment draft before publishing.');
            $draft = ModuleAssessmentRevision::query()->where('center_id', $center->id)->whereKey($assessment->draft_revision_id)->lockForUpdate()->with('questions.options')->firstOrFail();
            abort_if($draft->questions->isEmpty(), 422, 'An assessment needs at least one question.');
            foreach ($draft->questions as $index => $question) {
                $this->validateQuestion([
                    'question_type' => $question->question_type,
                    'prompt' => $question->prompt,
                    'answer_config' => $question->answer_config,
                    'options' => $question->options->map(fn ($option) => ['option_text' => $option->option_text, 'is_correct' => $option->is_correct])->all(),
                ], $index);
            }
            if ($assessment->published_revision_id) {
                ModuleAssessmentRevision::query()->whereKey($assessment->published_revision_id)->update(['status' => 'superseded']);
            }
            $draft->update(['status' => 'published', 'published_at' => now()]);
            $assessment->update(['status' => 'published', 'published_revision_id' => $draft->id, 'draft_revision_id' => null]);

            return $assessment->fresh(['draftRevision.questions.options', 'publishedRevision.questions.options']);
        }, 3);

        return response()->json(['data' => $this->assessmentPayload($assessment)]);
    }

    public function archive(Request $request): JsonResponse
    {
        [$center, , $module] = $this->resolveModule($request);
        $assessment = ModuleAssessment::query()->where('center_id', $center->id)->where('course_module_id', $module->id)->firstOrFail();
        $assessment->update(['status' => 'archived']);

        return response()->json(['data' => ['status' => 'archived']]);
    }

    private function createDraftRevision(ModuleAssessment $assessment, array $data): ModuleAssessmentRevision
    {
        $maxVersion = (int) $assessment->revisions()->max('version_number');
        $source = $assessment->publishedRevision()->with('questions.options')->first();
        $revision = ModuleAssessmentRevision::query()->create([
            'center_id' => $assessment->center_id, 'course_id' => $assessment->course_id, 'course_module_id' => $assessment->course_module_id,
            'module_assessment_id' => $assessment->id, 'version_number' => $maxVersion + 1, 'status' => 'draft',
            'title' => $data['title'], 'instructions' => $data['instructions'] ?? null, 'passing_score' => $data['passing_score'],
            'max_attempts' => $data['max_attempts'] ?? null, 'total_points' => 0,
        ]);
        if ($source) {
            foreach ($source->questions as $question) {
                $copy = ModuleAssessmentQuestion::query()->create([
                    'center_id' => $question->center_id, 'course_id' => $question->course_id, 'course_module_id' => $question->course_module_id,
                    'module_assessment_id' => $question->module_assessment_id, 'module_assessment_revision_id' => $revision->id,
                    'question_type' => $question->question_type, 'prompt' => $question->prompt, 'explanation' => $question->explanation,
                    'answer_config' => $question->answer_config, 'points' => $question->points, 'sort_order' => $question->sort_order,
                ]);
                foreach ($question->options as $option) {
                    ModuleAssessmentQuestionOption::query()->create([
                        'center_id' => $option->center_id, 'module_assessment_revision_id' => $revision->id,
                        'question_id' => $copy->id, 'option_text' => $option->option_text, 'is_correct' => $option->is_correct, 'sort_order' => $option->sort_order,
                    ]);
                }
            }
        }
        $assessment->update(['draft_revision_id' => $revision->id]);

        return $revision;
    }

    private function validateQuestion(array $question, int $index): void
    {
        $type = $question['question_type'];
        $options = $question['options'] ?? [];
        $correct = collect($options)->where('is_correct', true)->count();
        $base = "questions.{$index}";
        if ($type === Question::TYPE_TRUE_FALSE && count($options) !== 2) {
            throw ValidationException::withMessages(["{$base}.options" => ['True/false questions require exactly two options.']]);
        }
        if (in_array($type, [Question::TYPE_SINGLE_CHOICE, Question::TYPE_TRUE_FALSE], true) && (count($options) < 2 || $correct !== 1)) {
            throw ValidationException::withMessages(["{$base}.options" => ['Choice questions require at least two options and exactly one correct answer.']]);
        }
        if ($type === Question::TYPE_MULTIPLE_SELECT && (count($options) < 2 || $correct < 1)) {
            throw ValidationException::withMessages(["{$base}.options" => ['Multiple-select questions require at least two options and one correct answer.']]);
        }
        if (in_array($type, [Question::TYPE_SHORT_ANSWER, Question::TYPE_FILL_IN_THE_BLANKS], true)) {
            $config = $question['answer_config'] ?? null;
            $errors = $type === Question::TYPE_SHORT_ANSWER
                ? app(ExerciseAnswerGrader::class)->configurationErrors($config)
                : app(ExerciseAnswerGrader::class)->blankConfigurationErrors($config);
            if ($errors !== []) {
                throw ValidationException::withMessages(["{$base}.answer_config" => ['A valid answer key is required for this question.']]);
            }
        }
    }

    private function assessmentPayload(ModuleAssessment $assessment): array
    {
        $revisionPayload = function (?ModuleAssessmentRevision $revision): ?array {
            if (! $revision) {
                return null;
            }

            return [
                'id' => $revision->id, 'version_number' => $revision->version_number, 'status' => $revision->status,
                'title' => $revision->title, 'instructions' => $revision->instructions, 'total_points' => (float) $revision->total_points,
                'passing_score' => (float) $revision->passing_score, 'max_attempts' => $revision->max_attempts,
                'published_at' => $revision->published_at?->toIso8601String(),
                'questions' => $revision->questions->map(fn ($question) => [
                    'id' => $question->id, 'question_type' => $question->question_type, 'prompt' => $question->prompt,
                    'explanation' => $question->explanation, 'answer_config' => $question->answer_config,
                    'points' => (float) $question->points, 'sort_order' => $question->sort_order,
                    'options' => $question->options->map(fn ($option) => ['id' => $option->id, 'option_text' => $option->option_text, 'is_correct' => $option->is_correct, 'sort_order' => $option->sort_order])->values(),
                ])->values(),
            ];
        };

        return ['id' => $assessment->id, 'status' => $assessment->status, 'draft_revision' => $revisionPayload($assessment->draftRevision), 'published_revision' => $revisionPayload($assessment->publishedRevision)];
    }

    /** @return array{0: Center, 1: Course, 2: CourseModule} */
    private function resolveModule(Request $request): array
    {
        $center = $request->attributes->get('current_center');
        abort_unless($center instanceof Center, 404, 'Center not found.');
        $user = $request->user();
        abort_unless($user instanceof User && $user->isActive() && $center->isActive(), 403, 'Active user and center required.');
        $courseValue = (string) $request->route('course');
        $courseQuery = Course::query()->forCenter($center->id);
        ctype_digit($courseValue) ? $courseQuery->whereKey((int) $courseValue) : $courseQuery->where('slug', $courseValue);
        $course = $courseQuery->firstOrFail();
        $moduleValue = (string) $request->route('module');
        abort_unless(ctype_digit($moduleValue), 404, 'Module not found.');
        $module = CourseModule::query()->forCenter($center->id)->where('course_id', $course->id)->whereKey((int) $moduleValue)->firstOrFail();
        $isCenterAdmin = $user->hasRoleInCenter($center, 'center_admin');
        $isAssignedTeacher = $user->hasRoleInCenter($center, 'teacher') && (
            $course->teachers()->wherePivot('center_id', $center->id)->where('users.id', $user->id)->exists()
            || Cohort::query()->forCenter($center->id)->where('course_id', $course->id)->where('teacher_user_id', $user->id)
                ->whereNotIn('status', [Cohort::STATUS_DRAFT, Cohort::STATUS_CANCELLED])->exists()
        );
        abort_unless($user->isPlatformAdmin() || $isCenterAdmin || $isAssignedTeacher, 403, 'You are not assigned to manage this module assessment.');

        return [$center, $course, $module];
    }
}
