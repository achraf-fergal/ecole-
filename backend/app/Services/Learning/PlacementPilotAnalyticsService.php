<?php

namespace App\Services\Learning;

use App\Models\ExerciseAttempt;
use App\Models\PlacementItemReview;
use App\Models\PlacementPilotRun;
use App\Models\PlacementTestAssignment;
use App\Models\PlacementTestRevision;
use App\Models\Question;
use Illuminate\Support\Collection;

class PlacementPilotAnalyticsService
{
    /** Aggregate answers from immutable attempt snapshots; no student identifiers leave this service. */
    public function report(PlacementPilotRun $run): array
    {
        $run->loadMissing('placementTest.language');
        $attempts = ExerciseAttempt::query()->forCenter((int) $run->center_id)
            ->where('placement_test_id', $run->placement_test_id)
            ->where('placement_test_revision_id', $run->placement_test_revision_id)
            ->whereIn('placement_test_assignment_id', $run->assignments()->select('id'))
            ->with('answers')->orderBy('submitted_at')->orderBy('id')->get();
        $completed = $attempts->filter(fn (ExerciseAttempt $attempt): bool => in_array($attempt->status, [ExerciseAttempt::STATUS_SUBMITTED, ExerciseAttempt::STATUS_GRADED], true) && $attempt->submitted_at !== null);
        $firstByStudent = $completed->groupBy('student_profile_id')->map(fn (Collection $items): ExerciseAttempt => $items->sortBy(fn (ExerciseAttempt $item): string => $item->submitted_at->format('Y-m-d H:i:s.u').'-'.str_pad((string) $item->id, 20, '0', STR_PAD_LEFT))->first());
        $firstIds = $firstByStudent->map(fn (ExerciseAttempt $attempt): int => (int) $attempt->id)->all();
        $retakes = $completed->reject(fn (ExerciseAttempt $attempt): bool => in_array((int) $attempt->id, $firstIds, true));
        $incomplete = $attempts->filter(fn (ExerciseAttempt $attempt): bool => $attempt->status === ExerciseAttempt::STATUS_IN_PROGRESS);
        $assignmentCount = PlacementTestAssignment::query()->forCenter((int) $run->center_id)->where('placement_pilot_run_id', $run->id)->count();
        $revision = $run->revision;
        $questionSnapshots = collect($revision->questions_snapshot ?? [])->keyBy(fn (array $question): int => (int) $question['id']);
        // Candidate exposure is measured from immutable attempt-answer rows created
        // when the candidate's attempt is initialized. This is distinct from bank
        // usage (question imports) and does not claim a per-question view event.
        $exposureRows = $attempts->flatMap(fn (ExerciseAttempt $attempt) => $attempt->answers->map(fn ($answer) => [
            'question_id' => (int) $answer->question_id,
            'attempt_id' => (int) $attempt->id,
            'student_profile_id' => (int) $attempt->student_profile_id,
        ]))->groupBy('question_id');
        $sourceRevisionIds = collect($revision->questions_snapshot ?? [])
            ->pluck('source_placement_item_bank_revision_id')->filter()->map(fn ($id): int => (int) $id)->unique();
        $usageBySourceRevision = $sourceRevisionIds->isEmpty() ? collect() : Question::query()->forCenter((int) $run->center_id)
            ->whereIn('source_placement_item_bank_revision_id', $sourceRevisionIds)
            ->selectRaw('source_placement_item_bank_revision_id, COUNT(DISTINCT exercise_id) as usage_count')
            ->groupBy('source_placement_item_bank_revision_id')
            ->pluck('usage_count', 'source_placement_item_bank_revision_id');
        $stimuliById = collect($revision->stimuli_snapshot ?? [])->keyBy(fn (array $stimulus): int => (int) $stimulus['id']);
        $revisionReviews = PlacementItemReview::query()->forCenter((int) $run->center_id)
            ->where('placement_test_revision_id', $run->placement_test_revision_id)
            ->orderBy('round')->orderBy('id')->get();
        $itemRows = [];
        foreach ($questionSnapshots as $questionId => $question) {
            $responses = [];
            foreach ($firstByStudent as $attempt) {
                $responses[] = $attempt->answers->first(fn ($answer): bool => (int) $answer->question_id === (int) $questionId);
            }
            $scores = array_map(static function ($answer): float {
                if ($answer === null || (float) $answer->points_possible <= 0) {
                    return 0.0;
                }

                return max(0.0, min(1.0, (float) $answer->points_awarded / (float) $answer->points_possible));
            }, $responses);
            $answeredScores = [];
            foreach ($responses as $answer) {
                if ($answer === null || $this->unanswered($answer) || (float) $answer->points_possible <= 0) {
                    continue;
                }
                $answeredScores[] = max(0.0, min(1.0, (float) $answer->points_awarded / (float) $answer->points_possible));
            }
            $facility = count($scores) ? array_sum($scores) / count($scores) : null;
            $answeredFacility = count($answeredScores) ? array_sum($answeredScores) / count($answeredScores) : null;
            $skill = (string) ($question['assessment_skill'] ?? 'unclassified');
            $itemRestPairs = [];
            foreach ($firstByStudent as $attempt) {
                $sum = 0.0;
                $count = 0;
                $itemAnswer = $attempt->answers->first(fn ($answer): bool => (int) $answer->question_id === (int) $questionId);
                $itemScore = $itemAnswer === null || (float) $itemAnswer->points_possible <= 0 || $itemAnswer->points_awarded === null
                    ? 0.0 : max(0.0, min(1.0, (float) $itemAnswer->points_awarded / (float) $itemAnswer->points_possible));
                foreach ($attempt->answers as $answer) {
                    if ((int) $answer->question_id === (int) $questionId || $answer->assessment_skill_snapshot !== $skill) {
                        continue;
                    }
                    $denominator = (float) $answer->points_possible;
                    $sum += $denominator > 0 && $answer->points_awarded !== null ? max(0.0, min(1.0, (float) $answer->points_awarded / $denominator)) : 0.0;
                    $count++;
                }
                if ($count > 0) {
                    $itemRestPairs[] = [$itemScore, $sum];
                }
            }
            $correlation = $this->correlation($itemRestPairs);
            $answered = count(array_filter($responses, fn ($answer): bool => $answer !== null && ! $this->unanswered($answer)));
            $options = [];
            if (in_array($question['question_type'] ?? '', ['single_choice', 'true_false', 'multiple_select'], true)) {
                $keySnapshot = collect($responses)->first(fn ($answer): bool => $answer !== null);
                $optionSnapshots = $keySnapshot?->options_snapshot ?? ($question['options'] ?? []);
                $correctOptionIds = $keySnapshot === null
                    ? collect($optionSnapshots)->filter(fn (array $option): bool => (bool) ($option['is_correct'] ?? false))->pluck('id')->map(fn ($id): int => (int) $id)->all()
                    : array_values(array_unique(array_merge(
                        array_map('intval', $keySnapshot->correct_option_ids_snapshot ?? []),
                        $keySnapshot->correct_option_id_snapshot === null ? [] : [(int) $keySnapshot->correct_option_id_snapshot]
                    )));
                foreach ($optionSnapshots as $option) {
                    $optionId = (int) ($option['id'] ?? 0);
                    $selected = count(array_filter($responses, fn ($answer): bool => $answer !== null && $this->selected($answer, $optionId)));
                    $options[] = ['option_id' => $optionId, 'text' => (string) ($option['option_text'] ?? ''), 'is_correct' => in_array($optionId, $correctOptionIds, true), 'selected_count' => $selected, 'n' => count($firstByStudent), 'proportion_of_completed' => count($firstByStudent) ? $selected / count($firstByStudent) : null];
                }
            }
            $stimulusId = isset($question['placement_stimulus_id']) ? (int) $question['placement_stimulus_id'] : null;
            $stimulus = $stimulusId === null ? null : ($stimuliById->get($stimulusId)['title'] ?? null);
            $reviewRows = $revisionReviews->where('question_id', $questionId)->sortBy([['round', 'asc'], ['id', 'asc']])->values();
            $itemRows[] = [
                'identity' => ['center_id' => (int) $run->center_id, 'revision_id' => (int) $run->placement_test_revision_id, 'question_id' => (int) $questionId],
                'prompt' => (string) ($question['prompt'] ?? ''), 'skill' => $skill,
                'task_type' => $question['placement_task_type'] ?? null,
                'target_cefr_code' => $question['target_cefr_code'] ?? null,
                'stimulus' => $stimulus === null ? null : ['id' => $stimulusId, 'title' => $stimulus],
                'usage' => [
                    'bank_import_count' => isset($question['source_placement_item_bank_revision_id'])
                        ? (int) ($usageBySourceRevision->get((int) $question['source_placement_item_bank_revision_id']) ?? 0) : 0,
                    'source_bank_revision_id' => $question['source_placement_item_bank_revision_id'] ?? null,
                ],
                'candidate_exposure' => [
                    'attempt_exposure_count' => $exposureRows->get((int) $questionId, collect())->count(),
                    'distinct_candidate_count' => $exposureRows->get((int) $questionId, collect())->pluck('student_profile_id')->unique()->count(),
                    'incomplete_attempt_exposure_count' => $exposureRows->get((int) $questionId, collect())->filter(fn (array $row): bool => $incomplete->contains(fn (ExerciseAttempt $attempt): bool => (int) $attempt->id === $row['attempt_id']))->count(),
                ],
                'n' => count($firstByStudent),
                'facility' => $facility === null ? null : ['value' => $facility, 'ci95' => $this->facilityInterval($scores, (string) ($question['question_type'] ?? '')), 'ci_reason' => $this->facilityInterval($scores, (string) ($question['question_type'] ?? '')) === null ? 'Wilson intervals are shown only for dichotomous single-choice or true/false item scores.' : null],
                'answered_facility' => $answeredFacility === null ? null : ['value' => $answeredFacility, 'ci95' => $this->facilityInterval($answeredScores, (string) ($question['question_type'] ?? '')), 'ci_reason' => $this->facilityInterval($answeredScores, (string) ($question['question_type'] ?? '')) === null ? 'Wilson intervals are shown only for dichotomous single-choice or true/false item scores.' : null],
                'corrected_item_rest' => $correlation, 'unanswered_count' => count($responses) - $answered,
                'omission_proportion' => count($responses) ? (count($responses) - $answered) / count($responses) : null,
                'options' => $options, 'reviews' => $reviewRows->map(fn (PlacementItemReview $review): array => $this->reviewPayload($review))->values(),
            ];
        }

        $completedCount = $completed->count();
        $skillBreakdown = collect($itemRows)->groupBy('skill')->map(fn (Collection $items): array => $this->groupSummary($items, count($firstByStudent)))->all();
        $cefrBreakdown = collect($itemRows)->groupBy(fn (array $item): string => (string) ($item['target_cefr_code'] ?? 'unclassified').' · '.$item['skill'].' · '.(string) ($item['task_type'] ?? 'unclassified'))->map(fn (Collection $items): array => ['target_cefr_code' => $items->first()['target_cefr_code'], 'skill' => $items->first()['skill'], 'task_type' => $items->first()['task_type'], ...$this->groupSummary($items, count($firstByStudent))])->all();
        $taskTypeBreakdown = collect($itemRows)->groupBy(fn (array $item): string => (string) ($item['task_type'] ?? 'unclassified'))->map(fn (Collection $items): array => ['task_type' => $items->first()['task_type'], 'skill' => $items->first()['skill'], ...$this->groupSummary($items, count($firstByStudent))])->all();
        $stimulusBreakdown = collect($itemRows)->filter(fn (array $item): bool => $item['stimulus'] !== null)->groupBy(fn (array $item): string => $item['stimulus']['id'].' · '.$item['target_cefr_code'].' · '.$item['skill'])->map(fn (Collection $items): array => ['stimulus' => $items->first()['stimulus'], 'target_cefr_code' => $items->first()['target_cefr_code'], 'skill' => $items->first()['skill'], ...$this->groupSummary($items, count($firstByStudent))])->values();

        return [
            'pilot_run' => ['id' => (int) $run->id, 'name' => $run->name, 'status' => $run->status, 'test_id' => (int) $run->placement_test_id, 'revision_id' => (int) $run->placement_test_revision_id, 'language_id' => (int) $run->placementTest->language_id, 'language' => $run->placementTest->language?->only(['id', 'code', 'name'])],
            'population' => ['assigned_students' => $assignmentCount, 'completed_attempts' => $completedCount, 'first_attempt_students' => count($firstByStudent), 'first_attempt_mean_percentage' => $firstByStudent->filter(fn (ExerciseAttempt $attempt): bool => $attempt->percentage !== null)->avg('percentage'), 'retake_attempts' => $retakes->count(), 'retake_mean_percentage' => $retakes->filter(fn (ExerciseAttempt $attempt): bool => $attempt->percentage !== null)->avg('percentage'), 'incomplete_attempts' => $incomplete->count(), 'completion_rate' => $assignmentCount ? count($firstByStudent) / $assignmentCount : null],
            'selection_rule' => 'Primary CTT includes the earliest completed attempt per student for this pinned revision, ordered by submitted_at then attempt id. Incomplete attempts and later retakes are reported separately.',
            'warnings' => ['CTT statistics are descriptive prompts for expert review, not automatic item decisions.', 'This multi-skill, multi-level assessment weakens one-dimensional CTT assumptions. No pooled reliability coefficient is reported.', 'No minimum pilot sample size is defined by this application; pilot statistics must be treated as descriptive until a qualified assessment specialist defines and evaluates sample adequacy.', 'Facility is reported both across completed first attempts (omissions score zero) and among answered responses only; omission is also reported separately.', 'Candidate exposure counts item answer snapshots delivered when an attempt is initialized; it is distinct from bank import usage. Per-question viewport visibility, dwell time and response time are not captured.'],
            'breakdowns' => ['language' => $run->placementTest->language?->only(['id', 'code', 'name']), 'revision_id' => (int) $run->placement_test_revision_id, 'skill' => $skillBreakdown, 'target_cefr' => $cefrBreakdown, 'task_type' => $taskTypeBreakdown, 'shared_stimulus' => $stimulusBreakdown],
            'items' => $itemRows,
        ];
    }

