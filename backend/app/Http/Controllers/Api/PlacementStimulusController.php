<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\ExerciseAttempt;
use App\Models\PlacementMediaAsset;
use App\Models\PlacementStimulus;
use App\Models\PlacementTest;
use App\Models\PlacementTestAssignment;
use App\Models\PlacementTestRevision;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\Learning\PlacementStimulusService;
use App\Services\Learning\PlacementTestService;
use App\Services\Learning\PrivateStoredMediaAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PlacementStimulusController extends Controller
{
    public function index(Request $request, string $centerSlug, string $placementTest): JsonResponse
    {
        $center = $this->center($request);
        $test = $this->test($center, $placementTest);
        $stimuli = PlacementStimulus::query()->forCenter((int) $center->id)->where('exercise_id', $test->exercise_id)
            ->with('mediaAsset')->orderBy('id')->get()->map(fn (PlacementStimulus $item) => $this->payload($item));

        return response()->json(['data' => $stimuli]);
    }

    public function store(Request $request, string $centerSlug, string $placementTest, PlacementStimulusService $service): JsonResponse
    {
        $center = $this->center($request);
        $test = $this->test($center, $placementTest);
        $item = $service->save($center, $test, $this->validatedStimulus($request), $request->user());

        return response()->json(['data' => $this->payload($item->load('mediaAsset'))], 201);
    }

    public function update(Request $request, string $centerSlug, string $placementTest, string $stimulus, PlacementStimulusService $service): JsonResponse
    {
        $center = $this->center($request);
        $test = $this->test($center, $placementTest);
        $item = $service->save($center, $test, $this->validatedStimulus($request), $request->user(), (int) $stimulus);

        return response()->json(['data' => $this->payload($item->load('mediaAsset'))]);
    }

    public function uploadAudio(Request $request, string $centerSlug, string $placementTest, string $stimulus, PlacementStimulusService $service): JsonResponse
    {
        $center = $this->center($request);
        $test = $this->test($center, $placementTest);
        $item = PlacementStimulus::query()->forCenter((int) $center->id)->where('exercise_id', $test->exercise_id)
            ->whereKey((int) $stimulus)->firstOrFail();
        $data = $request->validate(['file' => ['required', 'file']]);
        $asset = $service->uploadAudio($center, $test, $item, $request->user(), $data['file']);
        $item->refresh()->load('mediaAsset');

        return response()->json(['data' => $this->payload($item)], 201);
    }

    public function adminPreview(Request $request, string $centerSlug, string $placementTest, string $stimulus, PrivateStoredMediaAccessService $media): JsonResponse
    {
        $center = $this->center($request);
        $test = $this->test($center, $placementTest);
        $item = PlacementStimulus::query()->forCenter((int) $center->id)->where('exercise_id', $test->exercise_id)
            ->whereKey((int) $stimulus)->with('mediaAsset')->firstOrFail();
        abort_unless($item->kind === PlacementStimulus::LISTENING && $item->mediaAsset, 404, 'Audio preview unavailable.');

        return response()->json(['data' => $media->createInlineUrl(
            $item->mediaAsset->storage_disk,
            $item->mediaAsset->storage_key,
            $item->mediaAsset->mime_type,
            $item->mediaAsset->original_filename
        )])->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function studentAudioAccess(
        Request $request,
        string $centerSlug,
        string $assignment,
        string $attempt,
        string $stimulus,
        PlacementTestService $placements,
        PrivateStoredMediaAccessService $media
    ): JsonResponse {
        $center = $this->center($request);
        $user = $request->user();
        abort_unless($user instanceof User && $user->isActive() && $user->hasRoleInCenter($center, 'student'), 403, 'Active student membership required.');
        $student = StudentProfile::query()->forCenter((int) $center->id)->where('user_id', $user->id)
            ->where('status', StudentProfile::STATUS_ACTIVE)->firstOrFail();
        $record = PlacementTestAssignment::query()->forCenter((int) $center->id)->whereKey((int) $assignment)
            ->where('student_profile_id', $student->id)->with('revision')->firstOrFail();
        $owned = $placements->ownedAttempt($user, $center, $record, (int) $attempt, true);
        abort_unless((int) $owned->placement_test_revision_id === (int) $record->placement_test_revision_id
            && $owned->placement_test_revision_id !== null, 404, 'Listening media not found.');
        $revision = PlacementTestRevision::query()->where('center_id', $center->id)
            ->where('placement_test_id', $record->placement_test_id)->whereKey($owned->placement_test_revision_id)->firstOrFail();
        abort_unless($this->isReferencedByListeningQuestion($revision, (int) $stimulus), 404, 'Listening media not found.');
        $snapshots = $revision->stimuli_snapshot ?? [];
        $snapshot = collect($snapshots)->first(fn ($item) => (int) ($item['id'] ?? 0) === (int) $stimulus);
        abort_unless(is_array($snapshot) && ($snapshot['kind'] ?? null) === PlacementStimulus::LISTENING
            && is_array($snapshot['media'] ?? null), 404, 'Listening media not found.');
        $mediaSnapshot = $snapshot['media'];
        $asset = PlacementMediaAsset::query()->forCenter((int) $center->id)->where('exercise_id', $owned->exercise_id)
            ->whereKey((int) ($mediaSnapshot['id'] ?? 0))->firstOrFail();
        abort_unless($asset->storage_disk === ($mediaSnapshot['storage_disk'] ?? null)
            && $asset->storage_key === ($mediaSnapshot['storage_key'] ?? null)
            && $asset->checksum_sha256 === ($mediaSnapshot['checksum_sha256'] ?? null), 404, 'Listening media not found.');
        $access = $asset->storage_disk === 's3'
            ? $media->createInlineUrl($asset->storage_disk, $asset->storage_key, $asset->mime_type, $asset->original_filename)
            : $media->createSignedStreamUrl((string) $center->slug, $record->id, $owned->id, (int) $stimulus);

        return response()->json(['data' => ['url' => $access['url'], 'mime_type' => $asset->mime_type, 'expires_at' => $access['expires_at']]])
            ->header('Cache-Control', 'private, no-store, max-age=0')
            ->header('Pragma', 'no-cache');
    }

    /** Serve private local audio with single byte-range support for browser seeking. */
    public function streamAudio(Request $request, string $centerSlug, string $assignment, string $attempt, string $stimulus): StreamedResponse
    {
        $center = Center::query()->where('slug', $centerSlug)->firstOrFail();
        $record = PlacementTestAssignment::query()->where('center_id', $center->id)->whereKey((int) $assignment)->firstOrFail();
        $owned = ExerciseAttempt::query()->where('center_id', $center->id)
            ->where('placement_test_assignment_id', $record->id)->where('student_profile_id', $record->student_profile_id)
            ->whereKey((int) $attempt)->where('status', ExerciseAttempt::STATUS_IN_PROGRESS)->firstOrFail();
        abort_unless($owned->placement_test_revision_id !== null
            && (int) $owned->placement_test_revision_id === (int) $record->placement_test_revision_id, 404, 'Listening media not found.');
        $revision = PlacementTestRevision::query()->where('center_id', $center->id)
            ->where('placement_test_id', $record->placement_test_id)->whereKey($owned->placement_test_revision_id)->firstOrFail();
        abort_unless($this->isReferencedByListeningQuestion($revision, (int) $stimulus), 404, 'Listening media not found.');
        $snapshot = collect($revision->stimuli_snapshot ?? [])->first(fn ($item) => (int) ($item['id'] ?? 0) === (int) $stimulus);
        abort_unless(is_array($snapshot) && ($snapshot['kind'] ?? null) === PlacementStimulus::LISTENING && is_array($snapshot['media'] ?? null), 404, 'Listening media not found.');
        $mediaSnapshot = $snapshot['media'];
        $asset = PlacementMediaAsset::query()->where('center_id', $center->id)->where('exercise_id', $owned->exercise_id)
            ->whereKey((int) ($mediaSnapshot['id'] ?? 0))->firstOrFail();
        abort_unless($asset->storage_disk === 'private'
            && $asset->storage_key === ($mediaSnapshot['storage_key'] ?? null)
            && $asset->checksum_sha256 === ($mediaSnapshot['checksum_sha256'] ?? null), 404, 'Listening media not found.');
        $disk = Storage::disk($asset->storage_disk);
        abort_unless($disk->exists($asset->storage_key), 404, 'Listening media not found.');
        $size = (int) $asset->size_bytes;
        $start = 0;
        $end = max(0, $size - 1);
        $status = 200;
        $range = $request->header('Range');
        if ($range !== null) {
            if (preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $matches) !== 1 || ($matches[1] === '' && $matches[2] === '')) {
                return response()->stream(fn () => null, 416, ['Content-Range' => "bytes */{$size}", 'Accept-Ranges' => 'bytes', 'Cache-Control' => 'private, no-store']);
            }
            if ($matches[1] === '') {
                $suffix = (int) $matches[2];
                $start = max(0, $size - $suffix);
            } else {
                $start = (int) $matches[1];
                if ($matches[2] !== '') {
                    $end = min($end, (int) $matches[2]);
                }
            }
            if ($start >= $size || $end < $start) {
                return response()->stream(fn () => null, 416, ['Content-Range' => "bytes */{$size}", 'Accept-Ranges' => 'bytes', 'Cache-Control' => 'private, no-store']);
            }
            $status = 206;
        }
        $length = $end - $start + 1;
        $headers = [
            'Content-Type' => $asset->mime_type,
            'Content-Length' => (string) $length,
            'Content-Disposition' => 'inline; filename="audio"',
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ];
        if ($status === 206) {
            $headers['Content-Range'] = "bytes {$start}-{$end}/{$size}";
        }

        return response()->stream(function () use ($disk, $asset, $start, $length): void {
            $stream = $disk->readStream($asset->storage_key);
            abort_unless(is_resource($stream), 404, 'Listening media not found.');
            if ($start > 0) {
                fseek($stream, $start);
            }
            $remaining = $length;
            while ($remaining > 0 && ! feof($stream)) {
                $chunk = fread($stream, min(8192, $remaining));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                echo $chunk;
                $remaining -= strlen($chunk);
                flush();
            }
            fclose($stream);
        }, $status, $headers);
    }

    /** @return array<string, mixed> */
    private function validatedStimulus(Request $request): array
    {
        return $request->validate([
            'kind' => ['required', 'in:reading_passage,listening_audio'],
            'title' => ['required', 'string', 'max:255'],
            // Listening stimuli intentionally carry a null reading_content value.
            'reading_content' => ['sometimes', 'nullable', 'array:blocks'],
            'reading_content.blocks' => ['sometimes', 'array', 'min:1', 'max:200'],
            'reading_content.blocks.*' => ['required', 'array:type,text,items'],
            'reading_content.blocks.*.type' => ['required', 'in:paragraph,heading,list'],
            'reading_content.blocks.*.text' => ['sometimes', 'string', 'max:5000'],
            'reading_content.blocks.*.items' => ['sometimes', 'array', 'min:1', 'max:100'],
            'reading_content.blocks.*.items.*' => ['string', 'max:2000'],
            'transcript' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'source_url' => ['sometimes', 'nullable', 'url:https', 'max:2048'],
            'attribution' => ['required', 'string', 'max:1000'],
            'content_license' => ['required', 'string', 'max:255'],
        ]);
    }

    /** @return array<string, mixed> */
    private function payload(PlacementStimulus $item): array
    {
        return [
            'id' => $item->id, 'kind' => $item->kind, 'title' => $item->title,
            'reading_content' => $item->reading_content, 'transcript' => $item->transcript,
            'source_url' => $item->source_url, 'attribution' => $item->attribution,
            'content_license' => $item->content_license,
            'media_asset' => $item->mediaAsset ? [
                'id' => $item->mediaAsset->id, 'original_filename' => $item->mediaAsset->original_filename,
                'mime_type' => $item->mediaAsset->mime_type, 'size_bytes' => $item->mediaAsset->size_bytes,
                'checksum_sha256' => $item->mediaAsset->checksum_sha256, 'status' => $item->mediaAsset->status,
            ] : null,
        ];
    }

    private function center(Request $request): Center
    {
        $center = $request->attributes->get('current_center');
        abort_unless($center instanceof Center, 404, 'Center not found.');

        return $center;
    }

    private function test(Center $center, string $id): PlacementTest
    {
        return PlacementTest::query()->forCenter((int) $center->id)->whereKey((int) $id)->firstOrFail();
    }

    private function isReferencedByListeningQuestion(PlacementTestRevision $revision, int $stimulusId): bool
    {
        return collect($revision->questions_snapshot ?? [])->contains(fn (array $question): bool => ($question['assessment_skill'] ?? null) === 'listening'
            && (int) ($question['placement_stimulus_id'] ?? 0) === $stimulusId
        );
    }
}
