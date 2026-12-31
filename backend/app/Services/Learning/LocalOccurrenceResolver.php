<?php

namespace App\Services\Learning;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Carbon;

/**
 * Resolves wall-clock slot boundaries without PHP's implicit DST normalization.
 * Gaps are skipped; folds select the earliest corresponding UTC instant.
 */
class LocalOccurrenceResolver
{
    public function resolve(string $localDate, string $localTime, string $timezone): ?Carbon
    {
        $wallTime = Carbon::createFromFormat('!Y-m-d H:i:s', "{$localDate} {$localTime}", 'UTC');
        $wallTimestamp = $wallTime->getTimestamp();
        $zone = new DateTimeZone($timezone);
        $transitions = $zone->getTransitions($wallTimestamp - 172800, $wallTimestamp + 172800);

        if (! is_array($transitions)) {
            return null;
        }

        $offsets = array_unique(array_map(
            static fn (array $transition): int => (int) $transition['offset'],
            $transitions,
        ));
        $matches = [];

        foreach ($offsets as $offset) {
            $candidateTimestamp = $wallTimestamp - $offset;
            $candidate = (new DateTimeImmutable('@'.$candidateTimestamp))->setTimezone($zone);

            if ($candidate->format('Y-m-d H:i:s') === "{$localDate} {$localTime}") {
                $matches[] = $candidateTimestamp;
            }
        }

        if ($matches === []) {
            return null;
        }

        return Carbon::createFromTimestampUTC(min($matches));
    }
}
