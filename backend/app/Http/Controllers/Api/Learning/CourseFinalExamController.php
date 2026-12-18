<?php

namespace App\Http\Controllers\Api\Learning;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\CourseFinalExamRevision;
use App\Models\Enrollment;
use App\Models\Exercise;
use App\Models\ExerciseAttempt;
use App\Models\Question;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\Learning\AdminExerciseService;
use App\Services\Learning\CourseCertificatePdfService;
use App\Services\Learning\CourseCertificateService;
use App\Services\Learning\ExerciseAnswerGrader;
use App\Services\Learning\ExerciseAttemptService;
use App\Services\Learning\LearningAccessService;
use App\Services\Learning\LearningProgressionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CourseFinalExamController extends Controller
{
    public function __construct(
        private AdminExerciseService $authoring,
        private ExerciseAttemptService $attempts,
        private LearningProgressionService $progression,
        private CourseCertificateService $certificates,
        private CourseCertificatePdfService $certificatePdf,
        private LearningAccessService $learningAccess,
    ) {}

    public function adminShow(Request $request): JsonResponse
    {
        [$center, $course] = $this->readManagementContext($request);
        $exam = $this->findExam($center, $course);

        return response()->json(['data' => [
            'exam' => $exam ? $this->adminPayload($exam) : null,
            'course' => [
                'title' => $course->title,
                'center_name' => $center->name,
                'center_logo_url' => $center->logo_url,
                'final_exam_policy' => $course->final_exam_policy ?? Course::FINAL_EXAM_NONE,
            ],
        ]]);
    }

    public function save(Request $request): JsonResponse
    {
        [, $course] = $this->managementContext($request);
        $validated = $request->validate([
            'enabled' => ['required', 'boolean'], 'title' => ['required', 'string', 'max:255'],
            'final_exam_policy' => ['sometimes', 'string', Rule::in(Course::FINAL_EXAM_POLICIES)],
            'instructions' => ['nullable', 'string', 'max:10000'], 'passing_score' => ['required', 'numeric', 'min:0', 'max:100'],
            'max_attempts' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'result_settings' => ['sometimes', 'nullable', 'array:show_score,show_percentage,show_pass_fail,show_question_results,show_student_answers,show_correct_answers,show_explanations,show_points_per_question,release_timing'],
            'questions' => ['present', 'array', 'max:100'],
            'questions.*' => ['required', 'array:id,prompt,question_type,assessment_skill,answer_config,explanation,points,sort_order,options'],
            'questions.*.id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'questions.*.prompt' => ['required', 'string', 'max:10000'],
            'questions.*.question_type' => ['required', 'string', Rule::in(Question::TYPES)],
            'questions.*.assessment_skill' => ['sometimes', 'nullable', Rule::in(Question::ASSESSMENT_SKILLS)],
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
            'result_settings.show_score' => ['sometimes', 'boolean'], 'result_settings.show_percentage' => ['sometimes', 'boolean'],
            'result_settings.show_pass_fail' => ['sometimes', 'boolean'], 'result_settings.show_question_results' => ['sometimes', 'boolean'],
            'result_settings.show_student_answers' => ['sometimes', 'boolean'], 'result_settings.show_correct_answers' => ['sometimes', 'boolean'],
            'result_settings.show_explanations' => ['sometimes', 'boolean'], 'result_settings.show_points_per_question' => ['sometimes', 'boolean'],
            'result_settings.release_timing' => ['sometimes', 'string', Rule::in(Exercise::RELEASE_TIMINGS)],
        ]);
        $this->validateQuestionConfigurations($validated['questions'] ?? []);
        if (array_key_exists('final_exam_policy', $validated)) {
            $course->update(['final_exam_policy' => $validated['final_exam_policy']]);
        } elseif ($course->final_exam_policy === Course::FINAL_EXAM_NONE) {
            $course->update(['final_exam_policy' => Course::FINAL_EXAM_OPTIONAL]);
        }
        $exam = $this->authoring->saveCourseFinalExam($course, $validated);

        return response()->json(['data' => $this->adminPayload($exam)], 201);
    }

    public function publish(Request $request): JsonResponse
    {
        [$center, $course] = $this->managementContext($request);
        $exam = $this->findExam($center, $course);
        abort_unless($exam instanceof Exercise, 404, 'Final exam not found.');

        return response()->json(['data' => $this->adminPayload($this->authoring->publishExercise($exam, $request->user()))]);
    }

    public function setAvailability(Request $request): JsonResponse
    {
        [, $course] = $this->managementContext($request);
        $validated = $request->validate(['enabled' => ['required', 'boolean']]);
        $exam = $this->authoring->setCourseFinalExamAvailability($course, (bool) $validated['enabled']);

        return response()->json(['data' => $this->adminPayload($exam)]);
    }

    public function unpublish(Request $request): JsonResponse
    {
        [$center, $course] = $this->managementContext($request);

        $exam = DB::transaction(function () use ($center, $course): Exercise {
            $lockedCourse = Course::query()->forCenter((int) $center->id)
                ->whereKey($course->id)->lockForUpdate()->firstOrFail();
            $lockedExam = Exercise::query()->forCenter((int) $center->id)
                ->where('course_final_exam_course_id', $lockedCourse->id)
                ->where('assessment_type', Exercise::TYPE_COURSE_FINAL)->lockForUpdate()->firstOrFail();

            if ($lockedExam->published_final_exam_revision_id) {
                CourseFinalExamRevision::query()->where('center_id', $center->id)
                    ->where('course_id', $lockedCourse->id)->where('exercise_id', $lockedExam->id)
                    ->whereKey($lockedExam->published_final_exam_revision_id)->lockForUpdate()->firstOrFail();
            }

            $lockedExam->update(['status' => Exercise::STATUS_DRAFT, 'published_at' => null]);

            return $lockedExam->fresh(['questions.options', 'draftFinalExamRevision', 'publishedFinalExamRevision']);
        }, 3);

        return response()->json(['data' => $this->adminPayload($exam)]);
    }

    public function certificateSettings(Request $request): JsonResponse
    {
        [, $course] = $this->certificateReadContext($request);

        return response()->json(['data' => $this->certificateSettingsPayload($course)]);
    }

    public function saveCertificateSettings(Request $request): JsonResponse
    {
        [, $course] = $this->certificateManagementContext($request);
        $validated = $request->validate([
            'certificate_enabled' => ['required', 'boolean'], 'certificate_title' => ['nullable', 'string', 'max:255'],
            'certificate_statement' => ['nullable', 'string', 'max:2000'],
            'certificate_signatory_name' => ['nullable', 'string', 'max:255'],
            'certificate_signatory_title' => ['nullable', 'string', 'max:255'],
            'final_exam_policy' => ['sometimes', 'string', Rule::in(Course::FINAL_EXAM_POLICIES)],
        ]);
        $course->update($validated);

        return response()->json(['data' => $this->certificateSettingsPayload($course->fresh())]);
    }

    public function studentStatus(Request $request): JsonResponse
    {
        [$center, $course, $student] = $this->studentContext($request);
        $exam = $this->findExam($center, $course);
        $state = $this->progression->courseFinalExamState($course, $student, $exam);
        $revision = $exam?->publishedFinalExamRevision;

        return response()->json(['data' => [
            'final_exam_policy' => $course->final_exam_policy ?? Course::FINAL_EXAM_NONE,
            'availability' => [
                'enabled' => (bool) $exam?->enabled,
                'published' => (bool) $exam?->isPublished(),
                'published_revision_number' => $revision?->version_number,
            ],
            'exam' => $exam && $revision && $exam->enabled && $exam->isPublished() ? [
                'id' => $exam->id, 'revision_id' => $revision->id, 'version_number' => $revision->version_number,
                'title' => $revision->title, 'instructions' => $revision->instructions,
                'total_points' => (float) $revision->total_points, 'passing_score' => (float) $revision->passing_score,
                'max_attempts' => $revision->max_attempts,
                'questions' => collect($revision->questions_snapshot ?? [])->map(fn ($question): array => [
                    'id' => (int) $question['id'], 'question_type' => $question['question_type'], 'assessment_skill' => $question['assessment_skill'] ?? null, 'prompt' => $question['prompt'],
                    'points' => (float) $question['points'],
                    'options' => collect($question['options'] ?? [])->map(fn ($option): array => [
                        'id' => (int) $option['id'], 'option_text' => $option['option_text'], 'sort_order' => (int) $option['sort_order'],
                    ])->values(),
                ])->values(),
            ] : null,
            'status' => $state['status'], 'reason_code' => $state['reason_code'] ?? null, 'eligible' => $state['eligible'], 'reasons' => $state['reasons'],
            'attempts_remaining' => $state['attempts_remaining'],
            'published_revision_id' => $exam?->published_final_exam_revision_id,
            'active_attempt' => $state['active_attempt'] ? $this->attempts->formatAttemptPayload($state['active_attempt']) : null,
            'latest_attempt' => $state['latest_attempt'] ? $this->attempts->formatAttemptPayload($state['latest_attempt']) : null,
            'certificate' => $state['certificate'] ? $this->studentCertificatePayload($state['certificate']) : null,
        ]]);
    }

    public function start(Request $request): JsonResponse
    {
        [$center, $course, $student] = $this->studentContext($request);
        $exam = $this->findExam($center, $course);
        abort_unless($exam instanceof Exercise, 404, 'Final exam is unavailable.');
        $attempt = $this->attempts->startOrResumeCourseFinalAttempt($request->user(), $course, $exam, $student, $center);

        $status = $attempt->status === ExerciseAttempt::STATUS_GRADED ? 200 : 201;

        return response()->json(['data' => $this->attempts->formatAttemptPayload($attempt)], $status);
    }

    public function attemptStatus(Request $request): JsonResponse
    {
        [$center, $course, $student] = $this->studentContext($request);
        $exam = $this->findExam($center, $course);
        abort_unless($exam instanceof Exercise, 404, 'Final exam not found.');
        $attemptId = $request->route('attempt');
        abort_unless(is_numeric($attemptId) && (int) $attemptId > 0, 404, 'Attempt not found.');
        $attempt = $this->ownedAttempt($center, $course, $student, $exam, (int) $attemptId);

        return response()->json(['data' => $this->attempts->formatAttemptPayload($attempt)]);
    }

    public function saveAnswers(Request $request): JsonResponse
    {
        [$center, $course, $student] = $this->studentContext($request);
        $exam = $this->findExam($center, $course);
        abort_unless($exam instanceof Exercise, 404, 'Final exam not found.');
        $answers = $this->validatedAnswers($request);
        $attemptId = $request->validate(['attempt_id' => ['required', 'integer', 'min:1']])['attempt_id'];
        $attempt = $this->ownedAttempt($center, $course, $student, $exam, (int) $attemptId, true);
        $updated = $this->attempts->saveAnswers($attempt, $answers);

        return response()->json(['data' => $this->attempts->formatAttemptPayload($updated)]);
    }

    public function submit(Request $request): JsonResponse
    {
        [$center, $course, $student] = $this->studentContext($request);
        $exam = $this->findExam($center, $course);
        abort_unless($exam instanceof Exercise, 404, 'Final exam not found.');
        $answers = $this->validatedAnswers($request);
        $attemptId = $request->validate(['attempt_id' => ['required', 'integer', 'min:1']])['attempt_id'];
        $targetAttempt = $this->ownedAttempt($center, $course, $student, $exam, (int) $attemptId);
        $graded = $this->attempts->submitAttempt($targetAttempt, $answers, true);
        $certificate = $graded->passed ? $this->certificates->issueForPassedFinalExam($course, $student, $graded) : null;

        return response()->json(['data' => [
            'attempt' => $this->attempts->formatAttemptPayload($graded),
            'certificate' => $certificate ? $this->studentCertificatePayload($certificate) : null,
        ]]);
    }

    public function history(Request $request): JsonResponse
    {
        [$center, $course, $student] = $this->studentContext($request);

        $exam = $this->findExam($center, $course);

        // A course without a configured final exam has no exam history.
        // Keep the student route valid and return an empty collection.
        if (! ($exam instanceof Exercise)) {
            return response()->json([
                'data' => [],
            ]);
        }

        $history = ExerciseAttempt::query()
            ->where('center_id', $center->id)
            ->where('exercise_id', $exam->id)
            ->where('student_profile_id', $student->id)
            ->whereIn('status', [
                ExerciseAttempt::STATUS_SUBMITTED,
                ExerciseAttempt::STATUS_GRADED,
            ])
            ->with('answers')
            ->orderByDesc('attempt_number')
            ->limit(50)
            ->get();

        return response()->json([
            'data' => $history
                ->map(fn (ExerciseAttempt $item): array => $this->attempts->formatAttemptPayload($item))
                ->values(),
        ]);
    }

    public function verify(string $token): JsonResponse
    {
        $notFound = static fn (): JsonResponse => response()->json([
            'message' => 'Certificate not found.',
        ], 404)->header('Cache-Control', 'no-store, private');

        if (! preg_match('/\A[a-fA-F0-9]{64}\z/', $token)) {
            return $notFound();
        }

        $certificate = Certificate::query()->where('verification_token', $token)->first();
        if (! $certificate) {
            return $notFound();
        }

        return response()->json(['data' => [
            'status' => $certificate->status, 'valid' => $certificate->status === Certificate::STATUS_ISSUED,
            'student_name' => $certificate->student_name_snapshot, 'course_title' => $certificate->course_title_snapshot,
            'center_name' => $certificate->center_name_snapshot, 'issued_at' => $certificate->issued_at->toDateString(),
            'certificate_number' => $certificate->certificate_number,
        ]])->header('Cache-Control', 'no-store, private');
    }

    public function downloadCertificate(Request $request): mixed
    {
        $certificate = (string) $request->route('certificate');
        $center = $request->attributes->get('current_center');
        $user = $request->user();
        if (! $center instanceof Center && $request->route('center') instanceof Center && $user instanceof User && $user->isPlatformAdmin()) {
            $center = $request->route('center');
        }
        abort_unless($center instanceof Center && $user instanceof User && $user->isActive(), 401, 'Authentication required.');
        $record = Certificate::query()->where('center_id', $center->id)->whereKey((int) $certificate)->firstOrFail();
        $ownsCertificate = (int) $record->user_id === (int) $user->id
            && StudentProfile::query()->forCenter((int) $center->id)->whereKey($record->student_profile_id)
                ->where('user_id', $user->id)->where('status', StudentProfile::STATUS_ACTIVE)->exists();
        $isAuthorizedStaff = $user->isPlatformAdmin() || $user->hasRoleInCenter($center, 'center_admin');
        abort_unless($ownsCertificate || $isAuthorizedStaff, 403, 'You cannot download this certificate.');
        abort_unless($record->status === Certificate::STATUS_ISSUED, 410, 'This certificate has been revoked.');

        return response($this->certificatePdf->contents($record), 200, [
            'Content-Disposition' => 'attachment; filename="'.$record->certificate_number.'.pdf"',
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store, no-cache, must-revalidate',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function certificates(Request $request): JsonResponse
    {
        [$center, $course] = $this->certificateReadContext($request);
        $records = Certificate::query()->where('center_id', $center->id)->where('course_id', $course->id)
            ->with(['revision:id,version_number', 'supersedes:id,certificate_number', 'replacement:id,certificate_number,supersedes_certificate_id'])
            ->orderByDesc('issued_at')->paginate(min(max((int) $request->query('per_page', 20), 1), 100));

        return response()->json(['data' => collect($records->items())->map(fn (Certificate $record): array => $this->certificateManagementDto($record)), 'meta' => [
            'current_page' => $records->currentPage(), 'last_page' => $records->lastPage(), 'total' => $records->total(),
        ]]);
    }

    public function revokeCertificate(Request $request): JsonResponse
    {
        [$center, $course] = $this->managementContext($request);
        $user = $request->user();
        abort_unless(
            $user instanceof User && $this->learningAccess->isCenterOperationalAdmin($user, $center),
            403,
            'Center administrator access required.'
        );
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:2000']]);
        $certificate = (string) $request->route('certificate');
        $record = Certificate::query()->where('center_id', $center->id)->where('course_id', $course->id)->whereKey((int) $certificate)->firstOrFail();
        if ($record->status !== Certificate::STATUS_REVOKED) {
            $record->update(['status' => Certificate::STATUS_REVOKED, 'revoked_at' => now(), 'revocation_reason' => $validated['reason'] ?? null]);
        }

        return response()->json(['data' => ['status' => $record->status, 'revoked_at' => $record->revoked_at?->toIso8601String()]]);
    }

    private function managementContext(Request $request): array
    {
        [$center, $course, $user] = $this->resolveManagementTarget($request);
        abort_unless(
            $this->learningAccess->canManageFinalExam($user, $course, $center),
            403,
            'You cannot manage assessments for this course.'
        );

        return [$center, $course];
    }

    private function readManagementContext(Request $request): array
    {
        [$center, $course, $user] = $this->resolveManagementTarget($request);
        abort_unless(
            $this->learningAccess->isAdministrativeViewer($user, $center)
                || $this->learningAccess->canManageFinalExam($user, $course, $center),
            403,
            'You cannot view assessments for this course.'
        );

        return [$center, $course];
    }

    private function resolveManagementTarget(Request $request): array
    {
        $center = $request->attributes->get('current_center');
        $user = $request->user();
        if (! $center instanceof Center && $user instanceof User && $user->isPlatformAdmin()) {
            $centerValue = $request->route('center');
            $center = $centerValue instanceof Center
                ? $centerValue
                : Center::query()->where('slug', (string) $centerValue)->first();
        }
        abort_unless($center instanceof Center && $user instanceof User && $user->isActive(), 401, 'Active center context required.');
        $course = $this->findCourse($request, $center);

        return [$center, $course, $user];
    }

    private function certificateReadContext(Request $request): array
    {
        [$center, $course, $user] = $this->resolveManagementTarget($request);
        abort_unless(
            $this->learningAccess->isAdministrativeViewer($user, $center)
                || $this->learningAccess->canManageCertificateSettings($user, $course, $center),
            403,
            'Certificate issuer settings are restricted to administrators.'
        );

        return [$center, $course];
    }

    private function certificateManagementContext(Request $request): array
    {
        [$center, $course] = $this->managementContext($request);
        $user = $request->user();
        abort_unless(
            $user instanceof User && $this->learningAccess->isCenterOperationalAdmin($user, $center),
            403,
            'Certificate issuer settings are restricted to administrators.'
        );

        return [$center, $course];
    }

    private function certificateManagementDto(Certificate $certificate): array
    {
        return [
            'id' => $certificate->id,
            'certificate_number' => $certificate->certificate_number,
            'student_name' => $certificate->student_name_snapshot,
            'course_title' => $certificate->course_title_snapshot,
            'issued_at' => $certificate->issued_at->toIso8601String(),
            'exam_revision' => $certificate->revision?->version_number,
            'supersedes' => $certificate->supersedes ? [
                'id' => $certificate->supersedes->id,
                'certificate_number' => $certificate->supersedes->certificate_number,
            ] : null,
            'superseded_by' => $certificate->replacement ? [
                'id' => $certificate->replacement->id,
                'certificate_number' => $certificate->replacement->certificate_number,
            ] : null,
            'status' => $certificate->status,
            'revoked_at' => $certificate->revoked_at?->toIso8601String(),
            'download_url' => $certificate->status === Certificate::STATUS_ISSUED
                ? route('api.centers.certificates.download', ['center' => $certificate->center_id, 'certificate' => $certificate->id], false)
                : null,
        ];
    }

    private function studentContext(Request $request): array
    {
        $center = $request->attributes->get('current_center');
        $user = $request->user();
        abort_unless($center instanceof Center && $user instanceof User && $user->isActive() && $center->isActive(), 401, 'Active student account and center required.');
        abort_unless($user->hasRoleInCenter($center, 'student'), 403, 'Student role required.');
        $course = $this->findCourse($request, $center);
        abort_unless($course->isPublished(), 404, 'Published course not found.');
        $student = StudentProfile::query()->forCenter((int) $center->id)->where('user_id', $user->id)
            ->where('status', StudentProfile::STATUS_ACTIVE)->firstOrFail();
        abort_unless(Enrollment::query()->forCenter((int) $center->id)->forStudentProfile($student->id)
            ->forCourseAccess($course, (int) $center->id)->activeAt()->exists(), 403, 'Active course enrollment required.');

        return [$center, $course, $student];
    }

    private function findCourse(Request $request, Center $center): Course
    {
        $value = (string) $request->route('course');
        $query = Course::query()->forCenter((int) $center->id);
        ctype_digit($value) ? $query->whereKey((int) $value) : $query->where('slug', $value);

        return $query->firstOrFail();
    }

    private function findExam(Center $center, Course $course): ?Exercise
    {
        return Exercise::query()
            ->where('center_id', $center->id)
            ->where('course_final_exam_course_id', $course->id)
            ->where('assessment_type', Exercise::TYPE_COURSE_FINAL)
            ->first();
    }

    private function activeAttempt(Center $center, StudentProfile $student, Exercise $exam): ExerciseAttempt
    {
        return ExerciseAttempt::query()->where('center_id', $center->id)->where('student_profile_id', $student->id)
            ->where('exercise_id', $exam->id)->where('status', ExerciseAttempt::STATUS_IN_PROGRESS)->with('answers')->firstOrFail();
    }

    private function ownedAttempt(Center $center, Course $course, StudentProfile $student, Exercise $exam, int $attemptId, bool $inProgressOnly = false): ExerciseAttempt
    {
        $query = ExerciseAttempt::query()->where('center_id', $center->id)->where('student_profile_id', $student->id)
            ->where('exercise_id', $exam->id)->whereHas('courseFinalExamRevision', fn ($revision) => $revision
            ->where('center_id', $center->id)->where('course_id', $course->id)->where('exercise_id', $exam->id));
        if ($inProgressOnly) {
            $query->where('status', ExerciseAttempt::STATUS_IN_PROGRESS);
        }

        return $query->with('answers')->whereKey($attemptId)->firstOrFail();
    }

    private function validatedAnswers(Request $request, bool $required = true): array
    {
        $unknown = array_diff(array_keys($request->all()), ['answers', 'attempt_id']);
        if ($unknown !== []) {
            throw ValidationException::withMessages([(string) reset($unknown) => ['This field is not accepted.']]);
        }

        return $request->validate([
            'answers' => [$required ? 'required' : 'sometimes', 'array'],
            'answers.*' => ['required', 'array:question_id,selected_option_id,selected_option_ids,text_answer,blank_answers'],
            'answers.*.question_id' => ['required', 'integer', 'min:1'], 'answers.*.selected_option_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'answers.*.selected_option_ids' => ['sometimes', 'array', 'max:100'], 'answers.*.selected_option_ids.*' => ['integer', 'min:1'],
            'answers.*.text_answer' => ['sometimes', 'nullable', 'string', 'max:5000'], 'answers.*.blank_answers' => ['sometimes', 'nullable', 'array'],
        ])['answers'] ?? [];
    }

    private function validateQuestionConfigurations(array $questions): void
    {
        $grader = app(ExerciseAnswerGrader::class);
        foreach ($questions as $index => $question) {
            $type = $question['question_type'];
            $options = $question['options'] ?? [];
            $correct = collect($options)->where('is_correct', true)->count();
            if (in_array($type, [Question::TYPE_SINGLE_CHOICE, Question::TYPE_TRUE_FALSE], true)
                && (count($options) < 2 || $correct !== 1 || ($type === Question::TYPE_TRUE_FALSE && count($options) !== 2))) {
                throw ValidationException::withMessages(["questions.{$index}.options" => ['Choice questions require one correct answer; true/false questions require two options.']]);
            }
            if ($type === Question::TYPE_MULTIPLE_SELECT && (count($options) < 2 || $correct < 1)) {
                throw ValidationException::withMessages(["questions.{$index}.options" => ['Multiple-select questions require at least two options and one correct answer.']]);
            }
            if ($type === Question::TYPE_SHORT_ANSWER && $grader->configurationErrors($question['answer_config'] ?? null, true) !== []) {
                throw ValidationException::withMessages(["questions.{$index}.answer_config" => ['A valid answer key is required.']]);
            }
            if ($type === Question::TYPE_FILL_IN_THE_BLANKS
                && ($grader->blankConfigurationErrors($question['answer_config'] ?? null, true) !== []
                    || $grader->promptPlaceholderErrors($question['prompt'], $question['answer_config'] ?? null) !== [])) {
                throw ValidationException::withMessages(["questions.{$index}.answer_config" => ['A valid answer key and prompt placeholders are required.']]);
            }
        }
    }

    private function adminPayload(Exercise $exam): array
    {
        $revision = $exam->draftFinalExamRevision ?? $exam->publishedFinalExamRevision;
        $questions = $revision?->questions()->with('options')->get() ?? collect();

        return [
            'id' => $exam->id, 'status' => $exam->status, 'enabled' => (bool) $exam->enabled,
            'title' => $revision?->title ?? $exam->title,
            'instructions' => $revision?->instructions ?? $exam->instructions,
            'passing_score' => (float) ($revision?->passing_score ?? $exam->passing_score),
            'max_attempts' => $revision?->max_attempts ?? $exam->max_attempts,
            'total_points' => (float) ($revision?->total_points ?? $exam->total_points),
            'result_settings' => Exercise::normalizeResultSettings($revision?->result_settings ?? $exam->resolvedResultSettings()),
            'published_at' => $exam->published_at?->toIso8601String(),
            'draft_version' => $exam->draftFinalExamRevision?->version_number,
            'published_version' => $exam->publishedFinalExamRevision?->version_number,
            'has_draft' => $exam->draft_final_exam_revision_id !== null,
            'course_title' => $exam->course?->title,
            'center_name' => $exam->center?->name,
            'center_logo_url' => $exam->center?->logo_url,
            'questions' => $questions->map(fn ($question): array => [
                'id' => $question->id, 'prompt' => $question->prompt, 'question_type' => $question->question_type,
                'assessment_skill' => $question->assessment_skill,
                'answer_config' => $question->answer_config, 'explanation' => $question->explanation,
                'points' => (float) $question->points, 'sort_order' => $question->sort_order,
                'options' => $question->options->map(fn ($option): array => [
                    'id' => $option->id, 'option_text' => $option->option_text, 'is_correct' => (bool) $option->is_correct, 'sort_order' => $option->sort_order,
                ])->values(),
            ])->values(),
        ];
    }

    private function certificateSettingsPayload(Course $course): array
    {
        return [
            'certificate_enabled' => (bool) $course->certificate_enabled, 'certificate_title' => $course->certificate_title,
            'certificate_statement' => $course->certificate_statement, 'certificate_signatory_name' => $course->certificate_signatory_name,
            'certificate_signatory_title' => $course->certificate_signatory_title,
            'final_exam_policy' => $course->final_exam_policy ?? Course::FINAL_EXAM_NONE,
        ];
    }

    private function studentCertificatePayload(Certificate $certificate): array
    {
        return [
            'status' => $certificate->status, 'certificate_number' => $certificate->certificate_number,
            'issued_at' => $certificate->issued_at->toDateString(),
            'verification_url' => $this->certificatePdf->verificationUrl($certificate),
            'download_url' => route('api.centers.certificates.download', ['center' => $certificate->center_id, 'certificate' => $certificate->id], false),
        ];
    }
}
