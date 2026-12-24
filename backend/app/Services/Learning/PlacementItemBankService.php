<?php

namespace App\Services\Learning;

use App\Models\Center;
use App\Models\Exercise;
use App\Models\Language;
use App\Models\LevelTemplate;
use App\Models\PlacementItemBankEntry;
use App\Models\PlacementItemBankReview;
use App\Models\PlacementItemBankRevision;
use App\Models\PlacementMediaAsset;
use App\Models\PlacementStimulus;
use App\Models\PlacementTest;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class PlacementItemBankService
{
    private const TASK_TYPES = [
        'selected_response', 'true_false', 'gap_fill', 'open_gap_fill',
        'word_in_context', 'collocation_choice', 'read_and_select', 'listen_and_select',
        'extended_reading', 'short_listening', 'extended_listening',
        'short_answer', 'other',
    ];

    private const REVIEW_CHECKLIST = [
        'content_accuracy', 'cefr_alignment', 'task_validity', 'answer_key',
        'distractors', 'language_quality', 'fairness_accessibility', 'source_rights',
    ];

    private const AUDIO_TYPES = [
        'mp3' => ['audio/mpeg'],
        'm4a' => ['audio/mp4'],
        'ogg' => ['audio/ogg', 'application/ogg'],
        'oga' => ['audio/ogg', 'application/ogg'],
        'wav' => ['audio/wav', 'audio/x-wav', 'audio/vnd.wave'],
        'webm' => ['audio/webm'],
    ];

    public function __construct(
        private ExerciseAnswerGrader $answerGrader,
        private AdminExerciseService $exerciseAuthoring,
        private PlacementTestService $placements,
    ) {}

    public static function taskTypes(): array
    {
        return PlacementAssessmentTaxonomy::taskTypes();
    }

    private function storageChecksum(string $diskName, string $key): ?string
    {
        $stream = Storage::disk($diskName)->readStream($key);
        if (! is_resource($stream)) {
            return null;
        }

        try {
            $context = hash_init('sha256');
            hash_update_stream($context, $stream);
            return hash_final($context);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /** @return Collection<int, PlacementItemBankEntry> */
    public function list(Center $center, array $filters = []): Collection
    {
        $query = PlacementItemBankEntry::query()->forCenter((int) $center->id)
            ->with([
                'language:id,center_id,code,name',
                'latestRevision' => fn ($revision) => $revision->with(['targetCefrLevel:id,code,name', 'reviews.reviewer:id,name'])->withCount('questions'),
                'latestApprovedRevision' => fn ($revision) => $revision->with(['targetCefrLevel:id,code,name', 'reviews.reviewer:id,name'])->withCount('questions'),
            ])
            ->orderByDesc('updated_at')->orderByDesc('id');

        if (($filters['status'] ?? 'active') !== 'all') {
            $query->where('status', $filters['status'] ?? PlacementItemBankEntry::STATUS_ACTIVE);
        }
        if (! empty($filters['language_id'])) {
            $query->where('language_id', (int) $filters['language_id']);
        }
        if (! empty($filters['q'])) {
            $term = trim((string) $filters['q']);
            $query->where(function ($builder) use ($term): void {
                $builder->where('title', 'like', '%'.$term.'%')
                    ->orWhereHas('latestRevision', function ($revision) use ($term): void {
                        $revision->where('learning_objective', 'like', '%'.$term.'%')
                            ->orWhere('cefr_descriptor', 'like', '%'.$term.'%')
                            ->orWhereRaw("JSON_EXTRACT(content_snapshot, '$.prompt') LIKE ?", ['%'.$term.'%']);
                    });
            });
        }
        if (! empty($filters['skill'])) {
            $query->whereHas('latestRevision', fn ($revision) => $revision->where('assessment_skill', $filters['skill']));
        }
        if (! empty($filters['question_type'])) {
            $query->whereHas('latestRevision', fn ($revision) => $revision->where('question_type', $filters['question_type']));
        }
        if (! empty($filters['task_type'])) {
            $query->whereHas('latestRevision', fn ($revision) => $revision->where('task_type', $filters['task_type']));
        }
        if (! empty($filters['cefr_code'])) {
            $query->whereHas('latestRevision', fn ($revision) => $revision->whereHas('targetCefrLevel', fn ($level) => $level->where('code', $filters['cefr_code'])));
        }

        return $query->paginate(\n            max(1, min(100, (int) ($filters['per_page'] ?? 25))),\n            ['*'],\n            'page',\n            max(1, (int) ($filters['page'] ?? 1)),\n        );
    }

    public function find(Center $center, int $entryId): PlacementItemBankEntry
    {
        return PlacementItemBankEntry::query()->forCenter((int) $center->id)
            ->with([
                'language:id,center_id,code,name',
                'creator:id,name',
                'latestRevision' => fn ($query) => $query->with(['targetCefrLevel:id,code,name', 'reviews.reviewer:id,name'])->withCount('questions'),
                'latestApprovedRevision' => fn ($query) => $query->with(['targetCefrLevel:id,code,name', 'reviews.reviewer:id,name'])->withCount('questions'),
                'revisions' => fn ($query) => $query->with(['creator:id,name', 'targetCefrLevel:id,code,name', 'reviews.reviewer:id,name'])->withCount('questions')->orderByDesc('version_number'),
            ])
            ->whereKey($entryId)->firstOrFail();
    }

    public function create(Center $center, User $actor, array $data): PlacementItemBankEntry
    {
        return DB::transaction(function () use ($center, $actor, $data): PlacementItemBankEntry {
            $this->assertLanguageAndLevel($center, (int) $data['language_id'], (int) $data['target_cefr_level_template_id']);
            $content = $this->normalizeContent($data);
            $entry = PlacementItemBankEntry::query()->create([
                'center_id' => $center->id,
                'language_id' => $data['language_id'],
                'created_by_user_id' => $actor->id,
                'title' => trim($data['title']),
                'status' => PlacementItemBankEntry::STATUS_ACTIVE,
            ]);
            $this->createRevision($entry, $actor, $data, $content);

            return $entry->fresh(['language', 'latestRevision']);
        }, 3);
    }

    public function updateDraft(Center $center, PlacementItemBankEntry $entry, User $actor, array $data): PlacementItemBankEntry
    {
        return DB::transaction(function () use ($center, $entry, $actor, $data): PlacementItemBankEntry {
            $locked = PlacementItemBankEntry::query()->forCenter((int) $center->id)->whereKey($entry->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === PlacementItemBankEntry::STATUS_ACTIVE, 409, 'Retired bank entries cannot be edited.');
            if (isset($data['language_id']) && (int) $data['language_id'] !== (int) $locked->language_id) {
                throw ValidationException::withMessages(['language_id' => ['The language of a bank entry is immutable. Create a new entry for a different language.']]);
            }
            $this->assertLanguageAndLevel($center, (int) $locked->language_id, (int) $data['target_cefr_level_template_id']);
            $content = $this->normalizeContent($data);
            $previousRevision = $locked->revisions()->orderByDesc('version_number')->first();
            $previousAudio = $previousRevision?->content_snapshot['stimulus']['audio_asset'] ?? null;
            if (($content['stimulus']['kind'] ?? null) === PlacementStimulus::LISTENING
                && ! is_array($content['stimulus']['audio_asset'] ?? null)
                && is_array($previousAudio)) {
                $content['stimulus']['audio_asset'] = $previousAudio;
            }
            $locked->update(['title' => trim($data['title'])]);
            $this->createRevision($locked, $actor, $data, $content);

            return $this->find($center, (int) $locked->id);
        }, 3);
    }

    public function addReview(
        Center $center,
        PlacementItemBankEntry $entry,
        int $revisionId,
        User $reviewer,
        array $data
    ): PlacementItemBankReview {
        return DB::transaction(function () use ($center, $entry, $revisionId, $reviewer, $data): PlacementItemBankReview {
            $lockedEntry = PlacementItemBankEntry::query()->forCenter((int) $center->id)
                ->whereKey($entry->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedEntry->status === PlacementItemBankEntry::STATUS_ACTIVE, 409, 'Retired bank entries cannot be reviewed.');
            $revision = PlacementItemBankRevision::query()->forCenter((int) $center->id)
                ->where('entry_id', $lockedEntry->id)->whereKey($revisionId)->lockForUpdate()->firstOrFail();
            abort_unless($revision->status === PlacementItemBankRevision::STATUS_DRAFT, 409, 'Only the draft bank revision can be reviewed.');
            abort_if((int) $revision->created_by_user_id === (int) $reviewer->id, 403, 'An item author cannot review their own bank revision.');

            $checklist = $data['checklist'];
            if ($data['decision'] === 'approve') {
                $requiredChecks = [
                    'content_accuracy', 'cefr_alignment', 'task_validity', 'answer_key',
                    'language_quality', 'fairness_accessibility', 'source_rights',
                ];
                foreach ($requiredChecks as $key) {
                    if (($checklist[$key] ?? null) !== 'satisfied') {
                        throw ValidationException::withMessages(['checklist.'.$key => ['This criterion must be marked satisfied before an item can be approved.']]);
                    }
                }
                $hasDistractors = ! empty($revision->content_snapshot['options']);
                if ($hasDistractors && ($checklist['distractors'] ?? null) !== 'satisfied') {
                    throw ValidationException::withMessages(['checklist.distractors' => ['Items with response options must pass the distractor review before approval.']]);
                }
            }
            $round = (int) PlacementItemBankReview::query()->forCenter((int) $center->id)
                ->where('placement_item_bank_revision_id', $revision->id)
                ->where('reviewer_user_id', $reviewer->id)->max('round') + 1;

            return PlacementItemBankReview::query()->create([
                'center_id' => $center->id,
                'placement_item_bank_revision_id' => $revision->id,
                'reviewer_user_id' => $reviewer->id,
                'round' => $round,
                'checklist' => $checklist,
                'decision' => $data['decision'],
                'note' => trim($data['note']),
                'reviewed_at' => now(),
            ]);
        }, 3);
    }

    public function publishRevision(Center $center, PlacementItemBankEntry $entry, int $revisionId): PlacementItemBankRevision
    {
        return DB::transaction(function () use ($center, $entry, $revisionId): PlacementItemBankRevision {
            $lockedEntry = PlacementItemBankEntry::query()->forCenter((int) $center->id)
                ->whereKey($entry->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedEntry->status === PlacementItemBankEntry::STATUS_ACTIVE, 409, 'Retired bank entries cannot be published.');
            $revision = PlacementItemBankRevision::query()->forCenter((int) $center->id)
                ->where('entry_id', $lockedEntry->id)->whereKey($revisionId)->lockForUpdate()->firstOrFail();
            abort_unless($revision->status === PlacementItemBankRevision::STATUS_DRAFT, 409, 'Only a draft bank revision can be published.');
            $latestId = $lockedEntry->revisions()->max('id');
            abort_unless((int) $latestId === (int) $revision->id, 409, 'Only the latest bank revision can be published.');

            $this->assertPublishableRevision($revision);
            $reviews = PlacementItemBankReview::query()->forCenter((int) $center->id)
                ->where('placement_item_bank_revision_id', $revision->id)
                ->where('reviewer_user_id', '<>', $revision->created_by_user_id)
                ->orderBy('reviewer_user_id')->orderByDesc('round')->get()
                ->groupBy('reviewer_user_id')->map(fn ($rows) => $rows->first())
                ->values();
            abort_unless($reviews->count() >= 2, 409, 'Two distinct assessment reviewers must review this exact item revision.');
            abort_unless($reviews->every(fn (PlacementItemBankReview $review): bool => $review->decision === 'approve'), 409, 'Every reviewer’s latest decision must approve this item revision.');

            $lockedEntry->revisions()->where('status', PlacementItemBankRevision::STATUS_APPROVED)
                ->update(['status' => PlacementItemBankRevision::STATUS_SUPERSEDED]);
            $revision->update(['status' => PlacementItemBankRevision::STATUS_APPROVED, 'approved_at' => now()]);

            return $revision->fresh(['targetCefrLevel', 'reviews.reviewer']);
        }, 3);
    }

    public function retire(Center $center, PlacementItemBankEntry $entry): PlacementItemBankEntry
    {
        $entry->newQuery()->where('center_id', $center->id)->whereKey($entry->id)
            ->where('status', PlacementItemBankEntry::STATUS_ACTIVE)
            ->update(['status' => PlacementItemBankEntry::STATUS_RETIRED, 'updated_at' => now()]);

        return $this->find($center, (int) $entry->id);
    }

    public function uploadListeningAudio(
        Center $center,
        PlacementItemBankEntry $entry,
        int $revisionId,
        User $actor,
        UploadedFile $file
    ): PlacementItemBankRevision {
        $diskName = (string) config('learning.media.upload_disk', 'private');
        $allowedDisks = config('learning.media.allowed_disks', []);
        abort_unless(is_array($allowedDisks) && in_array($diskName, $allowedDisks, true)
            && in_array($diskName, ['private', 's3'], true), 500, 'The configured item bank media disk is not allowed.');
        $size = (int) $file->getSize();
        $limitBytes = max(1, (int) config('learning.media.max_audio_kb', 25600)) * 1024;
        $extension = strtolower($file->getClientOriginalExtension());
        $mime = strtolower((string) (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath()));
        if (! $file->isValid() || $size < 1 || $size > $limitBytes
            || ! isset(self::AUDIO_TYPES[$extension]) || ! in_array($mime, self::AUDIO_TYPES[$extension], true)) {
            throw ValidationException::withMessages(['audio' => ['Upload a valid MP3, M4A, OGG, WAV or WebM audio file within the configured size limit.']]);
        }
        $checksum = hash_file('sha256', $file->getRealPath());
        abort_unless(is_string($checksum), 422, 'Could not verify the uploaded audio file.');
        $safeName = preg_replace('/[^\pL\pN._ -]/u', '_', basename(str_replace('\\', '/', $file->getClientOriginalName()))) ?: 'audio';
        $key = 'placement-bank/'.$center->id.'/'.$entry->id.'/'.Str::uuid().'.'.$extension;
        $disk = Storage::disk($diskName);
        abort_unless($disk->putFileAs(dirname($key), $file, basename($key), ['visibility' => 'private']), 500, 'Audio could not be stored.');

        try {
            return DB::transaction(function () use ($center, $entry, $revisionId, $actor, $diskName, $key, $safeName, $mime, $size, $checksum): PlacementItemBankRevision {
                $lockedEntry = PlacementItemBankEntry::query()->forCenter((int) $center->id)->whereKey($entry->id)->lockForUpdate()->firstOrFail();
                abort_unless($lockedEntry->status === PlacementItemBankEntry::STATUS_ACTIVE, 409, 'Retired bank entries cannot receive media.');
                $revision = PlacementItemBankRevision::query()->forCenter((int) $center->id)
                    ->where('entry_id', $lockedEntry->id)->whereKey($revisionId)->lockForUpdate()->firstOrFail();
                abort_unless($revision->status === PlacementItemBankRevision::STATUS_DRAFT, 409, 'Audio can only be attached to a draft item revision.');
                abort_unless($revision->assessment_skill === 'listening', 422, 'Audio can only be attached to a Listening item.');
                $snapshot = $revision->content_snapshot ?? [];
                $stimulus = $snapshot['stimulus'] ?? null;
                abort_unless(is_array($stimulus) && ($stimulus['kind'] ?? null) === PlacementStimulus::LISTENING, 422, 'A Listening stimulus must be configured before uploading audio.');
                $stimulus['audio_asset'] = [
                    'storage_disk' => $diskName, 'storage_key' => $key,
                    'original_filename' => mb_substr($safeName, 0, 255), 'mime_type' => $mime,
                    'size_bytes' => $size, 'checksum_sha256' => $checksum, 'uploaded_by_user_id' => $actor->id,
                ];
                $snapshot['stimulus'] = $stimulus;
                $revision->update(['content_snapshot' => $snapshot]);

                return $revision->fresh();
            }, 3);
        } catch (Throwable $exception) {
            $disk->delete($key);
            throw $exception;
        }
    }

    /**
     * Copy approved bank items into the test's editable Exercise while pinning
     * exact source revisions. Shared source audio is copied to test-owned media.
     *
     * @param list<int> $revisionIds
     * @return array{imported_count: int, question_ids: list<int>, draft_revision_id: int}
     */
    public function importIntoTest(Center $center, PlacementTest $test, User $actor, array $revisionIds): array
    {
        if ($revisionIds === [] || count(array_unique($revisionIds)) !== count($revisionIds)) {
            throw ValidationException::withMessages(['revision_ids' => ['Select one or more unique approved item revisions.']]);
        }

        $copiedFiles = [];
        try {
            return DB::transaction(function () use ($center, $test, $actor, $revisionIds, &$copiedFiles): array {
                $lockedTest = PlacementTest::query()->forCenter((int) $center->id)->whereKey($test->id)->lockForUpdate()->firstOrFail();
                abort_unless($lockedTest->status === PlacementTest::STATUS_DRAFT, 409, 'Items can only be imported into a draft placement test.');
                $exercise = Exercise::query()->forCenter((int) $center->id)->whereKey($lockedTest->exercise_id)->lockForUpdate()->firstOrFail();
                abort_unless($exercise->status === Exercise::STATUS_DRAFT, 409, 'The placement exercise must be in draft status.');

                $revisions = PlacementItemBankRevision::query()->forCenter((int) $center->id)
                    ->whereIn('id', $revisionIds)->orderBy('id')->get()->keyBy('id');
                if ($revisions->count() !== count($revisionIds)) {
                    abort(404, 'One or more item bank revisions were not found in this center.');
                }
                $entries = PlacementItemBankEntry::query()->forCenter((int) $center->id)
                    ->whereIn('id', $revisions->pluck('entry_id')->unique()->all())
                    ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $ordered = collect($revisionIds)->map(fn ($id) => $revisions->get($id))->values();
                foreach ($ordered as $revision) {
                    $entry = $entries->get((int) $revision->entry_id);
                    $latestApprovedId = $entry?->revisions()
                        ->where('status', PlacementItemBankRevision::STATUS_APPROVED)
                        ->orderByDesc('version_number')->value('id');
                    abort_unless($entry && $entry->status === PlacementItemBankEntry::STATUS_ACTIVE
                        && $revision->status === PlacementItemBankRevision::STATUS_APPROVED
                        && (int) $latestApprovedId === (int) $revision->id
                        && (int) $entry->language_id === (int) $lockedTest->language_id,
                        409, 'Only the latest approved item revision for an active entry and matching test language can be imported.');
                }

                $beforeIds = $exercise->questions()->pluck('id')->map(fn ($id): int => (int) $id)->all();
                $payload = $exercise->questions()->with('options')->orderBy('sort_order')->orderBy('id')->get()
                    ->map(fn (Question $question): array => [
                        'id' => (int) $question->id,
                        'prompt' => $question->prompt,
                        'question_type' => $question->question_type,
                        'assessment_skill' => $question->assessment_skill,
                        'placement_task_type' => $question->placement_task_type,
                        'target_cefr_level_template_id' => $question->target_cefr_level_template_id,
                        'placement_stimulus_id' => $question->placement_stimulus_id,
                        'answer_config' => $question->answer_config,
                        'explanation' => $question->explanation,
                        'points' => (float) $question->points,
                        'sort_order' => (int) $question->sort_order,
                        'options' => $question->options->map(fn (QuestionOption $option): array => [
                            'id' => (int) $option->id, 'option_text' => $option->option_text,
                            'is_correct' => (bool) $option->is_correct, 'sort_order' => (int) $option->sort_order,
                        ])->values()->all(),
                    ])->values()->all();

                $stimulusIdsByFingerprint = [];
                $existingStimuli = PlacementStimulus::query()->forCenter((int) $center->id)
                    ->where('exercise_id', $exercise->id)->with('mediaAsset')->get();
                foreach ($existingStimuli as $existingStimulus) {
                    if ($existingStimulus->kind === PlacementStimulus::LISTENING) {
                        $asset = $existingStimulus->mediaAsset;
                        $diskName = (string) ($asset?->storage_disk ?? '');
                        $key = (string) ($asset?->storage_key ?? '');
                        $allowedDisks = config('learning.media.allowed_disks', []);
                        if ($asset === null || $asset->status !== PlacementMediaAsset::STATUS_ACTIVE
                            || ! is_array($allowedDisks) || ! in_array($diskName, $allowedDisks, true)
                            || ! in_array($diskName, ['private', 's3'], true)
                            || ! Storage::disk($diskName)->exists($key)) {
                            continue;
                        }
                        $actualChecksum = $this->storageChecksum($diskName, $key);
                        if (! is_string($actualChecksum) || ! hash_equals((string) $asset->checksum_sha256, $actualChecksum)) {
                            continue;
                        }
                    }
                    $fingerprint = $this->runtimeStimulusFingerprint($existingStimulus);
                    $stimulusIdsByFingerprint[$fingerprint] = (int) $existingStimulus->id;
                }
                foreach ($ordered as $revision) {
                    $snapshot = $revision->content_snapshot;
                    $stimulusId = null;
                    if (is_array($snapshot['stimulus'] ?? null)) {
                        $fingerprint = $this->bankStimulusFingerprint($snapshot['stimulus']);
                        if (isset($stimulusIdsByFingerprint[$fingerprint])) {
                            $stimulusId = $stimulusIdsByFingerprint[$fingerprint];
                        } else {
                            $stimulusId = $this->cloneStimulusForExercise($center, $lockedTest, $exercise, $revision, $actor, $copiedFiles);
                            $stimulusIdsByFingerprint[$fingerprint] = $stimulusId;
                        }
                    }
                    $payload[] = [
                        'prompt' => $snapshot['prompt'],
                        'question_type' => $revision->question_type,
                        'assessment_skill' => $revision->assessment_skill,
                        'placement_task_type' => $revision->task_type,
                        'target_cefr_level_template_id' => $revision->target_cefr_level_template_id,
                        'placement_stimulus_id' => $stimulusId,
                        'source_placement_item_bank_revision_id' => $revision->id,
                        'answer_config' => $snapshot['answer_config'] ?? null,
                        'explanation' => $snapshot['explanation'] ?? null,
                        'points' => $snapshot['points'],
                        'sort_order' => count($payload),
                        'options' => $snapshot['options'] ?? [],
                    ];
                }

                $this->exerciseAuthoring->syncQuestionsAndOptions($exercise, $payload);
                $newQuestions = $exercise->questions()->whereNotIn('id', $beforeIds)->orderBy('id')->get(['id']);
                abort_unless($newQuestions->count() === count($ordered), 500, 'Imported item questions could not be reconciled.');
                $draft = $this->placements->contentChanged($center, $lockedTest->fresh());

                return [
                    'imported_count' => $newQuestions->count(),
                    'question_ids' => $newQuestions->pluck('id')->map(fn ($id): int => (int) $id)->values()->all(),
                    'draft_revision_id' => (int) $draft->id,
                ];
            }, 3);
        } catch (Throwable $exception) {
            foreach ($copiedFiles as [$diskName, $key]) {
                Storage::disk($diskName)->delete($key);
            }
            throw $exception;
        }
    }

    private function bankStimulusFingerprint(array $stimulus): string
    {
        $audio = $stimulus['audio_asset'] ?? null;
        $canonical = [
            'kind' => $stimulus['kind'] ?? null,
            'title' => $stimulus['title'] ?? null,
            'reading_content' => $stimulus['reading_content'] ?? null,
            'transcript' => $stimulus['transcript'] ?? null,
            'source_url' => $stimulus['source_url'] ?? null,
            'attribution' => $stimulus['attribution'] ?? null,
            'content_license' => $stimulus['content_license'] ?? null,
            'audio_asset' => is_array($audio) ? [
                'checksum_sha256' => strtolower((string) ($audio['checksum_sha256'] ?? '')),
                'mime_type' => strtolower((string) ($audio['mime_type'] ?? '')),
                'size_bytes' => (int) ($audio['size_bytes'] ?? 0),
            ] : null,
        ];

        return hash('sha256', json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function runtimeStimulusFingerprint(PlacementStimulus $stimulus): string
    {
        $asset = $stimulus->mediaAsset;

        return $this->bankStimulusFingerprint([
            'kind' => $stimulus->kind,
            'title' => $stimulus->title,
            'reading_content' => $stimulus->reading_content,
            'transcript' => $stimulus->transcript,
            'source_url' => $stimulus->source_url,
            'attribution' => $stimulus->attribution,
            'content_license' => $stimulus->content_license,
            'audio_asset' => $asset === null ? null : [
                'checksum_sha256' => $asset->checksum_sha256,
                'mime_type' => $asset->mime_type,
                'size_bytes' => $asset->size_bytes,
            ],
        ]);
    }

    private function cloneStimulusForExercise(
        Center $center,
        PlacementTest $test,
        Exercise $exercise,
        PlacementItemBankRevision $revision,
        User $actor,
        array &$copiedFiles
    ): int {
        $snapshot = $revision->content_snapshot;
        $stimulus = $snapshot['stimulus'];
        $kind = $stimulus['kind'];
        $mediaAssetId = null;

        if ($kind === PlacementStimulus::LISTENING) {
            $source = $stimulus['audio_asset'] ?? null;
            abort_unless(is_array($source), 409, 'A Listening item must have private audio before approval and import.');
            $sourceDisk = (string) ($source['storage_disk'] ?? '');
            $sourceKey = (string) ($source['storage_key'] ?? '');
            $allowed = config('learning.media.allowed_disks', []);
            $targetDisk = (string) config('learning.media.upload_disk', 'private');
            abort_unless(in_array($sourceDisk, ['private', 's3'], true) && is_array($allowed)
                && in_array($sourceDisk, $allowed, true) && in_array($targetDisk, $allowed, true)
                && in_array($targetDisk, ['private', 's3'], true)
                && Storage::disk($sourceDisk)->exists($sourceKey), 409, 'The approved Listening audio asset is unavailable.');
            $sourceChecksum = $this->storageChecksum($sourceDisk, $sourceKey);
            abort_unless(is_string($sourceChecksum) && hash_equals((string) ($source['checksum_sha256'] ?? ''), $sourceChecksum),
                409, 'The approved Listening audio checksum no longer matches the bank revision.');

            $extension = strtolower(pathinfo((string) ($source['original_filename'] ?? 'audio.mp3'), PATHINFO_EXTENSION)) ?: 'mp3';
            $key = 'placement/'.$center->id.'/'.$exercise->id.'/'.Str::uuid().'.'.$extension;
            $sourceStream = Storage::disk($sourceDisk)->readStream($sourceKey);
            abort_unless(is_resource($sourceStream), 409, 'The approved Listening audio could not be read.');
            $copiedFiles[] = [$targetDisk, $key];
            try {
                $stored = Storage::disk($targetDisk)->writeStream($key, $sourceStream, ['visibility' => 'private']);
            } finally {
                if (is_resource($sourceStream)) {
                    fclose($sourceStream);
                }
            }
            abort_unless($stored && Storage::disk($targetDisk)->exists($key), 500, 'The Listening audio could not be copied into the placement test.');
            $copiedChecksum = $this->storageChecksum($targetDisk, $key);
            abort_unless(is_string($copiedChecksum) && hash_equals($sourceChecksum, $copiedChecksum),
                500, 'The Listening audio copy failed its SHA-256 integrity check.');

            $asset = PlacementMediaAsset::query()->create([
                'center_id' => $center->id, 'exercise_id' => $exercise->id,
                'storage_disk' => $targetDisk, 'storage_key' => $key,
                'original_filename' => $source['original_filename'] ?? 'audio.'.$extension,
                'mime_type' => $source['mime_type'], 'size_bytes' => $source['size_bytes'],
                'checksum_sha256' => $source['checksum_sha256'], 'status' => PlacementMediaAsset::STATUS_ACTIVE,
                'uploaded_by_user_id' => $actor->id,
            ]);
            $mediaAssetId = $asset->id;
        }

        $created = PlacementStimulus::query()->create([
            'center_id' => $center->id,
            'exercise_id' => $exercise->id,
            'kind' => $kind,
            'title' => $stimulus['title'],
            'reading_content' => $stimulus['reading_content'] ?? null,
            'transcript' => $stimulus['transcript'] ?? null,
            'source_url' => $stimulus['source_url'] ?? null,
            'attribution' => $stimulus['attribution'],
            'content_license' => $stimulus['content_license'],
            'media_asset_id' => $mediaAssetId,
        ]);

        return (int) $created->id;
    }

    private function createRevision(PlacementItemBankEntry $entry, User $actor, array $data, array $content): PlacementItemBankRevision
    {
        $previous = $entry->revisions()->lockForUpdate()->orderByDesc('version_number')->first();
        if ($previous && $previous->status === PlacementItemBankRevision::STATUS_DRAFT) {
            $previous->update(['status' => PlacementItemBankRevision::STATUS_SUPERSEDED]);
        }

        $content['title'] = trim((string) ($data['title'] ?? $entry->title));

        return $entry->revisions()->create([
            'center_id' => $entry->center_id,
            'version_number' => (int) $entry->revisions()->max('version_number') + 1,
            'status' => PlacementItemBankRevision::STATUS_DRAFT,
            'assessment_skill' => $data['assessment_skill'],
            'target_cefr_level_template_id' => $data['target_cefr_level_template_id'],
            'question_type' => $data['question_type'],
            'task_type' => $data['task_type'],
            'learning_objective' => trim($data['learning_objective']),
            'cefr_descriptor' => trim($data['cefr_descriptor']),
            'content_snapshot' => $content,
            'created_by_user_id' => $actor->id,
        ]);
    }

    private function assertLanguageAndLevel(Center $center, int $languageId, int $levelId): void
    {
        abort_unless(Language::query()->where('center_id', $center->id)->whereKey($languageId)->where('is_active', true)->exists(), 422, 'Language must be active and belong to this center.');
        abort_unless(LevelTemplate::query()->whereKey($levelId)->where('is_active', true)->exists(), 422, 'Target CEFR template must be active.');
    }

    private function assertPublishableRevision(PlacementItemBankRevision $revision): void
    {
        $snapshot = $revision->content_snapshot ?? [];
        $question = new Question(['question_type' => $revision->question_type]);
        $options = collect($snapshot['options'] ?? [])->map(fn (array $option) => new QuestionOption($option));
        $question->setRelation('options', $options);
        $configurationErrors = $question->optionConfigurationErrors();
        if ($configurationErrors !== []) {
            throw ValidationException::withMessages(['content.options' => $configurationErrors]);
        }

        if ($revision->question_type === Question::TYPE_SHORT_ANSWER) {
            $errors = $this->answerGrader->configurationErrors($snapshot['answer_config'] ?? null, true);
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
        } elseif ($revision->question_type === Question::TYPE_FILL_IN_THE_BLANKS) {
            $errors = $this->answerGrader->blankConfigurationErrors($snapshot['answer_config'] ?? null, true);
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
        }

        $stimulus = $snapshot['stimulus'] ?? null;
        if (in_array($revision->assessment_skill, ['grammar', 'vocabulary'], true)) {
            abort_if($stimulus !== null, 422, 'Grammar and Vocabulary bank items cannot contain Reading or Listening stimuli.');
        } elseif ($revision->assessment_skill === 'reading') {
            abort_unless(is_array($stimulus) && $stimulus['kind'] === PlacementStimulus::READING
                && $this->validReadingContent($stimulus['reading_content'] ?? null), 422, 'Reading items need a valid structured passage.');
        } elseif ($revision->assessment_skill === 'listening') {
            abort_unless(is_array($stimulus) && $stimulus['kind'] === PlacementStimulus::LISTENING
                && is_array($stimulus['audio_asset'] ?? null), 422, 'Listening items need a private audio asset before approval.');
            $asset = $stimulus['audio_asset'];
            $allowed = config('learning.media.allowed_disks', []);
            abort_unless(is_array($allowed) && in_array($asset['storage_disk'] ?? null, $allowed, true)
                && in_array($asset['storage_disk'] ?? null, ['private', 's3'], true)
                && Storage::disk($asset['storage_disk'])->exists((string) ($asset['storage_key'] ?? ''))
                && hash_equals((string) ($asset['checksum_sha256'] ?? ''), (string) $this->storageChecksum((string) $asset['storage_disk'], (string) $asset['storage_key'])),
                422, 'Listening audio must exist on the configured private disk and match its stored checksum.');
        }
    }

    private function normalizeContent(array $data): array
    {
        $question = new Question(['question_type' => $data['question_type']]);
        $optionRows = collect($data['options'] ?? [])->map(fn (array $option) => new QuestionOption([
            'option_text' => $option['option_text'],
            'is_correct' => (bool) ($option['is_correct'] ?? false),
        ]));
        $question->setRelation('options', $optionRows);
        $optionErrors = $question->optionConfigurationErrors();
        if ($optionErrors !== []) {
            throw ValidationException::withMessages(['options' => $optionErrors]);
        }

        $answerConfig = $data['answer_config'] ?? null;
        $points = (float) $data['points'];
        if ($data['question_type'] === Question::TYPE_SHORT_ANSWER) {
            $errors = $this->answerGrader->configurationErrors($answerConfig, true);
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
            $answerConfig = $this->answerGrader->normalizeConfiguration($answerConfig);
        } elseif ($data['question_type'] === Question::TYPE_FILL_IN_THE_BLANKS) {
            $errors = $this->answerGrader->blankConfigurationErrors($answerConfig, true);
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
            $answerConfig = $this->answerGrader->normalizeBlankConfiguration($answerConfig);
            $points = (float) $this->answerGrader->minorUnitsToDecimalString(
                $this->answerGrader->sumBlankPointsMinorUnits($answerConfig)
            );
        } elseif ($answerConfig !== null) {
            throw ValidationException::withMessages(['answer_config' => ['Answer configuration is only supported for short-answer and fill-in-the-blanks items.']]);
        }

        $stimulus = $data['stimulus'] ?? null;
        if (in_array($data['assessment_skill'], ['grammar', 'vocabulary'], true)) {
            if ($stimulus !== null) {
                throw ValidationException::withMessages(['stimulus' => ['Grammar and Vocabulary items cannot have a Reading or Listening stimulus.']]);
            }
        } elseif ($data['assessment_skill'] === 'reading') {
            if (! is_array($stimulus) || ($stimulus['kind'] ?? null) !== PlacementStimulus::READING
                || ! $this->validReadingContent($stimulus['reading_content'] ?? null)) {
                throw ValidationException::withMessages(['stimulus' => ['Reading items require a structured Reading passage.']]);
            }
        } elseif ($data['assessment_skill'] === 'listening') {
            if (! is_array($stimulus) || ($stimulus['kind'] ?? null) !== PlacementStimulus::LISTENING) {
                throw ValidationException::withMessages(['stimulus' => ['Listening items require a Listening stimulus before audio can be uploaded.']]);
            }
            $stimulus['audio_asset'] = $stimulus['audio_asset'] ?? null;
        }

        if (is_array($stimulus)) {
            $stimulus['title'] = trim((string) ($stimulus['title'] ?? ''));
            $stimulus['attribution'] = trim((string) ($stimulus['attribution'] ?? ''));
            $stimulus['content_license'] = trim((string) ($stimulus['content_license'] ?? ''));
            if ($stimulus['title'] === '' || $stimulus['attribution'] === '' || $stimulus['content_license'] === '') {
                throw ValidationException::withMessages(['stimulus' => ['Stimulus title, attribution and license are required.']]);
            }
            $url = $stimulus['source_url'] ?? null;
            if ($url !== null && (! filter_var($url, FILTER_VALIDATE_URL) || strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https')) {
                throw ValidationException::withMessages(['stimulus.source_url' => ['Stimulus source URLs must use HTTPS.']]);
            }
        }

        $sourceUrl = $data['source_url'] ?? null;
        if ($sourceUrl !== null && (! filter_var($sourceUrl, FILTER_VALIDATE_URL) || strtolower((string) parse_url($sourceUrl, PHP_URL_SCHEME)) !== 'https')) {
            throw ValidationException::withMessages(['source_url' => ['Source URLs must use HTTPS.']]);
        }

        return [
            'prompt' => trim($data['prompt']),
            'explanation' => $data['explanation'] ?? null,
            'answer_config' => $answerConfig,
            'points' => $points,
            'options' => collect($data['options'] ?? [])->map(fn (array $option, int $index): array => [
                'option_text' => trim($option['option_text']),
                'is_correct' => (bool) ($option['is_correct'] ?? false),
                'sort_order' => (int) ($option['sort_order'] ?? $index),
            ])->values()->all(),
            'stimulus' => $stimulus,
            'source_title' => trim($data['source_title']),
            'source_url' => $sourceUrl,
            'attribution' => trim($data['attribution']),
            'content_license' => trim($data['content_license']),
            'accessibility_notes' => isset($data['accessibility_notes']) ? trim($data['accessibility_notes']) : null,
        ];
    }

    private function validReadingContent(mixed $content): bool
    {
        $blocks = is_array($content) ? ($content['blocks'] ?? null) : null;
        if (! is_array($blocks) || $blocks === []) {
            return false;
        }
        foreach ($blocks as $block) {
            if (! is_array($block)) return false;
            if (in_array($block['type'] ?? null, ['paragraph', 'heading'], true)) {
                if (! is_string($block['text'] ?? null) || trim($block['text']) === '' || strip_tags($block['text']) !== $block['text']) return false;
            } elseif (($block['type'] ?? null) === 'list') {
                if (! is_array($block['items'] ?? null) || $block['items'] === []) return false;
                foreach ($block['items'] as $item) {
                    if (! is_string($item) || trim($item) === '' || strip_tags($item) !== $item) return false;
                }
            } else {
                return false;
            }
        }

        return true;
    }

    public static function reviewChecklistKeys(): array
    {
        return self::REVIEW_CHECKLIST;
    }
}
