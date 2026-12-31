<?php

namespace App\Support;

use App\Models\Center;
use DateTimeZone;
use InvalidArgumentException;

class CenterTimezoneResolver
{
    public function resolve(Center $center): string
    {
        $timezone = is_string($center->timezone) ? trim($center->timezone) : '';

        if ($timezone === '' || ! in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            throw new InvalidArgumentException("Center {$center->id} has a missing or invalid IANA timezone.");
        }

        return $timezone;
    }
}
