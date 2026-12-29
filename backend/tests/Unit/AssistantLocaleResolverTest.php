<?php

namespace Tests\Unit;

use App\Services\Assistant\AssistantLocaleResolver;
use PHPUnit\Framework\TestCase;

class AssistantLocaleResolverTest extends TestCase
{
    private AssistantLocaleResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = new AssistantLocaleResolver();
    }

    public function test_arabic_script_overrides_the_page_locale(): void
    {
        self::assertSame('ar', $this->resolver->resolve('شحال كيدير ثمن الدورة؟', 'fr'));
    }

    public function test_latin_script_moroccan_darija_is_detected(): void
    {
        self::assertSame('ar', $this->resolver->resolve('Ch7al kaydir cours dyal anglais?', 'fr'));
    }

    public function test_french_is_detected_on_an_english_page(): void
    {
        self::assertSame('fr', $this->resolver->resolve('Bonjour, je cherche les horaires.', 'en'));
    }

    public function test_english_is_detected_on_a_french_page(): void
    {
        self::assertSame('en', $this->resolver->resolve('What is the price of this course?', 'fr'));
    }

    public function test_ambiguous_short_follow_ups_keep_the_previous_locale(): void
    {
        self::assertSame('fr-MA', $this->resolver->resolve('B1?', 'fr-MA'));
        self::assertSame('ar', $this->resolver->resolve('والثمن؟', 'ar'));
    }
}