    public function coverage(int $centerId): array
    {
        $codes = ['Pre-A1', 'A1', 'A2', 'B1', 'B2', 'C1', 'C2'];
        $skills = ['grammar', 'vocabulary', 'reading', 'listening'];
        $revisions = PlacementTestRevision::query()->where('center_id', $centerId)->with('placementTest')->get();
        $rows = [];
        foreach ($revisions as $revision) {
            $questions = collect($revision->questions_snapshot ?? []);
            $revisionReviews = PlacementItemReview::query()->forCenter($centerId)
                ->where('placement_test_revision_id', $revision->id)
                ->orderBy('round')->orderBy('id')->get();
            $latestPostPilotDecisions = $revisionReviews->where('stage', PlacementItemReview::STAGE_POST_PILOT)
                ->groupBy('question_id')
                ->map(fn (Collection $questionReviews): Collection => $questionReviews->groupBy('reviewer_user_id')
                    ->map(fn (Collection $reviewerReviews): PlacementItemReview => $reviewerReviews->sortBy([['round', 'asc'], ['id', 'asc']])->last()));
            $revisionRunIds = PlacementPilotRun::query()->forCenter($centerId)->where('placement_test_revision_id', $revision->id)->pluck('id');
            $pilotAssignmentIds = PlacementTestAssignment::query()->forCenter($centerId)
                ->whereIn('placement_pilot_run_id', $revisionRunIds)->select('id');
            $completedStudentCount = ExerciseAttempt::query()->forCenter($centerId)
                ->whereIn('placement_test_assignment_id', $pilotAssignmentIds)
                ->whereIn('status', [ExerciseAttempt::STATUS_SUBMITTED, ExerciseAttempt::STATUS_GRADED])
                ->whereNotNull('submitted_at')->distinct()->count('student_profile_id');
            $revisionPiloted = $completedStudentCount > 0;
            $testCreatorId = (int) ($revision->placementTest->created_by_user_id ?? 0);
            $latestPrePilotDecisions = $revisionReviews->where('stage', PlacementItemReview::STAGE_PRE_PILOT)
                ->groupBy('question_id')
                ->map(fn (Collection $questionReviews): Collection => $questionReviews->groupBy('reviewer_user_id')
                    ->map(fn (Collection $reviewerReviews): PlacementItemReview => $reviewerReviews->sortBy([['round', 'asc'], ['id', 'asc']])->last()));

            foreach ($skills as $skill) {
                foreach ($codes as $code) {
                    $levelItems = $questions->filter(fn (array $question): bool => ($question['assessment_skill'] ?? null) === $skill && strtoupper((string) ($question['target_cefr_code'] ?? '')) === strtoupper($code));
                    $taskTypes = $levelItems->pluck('placement_task_type')->filter()->unique()->values();
                    if ($taskTypes->isEmpty()) {
                        $taskTypes = collect(['unclassified']);
                    }
                    foreach ($taskTypes as $taskType) {
                        $items = $levelItems->filter(fn (array $item): bool => (string) ($item['placement_task_type'] ?? 'unclassified') === $taskType);
                        $reviewedCount = $items->filter(function (array $item) use ($latestPrePilotDecisions, $testCreatorId): bool {
                            $itemAuthorId = (int) ($item['item_author_user_id'] ?? $testCreatorId);
                            $reviewerDecisions = $latestPrePilotDecisions->get($item['id']) ?? collect();
                            $independent = $reviewerDecisions->reject(fn (PlacementItemReview $review, $reviewerId): bool => (int) $reviewerId === $itemAuthorId);

                            return $independent->count() >= 2
                                && $independent->every(fn (PlacementItemReview $review): bool => $review->decision === 'approved_for_pilot');
                        })->count();
                        $retainedCount = $items->filter(function (array $item) use ($latestPostPilotDecisions, $testCreatorId): bool {
                            $itemAuthorId = (int) ($item['item_author_user_id'] ?? $testCreatorId);
                            $reviewerDecisions = $latestPostPilotDecisions->get($item['id']) ?? collect();
                            $independent = $reviewerDecisions->reject(fn (PlacementItemReview $review, $reviewerId): bool => (int) $reviewerId === $itemAuthorId);

                            return $independent->isNotEmpty()
                                && $independent->every(fn (PlacementItemReview $review): bool => $review->decision === 'retain');
                        })->count();
                        $cellHasPilotData = $items->isNotEmpty() && $revisionPiloted;
                        $rows[] = [
                            'language_id' => (int) $revision->placementTest->language_id,
                            'revision_id' => (int) $revision->id,
                            'revision_status' => $revision->status,
                            'cefr_code' => $code,
                            'skill' => $skill,
                            'task_type' => $taskType,
                            'question_count' => $items->count(),
                            'draft_count' => $revision->status === 'draft' ? $items->count() : 0,
                            'reviewed_count' => $reviewedCount,
                            'approved_for_pilot_count' => $reviewedCount,
                            'piloted' => $cellHasPilotData,
                            'has_completed_pilot_data' => $cellHasPilotData,
                            'completed_student_count' => $cellHasPilotData ? $completedStudentCount : 0,
                            'evidence_status' => $cellHasPilotData ? 'descriptive_only' : 'no_completed_attempts',
                            'retained_count' => $retainedCount,
                        ];
                    }
                }
            }
        }

        return ['cefr_codes' => $codes, 'skills' => $skills, 'rows' => $rows];
    }

