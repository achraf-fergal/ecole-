<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\PlacementItemBankEntry;
use App\Models\PlacementItemBankRevision;
use App\Models\PlacementTest;
use App\Models\Question;
use App\Models\User;
use App\Services\Learning\PlacementAssessmentTaxonomy;
use App\Services\Learning\PlacementItemBankService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CenterAdminPlacementItemBankController extends Controller
{
    public function index(Request $request, string $centerSlug, PlacementItemBankService $bank): JsonResponse
    {
        $center = $this->center($request);
        $filters = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:120'],
            'language_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'skill' => ['sometimes', 'nullable', Rule::in(Question::ASSESSMENT_SKILLS)],
            'question_type' => ['sometimes', 'nullable', Rule::in(Question::TYPES)],
            'task_type' => ['sometimes', 'nullable', Rule::in(PlacementItemBankService::taskTypes())],
            'cefr_code' => ['sometimes', 'nullable', 'string', 'max:16'],
            'status' => ['sometimes', Rule::in(['active', 'retired', 'all'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $entries = $bank->list($center, $filters);
        $items = $entries->getCollection()->map(fn (PlacementItemBankEntry $entry): array => $this->entryPayload($entry))->values();

        return response()->json(['data' => [
            'items' => $items,
            'meta' => [
                'current_page' => $entries->currentPage(),
                'last_page' => $entries->lastPage(),
                'per_page' => $entries->perPage(),
                'total' => $entries->total(),
                'from' => $entries->firstItem(),
                'to' => $entries->lastItem(),
            ],
        ]]);
    }

    public function store(Request $request, string $centerSlug, PlacementItemBankService $bank): JsonResponse
    {
        $center = $this->center($request);
        $entry = $bank->create($center, $request->user(), $this->validatedItem($request));

        return response()->json(['data' => $this->entryPayload($bank->find($center, (int) $entry->id))], 201);
    }

    public function show(Request $request, string $centerSlug, string $entry, PlacementItemBankService $bank): JsonResponse
    {
        $center = $this->center($request);
        $record = $bank->find($center, (int) $entry);

        return response()->json(['data' => $this->entryPayload($record, true)]);
    }

    public function update(Request $request, string $centerSlug, string $entry, PlacementItemBankService $bank): JsonResponse
    {
        $center = $this->center($request);
        $record = PlacementItemBankEntry::query()->forCenter((int) $center->id)->whereKey((int) $entry)->firstOrFail();
        $updated = $bank->updateDraft($center, $record, $request->user(), $this->validatedItem($request));

        return response()->json(['data' => $this->entryPayload($updated, true)]);
    }

    public function review(Request $request, string $centerSlug, string $entry, string $revision, PlacementItemBankService $bank): JsonResponse
    {
        $center = $this->center($request);
        $this->assertReviewer($center, $request->user());
        $record = PlacementItemBankEntry::query()->forCenter((int) $center->id)->whereKey((int) $entry)->firstOrFail();
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'needs_revision', 'reject'])],
            'note' => ['required', 'string', 'min:5', 'max:5000'],
            'checklist' => ['required', 'array:content_accuracy,cefr_alignment,task_validity,answer_key,distractors,language_quality,fairness_accessibility,source_rights'],
            'checklist.content_accuracy' => ['required', Rule::in(['satisfied', 'needs_attention', 'not_applicable'])],
            'checklist.cefr_alignment' => ['required', Rule::in(['satisfied', 'needs_attention', 'not_applicable'])],
            'checklist.task_validity' => ['required', Rule::in(['satisfied', 'needs_attention', 'not_applicable'])],
            'checklist.answer_key' => ['required', Rule::in(['satisfied', 'needs_attention', 'not_applicable'])],
            'checklist.distractors' => ['required', Rule::in(['satisfied', 'needs_attention', 'not_applicable'])],
            'checklist.language_quality' => ['required', Rule::in(['satisfied', 'needs_attention', 'not_applicable'])],
            'checklist.fairness_accessibility' => ['required', Rule::in(['satisfied', 'needs_attention', 'not_applicable'])],
            'checklist.source_rights' => ['required', Rule::in(['satisfied', 'needs_attention', 'not_applicable'])],
        ]);
        $review = $bank->addReview($center, $record, (int) $revision, $request->user(), $data);

        return response()->json(['data' => $this->reviewPayload($review->load('reviewer:id,name'))], 201);
    }

    public function publish(Request $request, string $centerSlug, string $entry, string $revision, PlacementItemBankService $bank): JsonResponse
    {
        $center = $this->center($request);
        $this->assertReviewer($center, $request->user());
        $record = PlacementItemBankEntry::query()->forCenter((int) $center->id)->whereKey((int) $entry)->firstOrFail();
        $published = $bank->publishRevision($center, $record, (int) $revision);

        return response()->json(['data' => $this->revisionPayload($published->load('targetCefrLevel', 'reviews.reviewer'))]);
    }

    public function audioPreview(Request $request, string $centerSlug, string $entry, string $revision): JsonResponse
    {
        $center = $this->center($request);
        $record = PlacementItemBankRevision::query()->forCenter((int) $center->id)
            ->where('entry_id', (int) $entry)->whereKey((int) $revision)->firstOrFail();
        $this->assertAudioPreviewAccess($center, $request->user(), $record);
        $asset = $record->content_snapshot['stimulus']['audio_asset'] ?? null;
        abort_unless(is_array($asset), 404, 'This Listening revision has no audio asset.');
        $disk = (string) ($asset['storage_disk'] ?? '');
        $key = (string) ($asset['storage_key'] ?? '');
        $allowed = config('learning.media.allowed_disks', []);
        abort_unless(is_array($allowed) && in_array($disk, $allowed, true)
            && in_array($disk, ['private', 's3'], true)
            && Storage::disk($disk)->exists($key), 404, 'The Listening audio asset is unavailable.');
        $ttl = max(1, (int) config('learning.media.temporary_url_ttl_minutes', 3));
        $expiresAt = now()->addMinutes($ttl);

        return response()->json(['data' => [
            'url' => URL::temporarySignedRoute('api.placement-item-bank-media.stream', $expiresAt, [
                'centerSlug' => $center->slug, 'entry' => $entry, 'revision' => $revision,
            ]),
            'expires_at' => $expiresAt->toIso8601String(),
            'mime_type' => $asset['mime_type'] ?? 'application/octet-stream',
        ]]);
    }

    public function streamAudio(Request $request, string $centerSlug, string $entry, string $revision)
    {
        $center = Center::query()->where('slug', $centerSlug)->firstOrFail();
        $record = PlacementItemBankRevision::query()->forCenter((int) $center->id)
            ->where('entry_id', (int) $entry)->whereKey((int) $revision)->firstOrFail();
        $asset = $record->content_snapshot['stimulus']['audio_asset'] ?? null;
        abort_unless(is_array($asset), 404);
        $disk = (string) ($asset['storage_disk'] ?? '');
        $key = (string) ($asset['storage_key'] ?? '');
        $allowed = config('learning.media.allowed_disks', []);
        abort_unless(is_array($allowed) && in_array($disk, $allowed, true)
            && in_array($disk, ['private', 's3'], true), 404);
        $storage = Storage::disk($disk);
        abort_unless($storage->exists($key), 404);
        $stream = $storage->readStream($key);
        abort_unless(is_resource($stream), 404);

        return response()->stream(function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type' => $asset['mime_type'] ?? 'application/octet-stream',
            'Content-Length' => (string) ($asset['size_bytes'] ?? ''),
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function retire(Request $request, string $centerSlug, string $entry, PlacementItemBankService $bank): JsonResponse
    {
        $center = $this->center($request);
        $this->assertReviewer($center, $request->user());
        $record = PlacementItemBankEntry::query()->forCenter((int) $center->id)->whereKey((int) $entry)->firstOrFail();

        return response()->json(['data' => $this->entryPayload($bank->retire($center, $record), true)]);
    }

    public function uploadAudio(Request $request, string $centerSlug, string $entry, string $revision, PlacementItemBankService $bank): JsonResponse
    {
        $center = $this->center($request);
        $record = PlacementItemBankEntry::query()->forCenter((int) $center->id)->whereKey((int) $entry)->firstOrFail();
        $data = $request->validate(['audio' => ['required', 'file']]);
        $updated = $bank->uploadListeningAudio($center, $record, (int) $revision, $request->user(), $data['audio']);

        return response()->json(['data' => $this->revisionPayload($updated)]);
    }

    public function import(Request $request, string $centerSlug, string $placementTest, PlacementItemBankService $bank): JsonResponse
    {
        $center = $this->center($request);
        $test = PlacementTest::query()->forCenter((int) $center->id)->whereKey((int) $placementTest)->firstOrFail();
        $data = $request->validate([
            'revision_ids' => ['required', 'array', 'min:1', 'max:100'],
            'revision_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        $result = $bank->importIntoTest($center, $test, $request->user(), array_map('intval', $data['revision_ids']));

        return response()->json(['data' => $result], 201);
    }

    private function validatedItem(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:255'],
            'language_id' => ['required', 'integer', 'min:1'],
            'assessment_skill' => ['required', Rule::in(Question::ASSESSMENT_SKILLS)],
            'target_cefr_level_template_id' => ['required', 'integer', 'exists:level_templates,id'],
            'question_type' => ['required', Rule::in(Question::TYPES)],
            'task_type' => ['required', Rule::in(PlacementItemBankService::taskTypes()), 'max:64'],
            'learning_objective' => ['required', 'string', 'min:5', 'max:1000'],
            'cefr_descriptor' => ['required', 'string', 'min:5', 'max:5000'],
            'prompt' => ['required', 'string', 'min:2', 'max:12000'],
            'explanation' => ['sometimes', 'nullable', 'string', 'max:12000'],
            'answer_config' => ['sometimes', 'nullable', 'array'],
            'points' => ['required', 'numeric', 'gt:0', 'max:10000'],
            'options' => ['sometimes', 'array', 'max:30'],
            'options.*' => ['required', 'array:option_text,is_correct,sort_order'],
            'options.*.option_text' => ['required', 'string', 'max:2000'],
            'options.*.is_correct' => ['required', 'boolean'],
            'options.*.sort_order' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'stimulus' => ['sometimes', 'nullable', 'array:kind,title,reading_content,transcript,source_url,attribution,content_license'],
            'stimulus.kind' => ['required_with:stimulus', Rule::in(['reading_passage', 'listening_audio'])],
            'stimulus.title' => ['required_with:stimulus', 'string', 'max:255'],
            'stimulus.reading_content' => ['sometimes', 'nullable', 'array'],
            'stimulus.transcript' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'stimulus.source_url' => ['sometimes', 'nullable', 'url:https', 'max:2048'],
            'stimulus.attribution' => ['required_with:stimulus', 'string', 'max:1000'],
            'stimulus.content_license' => ['required_with:stimulus', 'string', 'max:255'],
            'source_title' => ['required', 'string', 'min:2', 'max:255'],
            'source_url' => ['sometimes', 'nullable', 'url:https', 'max:2048'],
            'attribution' => ['required', 'string', 'max:1000'],
            'content_license' => ['required', 'string', 'max:255'],
            'accessibility_notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);
        if (! PlacementAssessmentTaxonomy::isTaskAllowedForSkill($data['assessment_skill'], $data['task_type'])) {
            throw ValidationException::withMessages([
                'task_type' => ["Task type '{$data['task_type']}' is not allowed for skill '{$data['assessment_skill']}'."],
            ]);
        }
        PlacementAssessmentTaxonomy::assertCompatible($data['task_type'], $data['question_type']);

        return $data;
    }

    private function center(Request $request): Center
    {
        $center = $request->attributes->get('current_center') ?? $request->route('center');
        if ($center instanceof Center) {
            return $center;
        }
        $slug = is_string($center) ? $center : (string) $request->route('centerSlug');

        return Center::query()->where('slug', $slug)->firstOrFail();
    }

    private function assertAudioPreviewAccess(Center $center, ?User $user, PlacementItemBankRevision $revision): void
    {
        $isCenterAdmin = $user instanceof User && $user->isActive()
            && $user->hasRoleInCenter($center, 'center_admin');
        $isRevisionAuthor = $isCenterAdmin && (int) $revision->created_by_user_id === (int) $user->id;
        $isAssessmentReviewer = $isCenterAdmin && $user->hasRoleInCenter($center, 'assessment_reviewer');

        abort_unless($isRevisionAuthor || $isAssessmentReviewer,
            403, 'Active revision author or center assessment reviewer role required in this center.');
    }

    private function assertReviewer(Center $center, ?User $user): void
    {
        abort_unless($user instanceof User && $user->isActive()
            && $user->hasRoleInCenter($center, 'center_admin')
            && $user->hasRoleInCenter($center, 'assessment_reviewer'),
            403, 'Active center admin assessment reviewer role required in this center.');
    }

    private function entryPayload(PlacementItemBankEntry $entry, bool $withHistory = false): array
    {
        $latest = $entry->latestRevision;
        $payload = [
            'id' => (int) $entry->id,
            'title' => $entry->title,
            'status' => $entry->status,
            'language_id' => (int) $entry->language_id,
            'language' => $entry->language ? ['id' => (int) $entry->language->id, 'code' => $entry->language->code, 'name' => $entry->language->name] : null,
            'created_by_user_id' => (int) $entry->created_by_user_id,
            'latest_revision' => $latest ? $this->revisionPayload($latest) : null,
            'latest_approved_revision' => $entry->relationLoaded('latestApprovedRevision') && $entry->latestApprovedRevision
                ? $this->revisionPayload($entry->latestApprovedRevision)
                : null,
        ];
        if ($withHistory) {
            $payload['revisions'] = $entry->revisions->map(fn (PlacementItemBankRevision $revision): array => $this->revisionPayload($revision))->values()->all();
        }

        return $payload;
    }

    private function revisionPayload(PlacementItemBankRevision $revision): array
    {
        $snapshot = $revision->content_snapshot ?? [];
        $stimulus = $snapshot['stimulus'] ?? null;
        if (is_array($stimulus) && is_array($stimulus['audio_asset'] ?? null)) {
            $audio = $stimulus['audio_asset'];
            $stimulus['audio_asset'] = [
                'available' => true,
                'original_filename' => $audio['original_filename'] ?? 'audio',
                'mime_type' => $audio['mime_type'] ?? null,
                'size_bytes' => $audio['size_bytes'] ?? null,
            ];
        }
        $snapshot['stimulus'] = $stimulus;

        return [
            'id' => (int) $revision->id,
            'version_number' => (int) $revision->version_number,
            'status' => $revision->status,
            'assessment_skill' => $revision->assessment_skill,
            'target_cefr_level_template_id' => (int) $revision->target_cefr_level_template_id,
            'target_cefr_level' => $revision->targetCefrLevel ? ['id' => (int) $revision->targetCefrLevel->id, 'code' => $revision->targetCefrLevel->code, 'name' => $revision->targetCefrLevel->name] : null,
            'question_type' => $revision->question_type,
            'task_type' => $revision->task_type,
            'learning_objective' => $revision->learning_objective,
            'cefr_descriptor' => $revision->cefr_descriptor,
            'content' => $snapshot,
            'created_by_user_id' => (int) $revision->created_by_user_id,
            'approved_at' => $revision->approved_at?->toIso8601String(),
            'usage_count' => (int) ($revision->questions_count ?? $revision->questions()->count()),
            'reviews' => $revision->relationLoaded('reviews')
                ? $revision->reviews->map(fn ($review): array => $this->reviewPayload($review))->values()->all()
                : [],
        ];
    }

    private function reviewPayload($review): array
    {
        return [
            'id' => (int) $review->id,
            'reviewer_user_id' => (int) $review->reviewer_user_id,
            'reviewer_name' => $review->reviewer?->name,
            'round' => (int) $review->round,
            'checklist' => $review->checklist,
            'decision' => $review->decision,
            'note' => $review->note,
            'reviewed_at' => $review->reviewed_at?->toIso8601String(),
        ];
    }
}
