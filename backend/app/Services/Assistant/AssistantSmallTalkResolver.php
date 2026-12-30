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

    private const HOW_ARE_YOU = [
        'ar' => [
            'كيف حالك', 'كيداير', 'كيف داير', 'لاباس', 'لاباس عليك',
            'kidayer', 'labas', 'labas 3lik',
        ],
        'fr' => [
            'comment allez vous', 'comment vas tu', 'ça va', 'ca va',
            'bonjour comment allez vous', 'salut comment vas tu',
        ],
        'en' => [
            'how are you', 'how are you doing', 'how is it going',
            'hello how are you', 'hi how are you', 'hey how are you',
        ],
    ];

    private const THANKS = [
        'ar' => [
            'شكرا', 'شكرا جزيلا', 'شكرا لك', 'شكرا بزاف',
            'choukran', 'shukran',
        ],
        'fr' => ['merci', 'merci beaucoup', 'merci infiniment'],
        'en' => [
            'thank you', 'thanks', 'thank you very much', 'thanks a lot',
            'much appreciated',
        ],
    ];

    private const FAREWELLS = [
        'ar' => ['مع السلامة', 'بسلامة', 'الى اللقاء'],
        'fr' => ['au revoir', 'à bientôt', 'a bientôt', 'a bientot'],
        'en' => ['bye', 'goodbye', 'good bye', 'see you', 'see you soon', 'see you later'],
    ];

    public function __construct(
        private AssistantTextNormalizer $normalizer,
    ) {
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

        if (in_array($normalized, self::HOW_ARE_YOU[$language], true)) {
            return [
                'answer' => $this->howAreYou($center, $language),
                'status' => 'answered_how_are_you',
                'sources' => [],
            ];
        }

        if (in_array($normalized, self::THANKS[$language], true)) {
            return [
                'answer' => $this->thanks($language),
                'status' => 'answered_thanks',
                'sources' => [],
            ];
        }

        if (in_array($normalized, self::FAREWELLS[$language], true)) {
            return [
                'answer' => $this->farewell($center, $language),
                'status' => 'answered_farewell',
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

    private function howAreYou(Center $center, string $language): string
    {
        return match ($language) {
            'ar' => "أنا بخير، شكرًا لسؤالك! أنا المساعد الافتراضي لـ {$center->name}. كيف يمكنني مساعدتك اليوم؟",
            'fr' => "Je vais bien, merci ! Je suis l’assistant virtuel du centre {$center->name}. Comment puis-je vous aider aujourd’hui ?",
            default => "I’m doing well, thank you! I’m the virtual assistant for {$center->name}. How can I help you today?",
        };
    }

    private function thanks(string $language): string
    {
        return match ($language) {
            'ar' => 'على الرحب والسعة! لا تتردد في سؤالي عن الدورات أو الأسعار أو المواعيد.',
            'fr' => 'Avec plaisir ! N’hésitez pas à me poser vos questions sur les cours, les tarifs ou les horaires.',
            default => 'You’re welcome! Feel free to ask me about courses, prices or schedules.',
        };
    }

    private function farewell(Center $center, string $language): string
    {
        return match ($language) {
            'ar' => "إلى اللقاء! شكرًا لتواصلك مع {$center->name}.",
            'fr' => "Au revoir ! Merci de votre visite au centre {$center->name}.",
            default => "Goodbye! Thank you for visiting {$center->name}.",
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
