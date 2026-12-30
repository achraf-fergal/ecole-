<?php

namespace App\Services\Assistant;

/**
 * Normalizes user-visible text for deterministic intent and FAQ matching.
 *
 * This is intentionally a matching normalizer, not a linguistic stemmer:
 * it unifies common Arabic orthographic variants without conflating letters
 * such as ta marbuta and ta.
 */
class AssistantTextNormalizer
{
    public function normalize(string $text): string
    {
        $normalized = mb_strtolower(trim($text), 'UTF-8');

        // Remove Arabic combining marks and tatweel so vocalized and
        // non-vocalized forms can be matched consistently.
        $normalized = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}\x{0640}]/u', '', $normalized) ?? $normalized;

        $normalized = strtr($normalized, [
            'أ' => 'ا',
            'إ' => 'ا',
            'آ' => 'ا',
            'ٱ' => 'ا',
            'ى' => 'ي',
            'ؤ' => 'و',
            'ئ' => 'ي',
            'ک' => 'ك',
            'ی' => 'ي',
        ]);

        $normalized = preg_replace('/[^\pL\pN]+/u', ' ', $normalized) ?? $normalized;

        return trim(preg_replace('/\s+/u', ' ', $normalized) ?? $normalized);
    }
}
