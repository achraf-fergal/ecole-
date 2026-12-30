<?php

namespace Tests\Unit;

use App\Models\Center;
use App\Services\Assistant\AssistantHandoffService;
use PHPUnit\Framework\TestCase;

class AssistantHandoffServiceTest extends TestCase
{
    private AssistantHandoffService $handoff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->handoff = new AssistantHandoffService();
    }

    public function test_detects_clear_human_handoff_requests_across_supported_languages(): void
    {
        foreach ([
            'I want to speak to a human agent.',
            'Talk to someone please.',
            'Je voudrais parler à un conseiller.',
            'أريد التحدث مع موظف',
            'Bghit nhder m3a chi wahed 3afak',
            'agent',
        ] as $message) {
            self::assertTrue($this->handoff->isHandoffRequest($message), $message);
        }
    }

    public function test_does_not_treat_unrelated_course_content_as_a_handoff_request(): void
    {
        self::assertFalse($this->handoff->isHandoffRequest('I am interested in human biology courses.'));
        self::assertFalse($this->handoff->isHandoffRequest('The course includes an agent-based simulation.'));
    }

    public function test_human_as_noun_modifier_with_polite_please_is_not_a_handoff_request(): void
    {
        // Reported false positive: "human" modifies "resources" here; the
        // trailing "please" must not silence the assistant.
        self::assertFalse($this->handoff->isHandoffRequest('Do you offer a human resources course please?'));
        self::assertFalse($this->handoff->isHandoffRequest('I am looking for a human rights course, please.'));
        self::assertFalse($this->handoff->isHandoffRequest('Do you sell human biology courses please?'));
        self::assertFalse($this->handoff->isHandoffRequest('Is there a travel agent course please?'));
    }

    public function test_standalone_human_requests_still_trigger_handoff(): void
    {
        foreach ([
            'human please',
            'I need a human please.',
            'human help please',
            'Can I get a human?',
        ] as $message) {
            self::assertTrue($this->handoff->isHandoffRequest($message), $message);
        }
    }

    public function test_handoff_and_closed_responses_include_only_published_center_contact_fields(): void
    {
        $center = new Center([
            'phone' => '+212600000123',
            'email' => 'office@example.test',
        ]);

        $handoff = $this->handoff->answer($center, 'fr-MA');
        self::assertStringContainsString('Téléphone : +212600000123', $handoff);
        self::assertStringContainsString('E-mail : office@example.test', $handoff);

        $closed = $this->handoff->answer($center, 'ar', true);
        self::assertStringContainsString('+212600000123', $closed);
        self::assertStringContainsString('البريد الإلكتروني', $closed);
    }

    public function test_does_not_trigger_handoff_for_general_french_or_arabic_course_content(): void
    {
        foreach ([
            'Je voudrais parler du planning du cours.',
            'موظف الاستقبال يشرح شروط التسجيل.',
            'خدمة العملاء متاحة من التاسعة صباحاً.',
            'The lesson explains how to speak in public.',
        ] as $message) {
            self::assertFalse($this->handoff->isHandoffRequest($message), $message);
        }
    }

}
