<?php

namespace App\Services\Assistant;

/**
 * Shared whole-phrase boundary matching used by the knowledge resolver
 * (course gate, recent-context detection, catalogue requests) and by the
 * engine (course intents).
 *
 * Both sides are lowercased, Latin-accent-folded and stripped of
 * punctuation, then needles must appear as complete token sequences —
 * never as substrings inside unrelated words. This replaces the two
 * previously duplicated private copies in AssistantEngine and
 * AssistantKnowledgeResolver.
 */
final class AssistantPhraseMatcher
{
    /**
     * @param  array<int, string>  $needles
     */
    public static function containsAny(string $haystack, array $needles): bool
    {
        $paddedHaystack = self::pad($haystack);

        foreach ($needles as $needle) {
            $paddedNeedle = self::pad($needle);

            if (trim($paddedNeedle) !== '' && str_contains($paddedHaystack, $paddedNeedle)) {
                return true;
            }
        }

        return false;
    }

    private static function pad(string $text): string
    {
        $normalized = AssistantTextNormalizer::foldAccents(mb_strtolower($text));
        $normalized = preg_replace('/[^\pL\pN]+/u', ' ', $normalized) ?? $normalized;

        return ' '.trim(preg_replace('/\s+/u', ' ', $normalized) ?? $normalized).' ';
    }
}
