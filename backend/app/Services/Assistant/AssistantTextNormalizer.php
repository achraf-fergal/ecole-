<?php

namespace App\Services\Assistant;

/**
 * Normalizes user-visible text for deterministic intent and FAQ matching.
 *
 * This is intentionally a matching normalizer, not a linguistic stemmer:
 * it unifies common Arabic orthographic variants without conflating letters
 * such as ta marbuta and ta, and folds Latin accents (é -> e) so accented
 * and unaccented spellings of the same word match each other.
 */
class AssistantTextNormalizer
{
    /**
     * Latin diacritic folding map (lowercase keys; normalize() lowercases
     * first, and foldAccents() is documented to expect lowercased input).
     *
     * @var array<string, string>
     */
    private const ACCENT_MAP = [
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'ā' => 'a', 'ă' => 'a', 'ą' => 'a',
        'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ē' => 'e', 'ĕ' => 'e', 'ė' => 'e', 'ę' => 'e', 'ě' => 'e',
        'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ĩ' => 'i', 'ī' => 'i', 'ĭ' => 'i', 'į' => 'i', 'ı' => 'i',
        'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o', 'ō' => 'o', 'ŏ' => 'o', 'ő' => 'o',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ũ' => 'u', 'ū' => 'u', 'ŭ' => 'u', 'ů' => 'u', 'ű' => 'u', 'ų' => 'u',
        'ý' => 'y', 'ÿ' => 'y', 'ŷ' => 'y',
        'ç' => 'c', 'ć' => 'c', 'ĉ' => 'c', 'ċ' => 'c', 'č' => 'c',
        'ñ' => 'n', 'ń' => 'n',
        'ß' => 'ss', 'æ' => 'ae', 'œ' => 'oe', 'þ' => 'th', 'ð' => 'd', 'đ' => 'd',
        'ł' => 'l', 'š' => 's', 'ś' => 's', 'ş' => 's', 'ž' => 'z', 'ź' => 'z', 'ż' => 'z',
        'ř' => 'r', 'ť' => 't', 'ţ' => 't',
    ];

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

        // Fold Latin accents so "général" and "general" are the same token.
        $normalized = strtr($normalized, self::ACCENT_MAP);

        $normalized = preg_replace('/[^\pL\pN]+/u', ' ', $normalized) ?? $normalized;

        return trim(preg_replace('/\s+/u', ' ', $normalized) ?? $normalized);
    }

    /**
     * Fold Latin accents for callers that only lowercase (phrase matching).
     * Input is expected to be lowercased already.
     */
    public static function foldAccents(string $text): string
    {
        return strtr($text, self::ACCENT_MAP);
    }
}
