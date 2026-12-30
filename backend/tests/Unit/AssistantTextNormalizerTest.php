<?php

namespace Tests\Unit;

use App\Services\Assistant\AssistantTextNormalizer;
use PHPUnit\Framework\TestCase;

class AssistantTextNormalizerTest extends TestCase
{
    private AssistantTextNormalizer $normalizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->normalizer = new AssistantTextNormalizer();
    }

    public function test_latin_accents_are_folded_so_accented_and_plain_spellings_match(): void
    {
        self::assertSame('general ou', $this->normalizer->normalize('Général où'));
        self::assertSame('bientot', AssistantTextNormalizer::foldAccents('bientôt'));
        self::assertSame(
            $this->normalizer->normalize('cours de français'),
            $this->normalizer->normalize('cours de francais')
        );
    }

    public function test_arabic_normalization_is_unchanged_by_accent_folding(): void
    {
        self::assertSame('كيف اسجل', $this->normalizer->normalize('كيفَ أسجلُ؟'));
    }
}
