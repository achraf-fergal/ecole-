<?php

namespace App\Services\Assistant;

use Illuminate\Support\Str;

class AssistantLocaleResolver
{
    private const DARIJA_WORDS = [
        'ch7al', 'chhal', 'bchhal', 'bsh7al', 'wach', 'wash', 'wesh',
        'wa9tach', 'waqtach', 'w9tach', 'fash', 'fin', 'fayn', 'kifach',
        'kidayr', 'bghit', 'bghiti', 'bghina', 'bghaw', '3afak', 'afak',
        '3lach', 'lach', 'imta', 'mta', 'daba', 'ghdda', 'lyoum', 'lyum',
        'zwin', 'mzyan', 'mzyana', 'bzaaf', 'bzaf', 'chno', 'achno', 'salam', 'salam3likom', 'salam3alaykom', 'slm',
        'ashno', 'chkon', 'shkon', 'wa9ila', 'ma3lich', 'safi', '3ndi',
        'salam', 'salam3likom', 'salam3alaykom', 'slm',
        '3ndna', 'kayn', 'kayna', 'kayen', 's3a', 'sa3a', 'wa9t',
    ];

    private const FRENCH_WORDS = [
        'bonjour', 'bonsoir', 'merci', 'cours', 'prix', 'tarif', 'tarifs',
        'horaire', 'horaires', 'inscription', 'inscrire', 'niveau',
        'formation', 'durée', 'duree', 'combien', 'quand', 'quel',
        'quelle', 'quels', 'quelles', 'voudrais', 'cherche', 'comment',
        'pourrais', 'étudier', 'etudier', 'français', 'francais', 'salut', 'coucou',
        'qui', 'êtes', 'etes', 'rôle', 'role',
    ];

    private const ENGLISH_WORDS = [
        'hello', 'hi', 'thanks', 'thank', 'what', 'how', 'price', 'prices',
        'cost', 'course', 'courses', 'schedule', 'schedules', 'when',
        'where', 'please', 'tell', 'about', 'does', 'have', 'which',
        'available', 'registration', 'register', 'want', 'need', 'hey', 'who', 'name', 'role',
    ];

    public function resolve(string $text, ?string $fallback = 'en'): string
    {
        if (preg_match('/\p{Arabic}/u', $text) === 1) {
            return 'ar';
        }

        $tokens = preg_split('/[^\pL\pN]+/u', Str::lower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (array_intersect($tokens, self::DARIJA_WORDS) !== []) {
            return 'ar';
        }

        $frenchScore = count(array_intersect($tokens, self::FRENCH_WORDS));
        $englishScore = count(array_intersect($tokens, self::ENGLISH_WORDS));

        if ($frenchScore > 0 && $frenchScore > $englishScore) {
            return 'fr';
        }

        if ($englishScore > 0 && $englishScore > $frenchScore) {
            return 'en';
        }

        $fallback = trim((string) $fallback);

        return $fallback !== '' ? $fallback : 'en';
    }
}
