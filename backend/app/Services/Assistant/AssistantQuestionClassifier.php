<?php

namespace App\Services\Assistant;

/**
 * Decides whether a visitor question asks about this center's own facts
 * (courses, prices, schedules, registration, contacts, policies...).
 *
 * The engine uses it for exactly one decision: when no verified center
 * information matches, a general question may be answered by the AI
 * provider from general knowledge, while a center-specific question must
 * keep abstaining instead of letting the model invent center facts.
 * The bias is deliberately toward "center-specific": a false specific
 * only loses a nice answer, a false general could leak invented facts.
 */
class AssistantQuestionClassifier
{
    /**
     * @var array<int, string>
     */
    private const CENTER_SPECIFIC_PHRASES = [
        // English
        'your course', 'your courses', 'your classes', 'this center', 'the center',
        'at the center', 'how much', 'how do i register', 'how to register',
        'how do i enroll', 'how to enroll', 'sign up', 'signing up',
        'where are you located', 'where is the center', 'your address',
        'your phone', 'contact you', 'reach you', 'open on', 'opening hours',
        // French
        'vos cours', 'votre centre', 'au centre', 'comment m inscrire',
        'comment s inscrire', 'les horaires du centre', 'votre adresse', 'combien coûte',
        'combien coute',
        // Arabic / Darija (normalized forms: hamza variants unified to ا)
        'المركز ديالكم', 'في المركز', 'عندكم', 'التسجيل في', 'شحال الثمن', 'ثمن الدورة',
        'مواعيد الدورات', 'أين يوجد المركز', 'اين يوجد المركز', 'رقم الهاتف',
    ];

    /**
     * Single tokens that almost always make a question center-specific.
     * Both accented and unaccented French spellings are listed because
     * this classifier keeps accents (lowercase + punctuation removal only).
     *
     * @var array<int, string>
     */
    private const CENTER_SPECIFIC_TOKENS = [
        // English
        'course', 'courses', 'class', 'classes', 'training', 'program', 'programme',
        'tuition', 'fee', 'fees', 'price', 'prices', 'pricing', 'cost', 'costs',
        'schedule', 'schedules', 'timetable', 'registration', 'register', 'enroll',
        'enrolment', 'enrollment', 'address', 'location', 'phone', 'telephone',
        'email', 'contact', 'payment', 'pay', 'certificate', 'certificates',
        'exam', 'exams', 'level', 'levels', 'duration', 'center', 'centre',
        // French
        'cours', 'prix', 'tarif', 'tarifs', 'horaire', 'horaires', 'inscription',
        'inscrire', 'adresse', 'paiement', 'certificat', 'examen', 'niveau',
        'duree', 'durée', 'téléphone', 'telephone', 'centre',
        // Arabic
        'دورة', 'دورات', 'برنامج', 'سعر', 'اسعار', 'أسعار', 'ثمن', 'تسجيل',
        'مواعيد', 'جدول', 'عنوان', 'هاتف', 'بريد', 'دفع', 'شهادة', 'امتحان',
        'مستوى', 'مدة', 'مركز', 'مركزكم',
        // Moroccan Darija (Latin script)
        'ch7al', 'chhal', 'bchhal', 'bsh7al', 'wa9tach', 'waqtach', 'w9tach',
    ];

    public function isCenterSpecific(string $text, ?string $centerName = null): bool
    {
        $normalized = $this->normalize($text);
        if ($normalized === '') {
            return true;
        }

        $tokens = preg_split('/\s+/', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $padded = ' '.$normalized.' ';

        foreach (self::CENTER_SPECIFIC_PHRASES as $phrase) {
            $normalizedPhrase = $this->normalize($phrase);
            if ($normalizedPhrase !== '' && str_contains($padded, ' '.$normalizedPhrase.' ')) {
                return true;
            }
        }

        if (array_intersect($tokens, self::CENTER_SPECIFIC_TOKENS) !== []) {
            return true;
        }

        // Mentioning the center by name is center-specific even when the
        // question contains no keyword above ("... at Casablanca Language Center?").
        if ($centerName !== null && trim($centerName) !== '') {
            $nameTokens = array_values(array_filter(
                preg_split('/\s+/', $this->normalize($centerName), -1, PREG_SPLIT_NO_EMPTY) ?: [],
                fn (string $token): bool => mb_strlen($token) > 2
            ));

            if ($nameTokens !== [] && array_intersect($tokens, $nameTokens) !== []) {
                return true;
            }
        }

        return false;
    }

    private function normalize(string $text): string
    {
        $normalized = mb_strtolower(trim($text), 'UTF-8');
        $normalized = strtr($normalized, [
            'أ' => 'ا',
            'إ' => 'ا',
            'آ' => 'ا',
            'ٱ' => 'ا',
        ]);
        $normalized = preg_replace('/[^\pL\pN]+/u', ' ', $normalized) ?? $normalized;

        return trim(preg_replace('/\s+/u', ' ', $normalized) ?? $normalized);
    }
}
