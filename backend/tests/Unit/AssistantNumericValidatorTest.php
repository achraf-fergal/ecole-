<?php

namespace Tests\Unit;

use App\Services\Assistant\AssistantNumericValidator;
use PHPUnit\Framework\TestCase;

/**
 * The validator must catch invented prices/dates in generated answers
 * without flagging the same value written differently across
 * en/fr/ar conventions (Arabic-Indic digits, thousands separators,
 * trailing ".00", rephrased dates and times).
 */
class AssistantNumericValidatorTest extends TestCase
{
    private AssistantNumericValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = new AssistantNumericValidator();
    }

    public function test_grounded_price_with_trailing_decimals_passes(): void
    {
        $result = $this->validator->validate('The price is 1200.00 MAD.', ['price 1200 MAD']);

        self::assertTrue($result['valid']);
        self::assertSame([], $result['violations']);
    }

    public function test_invented_price_is_reported_as_violation(): void
    {
        $result = $this->validator->validate('The price is 1500 MAD.', ['price 1200 MAD']);

        self::assertFalse($result['valid']);
        self::assertContains('1500', $result['violations']);
    }

    public function test_arabic_indic_digits_match_western_digits_in_facts(): void
    {
        self::assertTrue($this->validator->isGrounded('السعر ١٢٠٠ درهم', ['price 1200 MAD']));

        $result = $this->validator->validate('السعر ١٥٠٠ درهم', ['price 1200 MAD']);
        self::assertFalse($result['valid']);
        self::assertContains('1500', $result['violations']);
    }

    public function test_thousands_separator_variants_match_the_same_value(): void
    {
        self::assertTrue($this->validator->isGrounded('Tarif : 1 200 MAD', ['1200']));
        self::assertTrue($this->validator->isGrounded('Tarif : 1.200 MAD', ['1200']));
        self::assertTrue($this->validator->isGrounded('Tarif : 1,200 MAD', ['1200']));
    }

    public function test_rephrased_date_is_grounded_by_its_components(): void
    {
        self::assertTrue($this->validator->isGrounded(
            'The next group starts on 1 September 2026.',
            ['The next group starts on 2026-09-01.']
        ));

        $result = $this->validator->validate(
            'The next group starts on 2027-01-15.',
            ['The next group starts on 2026-09-01.']
        );
        self::assertFalse($result['valid']);
        self::assertContains('2027-01-15', $result['violations']);
    }

    public function test_times_must_exist_in_the_facts(): void
    {
        self::assertTrue($this->validator->isGrounded(
            'Classes meet at 18:30.',
            ['Monday 18:30–20:00']
        ));

        $result = $this->validator->validate('Classes meet at 19:45.', ['Monday 18:30–20:00']);
        self::assertFalse($result['valid']);
        self::assertContains('19:45', $result['violations']);
    }

    public function test_level_codes_and_ordinals_are_not_treated_as_claims(): void
    {
        self::assertTrue($this->validator->isGrounded(
            'The A1 course costs 1200 MAD.',
            ['1200']
        ));

        self::assertTrue($this->validator->isGrounded(
            'The 1st group starts on 2026-09-01.',
            ['2026-09-01']
        ));
    }

    public function test_answer_without_numbers_is_trivially_valid(): void
    {
        $result = $this->validator->validate('Please contact the center for details.', []);

        self::assertTrue($result['valid']);
        self::assertSame([], $result['checked']);
    }

    public function test_nested_tool_results_can_be_passed_as_facts_directly(): void
    {
        $toolResult = ['pricing' => ['mode' => 'fixed', 'amount' => '900.00', 'currency' => 'MAD']];

        self::assertTrue($this->validator->isGrounded('The course costs 900 MAD.', [$toolResult]));
        self::assertFalse($this->validator->isGrounded('The course costs 950 MAD.', [$toolResult]));
    }

    public function test_percentages_are_checked_too(): void
    {
        self::assertTrue($this->validator->isGrounded('A 10% discount applies.', ['discount 10%']));
        self::assertFalse($this->validator->isGrounded('A 25% discount applies.', ['discount 10%']));
    }
}