    private function unanswered($answer): bool
    {
        if ($answer->question_type_snapshot === 'fill_in_the_blanks') {
            $blankAnswers = $answer->text_answer !== null ? json_decode((string) $answer->text_answer, true) : null;

            return ! is_array($blankAnswers) || collect($blankAnswers)->every(fn ($value): bool => $value === null || trim((string) $value) === '');
        }

        return $answer->selected_option_id === null && (empty($answer->selected_option_ids)) && ($answer->text_answer === null || trim((string) $answer->text_answer) === '');
    }

    private function groupSummary(Collection $items, int $studentCount): array
    {
        $facilities = $items->pluck('facility.value')->filter(fn ($value): bool => $value !== null);
        $answeredFacilities = $items->pluck('answered_facility.value')->filter(fn ($value): bool => $value !== null);

        return [
            'question_count' => $items->count(),
            'student_n_per_item' => $studentCount,
            'student_item_observations' => $items->count() * $studentCount,
            'mean_item_facility' => $facilities->isNotEmpty() ? $facilities->avg() : null,
            'mean_answered_item_facility' => $answeredFacilities->isNotEmpty() ? $answeredFacilities->avg() : null,
        ];
    }
    private function selected($answer, int $optionId): bool
    {
        return (int) $answer->selected_option_id === $optionId || in_array($optionId, array_map('intval', $answer->selected_option_ids ?? []), true);
    }

