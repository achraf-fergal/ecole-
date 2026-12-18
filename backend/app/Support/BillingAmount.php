<?php

namespace App\Support;

use InvalidArgumentException;

final class BillingAmount
{
    public const MAX_CENTS = 999999999999;

    public static function toCents(mixed $amount): int
    {
        if (! is_string($amount) && ! is_int($amount) && ! is_float($amount)) {
            throw new InvalidArgumentException('Amount must be a decimal value.');
        }

        if (is_float($amount) && ! is_finite($amount)) {
            throw new InvalidArgumentException('Amount must be a finite decimal value.');
        }

        $amount = (string) $amount;
        if (! preg_match('/^(0|[1-9][0-9]{0,9})(?:\.([0-9]{1,2}))?$/D', $amount, $matches)) {
            throw new InvalidArgumentException('Amount must have at most two decimal places.');
        }

        $whole = (int) $matches[1];
        $fraction = str_pad($matches[2] ?? '', 2, '0');
        $cents = ($whole * 100) + (int) $fraction;
        if ($cents > self::MAX_CENTS) {
            throw new InvalidArgumentException('Amount exceeds the supported decimal range.');
        }

        return $cents;
    }

    public static function multiply(int $amountCents, int $count): int
    {
        if ($amountCents < 0 || $count < 0 || ($count > 0 && $amountCents > intdiv(self::MAX_CENTS, $count))) {
            throw new InvalidArgumentException('Calculated amount exceeds the supported decimal range.');
        }

        return $amountCents * $count;
    }

    public static function format(int $amountCents): string
    {
        if ($amountCents < 0) {
            throw new InvalidArgumentException('Amount cannot be negative.');
        }

        return intdiv($amountCents, 100).'.'.str_pad((string) ($amountCents % 100), 2, '0', STR_PAD_LEFT);
    }
}
