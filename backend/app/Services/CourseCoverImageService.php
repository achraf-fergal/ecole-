<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class CourseCoverImageService
{
    /**
     * @return array{path: string, url: string}
     */
    public function store(UploadedFile $image, int $centerId, int $courseId): array
    {
        $path = $image->storePublicly("courses/{$centerId}/{$courseId}", 'public');
        if (! is_string($path)) {
            throw new RuntimeException('The course cover image could not be stored.');
        }

        return [
            'path' => $path,
            'url' => Storage::disk('public')->url($path),
        ];
    }

    public function delete(string $path): void
    {
        Storage::disk('public')->delete($path);
    }
}
