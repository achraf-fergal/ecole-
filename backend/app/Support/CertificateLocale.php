<?php

namespace App\Support;

final class CertificateLocale
{
    public static function normalize(?string $locale): string
    {
        $locale = strtolower(trim((string) $locale));
        $language = preg_split('/[-_]/', $locale, 2)[0] ?? '';

        return in_array($language, ['en', 'fr', 'ar'], true) ? $language : 'en';
    }

    public static function verificationUrl(string $frontendUrl, string $token, ?string $locale): string
    {
        return rtrim($frontendUrl, '/')
            . '/certificates/verify/'
            . rawurlencode($token)
            . '?locale='
            . rawurlencode(self::normalize($locale));
    }
}
