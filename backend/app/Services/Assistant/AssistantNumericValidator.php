<?php

namespace App\Services\Assistant;

/**
 * Numeric grounding check for model-generated answers.
 *
 * The most damaging assistant failure is a fluent answer with an
 * invented price, date or phone number. This validator extracts every
 * number from a candidate answer and verifies each one against the
 * set of numbers present in the verified facts (tool results, FAQ
 * text, ...) that the answer is allowed to use. Any number that does
 * not appear in the facts is a violation, and the caller must not
 * send the answer as-is (fall back to deterministic formatting or
 * abstain).
 *
 * Normalization handles the ways the same value is written across
 * en/fr/ar text: Arabic-Indic digits (١٢٠٠), thousands separators
 * ("1 200", "1.200", "1,200"), trailing decimal zeros ("1200.00"),
 * and rephrased dates/times (fact "2026-09-01" also grounds the bare
 * components 2026, 9 and 1, so "1 September 2026" validates).
 *
 * Deliberate blind spots, documented rather than hidden:
 * - Digits glued to a preceding letter are skipped (level codes like
 *   "A1", "B2"), as are English/French ordinals ("1st", "1ère").
 * - A number immediately followed by letters is still checked
 *   ("1200DH" checks 1200), matching Moroccan price conventions.
 * - The check is set-membership, not semantic: "1200" in a fact about
 *   seats would also ground "1200 MAD" in an answer. Callers should
 *   pass only the facts relevant to the question being answered.
 */
class AssistantNumericValidator
{
    /**
     * @var array<string, string>|null
     */
    private ?array $digitMap = null;

    /**
     * @param array<int, mixed> $allowedSources Fact texts (strings, or
     *        nested arrays of scalars such as tool results) whose
     *        numbers the answer is allowed to use.
     * @return array{valid: bool, violations: array<int, string>, checked: array<int, string>}
     */
    public function validate(string $answer, array $allowedSources): array
    {
        $allowed = $this->allowedNumbers($allowedSources);
        $checked = $this->extractNumbers($answer);

        $violations = [];
        foreach ($checked as $number) {
            if (! isset($allowed[$number])) {
                $violations[] = $number;
            }
        }

        return [
            'valid' => $violations === [],
            'violations' => $violations,
            'checked' => $checked,
        ];
    }

    /**
     * @param array<int, mixed> $allowedSources
     */
    public function isGrounded(string $answer, array $allowedSources): bool
    {
        return $this->validate($answer, $allowedSources)['valid'];
    }

    /**
     * Normalized numeric tokens found in the text, in order of first
     * appearance, duplicates removed.
     *
     * @return array<int, string>
     */
    public function extractNumbers(string $text): array
    {
        $normalizedText = $this->toWesternDigits($text);
        $pattern = '/(?<![\p{L}\d])(\d{1,2}:\d{2}(?::\d{2})?|\d{4}-\d{2}-\d{2}|\d{1,2}[.,\/-]\d{1,2}[.,\/-]\d{2,4}|\d{1,3}(?:[ ,\x{00A0}.]\d{3})+(?:[.,]\d{1,2})?|\d+(?:[.,]\d{1,2})?)/u';

        if (preg_match_all($pattern, $normalizedText, $matches, PREG_OFFSET_CAPTURE) === false) {
            return [];
        }

        $numbers = [];

        foreach ($matches[0] as $index => [$rawMatch, $offset]) {
            if ($this->isOrdinalSuffix($normalizedText, $offset + strlen($rawMatch))) {
                continue;
            }

            $normalized = $this->normalizeToken($matches[1][$index][0]);

            if ($normalized !== null && ! in_array($normalized, $numbers, true)) {
                $numbers[] = $normalized;
            }
        }

        return $numbers;
    }

