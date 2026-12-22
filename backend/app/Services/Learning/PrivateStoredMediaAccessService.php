<?php

namespace App\Services\Learning;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/** Shared short-lived access for private local and S3 objects. */
class PrivateStoredMediaAccessService
{
    /** @return array{url: string, expires_at: string} */
    public function createSignedStreamUrl(string $centerSlug, int $assignmentId, int $attemptId, int $stimulusId): array
    {
        $ttl = max(1, min(15, (int) config('learning.media.temporary_url_ttl_minutes', 3)));
        $expiresAt = now()->addMinutes($ttl);

        return [
            'url' => URL::temporarySignedRoute('api.placement-media.stream', $expiresAt, [
                'centerSlug' => $centerSlug, 'assignment' => $assignmentId,
                'attempt' => $attemptId, 'stimulus' => $stimulusId,
            ]),
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    /** @return array{url: string, expires_at: string} */
    public function createInlineUrl(string $diskName, string $key, string $mimeType, string $filename): array
    {
        $allowed = config('learning.media.allowed_disks', ['private', 's3']);
        abort_unless(is_array($allowed) && in_array($diskName, $allowed, true), 404, 'Private media is unavailable.');
        $normalized = str_replace('\\', '/', $key);
        abort_unless($normalized !== '' && ! str_starts_with($normalized, '/')
            && ! str_contains($normalized, "\0") && ! in_array('..', explode('/', $normalized), true)
            && ! in_array('.', explode('/', $normalized), true), 404, 'Private media is unavailable.');

        $disk = Storage::disk($diskName);
        abort_unless($disk->exists($normalized), 404, 'Private media is unavailable.');
        $ttl = max(1, min(15, (int) config('learning.media.temporary_url_ttl_minutes', 3)));
        $expiresAt = now()->addMinutes($ttl);
        $safeFilename = mb_substr(preg_replace('/[\x00-\x1F\x7F"\\\\\/]/u', '_', basename(str_replace('\\', '/', $filename))) ?: 'audio', 180);
        $url = $disk->temporaryUrl($normalized, $expiresAt, $diskName === 's3' ? [
            'ResponseContentType' => $mimeType,
            'ResponseContentDisposition' => 'inline; filename="'.$safeFilename.'"',
        ] : []);

        return ['url' => $url, 'expires_at' => $expiresAt->toIso8601String()];
    }
}
