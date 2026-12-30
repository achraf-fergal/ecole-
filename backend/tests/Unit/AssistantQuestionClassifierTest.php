<?php

namespace Tests\Unit;

use App\Services\Assistant\AssistantQuestionClassifier;
use PHPUnit\Framework\TestCase;

class AssistantQuestionClassifierTest extends TestCase
{
    private AssistantQuestionClassifier $classifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classifier = new AssistantQuestionClassifier();
    }

    public function test_center_specific_questions_are_detected_across_languages(): void
    {
        foreach ([
            'What are your course prices?',
            'How do I register for a course?',
            'When does registration open?',
            'Où se trouve le centre ?',
            'Quels sont les horaires de vos cours ?',
            'شحال ثمن الدورة؟',
            'أريد التسجيل في دورة إنجليزية',
            'Do you offer a human resources course please?',
        ] as $message) {
            self::assertTrue(
                $this->classifier->isCenterSpecific($message, 'Casablanca Language Center'),
                $message
            );
        }
    }

    public function test_center_name_mention_is_center_specific(): void
    {
        self::assertTrue($this->classifier->isCenterSpecific(
            'Do you have offers at Casablanca Language Center this month?',
            'Casablanca Language Center'
        ));
    }

    public function test_general_questions_are_not_center_specific(): void
    {
        foreach ([
            "How do you say 'thank you' in Spanish?",
            'Give me tips to learn English faster.',
            'What is the past tense of the verb go?',
            'Tell me a short joke please.',
            'Comment dit-on merci en anglais ?',
            'كيف أقول شكرا بالإسبانية؟',
        ] as $message) {
            self::assertFalse(
                $this->classifier->isCenterSpecific($message, 'Casablanca Language Center'),
                $message
            );
        }
    }

    public function test_empty_text_is_treated_as_center_specific_so_the_engine_abstains(): void
    {
        self::assertTrue($this->classifier->isCenterSpecific('   '));
        self::assertTrue($this->classifier->isCenterSpecific('?!'));
    }
}
