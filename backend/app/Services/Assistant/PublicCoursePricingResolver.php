<?php

namespace App\Services\Assistant;

use App\Models\Course;

class PublicCoursePricingResolver
{
    /**
     * Apply the same public pricing rules used by the course details endpoint.
     *
     * @return array{mode: string, amount: string|float|int|null, currency: string|null}
     */
    public function resolve(Course $course): array
    {
        $allowedModes = [
            Course::PRICING_FIXED,
            Course::PRICING_FROM,
            Course::PRICING_UPON_REQUEST,
            Course::PRICING_FREE,
        ];

        $mode = in_array($course->pricing_mode, $allowedModes, true)
            ? $course->pricing_mode
            : Course::PRICING_UPON_REQUEST;

        $amount = null;

        if (in_array($mode, [Course::PRICING_FIXED, Course::PRICING_FROM], true)) {
            if ($course->price !== null && (float) $course->price > 0) {
                $amount = $course->price;
            } else {
                $mode = Course::PRICING_UPON_REQUEST;
            }
        }

        return [
            'mode' => $mode,
            'amount' => $amount,
            'currency' => $course->currency,
        ];
    }
}
