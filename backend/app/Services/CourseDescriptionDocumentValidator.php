<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use JsonException;

class CourseDescriptionDocumentValidator
{
    private const FONT_SIZES = ['14px', '16px', '18px', '20px', '24px', '28px'];

    private int $nodeCount = 0;

    /**
     * Decode structured fields sent as JSON strings in multipart form requests.
     *
     * @param  array<int, string>  $fields
     */
    public function decodeRequestFields(Request $request, array $fields): void
    {
        foreach ($fields as $field) {
            $value = $request->input($field);
            if (! is_string($value)) {
                continue;
            }

            try {
                $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw ValidationException::withMessages([
                    $field => ['This field must contain valid JSON data.'],
                ]);
            }

            if (! is_array($decoded)) {
                throw ValidationException::withMessages([
                    $field => ['This field must contain a JSON object or array.'],
                ]);
            }

            $request->merge([$field => $decoded]);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function validate(mixed $document): ?array
    {
        if ($document === null) {
            return null;
        }

        if (! is_array($document) || ($document['type'] ?? null) !== 'doc') {
            $this->fail('The course description must be a valid rich text document.');
        }

        $this->nodeCount = 0;
        $this->validateNode($document, 0, null, 0);

        return $document;
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function validateNode(array $node, int $depth, ?string $parent, int $index): void
    {
        if ($depth > 20 || ++$this->nodeCount > 1500) {
            $this->fail('The course description is too large or deeply nested.');
        }

        $type = $node['type'] ?? null;
        $allowedTypes = [
            'doc', 'paragraph', 'heading', 'blockquote', 'bulletList', 'orderedList',
            'listItem', 'text', 'hardBreak', 'codeBlock', 'horizontalRule', 'image',
        ];

        if (! is_string($type) || ! in_array($type, $allowedTypes, true)) {
            $this->fail('The course description contains an unsupported content block.');
        }

        if (($parent === null && ($type !== 'doc' || $depth !== 0)) || ($parent !== null && ! $this->isValidChild($parent, $type, $index))) {
            $this->fail('The course description contains content in an unsupported location.');
        }

        if (array_diff(array_keys($node), ['type', 'attrs', 'content', 'text', 'marks']) !== []) {
            $this->fail('The course description contains unsupported document data.');
        }

        if (array_key_exists('attrs', $node)) {
            $this->validateNodeAttributes($type, $node['attrs']);
        }

        if ($type === 'text') {
            if (! is_string($node['text'] ?? null) || $node['text'] === '' || mb_strlen($node['text']) > 50000 || array_key_exists('content', $node)) {
                $this->fail('The course description contains invalid text.');
            }
        } elseif (array_key_exists('text', $node)) {
            $this->fail('Only text blocks can contain text.');
        }

        $content = $node['content'] ?? null;
        if (array_key_exists('content', $node) && (! is_array($content) || ! array_is_list($content))) {
            $this->fail('The course description contains invalid child content.');
        }

        $children = is_array($content) ? $content : [];
        if ($type === 'doc' && ! array_key_exists('content', $node)) {
            $this->fail('The course description must contain a document body.');
        }
        if (array_key_exists('content', $node) && ! in_array($type, ['doc', 'paragraph', 'heading', 'blockquote', 'bulletList', 'orderedList', 'listItem', 'codeBlock'], true)) {
            $this->fail('This course description block cannot contain child content.');
        }
        if (in_array($type, ['blockquote', 'bulletList', 'orderedList', 'listItem'], true) && $children === []) {
            $this->fail('A course description block is missing required content.');
        }

        foreach ($children as $childIndex => $child) {
            if (! is_array($child)) {
                $this->fail('The course description contains an invalid content block.');
            }
            $this->validateNode($child, $depth + 1, $type, $childIndex);
        }

        if (array_key_exists('marks', $node)) {
            $this->validateMarks($type, $parent, $node['marks']);
        }
    }

    private function isValidChild(string $parent, string $child, int $index): bool
    {
        $blockTypes = ['paragraph', 'heading', 'blockquote', 'bulletList', 'orderedList', 'codeBlock', 'horizontalRule', 'image'];

        return match ($parent) {
            'doc', 'blockquote' => in_array($child, $blockTypes, true),
            'paragraph', 'heading' => in_array($child, ['text', 'hardBreak'], true),
            'bulletList', 'orderedList' => $child === 'listItem',
            'listItem' => $index === 0 ? $child === 'paragraph' : in_array($child, $blockTypes, true),
            'codeBlock' => $child === 'text',
            default => false,
        };
    }

    private function validateNodeAttributes(string $type, mixed $attributes): void
    {
        if (! is_array($attributes)) {
            $this->fail('The course description contains invalid block attributes.');
        }

        $allowedAttributes = match ($type) {
            'paragraph' => ['textAlign'],
            'heading' => ['level', 'textAlign'],
            'orderedList' => ['start', 'type'],
            'codeBlock' => ['language'],
            'image' => [
                'src',
                'alt',
                'title',
                'width',
                'height',
                'alignment',
                'widthPercent',
                'caption',
                'textWrap',
            ],
            default => [],
        };

        if (array_diff(array_keys($attributes), $allowedAttributes) !== []) {
            $this->fail('The course description contains attributes that are not supported.');
        }

        if (in_array($type, ['paragraph', 'heading'], true) && isset($attributes['textAlign']) && ! in_array($attributes['textAlign'], ['left', 'center', 'right', 'justify'], true)) {
            $this->fail('Text alignment must use a supported value.');
        }
        if ($type === 'heading' && isset($attributes['level']) && (! is_int($attributes['level']) || $attributes['level'] < 2 || $attributes['level'] > 6)) {
            $this->fail('Course description headings must be between level 2 and 6.');
        }
        if ($type === 'orderedList' && isset($attributes['start']) && (! is_int($attributes['start']) || $attributes['start'] < 1)) {
            $this->fail('Ordered lists must have a positive starting number.');
        }
        if ($type === 'orderedList' && isset($attributes['type']) && ! in_array($attributes['type'], ['1', 'a', 'A', 'i', 'I'], true)) {
            $this->fail('Ordered lists must use a supported marker style.');
        }

        if ($type === 'image') {
            $src = $attributes['src'] ?? null;
            if (! is_string($src) || ! $this->isSafeUrl($src, ['http', 'https'])) {
                $this->fail('Course description images must use a public HTTP or HTTPS URL.');
            }
            foreach (['alt', 'title', 'caption'] as $textAttribute) {
                if (isset($attributes[$textAttribute]) && (! is_string($attributes[$textAttribute]) || mb_strlen($attributes[$textAttribute]) > 2000)) {
                    $this->fail('Image alternative text and captions must be plain text.');
                }
            }
            if (isset($attributes['alignment']) && ! in_array($attributes['alignment'], ['left', 'center', 'right', 'full'], true)) {
                $this->fail('Image alignment must use a supported value.');
            }
            if (
                isset($attributes['textWrap']) &&
                ! in_array($attributes['textWrap'], ['none', 'start', 'end'], true)
            ) {
                $this->fail('Image text wrapping must use a supported value.');
            }
            if (isset($attributes['widthPercent']) && (! is_int($attributes['widthPercent']) || $attributes['widthPercent'] < 20 || $attributes['widthPercent'] > 100)) {
                $this->fail('Image width must be between 20 and 100 percent.');
            }
            foreach (['width', 'height'] as $dimension) {
                if (isset($attributes[$dimension]) && (! is_int($attributes[$dimension]) || $attributes[$dimension] < 50 || $attributes[$dimension] > 3000)) {
                    $this->fail('Image dimensions must be between 50 and 3000 pixels.');
                }
            }
        }
    }

    private function validateMarks(string $nodeType, ?string $parent, mixed $marks): void
    {
        if (! in_array($nodeType, ['text', 'hardBreak'], true) || ! is_array($marks) || ! array_is_list($marks) || ($parent === 'codeBlock' && $marks !== [])) {
            $this->fail('The course description contains invalid text formatting.');
        }

        $seen = [];
        foreach ($marks as $mark) {
            if (! is_array($mark) || array_diff(array_keys($mark), ['type', 'attrs']) !== [] || ! is_string($mark['type'] ?? null)) {
                $this->fail('The course description contains unsupported text formatting.');
            }

            $type = $mark['type'];
            $allowedAttributes = match ($type) {
                'link' => ['href', 'target', 'rel', 'class', 'title'],
                'highlight' => ['color'],
                'textStyle' => ['fontSize'],
                default => [],
            };

            if (! in_array($type, ['bold', 'italic', 'underline', 'strike', 'code', 'highlight', 'link', 'textStyle'], true) || isset($seen[$type])) {
                $this->fail('The course description contains unsupported or repeated text formatting.');
            }
            $seen[$type] = true;
            $attributes = $mark['attrs'] ?? [];
            if (! is_array($attributes) || array_diff(array_keys($attributes), $allowedAttributes) !== []) {
                $this->fail('The course description contains unsupported text style values.');
            }
            foreach ($attributes as $name => $value) {
                if ($value !== null && ! is_string($value)) {
                    $this->fail('Text style values must be plain text.');
                }
                if ($name === 'fontSize' && $value !== null && ! in_array($value, self::FONT_SIZES, true)) {
                    $this->fail('Font size must use one of the supported sizes.');
                }
            }
            if ($type === 'link' && (! is_string($attributes['href'] ?? null) || ! $this->isSafeUrl($attributes['href'], ['http', 'https', 'mailto']))) {
                $this->fail('Links must use HTTP, HTTPS, or mailto destinations.');
            }
            if ($type === 'highlight' && isset($attributes['color']) && ! preg_match('/^#[\da-f]{3,8}$/i', $attributes['color'])) {
                $this->fail('Highlight colors must use a hexadecimal color value.');
            }
        }
    }

    /**
     * @param  array<int, string>  $protocols
     */
    private function isSafeUrl(string $value, array $protocols): bool
    {
        $url = trim($value);
        if (preg_match('/[\x00-\x20]/', $url) === 1) {
            return false;
        }

        $parts = parse_url($url);
        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $scheme = $parts['scheme'] ?? null;
        if (! is_string($scheme) || ! in_array(strtolower($scheme), $protocols, true)) {
            return false;
        }

        return ! in_array(strtolower($scheme), ['http', 'https'], true)
            || is_string($parts['host'] ?? null);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages([
            'description_content_json' => [$message],
        ]);
    }
}
