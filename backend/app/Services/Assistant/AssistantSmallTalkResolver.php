<?php

namespace App\Services\Assistant;

use App\Models\Center;

/**
 * Answers basic conversational intents without depending on center FAQ data
 * or an external language model.
 */
class AssistantSmallTalkResolver
{
    private const GREETINGS = [
        'ar' => [
            'مرحبا', 'مرحبا بك', 'اهلا', 'اهلا بك', 'اهلا وسهلا',
            'السلام عليكم', 'السلام عليكم ورحمة الله وبركاته',
            'سلام', 'سلام عليكم', 'صباح الخير', 'مساء الخير',
            'salam', 'salam 3likom', 'salam 3alaykom', 'slm',
        ],
        'fr' => ['bonjour', 'bonsoir', 'salut', 'coucou'],
        'en' => ['hello', 'hi', 'hey', 'good morning', 'good afternoon', 'good evening'],
    ];

    private const IDENTITY_QUESTIONS = [
        'ar' => [
            'من انت', 'من انة', 'من انتي', 'من انتم', 'من تكون',
            'ما اسمك', 'ما هو اسمك', 'ما دورك', 'ما هو دورك',
            'ماذا تفعل', 'ماذا تستطيع ان تفعل', 'شنو انت',
            'شكون انت', 'شكون نتا', 'شكون نتي', 'اش كتدير',
            'شنو كتدير', 'اشنو كتدير', 'واش نتا روبوت', 'واش نتي روبوت',
        ],
        'fr' => [
            'qui es tu', 'qui etes vous', 'qui êtes vous',
            'quel est ton role', 'quel est ton rôle',
            'quel est votre role', 'quel est votre rôle',
            'que peux tu faire', 'que pouvez vous faire',
        ],
        'en' => [
            'who are you', 'what are you', 'what is your role',
            'what can you do', 'what do you do', 'what is your name',
            'whats your name',
        ],
    ];

    public function __construct(
        private AssistantTextNormalizer $normalizer,
    ) {
        fwrite(STDERR, "DIAG:smalltalk-constructor\\n");
    }

    /**
     * @return array{answer: string, status: string, sources: array<int, array<string, mixed>>}|null
     */
    public function resolve(Center $center, string $question, string $locale): ?array
    {
        $language = strtolower(substr($locale, 0, 2));
        if (! in_array($language, ['ar', 'fr', 'en'], true)) {
            $language = 'en';
        }

        $normalized = $this->normalizer->normalize($question);
        if ($normalized === '') {
            return null;
        }

        if (in_array($normalized, self::GREETINGS[$language], true)) {
            return [
                'answer' => $this->greeting($center, $language),
                'status' => 'answered_greeting',
                'sources' => [],
            ];
        }

        if (in_array($normalized, self::IDENTITY_QUESTIONS[$language], true)) {
            return [
                'answer' => $this->identity($center, $language),
                'status' => 'answered_identity',
                'sources' => [],
            ];
        }

        return null;
    }

    private function greeting(Center $center, string $language): string
    {
        return match ($language) {
            'ar' => "مرحباً بك في {$center->name}! أنا المساعد الافتراضي للمركز. يمكنني مساعدتك بشأن الدورات والأسعار والمواعيد والمعلومات التي نشرها المركز. ما الذي تود معرفته؟",
            'fr' => "Bienvenue au centre {$center->name} ! Je suis l’assistant virtuel du centre. Je peux vous renseigner sur les cours, les tarifs, les horaires et les informations publiées par le centre. Que souhaitez-vous savoir ?",
            default => "Welcome to {$center->name}! I am the center’s virtual assistant. I can help with courses, prices, schedules and information published by the center. What would you like to know?",
        };
    }

    private function identity(Center $center, string $language): string
    {
        return match ($language) {
            'ar' => "أنا المساعد الافتراضي لـ {$center->name}. أساعدك في الوصول إلى المعلومات المنشورة عن الدورات والأسعار والمواعيد والأسئلة الشائعة. ما الذي تود معرفته؟",
            'fr' => "Je suis l’assistant virtuel du centre {$center->name}. Je vous aide à consulter les informations publiées sur les cours, les tarifs, les horaires et les questions fréquentes. Que souhaitez-vous savoir ?",
            default => "I am the virtual assistant for {$center->name}. I help you find published information about courses, prices, schedules and frequently asked questions. What would you like to know?",
        };
    }
}
