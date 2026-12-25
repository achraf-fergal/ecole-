<?php

namespace App\Services\Learning;

use App\Models\Center;
use App\Models\Exercise;
use App\Models\PlacementMediaAsset;
use App\Models\PlacementStimulus;
use App\Models\PlacementTest;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class PlacementStimulusService
{
    public function __construct(private PlacementTestService $placements) {}

    private const AUDIO_TYPES = [
        'mp3' => ['audio/mpeg'],
        'm4a' => ['audio/mp4'],
        'ogg' => ['audio/ogg', 'application/ogg'],
        'oga' => ['audio/ogg', 'application/ogg'],
        'wav' => ['audio/wav', 'audio/x-wav', 'audio/vnd.wave'],
        'webm' => ['audio/webm'],
    ];

    public function save(Center $center, PlacementTest $test, array $data, User $actor, ?int $id = null): PlacementStimulus
    {
        return DB::transaction(function () use ($center, $test, $data, $actor, $id): PlacementStimulus {
            $lockedTest = PlacementTest::query()->forCenter((int) $center->id)->whereKey($test->id)->lockForUpdate()->firstOrFail();
            $exercise = Exercise::query()->forCenter((int) $center->id)->whereKey($lockedTest->exercise_id)
                ->where('assessment_type', Exercise::TYPE_PLACEMENT)->firstOrFail();
            $kind = (string) ($data['kind'] ?? '');
            abort_unless(in_array($kind, [PlacementStimulus::READING, PlacementStimulus::LISTENING], true), 422, 'Unsupported Placement stimulus kind.');
            $content = $kind === PlacementStimulus::READING ? $this->normalizeReadingContent($data['reading_content'] ?? null) : null;
            $transcript = $kind === PlacementStimulus::LISTENING ? $this->plainText($data['transcript'] ?? null, 10000) : null;
            $attributes = [
                'kind' => $kind,
                'title' => trim((string) ($data['title'] ?? '')),
                'reading_content' => $content,
                'transcript' => $transcript,
                'source_url' => $data['source_url'] ?? null,
                'attribution' => trim((string) ($data['attribution'] ?? '')),
                'content_license' => trim((string) ($data['content_license'] ?? '')),
            ];
            if ($attributes['title'] === '' || $attributes['attribution'] === '' || $attributes['content_license'] === '') {
                throw ValidationException::withMessages(['stimulus' => ['Title, attribution and content license are required.']]);
            }
            if ($attributes['source_url'] !== null && (! filter_var($attributes['source_url'], FILTER_VALIDATE_URL)
                || strtolower((string) parse_url($attributes['source_url'], PHP_URL_SCHEME)) !== 'https')) {
                throw ValidationException::withMessages(['source_url' => ['External source URLs must use HTTPS.']]);
            }
            if ($id === null) {
                $created = PlacementStimulus::query()->create($attributes + [
                    'center_id' => $center->id,
                    'exercise_id' => $exercise->id,
                ]);
                $this->placements->contentChanged($center, $lockedTest, $actor);

                return $created;
            }
            $stimulus = PlacementStimulus::query()->forCenter((int) $center->id)->where('exercise_id', $exercise->id)
                ->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($stimulus->kind !== $kind && $stimulus->questions()->exists()) {
                abort(409, 'A stimulus kind cannot change while questions reference it.');
            }
            $stimulus->update($attributes);
            $this->placements->contentChanged($center, $lockedTest, $actor);

            return $stimulus->fresh('mediaAsset');
        }, 3);
    }

    public function uploadAudio(Center $center, PlacementTest $test, PlacementStimulus $stimulus, User $actor, UploadedFile $file): PlacementMediaAsset
    {
        abort_unless($stimulus->kind === PlacementStimulus::LISTENING, 422, 'Audio can only be attached to a Listening stimulus.');
        $diskName = (string) config('learning.media.upload_disk', 'private');
        $allowedDisks = config('learning.media.allowed_disks', ['private', 's3']);
        abort_unless(is_array($allowedDisks) && in_array($diskName, $allowedDisks, true), 500, 'The configured Placement media disk is not allowed.');
        $limitBytes = max(1, (int) config('learning.media.max_audio_kb', 25600)) * 1024;
        $size = (int) $file->getSize();
        if (! $file->isValid() || $size < 1 || $size > $limitBytes) {
            throw ValidationException::withMessages(['file' => ['Audio file is invalid or exceeds the configured size limit.']]);
        }
        $extension = strtolower($file->getClientOriginalExtension());
        $mime = strtolower((string) (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath()));
        if (! isset(self::AUDIO_TYPES[$extension]) || ! in_array($mime, self::AUDIO_TYPES[$extension], true)) {
            throw ValidationException::withMessages(['file' => ['Upload an MP3, M4A, OGG, WAV or WebM audio file with matching detected audio content.']]);
        }
        $checksum = hash_file('sha256', $file->getRealPath());
        abort_unless(is_string($checksum), 422, 'Could not verify uploaded audio.');
        $safeName = $this->safeFilename($file->getClientOriginalName(), $extension);
        $key = 'placement/'.$center->id.'/'.$test->exercise_id.'/'.Str::uuid().'.'.$extension;
        $disk = Storage::disk($diskName);
        abort_unless($disk->putFileAs(dirname($key), $file, basename($key), ['visibility' => 'private']), 500, 'Audio could not be stored.');

        try {
            return DB::transaction(function () use ($center, $test, $stimulus, $actor, $diskName, $key, $safeName, $mime, $size, $checksum): PlacementMediaAsset {
                $lockedTest = PlacementTest::query()->forCenter((int) $center->id)->whereKey($test->id)->lockForUpdate()->firstOrFail();
                $lockedStimulus = PlacementStimulus::query()->forCenter((int) $center->id)->where('exercise_id', $lockedTest->exercise_id)
                    ->whereKey($stimulus->id)->lockForUpdate()->firstOrFail();
                abort_unless($lockedStimulus->kind === PlacementStimulus::LISTENING, 422, 'Audio can only be attached to a Listening stimulus.');
                $asset = PlacementMediaAsset::query()->create([
                    'center_id' => $center->id, 'exercise_id' => $lockedTest->exercise_id,
                    'storage_disk' => $diskName, 'storage_key' => $key, 'original_filename' => $safeName,
                    'mime_type' => $mime, 'size_bytes' => $size, 'checksum_sha256' => $checksum,
                    'status' => PlacementMediaAsset::STATUS_ACTIVE, 'uploaded_by_user_id' => $actor->id,
                ]);
                $lockedStimulus->update(['media_asset_id' => $asset->id]);
                $this->placements->contentChanged($center, $lockedTest, $actor);

                return $asset;
            }, 3);
        } catch (Throwable $exception) {
            $disk->delete($key);
            throw $exception;
        }
    }

    /** @return array{blocks: list<array{type: string, text?: string, items?: list<string>}>} */
    private function normalizeReadingContent(mixed $content): array
    {
        if (! is_array($content) || ! isset($content['blocks']) || ! is_array($content['blocks']) || $content['blocks'] === []) {
            throw ValidationException::withMessages(['reading_content' => ['Provide structured Reading content with at least one block.']]);
        }
        $blocks = [];
        foreach ($content['blocks'] as $index => $block) {
            if (! is_array($block) || ! in_array($block['type'] ?? null, ['paragraph', 'heading', 'list'], true)) {
                throw ValidationException::withMessages(["reading_content.blocks.{$index}" => ['Unsupported Reading content block.']]);
            }
            if ($block['type'] === 'list') {
                $items = $block['items'] ?? null;
                if (! is_array($items) || $items === []) {
                    throw ValidationException::withMessages(["reading_content.blocks.{$index}.items" => ['Lists require at least one item.']]);
                }
                $blocks[] = ['type' => 'list', 'items' => array_map(fn ($item) => $this->requiredPlainText($item, 2000), $items)];
            } else {
                $blocks[] = ['type' => $block['type'], 'text' => $this->requiredPlainText($block['text'] ?? null, 5000)];
            }
        }

        return ['blocks' => $blocks];
    }

    private function requiredPlainText(mixed $value, int $max): string
    {
        $text = $this->plainText($value, $max);
        if ($text === '' || strip_tags($text) !== $text) {
            throw ValidationException::withMessages(['reading_content' => ['Stimulus text must be plain text in structured blocks; HTML is not accepted.']]);
        }

        return $text;
    }

    private function plainText(mixed $value, int $max): string
    {
        if ($value === null) {
            return '';
        }
        if (! is_string($value) || mb_strlen($value) > $max) {
            throw ValidationException::withMessages(['stimulus' => ['Stimulus text is invalid or too long.']]);
        }

        return trim($value);
    }

    private function safeFilename(string $filename, string $extension): string
    {
        $name = basename(str_replace('\\', '/', $filename));
        $name = preg_replace('/[^\pL\pN._ -]/u', '_', $name) ?: 'audio';

        return mb_substr(pathinfo($name, PATHINFO_FILENAME), 0, 220).'.'.$extension;
    }
}