    private function facilityInterval(array $scores, string $questionType): ?array
    {
        $n = count($scores);
        if (! in_array($questionType, ['single_choice', 'true_false'], true)
            || $n < 1 || count(array_filter($scores, fn (float $score): bool => $score !== 0.0 && $score !== 1.0)) > 0) {
            return null;
        }
        $p = array_sum($scores) / $n;
        $z = 1.959963984540054;
        $denom = 1 + ($z * $z / $n);
        $center = ($p + $z * $z / (2 * $n)) / $denom;
        $half = ($z * sqrt(($p * (1 - $p) / $n) + ($z * $z / (4 * $n * $n)))) / $denom;

        return ['method' => 'Wilson 95% interval for dichotomous normalized item scores', 'lower' => max(0.0, $center - $half), 'upper' => min(1.0, $center + $half)];
    }

    private function correlation(array $pairs): array
    {
        $n = count($pairs);
        if ($n < 3) {
            return ['value' => null, 'n' => $n, 'reason' => 'At least three paired responses are required.'];
        }
        $xs = array_column($pairs, 0);
        $ys = array_column($pairs, 1);
        $meanX = array_sum($xs) / $n;
        $meanY = array_sum($ys) / $n;
        $cov = $varX = $varY = 0.0;
        foreach ($pairs as [$x, $y]) {
            $dx = $x - $meanX;
            $dy = $y - $meanY;
            $cov += $dx * $dy;
            $varX += $dx * $dx;
            $varY += $dy * $dy;
        }
        if ($varX == 0.0 || $varY == 0.0) {
            return ['value' => null, 'n' => $n, 'reason' => 'Correlation is undefined because item or within-skill rest scores have zero variance.'];
        }

        $correlation = $cov / sqrt($varX * $varY);
        $interval = null;
        $intervalReason = null;
        if ($n < 4 || abs($correlation) >= 1.0) {
            $intervalReason = $n < 4 ? 'Fisher z intervals require at least four paired observations.' : 'Fisher z interval is undefined for a perfect sample correlation.';
        } else {
            $fisher = atanh($correlation);
            $margin = 1.959963984540054 / sqrt($n - 3);
            $interval = ['method' => 'Fisher z 95% interval for Pearson correlation', 'lower' => tanh($fisher - $margin), 'upper' => tanh($fisher + $margin)];
        }

        return ['value' => $correlation, 'n' => $n, 'reason' => null, 'ci95' => $interval, 'ci_reason' => $intervalReason];
    }

    private function reviewPayload(PlacementItemReview $review): array
    {
        return ['id' => (int) $review->id, 'reviewer_user_id' => (int) $review->reviewer_user_id, 'stage' => $review->stage, 'round' => (int) $review->round, 'checklist' => $review->checklist, 'decision' => $review->decision, 'note' => $review->note, 'reviewed_at' => $review->reviewed_at?->toIso8601String()];
    }
}
