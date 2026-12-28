<?php

namespace App\Services\Learning;

use App\Exceptions\ScheduleVersionConflictException;
use App\Models\Center;
use App\Models\Cohort;
use App\Models\CohortSchedule;
use App\Models\CohortScheduleVersion;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CohortScheduleCompatibilityService
{
    public function __construct(
        private CohortScheduleVersionService $versionService,
        private PublishCohortScheduleVersionService $publishService,
    ) {}

    /**
     * Legacy compatibility adapter for PUT /admin/cohorts/{cohort}/schedules.
     *
     * @param  array<int, array<string, mixed>>  $rawSlots
     */
    public function saveSchedules(
        Center $center,
        Cohort $cohort,
        User $actor,
        array $rawSlots,
    ): CohortScheduleVersion {
        if ((int) $cohort->center_id !== (int) $center->id) {
            throw ValidationException::withMessages([
                'cohort_id' => ['Cohort does not belong to this center.'],
            ]);
        }

        $normalizedSlots = $this->versionService->normalizeAndValidateSlots(
            $rawSlots,
            $cohort->course?->study_format === 'online' ? 'online' : 'in_person',
        );
        $this->versionService->assertDeliveryModesAllowed($cohort, $normalizedSlots);

        return DB::transaction(function () use ($center, $cohort, $actor, $normalizedSlots): CohortScheduleVersion {
            /** @var Cohort $lockedCohort */
            $lockedCohort = Cohort::query()
                ->forCenter($center->id)
                ->whereKey($cohort->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($lockedCohort->status, [Cohort::STATUS_COMPLETED, Cohort::STATUS_CANCELLED], true)) {
                throw ValidationException::withMessages([
                    'cohort' => ['Schedules cannot be edited for completed or cancelled cohorts.'],
                ]);
            }

            $draft = CohortScheduleVersion::query()
                ->where('center_id', $center->id)
                ->where('cohort_id', $lockedCohort->id)
                ->where('status', CohortScheduleVersion::STATUS_DRAFT)
                ->lockForUpdate()
                ->with('schedules')
                ->first();

            if ($draft === null) {
                $draft = $this->versionService->createDraft(
                    center: $center,
                    cohort: $lockedCohort,
                    actor: $actor,
                    idempotencyKey: 'compat-'.Str::uuid(),
                );
                $draft->load('schedules');
            }

            $this->assertSuppliedIdentifiersValid($center, $lockedCohort, $draft, $normalizedSlots);

            $mappedSlots = $this->mapLegacySlotsPreservingIdentity($center, $lockedCohort, $draft, $normalizedSlots);

            $updatedDraft = $this->versionService->updateDraft(
                center: $center,
                cohort: $lockedCohort,
                draft: $draft,
                actor: $actor,
                payload: [
                    'lock_version' => (int) $draft->lock_version,
                    'slots' => $mappedSlots,
                ],
            );

            if ($lockedCohort->status === Cohort::STATUS_DRAFT) {
                return $updatedDraft;
            }

            return $this->publishService->publish(
                center: $center,
                cohort: $lockedCohort,
                version: $updatedDraft,
                actor: $actor,
            );
        }, 3);
    }

    /**
     * @param  array<int, array<string, mixed>>  $normalizedSlots
     */
    private function assertSuppliedIdentifiersValid(
        Center $center,
        Cohort $cohort,
        CohortScheduleVersion $draft,
        array $normalizedSlots,
    ): void {
        $draftIds = $draft->schedules->pluck('id')->all();
        $cohortSlotKeys = CohortSchedule::query()
            ->where('center_id', $center->id)
            ->where('cohort_id', $cohort->id)
            ->pluck('slot_key')
            ->all();

        foreach ($normalizedSlots as $index => $slot) {
            if ($slot['id'] !== null && ! in_array($slot['id'], $draftIds, true)) {
                // Also allow passing the copied_from_schedule_id from the published base version, mapping it to the draft clone.
                $draftClone = $draft->schedules->firstWhere('copied_from_schedule_id', $slot['id']);
                if ($draftClone === null) {
                    throw ValidationException::withMessages([
                        "slots.{$index}.id" => ['Supplied schedule id does not belong to this cohort.'],
                    ]);
                }
            }

            if ($slot['slot_key'] !== null && ! in_array($slot['slot_key'], $cohortSlotKeys, true)) {
                throw ValidationException::withMessages([
                    "slots.{$index}.slot_key" => ['Supplied slot_key does not belong to this cohort.'],
                ]);
            }
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $normalizedSlots
     * @return array<int, array<string, mixed>>
     */
    private function mapLegacySlotsPreservingIdentity(
        Center $center,
        Cohort $cohort,
        CohortScheduleVersion $draft,
        array $normalizedSlots,
    ): array {
        $draftSlots = $draft->schedules->values();
        $usedDraftIds = [];

        $slotsWithAssignments = TeachingAssignment::query()
            ->where('center_id', $center->id)
            ->where('cohort_id', $cohort->id)
            ->where('assignment_scope', TeachingAssignment::SCOPE_SCHEDULE)
            ->whereNotNull('cohort_schedule_id')
            ->pluck('cohort_schedule_id')
            ->unique()
            ->all();

        // First pass: resolve explicit id / slot_key matches.
        $resolved = [];
        foreach ($normalizedSlots as $index => $slot) {
            $matched = null;

            if ($slot['id'] !== null) {
                $matched = $draftSlots->firstWhere('id', $slot['id'])
                    ?? $draftSlots->firstWhere('copied_from_schedule_id', $slot['id']);
            } elseif ($slot['slot_key'] !== null) {
                $matched = $draftSlots->firstWhere('slot_key', $slot['slot_key']);
            }

            if ($matched !== null) {
                $usedDraftIds[] = $matched->id;
                $slot['id'] = $matched->id;
                $slot['slot_key'] = $matched->slot_key;
            }

            $resolved[$index] = $slot;
        }

        // Second pass: exact unique matching for legacy clients without IDs.
        foreach ($resolved as $index => $slot) {
            if ($slot['id'] !== null || $slot['slot_key'] !== null) {
                continue;
            }

            $remaining = $draftSlots->reject(static fn (CohortSchedule $candidate): bool => in_array($candidate->id, $usedDraftIds, true));

            $exactMatches = $remaining->filter(static fn (CohortSchedule $candidate): bool => (int) $candidate->day_of_week === $slot['day_of_week']
                && (string) $candidate->start_time === $slot['start_time']
                && (string) $candidate->end_time === $slot['end_time']
                && ($candidate->location_label ?? null) === $slot['location_label']
                && ($candidate->delivery_mode ?? 'in_person') === $slot['delivery_mode'])->values();

            if ($exactMatches->count() === 1) {
                $matched = $exactMatches->first();
                $usedDraftIds[] = $matched->id;
                $resolved[$index]['id'] = $matched->id;
                $resolved[$index]['slot_key'] = $matched->slot_key;

                continue;
            }

            $dayMatches = $remaining->filter(static fn (CohortSchedule $candidate): bool => (int) $candidate->day_of_week === $slot['day_of_week'])->values();

            if ($dayMatches->count() === 1) {
                $matched = $dayMatches->first();
                $usedDraftIds[] = $matched->id;
                $resolved[$index]['id'] = $matched->id;
                $resolved[$index]['slot_key'] = $matched->slot_key;

                continue;
            }

            $ambiguousWithAssignments = $dayMatches->contains(
                static fn (CohortSchedule $candidate): bool => in_array($candidate->id, $slotsWithAssignments, true)
                    || ($candidate->copied_from_schedule_id !== null && in_array($candidate->copied_from_schedule_id, $slotsWithAssignments, true))
            );

            if ($dayMatches->count() > 1 && $ambiguousWithAssignments) {
                throw new ScheduleVersionConflictException(
                    'versioned_editor_required',
                    'Ambiguous slot matching when schedule-level teacher assignments exist; use the versioned schedule editor.',
                    409
                );
            }
        }

        // If unmatched remaining slots have schedule-level teaching assignments, reject ambiguously replaced slots.
        $unmatchedWithAssignments = $draftSlots
            ->reject(static fn (CohortSchedule $candidate): bool => in_array($candidate->id, $usedDraftIds, true))
            ->filter(
                static fn (CohortSchedule $candidate): bool => in_array($candidate->id, $slotsWithAssignments, true)
                    || ($candidate->copied_from_schedule_id !== null && in_array($candidate->copied_from_schedule_id, $slotsWithAssignments, true))
            );

        $hasUnmatchedIncoming = collect($resolved)->contains(static fn (array $slot): bool => $slot['id'] === null && $slot['slot_key'] === null);
        if ($unmatchedWithAssignments->isNotEmpty() && $hasUnmatchedIncoming) {
            throw new ScheduleVersionConflictException(
                'versioned_editor_required',
                'Cannot unambiguously match modified slots with existing schedule-level teacher assignments; use the versioned schedule editor.',
                409
            );
        }

        return array_values($resolved);
    }
}