    /**
     * @param array<int, mixed> $allowedSources
     * @return array<string, true>
     */
    private function allowedNumbers(array $allowedSources): array
    {
        $allowed = [];

        foreach ($this->flattenToStrings($allowedSources) as $source) {
            foreach ($this->extractNumbers($source) as $number) {
                $allowed[$number] = true;

                // Rephrased dates/times: also ground the bare
                // components ("2026-09-01" -> 2026, 9, 1;
                // "18:30" -> 18, 30).
                if (str_contains($number, ':')) {
                    foreach (explode(':', $number) as $part) {
                        $allowed[ltrim($part, '0') ?: '0'] = true;
                    }
                } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $number, $dateMatch) === 1
                    || preg_match('/^(\d{1,2})[.,\/-](\d{1,2})[.,\/-](\d{2,4})$/', $number, $dateMatch) === 1) {
                    foreach (array_slice($dateMatch, 1) as $part) {
                        $allowed[ltrim($part, '0') ?: '0'] = true;
                        // Two-digit years also ground the long form.
                        if (strlen($part) === 2 && (int) $part < 100) {
                            $allowed['20'.$part] = true;
                        }
                    }
                }
            }
        }

        return $allowed;
    }

    /**
     * @param array<int, mixed> $values
     * @return array<int, string>
     */
    private function flattenToStrings(array $values): array
    {
        $strings = [];

        foreach ($values as $value) {
            if (is_array($value)) {
                array_push($strings, ...$this->flattenToStrings($value));
            } elseif (is_string($value) || is_int($value) || is_float($value)) {
                $strings[] = (string) $value;
            }
        }

        return $strings;
    }

    private function normalizeToken(string $token): ?string
    {
        // Times: zero-pad the hour, drop ":00" seconds.
        if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $token, $timeMatch) === 1) {
            $time = sprintf('%02d:%s', (int) $timeMatch[1], $timeMatch[2]);

            if (isset($timeMatch[3]) && $timeMatch[3] !== '00') {
                $time .= ':'.$timeMatch[3];
            }

            return $time;
        }

        // ISO dates stay as-is.
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $token) === 1) {
            return $token;
        }

        // Other dates: unify separators to "-".
        if (preg_match('/^(\d{1,2})[.,\/-](\d{1,2})[.,\/-](\d{2,4})$/', $token, $dateMatch) === 1) {
            return $dateMatch[1].'-'.$dateMatch[2].'-'.$dateMatch[3];
        }

        // Grouped integers ("1 200", "1.200", "1,200", "1.200,50"):
        // strip group separators, keep an optional decimal tail.
        if (preg_match('/^\d{1,3}(?:[ ,\x{00A0}.]\d{3})+(?:[.,](\d{1,2}))?$/', $token, $groupMatch) === 1) {
            $integerPart = preg_replace('/[ ,\x{00A0}.]/', '', $token);
            $decimal = $groupMatch[1] ?? null;

            if ($decimal !== null && strlen($token) > strlen((string) $integerPart)) {
                // The stripped digits end with the decimal tail;
                // rebuild the integer part without it.
                $integerPart = substr((string) $integerPart, 0, -strlen($decimal));
                $integerPart = ltrim($integerPart, '0') ?: '0';

                return $this->withDecimal($integerPart, $decimal);
            }

            return ltrim((string) $integerPart, '0') ?: '0';
        }

        // Plain integers and decimals ("1200", "1200.00", "1,5").
        if (preg_match('/^(\d+)(?:[.,](\d{1,2}))?$/', $token, $decimalMatch) === 1) {
            $integerPart = ltrim($decimalMatch[1], '0') ?: '0';

            return $this->withDecimal($integerPart, $decimalMatch[2] ?? null);
        }

        return null;
    }

    private function withDecimal(string $integerPart, ?string $decimal): string
    {
        if ($decimal === null || $decimal === '') {
            return $integerPart;
        }

        $decimal = rtrim($decimal, '0');

        return $decimal === '' ? $integerPart : $integerPart.'.'.$decimal;
    }

    private function isOrdinalSuffix(string $text, int $position): bool
    {
        $following = mb_strtolower(substr($text, $position, 12));

        foreach (['st', 'nd', 'rd', 'th'] as $suffix) {
            if (str_starts_with($following, $suffix)) {
                $after = substr($following, strlen($suffix), 1);
                return $after === '' || preg_match('/[\p{L}\d]/u', $after) !== 1;
            }
        }

        return str_starts_with($following, 'ère');
    }

    private function toWesternDigits(string $text): string
    {
        if ($this->digitMap === null) {
            $this->digitMap = [];

            for ($digit = 0; $digit <= 9; $digit++) {
                // Arabic-Indic digits (U+0660–U+0669) and Extended
                // Arabic-Indic digits (U+06F0–U+06F9).
                $this->digitMap[mb_chr(0x0660 + $digit, 'UTF-8')] = (string) $digit;
                $this->digitMap[mb_chr(0x06F0 + $digit, 'UTF-8')] = (string) $digit;
            }
        }

        return strtr($text, $this->digitMap);
    }
}
