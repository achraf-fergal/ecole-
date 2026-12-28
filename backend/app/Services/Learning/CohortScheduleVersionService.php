<?php

namespace App\Services\Learning;

use App\Exceptions\ScheduleVersionConflictException;
use App\Models\Center;
use App\Models\Cohort;
use App\Models\CohortSchedule;
use App\Models\CohortScheduleVersion;
use App\Models\TeachingAssignment;
use App\Models\User;
use DateTimeZone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CohortScheduleVersionService
{
    /**
     * Create one Draft schedule version per Cohort with strict idempotency and base-version cloning.
     *
     * @param  array<string, mixed>  $payload
     */
    public function createDraft(
        Center $center,
        Cohort $cohort,
        User $actor,
        string $idempotencyKey,
        array $payload = [],
    ): CohortScheduleVersion {
        $normalizedKey = trim($idempotencyKey);
        if ($normalizedKey === '' || mb_strlen($normalizedKey) > 120) {
            throw ValidationException::withMessages([
                'idempotency_key' => ['A valid Idempotency-Key header (1-120 characters) is required.'],
            ]);
        }

        if ((int) $cohort->center_id !== (int) $center->id) {
            throw ValidationException::withMessages([
                'cohort_id' => ['Cohort does not belong to this center.'],
            ]);
        }

        $timezone = $this->resolveValidatedTimezone($center);
        $effectiveFromDate = $this->validateOptionalDate($payload['effective_from_date'] ?? null, 'effective_from_date');
        $baseVersionId = isset($payload['base_version_id']) ? (int) $payload['base_version_id'] : null;
        $notes = isset($payload['notes']) ? trim((string) $payload['notes']) : null;
        if ($notes === '') {
            $notes = null;
        }

        $normalizedSlots = array_key_exists('slots', $payload)
            ? $this->normalizeAndValidateSlots(
                is_array($payload['slots']) ? $payload['slots'] : [],
                $this->defaultDeliveryMode($cohort),
            )
            : null;
        if ($normalizedSlots !== null) {
            $this->assertDeliveryModesAllowed($cohort, $normalizedSlots);
        }

        $requestHash = $this->computeRequestHash([
            'effective_from_date' => $effectiveFromDate,
            'base_version_id' => $baseVersionId,
            'notes' => $notes,
            'slots' => $normalizedSlots,
        ]);

        return DB::transaction(function () use (
            $center,
            $cohort,
            $actor,
            $normalizedKey,
            $requestHash,
            $timezone,
            $effectiveFromDate,
            $baseVersionId,
            $notes,
            $normalizedSlots
        ): CohortScheduleVersion {
            /** @var Cohort $lockedCohort */
            $lockedCohort = Cohort::query()
                ->forCenter($center->id)
                ->whereKey($cohort->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($lockedCohort->status, [Cohort::STATUS_COMPLETED, Cohort::STATUS_CANCELLED], true)) {
                throw ValidationException::withMessages([
                    'cohort' => ['Schedule versions cannot be created for completed or cancelled cohorts.'],
                ]);
            }

            $existingByKey = CohortScheduleVersion::query()
                ->where('center_id', $center->id)
                ->where('cohort_id', $lockedCohort->id)
                ->where('create_request_key', $normalizedKey)
                ->lockForUpdate()
                ->first();

            if ($existingByKey !== null) {
                if (hash_equals((string) $existingByKey->create_request_hash, $requestHash)) {
                    return $existingByKey->load('schedules');
                }

                throw new ScheduleVersionConflictException(
                    'idempotency_key_reused',
                    'Idempotency-Key was already used with a different request payload.',
                    409
                );
            }

            $existingDraft = CohortScheduleVersion::query()
                ->where('center_id', $center->id)
                ->where('cohort_id', $lockedCohort->id)
                ->where('status', CohortScheduleVersion::STATUS_DRAFT)
                ->lockForUpdate()
                ->first();

            if ($existingDraft !== null) {
                throw new ScheduleVersionConflictException(
                    'draft_exists',
                    'A draft schedule version already exists for this cohort.',
                    409,
                    ['existing_draft_id' => $existingDraft->id]
                );
            }

            $baseVersion = $this->resolveBaseVersionAtProposedDate($center, $lockedCohort, $timezone, $effectiveFromDate);

            if ($baseVersionId !== null && $baseVersion?->id !== $baseVersionId) {
                throw new ScheduleVersionConflictException(
                    'stale_base',
                    'The specified base schedule version is no longer the latest effective version.',
                    409,
                    ['current_base_version_id' => $baseVersion?->id]
                );
            }

            $nextVersionNumber = ((int) CohortScheduleVersion::query()
                ->where('center_id', $center->id)
                ->where('cohort_id', $lockedCohort->id)
                ->lockForUpdate()
                ->max('version_number')) + 1;

            /** @var CohortScheduleVersion $draft */
            $draft = CohortScheduleVersion::query()->create([
                'center_id' => $center->id,
                'cohort_id' => $lockedCohort->id,
                'version_number' => $nextVersionNumber,
                'status' => CohortScheduleVersion::STATUS_DRAFT,
                'lock_version' => 1,
                'timezone_snapshot' => $timezone,
                'effective_from_date' => $effectiveFromDate,
                'copied_from_version_id' => $baseVersion?->id,
                'create_request_key' => $normalizedKey,
                'create_request_hash' => $requestHash,
                'notes' => $notes,
                'created_by_user_id' => $actor->id,
                'is_baseline_backfill' => false,
            ]);

            $clonedSlotMap = [];

            if ($normalizedSlots !== null) {
                $clonedSlotMap = $this->insertSlotsForNewDraft($center, $lockedCohort, $draft, $normalizedSlots, $baseVersion);
            } elseif ($baseVersion !== null) {
                $baseVersion->loadMissing('schedules');
                foreach ($baseVersion->schedules as $sourceSlot) {
                    $createdSlot = CohortSchedule::query()->create([
                        'center_id' => $center->id,
                        'cohort_id' => $lockedCohort->id,
                        'schedule_version_id' => $draft->id,
                        'slot_key' => $sourceSlot->slot_key,
                        'copied_from_schedule_id' => $sourceSlot->id,
                        'day_of_week' => $sourceSlot->day_of_week,
                        'start_time' => $sourceSlot->start_time,
                        'end_time' => $sourceSlot->end_time,
                        'location_label' => $sourceSlot->location_label,
                        'delivery_mode' => $lockedCohort->course?->study_format === 'online'
                            ? 'online'
                            : $sourceSlot->delivery_mode,
                    ]);
                    $clonedSlotMap[(int) $sourceSlot->id] = $createdSlot;
                }
            }

            if ($baseVersion !== null && $clonedSlotMap !== []) {
                $this->cloneScheduleAssignmentsToDraft(
                    center: $center,
                    cohort: $lockedCohort,
                    baseVersion: $baseVersion,
                    clonedSlotMap: $clonedSlotMap,
                    actor: $actor,
                    timezone: $timezone,
                    destEffectiveFromDate: $effectiveFromDate,
                );
            }

            $freshDraft = $draft->fresh(['schedules']);
            $freshDraft->wasRecentlyCreated = true;

            return $freshDraft;
        }, 3);
    }

    /**
     * Update an existing Draft schedule version with optimistic concurrency via lock_version.
     *
     * @param  array<string, mixed>  $payload
     */
    public function updateDraft(
        Center $center,
        Cohort $cohort,
        CohortScheduleVersion $draft,
        User $actor,
        array $payload,
    ): CohortScheduleVersion {
        if ((int) $cohort->center_id !== (int) $center->id) {
            throw ValidationException::withMessages([
                'cohort_id' => ['Cohort does not belong to this center.'],
            ]);
        }

        if (! isset($payload['lock_version']) || ! is_numeric($payload['lock_version']) || (int) $payload['lock_version'] < 1) {
            throw ValidationException::withMessages([
                'lock_version' => ['A valid lock_version is required to update a draft schedule version.'],
            ]);
        }

        $expectedLockVersion = (int) $payload['lock_version'];
        $hasEffectiveFrom = array_key_exists('effective_from_date', $payload);
        $effectiveFromDate = $hasEffectiveFrom
            ? $this->validateOptionalDate($payload['effective_from_date'], 'effective_from_date')
            : null;
        $hasNotes = array_key_exists('notes', $payload);
        $notes = $hasNotes ? (trim((string) ($payload['notes'] ?? '')) ?: null) : null;
        $hasSlots = array_key_exists('slots', $payload);
        $normalizedSlots = $hasSlots
            ? $this->normalizeAndValidateSlots(
                is_array($payload['slots']) ? $payload['slots'] : [],
                $this->defaultDeliveryMode($cohort),
            )
            : null;
        if ($normalizedSlots !== null) {
            $this->assertDeliveryModesAllowed($cohort, $normalizedSlots);
        }

        return DB::transaction(function () use (
            $center,
            $cohort,
            $draft,
            $expectedLockVersion,
            $hasEffectiveFrom,
            $effectiveFromDate,
            $hasNotes,
            $notes,
            $hasSlots,
            $normalizedSlots
        ): CohortScheduleVersion {
            /** @var Cohort $lockedCohort */
            $lockedCohort = Cohort::query()
                ->forCenter($center->id)
                ->whereKey($cohort->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($lockedCohort->status, [Cohort::STATUS_COMPLETED, Cohort::STATUS_CANCELLED], true)) {
                throw ValidationException::withMessages([
                    'cohort' => ['Schedule versions cannot be edited for completed or cancelled cohorts.'],
                ]);
            }

            /** @var CohortScheduleVersion $lockedDraft */
            $lockedDraft = CohortScheduleVersion::query()
                ->where('center_id', $center->id)
                ->where('cohort_id', $lockedCohort->id)
                ->whereKey($draft->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedDraft->status !== CohortScheduleVersion::STATUS_DRAFT) {
                throw new ScheduleVersionConflictException(
                    'invalid_lifecycle_state',
                    'Only a draft schedule version can be updated.',
                    409
                );
            }

            if ((int) $lockedDraft->lock_version !== $expectedLockVersion) {
                throw new ScheduleVersionConflictException(
                    'stale_version',
                    'The draft schedule version has been modified by another request.',
                    409,
                    ['current_lock_version' => (int) $lockedDraft->lock_version]
                );
            }

            $updates = [
                'lock_version' => ((int) $lockedDraft->lock_version) + 1,
            ];
            if ($hasEffectiveFrom) {
                $updates['effective_from_date'] = $effectiveFromDate;
            }
            if ($hasNotes) {
                $updates['notes'] = $notes;
            }

            $lockedDraft->update($updates);

            if ($hasSlots && $normalizedSlots !== null) {
                $this->syncDraftSlots($center, $lockedCohort, $lockedDraft, $normalizedSlots);
            }

            return $lockedDraft->fresh(['schedules']);
        }, 3);
    }

    /**
     * Resolve the latest published version effective at the proposed date for cloning.
     */
    public function resolveBaseVersionAtProposedDate(
        Center $center,
        Cohort $cohort,
        string $timezone,
        ?string $proposedDate = null,
    ): ?CohortScheduleVersion {
        $nowUtc = Carbon::now('UTC');
        $todayLocal = $nowUtc->copy()->setTimezone($timezone)->toDateString();

        if ($proposedDate !== null && $proposedDate > $todayLocal) {
            $anchorUtc = Carbon::createFromFormat('!Y-m-d', $proposedDate, $timezone)->setTimezone('UTC');
        } else {
            $anchorUtc = $nowUtc;
            if ($proposedDate === null && $cohort->starts_at !== null) {
                $startsAtUtc = $cohort->starts_at->copy()->setTimezone('UTC');
                if ($startsAtUtc->gt($anchorUtc)) {
                    $anchorUtc = $startsAtUtc;
                }
            }
        }

        $anchorKey = $anchorUtc->format('Y-m-d H:i:s.u');

        return CohortScheduleVersion::query()
            ->where('center_id', $center->id)
            ->where('cohort_id', $cohort->id)
            ->where('status', CohortScheduleVersion::STATUS_PUBLISHED)
            ->where('effective_from_at_utc', '<=', $anchorKey)
            ->where(function ($query) use ($anchorKey): void {
                $query->whereNull('effective_until_at_utc')
                    ->orWhere('effective_until_at_utc', '>', $anchorKey);
            })
            ->orderByDesc('effective_from_at_utc')
            ->orderByDesc('version_number')
            ->orderByDesc('id')
            ->with('schedules')
            ->first();
    }

    /**
     * @param  array<int, array<string, mixed>>  $rawSlots
     * @return array<int, array{
     *     id: ?int,
     *     slot_key: ?string,
     *     copied_from_schedule_id: ?int,
     *     day_of_week: int,
     *     start_time: string,
     *     end_time: string,
     *     location_label: ?string,
     *     delivery_mode: string
     * }>
     */
    public function normalizeAndValidateSlots(array $rawSlots, string $defaultDeliveryMode = 'in_person'): array
    {
        $normalized = [];

        foreach ($rawSlots as $index => $slot) {
            if (! is_array($slot)) {
                throw ValidationException::withMessages([
                    "slots.{$index}" => ['Each slot must be an object.'],
                ]);
            }

            $day = isset($slot['day_of_week']) ? (int) $slot['day_of_week'] : 0;
            if ($day < 1 || $day > 7) {
                throw ValidationException::withMessages([
                    "slots.{$index}.day_of_week" => ['Day of week must be between 1 and 7.'],
                ]);
            }

            $startTime = $this->normalizeTime($slot['start_time'] ?? null, "slots.{$index}.start_time");
            $endTime = $this->normalizeTime($slot['end_time'] ?? null, "slots.{$index}.end_time");

            if ($endTime <= $startTime) {
                throw ValidationException::withMessages([
                    "slots.{$index}.end_time" => ['End time must be after start time.'],
                ]);
            }

            $location = isset($slot['location_label']) ? trim((string) $slot['location_label']) : null;
            if ($location === '') {
                $location = null;
            }
            if ($location !== null && mb_strlen($location) > 120) {
                throw ValidationException::withMessages([
                    "slots.{$index}.location_label" => ['Location label may not exceed 120 characters.'],
                ]);
            }

            $slotKey = isset($slot['slot_key']) && trim((string) $slot['slot_key']) !== ''
                ? trim((string) $slot['slot_key'])
                : null;
            if ($slotKey !== null && ! Str::isUuid($slotKey)) {
                throw ValidationException::withMessages([
                    "slots.{$index}.slot_key" => ['slot_key must be a valid UUID.'],
                ]);
            }

            $normalized[] = [
                'id' => isset($slot['id']) && $slot['id'] !== '' ? (int) $slot['id'] : null,
                'slot_key' => $slotKey,
                'copied_from_schedule_id' => isset($slot['copied_from_schedule_id']) && $slot['copied_from_schedule_id'] !== ''
                    ? (int) $slot['copied_from_schedule_id']
                    : null,
                'day_of_week' => $day,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'location_label' => $location,
                'delivery_mode' => $this->normalizeDeliveryMode($slot['delivery_mode'] ?? $defaultDeliveryMode, $index),
            ];
        }

        $seenIds = [];
        $seenSlotKeys = [];

        foreach ($normalized as $index => $slot) {
            if ($slot['id'] !== null) {
                if (isset($seenIds[$slot['id']])) {
                    throw ValidationException::withMessages([
                        "slots.{$index}.id" => [
                            'A schedule slot id may only appear once in the request.',
                        ],
                    ]);
                }

                $seenIds[$slot['id']] = true;
            }

            if ($slot['slot_key'] !== null) {
                if (isset($seenSlotKeys[$slot['slot_key']])) {
                    throw ValidationException::withMessages([
                        "slots.{$index}.slot_key" => [
                            'A slot_key may only appear once in a schedule version.',
                        ],
                    ]);
                }

                $seenSlotKeys[$slot['slot_key']] = true;
            }
        }

        $this->assertNoSlotOverlaps($normalized);

        return $normalized;
    }

    /**
     * @param  array<int, array<string, mixed>>  $slots
     */
    public function assertDeliveryModesAllowed(Cohort $cohort, array $slots): void
    {
        $format = $cohort->course?->study_format;
        $allowedMode = match ($format) {
            'in_person' => 'in_person',
            'online' => 'online',
            default => null,
        };

        foreach ($slots as $index => $slot) {
            if ($allowedMode !== null && $slot['delivery_mode'] !== $allowedMode) {
                throw ValidationException::withMessages([
                    "slots.{$index}.delivery_mode" => ["{$format} courses require {$allowedMode} schedule slots."],
                ]);
            }
        }
    }

    private function normalizeDeliveryMode(mixed $mode, int $index): string
    {
        $mode = is_string($mode) ? trim($mode) : '';
        if (! in_array($mode, ['in_person', 'online'], true)) {
            throw ValidationException::withMessages([
                "slots.{$index}.delivery_mode" => ['Delivery mode must be in_person or online.'],
            ]);
        }

        return $mode;
    }

    private function defaultDeliveryMode(Cohort $cohort): string
    {
        return $cohort->course?->study_format === 'online' ? 'online' : 'in_person';
    }

    /**
     * @param  array<int, array{day_of_week: int, start_time: string, end_time: string}>  $slots
     */
    public function assertNoSlotOverlaps(array $slots): void
    {
        $byDay = [];
        foreach ($slots as $slot) {
            $byDay[$slot['day_of_week']][] = $slot;
        }

        foreach ($byDay as $day => $daySlots) {
            usort($daySlots, static fn (array $a, array $b): int => strcmp($a['start_time'], $b['start_time']));
            $previous = null;

            foreach ($daySlots as $slot) {
                if ($previous !== null) {
                    if ($slot['start_time'] === $previous['start_time']) {
                        throw ValidationException::withMessages([
                            'slots' => ["Duplicate schedule slot start time on day {$day} at {$slot['start_time']}."],
                        ]);
                    }
                    if ($slot['start_time'] < $previous['end_time']) {
                        throw ValidationException::withMessages([
                            'slots' => ["Overlapping schedule slots on day {$day} ({$previous['start_time']}-{$previous['end_time']} and {$slot['start_time']}-{$slot['end_time']})."],
                        ]);
                    }
                }
                $previous = $slot;
            }
        }
    }

    /**
     * @param  array<int, array{
     *     id: ?int,
     *     slot_key: ?string,
     *     copied_from_schedule_id: ?int,
     *     day_of_week: int,
     *     start_time: string,
     *     end_time: string,
     *     location_label: ?string,
     *     delivery_mode: string
     * }>  $slots
     * @return array<int, CohortSchedule> Map of source_slot_id => created draft CohortSchedule
     */
    private function insertSlotsForNewDraft(
        Center $center,
        Cohort $cohort,
        CohortScheduleVersion $draft,
        array $slots,
        ?CohortScheduleVersion $baseVersion,
    ): array {
        $baseByKey = $baseVersion?->schedules->keyBy('slot_key') ?? collect();
        $clonedSlotMap = [];

        foreach ($slots as $slot) {
            $slotKey = $slot['slot_key'] ?? (string) Str::uuid();
            $copiedFromId = $slot['copied_from_schedule_id'] ?? $baseByKey->get($slotKey)?->id;

            $created = CohortSchedule::query()->create([
                'center_id' => $center->id,
                'cohort_id' => $cohort->id,
                'schedule_version_id' => $draft->id,
                'slot_key' => $slotKey,
                'copied_from_schedule_id' => $copiedFromId,
                'day_of_week' => $slot['day_of_week'],
                'start_time' => $slot['start_time'],
                'end_time' => $slot['end_time'],
                'location_label' => $slot['location_label'],
                'delivery_mode' => $slot['delivery_mode'],
            ]);

            if ($copiedFromId !== null) {
                $clonedSlotMap[(int) $copiedFromId] = $created;
            }
        }

        return $clonedSlotMap;
    }

    /**
     * Clone explicit schedule-scope overrides from a published base version to the new Draft slots,
     * clipping effective dates to the destination version interval and recording copied_from_assignment_id.
     *
     * @param  array<int, CohortSchedule>  $clonedSlotMap
     */
    private function cloneScheduleAssignmentsToDraft(
        Center $center,
        Cohort $cohort,
        CohortScheduleVersion $baseVersion,
        array $clonedSlotMap,
        User $actor,
        string $timezone,
        ?string $destEffectiveFromDate,
    ): void {
        $sourceSlotIds = array_keys($clonedSlotMap);
        if ($sourceSlotIds === []) {
            return;
        }

        $sourceAssignments = TeachingAssignment::query()
            ->where('center_id', $center->id)
            ->where('cohort_id', $cohort->id)
            ->where('assignment_scope', TeachingAssignment::SCOPE_SCHEDULE)
            ->whereIn('status', [TeachingAssignment::STATUS_ACTIVE, TeachingAssignment::STATUS_SCHEDULED])
            ->whereIn('cohort_schedule_id', $sourceSlotIds)
            ->orderBy('id')
            ->get();

        if ($sourceAssignments->isEmpty()) {
            return;
        }

        $todayLocal = now($timezone)->toDateString();
        $destStart = $destEffectiveFromDate ?? $cohort->starts_at?->copy()->setTimezone($timezone)->toDateString();
        $destEnd = $cohort->ends_at?->copy()->setTimezone($timezone)->toDateString();

        foreach ($sourceAssignments as $sourceAssignment) {
            $newSlot = $clonedSlotMap[(int) $sourceAssignment->cohort_schedule_id] ?? null;
            if (! $newSlot instanceof CohortSchedule) {
                continue;
            }

            $srcFrom = $sourceAssignment->getRawOriginal('effective_from');
            $srcUntil = $sourceAssignment->getRawOriginal('effective_until');
            $srcFrom = is_string($srcFrom) ? $srcFrom : null;
            $srcUntil = is_string($srcUntil) ? $srcUntil : null;

            $clippedFrom = $this->maxDateString($srcFrom, $destStart);
            $clippedUntil = $this->minDateString($srcUntil, $destEnd);

            if ($clippedFrom !== null && $clippedUntil !== null && $clippedUntil <= $clippedFrom) {
                continue;
            }

            $clonedStatus = ($clippedFrom !== null && $clippedFrom > $todayLocal)
                ? TeachingAssignment::STATUS_SCHEDULED
                : $sourceAssignment->status;

            TeachingAssignment::query()->create([
                'center_id' => $center->id,
                'teacher_user_id' => $sourceAssignment->teacher_user_id,
                'course_id' => $sourceAssignment->course_id,
                'cohort_id' => $cohort->id,
                'cohort_schedule_id' => $newSlot->id,
                'copied_from_assignment_id' => $sourceAssignment->id,
                'assignment_scope' => TeachingAssignment::SCOPE_SCHEDULE,
                'role' => $sourceAssignment->role,
                'status' => $clonedStatus,
                'effective_from' => $clippedFrom,
                'effective_until' => $clippedUntil,
                'assigned_by_user_id' => $actor->id,
                'notes' => $sourceAssignment->notes,
            ]);
        }
    }

    private function maxDateString(?string $a, ?string $b): ?string
    {
        if ($a === null) {
            return $b;
        }
        if ($b === null) {
            return $a;
        }

        return $a >= $b ? $a : $b;
    }

    private function minDateString(?string $a, ?string $b): ?string
    {
        if ($a === null) {
            return $b;
        }
        if ($b === null) {
            return $a;
        }

        return $a <= $b ? $a : $b;
    }

    /**
     * @param  array<int, array{
     *     id: ?int,
     *     slot_key: ?string,
     *     copied_from_schedule_id: ?int,
     *     day_of_week: int,
     *     start_time: string,
     *     end_time: string,
     *     location_label: ?string,
     *     delivery_mode: string
     * }>  $slots
     */
    private function syncDraftSlots(
        Center $center,
        Cohort $cohort,
        CohortScheduleVersion $draft,
        array $slots,
    ): void {
        $existingSlots = CohortSchedule::query()
            ->where('center_id', $center->id)
            ->where('cohort_id', $cohort->id)
            ->where('schedule_version_id', $draft->id)
            ->lockForUpdate()
            ->get();

        $existingById = $existingSlots->keyBy('id');
        $existingByKey = $existingSlots->keyBy('slot_key');
        $retainedIds = [];
        $toInsert = [];

        foreach ($slots as $index => $slot) {
            /** @var ?CohortSchedule $target */
            $target = null;

            if ($slot['id'] !== null) {
                $target = $existingById->get($slot['id']);
                if ($target === null) {
                    throw ValidationException::withMessages([
                        "slots.{$index}.id" => ['Schedule slot id does not belong to this draft version.'],
                    ]);
                }
            } elseif ($slot['slot_key'] !== null) {
                $target = $existingByKey->get($slot['slot_key']);
            }

            if ($target !== null) {
                $retainedIds[] = $target->id;
                $target->update([
                    'day_of_week' => $slot['day_of_week'],
                    'start_time' => $slot['start_time'],
                    'end_time' => $slot['end_time'],
                    'location_label' => $slot['location_label'],
                    'delivery_mode' => $slot['delivery_mode'],
                ]);
            } else {
                $toInsert[] = [
                    'center_id' => $center->id,
                    'cohort_id' => $cohort->id,
                    'schedule_version_id' => $draft->id,
                    'slot_key' => $slot['slot_key'] ?? (string) Str::uuid(),
                    'copied_from_schedule_id' => $slot['copied_from_schedule_id'],
                    'day_of_week' => $slot['day_of_week'],
                    'start_time' => $slot['start_time'],
                    'end_time' => $slot['end_time'],
                    'location_label' => $slot['location_label'],
                    'delivery_mode' => $slot['delivery_mode'],
                ];
            }
        }

        // Delete draft slot assignments before deleting removed draft slots (restrictOnDelete FK).
        $toDeleteIds = $existingSlots->pluck('id')->diff($retainedIds)->values()->all();
        if ($toDeleteIds !== []) {
            TeachingAssignment::query()
                ->where('center_id', $center->id)
                ->where('cohort_id', $cohort->id)
                ->where('assignment_scope', TeachingAssignment::SCOPE_SCHEDULE)
                ->whereIn('cohort_schedule_id', $toDeleteIds)
                ->delete();

            CohortSchedule::query()
                ->where('center_id', $center->id)
                ->where('cohort_id', $cohort->id)
                ->where('schedule_version_id', $draft->id)
                ->whereIn('id', $toDeleteIds)
                ->delete();
        }

        foreach ($toInsert as $row) {
            CohortSchedule::query()->create($row);
        }
    }

    private function resolveValidatedTimezone(Center $center): string
    {
        $raw = $center->timezone;
        if (! is_string($raw) || trim($raw) === '') {
            throw ValidationException::withMessages([
                'timezone' => ['Center timezone is required for schedule versioning.'],
            ]);
        }

        $timezone = trim($raw);
        if (! in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            throw ValidationException::withMessages([
                'timezone' => ["Center timezone '{$timezone}' is not a valid IANA identifier."],
            ]);
        }

        return $timezone;
    }

    private function validateOptionalDate(mixed $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value)) {
            throw ValidationException::withMessages([
                $field => ['Date must be formatted as Y-m-d.'],
            ]);
        }

        $parsed = Carbon::createFromFormat('!Y-m-d', $value);
        if (! $parsed || $parsed->format('Y-m-d') !== $value) {
            throw ValidationException::withMessages([
                $field => ['Date must be a valid Y-m-d calendar date.'],
            ]);
        }

        return $value;
    }

    private function normalizeTime(mixed $value, string $field): string
    {
        if (! is_string($value)) {
            throw ValidationException::withMessages([
                $field => ['Time must be a valid HH:MM or HH:MM:SS string.'],
            ]);
        }

        $trimmed = trim($value);
        if (preg_match('/^\d{2}:\d{2}$/', $trimmed) === 1) {
            $parsed = Carbon::createFromFormat('!H:i', $trimmed);
            if ($parsed && $parsed->format('H:i') === $trimmed) {
                return $trimmed.':00';
            }
        } elseif (preg_match('/^\d{2}:\d{2}:\d{2}$/', $trimmed) === 1) {
            $parsed = Carbon::createFromFormat('!H:i:s', $trimmed);
            if ($parsed && $parsed->format('H:i:s') === $trimmed) {
                return $trimmed;
            }
        }

        throw ValidationException::withMessages([
            $field => ['Time must be a valid 24-hour time (HH:MM).'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $normalized
     */
    private function computeRequestHash(array $normalized): string
    {
        return hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR));
    }
}
