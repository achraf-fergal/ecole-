<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\ExerciseAttempt;
use App\Models\PlacementItemReview;
use App\Models\PlacementPilotRun;
use App\Models\PlacementTest;
use App\Models\PlacementTestAssignment;
use App\Models\PlacementTestRevision;
use App\Services\Learning\PlacementPilotAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PlacementPilotController extends Controller
{
    private const CHECKLIST = ['target_alignment', 'objective_alignment', 'linguistic_clarity', 'answer_key', 'distractors', 'fairness_accessibility', 'stimulus_rights_quality'];

    public function runs(Request $request, string $centerSlug, string $placementTest): JsonResponse
    {
        $center = $this->center($request);
        $test = $this->test($center, (int) $placementTest);

        return response()->json(['data' => PlacementPilotRun::query()->forCenter((int) $center->id)->where('placement_test_id', $test->id)->withCount('assignments')->orderByDesc('created_at')->get()->map(fn (PlacementPilotRun $run): array => $this->runPayload($run))]);
    }

    public function createRun(Request $request, string $centerSlug, string $placementTest): JsonResponse
    {
        $center = $this->center($request);
        $test = $this->test($center, (int) $placementTest);
        $data = $request->validate([
            'revision_id' => ['required', 'integer', 'min:1'], 'name' => ['required', 'string', 'max:255'],
            'purpose' => ['required', 'string', 'max:5000'], 'target_population_notes' => ['nullable', 'string', 'max:5000'],
        ]);
        $revision = PlacementTestRevision::query()->where('center_id', $center->id)->where('placement_test_id', $test->id)->whereKey($data['revision_id'])->firstOrFail();
        abort_unless($revision->status === PlacementTestRevision::PUBLISHED, 422, 'Pilot runs require a published immutable revision.');
        $run = PlacementPilotRun::query()->create([
            'center_id' => $center->id, 'placement_test_id' => $test->id, 'placement_test_revision_id' => $revision->id,
            'created_by_user_id' => $request->user()->id, 'name' => $data['name'], 'purpose' => $data['purpose'],
            'target_population_notes' => $data['target_population_notes'] ?? null, 'status' => PlacementPilotRun::DRAFT,
        ]);

        return response()->json(['data' => $this->runPayload($run)], 201);
    }

    public function updateRun(Request $request, string $centerSlug, string $pilotRun): JsonResponse
    {
        $center = $this->center($request);
        $data = $request->validate(['status' => ['required', Rule::in([PlacementPilotRun::OPEN, PlacementPilotRun::CLOSED])]]);
        $run = DB::transaction(function () use ($center, $pilotRun, $data): PlacementPilotRun {
            $candidate = PlacementPilotRun::query()->forCenter((int) $center->id)->whereKey((int) $pilotRun)->firstOrFail();
            $revision = PlacementTestRevision::query()->where('center_id', $center->id)
                ->where('placement_test_id', $candidate->placement_test_id)
                ->whereKey($candidate->placement_test_revision_id)->lockForUpdate()->firstOrFail();
            $locked = PlacementPilotRun::query()->forCenter((int) $center->id)->whereKey((int) $pilotRun)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($locked->status, [PlacementPilotRun::DRAFT, PlacementPilotRun::OPEN], true), 409, 'A closed pilot run cannot be reopened or edited.');
            if ($data['status'] === PlacementPilotRun::OPEN) {
                abort_unless($locked->status === PlacementPilotRun::DRAFT, 409, 'Pilot run is already open.');
                $this->assertQuestionsApprovedForPilot($locked, $revision);
                $locked->update(['status' => PlacementPilotRun::OPEN, 'started_at' => now()]);
            } else {
                abort_unless($locked->status === PlacementPilotRun::OPEN, 409, 'Only an open pilot run can be closed.');
                $locked->update(['status' => PlacementPilotRun::CLOSED, 'closed_at' => now()]);
            }

            return $locked->fresh();
        });

        return response()->json(['data' => $this->runPayload($run)]);
    }

    public function linkAssignments(Request $request, string $centerSlug, string $pilotRun): JsonResponse
    {
        $center = $this->center($request);
        $data = $request->validate(['assignment_ids' => ['required', 'array', 'min:1'], 'assignment_ids.*' => ['required', 'integer', 'distinct']]);
        $assignmentIds = array_map('intval', $data['assignment_ids']);
        sort($assignmentIds);

        $linkedCount = DB::transaction(function () use ($center, $pilotRun, $assignmentIds): int {
            // Read immutable run identity without locking to match start path lock order: Assignments -> PilotRun.
            $candidate = PlacementPilotRun::query()->forCenter((int) $center->id)->whereKey((int) $pilotRun)->firstOrFail();

            $assignments = PlacementTestAssignment::query()
                ->forCenter((int) $center->id)
                ->where('placement_test_id', $candidate->placement_test_id)
                ->where('placement_test_revision_id', $candidate->placement_test_revision_id)
                ->whereIn('id', $assignmentIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            abort_unless($assignments->count() === count($assignmentIds), 422, 'Every assignment must belong to this center, test and pinned revision.');

            $run = PlacementPilotRun::query()->forCenter((int) $center->id)->whereKey($candidate->id)->lockForUpdate()->firstOrFail();
            abort_unless(
                (int) $run->placement_test_id === (int) $candidate->placement_test_id
                    && (int) $run->placement_test_revision_id === (int) $candidate->placement_test_revision_id,
                409,
                'Pilot run identity changed during assignment linking.'
            );
            abort_unless($run->status === PlacementPilotRun::OPEN, 409, 'Assignments can only be linked while the pilot run is open.');

            foreach ($assignments as $assignment) {
                abort_if($assignment->placement_pilot_run_id !== null && (int) $assignment->placement_pilot_run_id !== (int) $run->id, 409, 'An assignment cannot belong to more than one pilot run.');
                if ($assignment->placement_pilot_run_id === null) {
                    $existingAttempt = ExerciseAttempt::query()->forCenter((int) $center->id)->where('placement_test_assignment_id', $assignment->id)->exists();
                    abort_if($existingAttempt, 409, 'Assignments with pre-existing attempts cannot be included in a controlled pilot.');
                }
            }
            PlacementTestAssignment::query()->forCenter((int) $center->id)->whereIn('id', $assignments->pluck('id'))->update(['placement_pilot_run_id' => $run->id]);

            return $assignments->count();
        });

        return response()->json(['data' => ['linked_count' => $linkedCount]]);
    }

    public function report(Request $request, string $centerSlug, string $pilotRun, PlacementPilotAnalyticsService $analytics): JsonResponse
    {
        $center = $this->center($request);
        $this->assertReviewer($center, $request);
        $run = PlacementPilotRun::query()->forCenter((int) $center->id)->whereKey((int) $pilotRun)->with('placementTest')->firstOrFail();

        return response()->json(['data' => $analytics->report($run)]);
    }

    public function coverage(Request $request, string $centerSlug, PlacementPilotAnalyticsService $analytics): JsonResponse
    {
        $center = $this->center($request);
        $this->assertReviewer($center, $request);

        return response()->json(['data' => $analytics->coverage((int) $center->id)]);
    }

    public function createItemReview(Request $request, string $centerSlug, string $placementTest, string $revision): JsonResponse
    {
        $center = $this->center($request);
        $this->assertReviewer($center, $request);
        $test = $this->test($center, (int) $placementTest);
        $data = $request->validate([
            'question_id' => ['required', 'integer', 'min:1'], 'stage' => ['required', Rule::in([PlacementItemReview::STAGE_PRE_PILOT, PlacementItemReview::STAGE_POST_PILOT])],
            'round' => ['required', 'integer', 'min:1', 'max:65535'], 'decision' => ['required', 'string'], 'note' => ['required', 'string', 'max:5000'],
            'checklist' => ['required', 'array'], 'checklist.target_alignment' => ['required', Rule::in(['satisfied', 'needs_attention', 'not_applicable'])],
            'checklist.objective_alignment' => ['required', Rule::in(['satisfied', 'needs_attention', 'not_applicable'])],
            'checklist.linguistic_clarity' => ['required', Rule::in(['satisfied', 'needs_attention', 'not_applicable'])],
            'checklist.answer_key' => ['required', Rule::in(['satisfied', 'needs_attention', 'not_applicable'])],
            'checklist.distractors' => ['required', Rule::in(['satisfied', 'needs_attention', 'not_applicable'])],
            'checklist.fairness_accessibility' => ['required', Rule::in(['satisfied', 'needs_attention', 'not_applicable'])],
            'checklist.stimulus_rights_quality' => ['required', Rule::in(['satisfied', 'needs_attention', 'not_applicable'])],
        ]);
        $allowedDecisions = $data['stage'] === PlacementItemReview::STAGE_PRE_PILOT
            ? ['approved_for_pilot', 'needs_revision', 'rejected'] : ['retain', 'revise', 'retire', 'insufficient_evidence'];
        abort_unless(in_array($data['decision'], $allowedDecisions, true), 422, 'Decision is not valid for the selected review stage.');
        if ($data['stage'] === PlacementItemReview::STAGE_PRE_PILOT) {
            if ($data['decision'] === 'approved_for_pilot') {
                foreach (['target_alignment', 'objective_alignment', 'linguistic_clarity', 'answer_key', 'fairness_accessibility', 'stimulus_rights_quality'] as $criterion) {
                    abort_unless(($data['checklist'][$criterion] ?? null) === 'satisfied', 422, "The {$criterion} criterion must be marked satisfied before approving an item for pilot.");
                }
            }
        }
        $review = DB::transaction(function () use ($center, $test, $revision, $data, $request): PlacementItemReview {
            $revisionModel = PlacementTestRevision::query()->where('center_id', $center->id)
                ->where('placement_test_id', $test->id)->whereKey((int) $revision)->lockForUpdate()->firstOrFail();
            $questionSnapshot = collect($revisionModel->questions_snapshot ?? [])->first(fn (array $question): bool => (int) $question['id'] === (int) $data['question_id']);
            abort_unless(is_array($questionSnapshot), 422, 'Question is not part of this immutable revision.');
            $itemAuthorId = (int) ($questionSnapshot['item_author_user_id'] ?? $test->created_by_user_id ?? 0);
            abort_if($itemAuthorId > 0 && (int) $request->user()->id === $itemAuthorId, 403, 'An item author cannot review their own question.');
            if ($data['stage'] === PlacementItemReview::STAGE_PRE_PILOT && $data['decision'] === 'approved_for_pilot'
                && ! empty($questionSnapshot['options'])) {
                abort_unless(($data['checklist']['distractors'] ?? null) === 'satisfied', 422, 'The distractors criterion must be marked satisfied for items with response options.');
            }

            if ($data['stage'] === PlacementItemReview::STAGE_PRE_PILOT) {
                $hasStartedRun = PlacementPilotRun::query()->forCenter((int) $center->id)
                    ->where('placement_test_revision_id', $revisionModel->id)->whereNotNull('started_at')->exists();
                abort_unless(! $hasStartedRun, 409, 'Pre-pilot reviews are closed after a run starts for this revision.');
            } else {
                $hasClosedCompletedRun = PlacementPilotRun::query()->forCenter((int) $center->id)
                    ->where('placement_test_revision_id', $revisionModel->id)->where('status', PlacementPilotRun::CLOSED)
                    ->whereHas('assignments.results')->exists();
                abort_unless($hasClosedCompletedRun, 409, 'Post-pilot review requires a closed run with at least one completed attempt.');

                $hasOpenRun = PlacementPilotRun::query()->forCenter((int) $center->id)
                    ->where('placement_test_id', $test->id)
                    ->where('placement_test_revision_id', $revisionModel->id)
                    ->where('status', PlacementPilotRun::OPEN)
                    ->exists();
                abort_if($hasOpenRun, 409, 'Post-pilot review cannot start while another pilot run for this revision is still open.');

                $hasInProgressAttempt = ExerciseAttempt::query()->forCenter((int) $center->id)
                    ->where('placement_test_revision_id', $revisionModel->id)
                    ->where('status', ExerciseAttempt::STATUS_IN_PROGRESS)
                    ->whereIn('placement_test_assignment_id', function ($query) use ($center, $revisionModel): void {
                        $query->select('id')
                            ->from('placement_test_assignments')
                            ->where('center_id', $center->id)
                            ->where('placement_test_revision_id', $revisionModel->id)
                            ->whereNotNull('placement_pilot_run_id');
                    })
                    ->exists();
                abort_if($hasInProgressAttempt, 409, 'Post-pilot review must wait until all in-progress pilot attempts for this revision finish.');
            }

            $previousRound = PlacementItemReview::query()->forCenter((int) $center->id)
                ->where('placement_test_revision_id', $revisionModel->id)
                ->where('question_id', (int) $data['question_id'])
                ->where('reviewer_user_id', (int) $request->user()->id)
                ->where('stage', $data['stage'])
                ->max('round');
            abort_if($previousRound !== null && (int) $data['round'] <= (int) $previousRound, 409, 'Review round must be strictly greater than the previous round for this reviewer, question, revision and stage.');

            return PlacementItemReview::query()->create([
                'center_id' => $center->id, 'placement_test_revision_id' => $revisionModel->id, 'question_id' => $data['question_id'],
                'reviewer_user_id' => $request->user()->id, 'stage' => $data['stage'], 'round' => $data['round'], 'checklist' => $data['checklist'],
                'decision' => $data['decision'], 'note' => $data['note'], 'reviewed_at' => now(),
            ]);
        });

        return response()->json(['data' => $this->reviewPayload($review)], 201);
    }

    private function center(Request $request): Center
    {
        $center = $request->attributes->get('current_center');
        abort_unless($center instanceof Center, 404, 'Center not found.');

        return $center;
    }

    private function test(Center $center, int $id): PlacementTest
    {
        return PlacementTest::query()->forCenter((int) $center->id)->whereKey($id)->firstOrFail();
    }

    private function assertReviewer(Center $center, Request $request): void
    {
        $user = $request->user();
        abort_unless($user !== null && $user->isActive() && $user->hasRoleInCenter($center, 'center_admin') && $user->hasRoleInCenter($center, 'assessment_reviewer'), 403, 'Active center admin assessment reviewer role required in this center.');
    }

    private function assertQuestionsApprovedForPilot(PlacementPilotRun $run, PlacementTestRevision $revision): void
    {
        $testCreatorId = (int) PlacementTest::query()->forCenter((int) $run->center_id)
            ->whereKey($run->placement_test_id)->value('created_by_user_id');
        $questions = collect($revision->questions_snapshot ?? []);
        $questionIds = $questions->pluck('id')->map(fn ($id): int => (int) $id);
        $reviews = PlacementItemReview::query()->forCenter((int) $run->center_id)
            ->where('placement_test_revision_id', $run->placement_test_revision_id)
            ->where('stage', PlacementItemReview::STAGE_PRE_PILOT)->whereIn('question_id', $questionIds)
            ->orderBy('round')->orderBy('id')->get()->groupBy('question_id');

        foreach ($questions as $question) {
            $questionId = (int) $question['id'];
            $itemAuthorId = (int) ($question['item_author_user_id'] ?? $testCreatorId);
            $reviewers = ($reviews->get($questionId) ?? collect())->groupBy('reviewer_user_id');
            $independentReviewers = $reviewers->reject(fn ($rows, $reviewerId): bool => (int) $reviewerId === $itemAuthorId);
            abort_unless($independentReviewers->count() >= 2, 409, 'Every revision question needs approval from two distinct reviewers other than that question’s author before a pilot can open.');
            foreach ($independentReviewers as $reviewerRows) {
                $latest = $reviewerRows->last();
                abort_unless($latest->decision === 'approved_for_pilot', 409, 'All latest independent reviewer decisions must approve each question for pilot.');
            }
        }
    }
    private function runPayload(PlacementPilotRun $run): array
    {
        return ['id' => (int) $run->id, 'placement_test_id' => (int) $run->placement_test_id, 'revision_id' => (int) $run->placement_test_revision_id, 'name' => $run->name, 'purpose' => $run->purpose, 'target_population_notes' => $run->target_population_notes, 'status' => $run->status, 'assignment_count' => $run->assignments_count ?? $run->assignments()->count(), 'started_at' => $run->started_at?->toIso8601String(), 'closed_at' => $run->closed_at?->toIso8601String()];
    }

    private function reviewPayload(PlacementItemReview $review): array
    {
        return ['id' => (int) $review->id, 'revision_id' => (int) $review->placement_test_revision_id, 'question_id' => (int) $review->question_id, 'reviewer_user_id' => (int) $review->reviewer_user_id, 'stage' => $review->stage, 'round' => (int) $review->round, 'checklist' => $review->checklist, 'decision' => $review->decision, 'note' => $review->note, 'reviewed_at' => $review->reviewed_at?->toIso8601String()];
    }
}
