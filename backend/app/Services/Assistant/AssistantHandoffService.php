<?php

namespace App\Services\Assistant;

use App\Models\Center;
use Illuminate\Support\Str;

class AssistantHandoffService
{
    private const HANDOFF_PHRASES = [
        'talk to a human',
        'speak to a human',
        'talk with a human',
        'speak with a human',
        'talk to someone',
        'speak to someone',
        'talk with someone',
        'speak with someone',
        'talk to a person',
        'speak to a person',
        'speak with a person',
        'human agent',
        'real person',
        'real human',
        'human support',
        'support agent',
        'talk to an agent',
        'speak to an agent',
        'talk with an agent',
        'speak with an agent',
        'parler à un conseiller',
        'parler a un conseiller',
        'parler à une personne',
        'parler a une personne',
        'parler avec un agent',
        'je veux un conseiller',
        'je voudrais parler au service client',
        'je voudrais parler à un conseiller',
        'je souhaite parler à un conseiller',
        'contacter le service client',
        'un agent humain',
        'شخص حقيقي',
        'التحدث مع شخص',
        'أتحدث مع شخص',
        'اريد التحدث مع موظف',
        'أريد التحدث مع موظف',
        'بغيت نهضر مع موظف',
        'بغيت نهضر مع خدمة العملاء',
        'أريد التواصل مع خدمة العملاء',
        'اريد التواصل مع خدمة العملاء',
        'التواصل مع الإدارة',
        'مساعدة بشرية',
        'bghit nhder m3a chi wahed',
        'bghit nhder m3a chi wa7ed',
        'bghit ntklem m3a chi wahed',
        'bghit ntklm m3a chi wahed',
        'bghit chi wahed',
        'khasni chi wahed',
    ];

    public function isHandoffRequest(string $text): bool
    {
        $normalized = Str::lower(trim($text));
        $normalized = preg_replace('/[^\pL\pN]+/u', ' ', $normalized) ?? $normalized;
        $normalized = trim(preg_replace('/\s+/u', ' ', $normalized) ?? $normalized);
        $tokens = preg_split('/[^\pL\pN]+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $paddedText = ' '.$normalized.' ';

        foreach (self::HANDOFF_PHRASES as $phrase) {
            $normalizedPhrase = Str::lower($phrase);
            $normalizedPhrase = preg_replace('/[^\pL\pN]+/u', ' ', $normalizedPhrase) ?? $normalizedPhrase;
            $normalizedPhrase = trim(preg_replace('/\s+/u', ' ', $normalizedPhrase) ?? $normalizedPhrase);

            if (str_contains($paddedText, ' '.$normalizedPhrase.' ')) {
                return true;
            }
        }

        // Standalone English requests are valid; embedded uses such as "human biology" are not.
        if (count($tokens) === 1 && in_array($tokens[0], ['human', 'person', 'agent', 'staff', 'employee'], true)) {
            return true;
        }

        if (in_array('human', $tokens, true) && array_intersect($tokens, ['please', 'help', 'support', 'representative']) !== []) {
            return true;
        }

        return in_array('agent', $tokens, true)
            && (array_intersect($tokens, ['please', 'call', 'speak', 'talk', 'want', 'need']) !== []);
    }

    public function answer(Center $center, string $locale, bool $closed = false): string
    {
        $language = Str::lower(Str::before($locale, '-'));

        $intro = match ($language) {
            'fr' => $closed
                ? "Cette conversation est clôturée. Pour reprendre contact avec le centre, utilisez les coordonnées suivantes :"
                : "Cette conversation a été ajoutée à la file de suivi humain du centre. Pour joindre directement l'équipe :",
            'ar' => $closed
                ? 'هذه المحادثة مغلقة. لإعادة التواصل مع المركز، استخدم معلومات الاتصال التالية:'
                : 'تم تحويل هذه المحادثة إلى قائمة المتابعة البشرية لدى المركز. للتواصل مباشرة مع فريق المركز:',
            default => $closed
                ? 'This conversation is closed. To contact the center again, use the center details below:'
                : 'This conversation has been marked for human follow-up in the center inbox. To contact the center directly:',
        };

        $contacts = collect([
            $center->phone ? match ($language) {
                'fr' => 'Téléphone : '.$center->phone,
                'ar' => 'الهاتف: '.$center->phone,
                default => 'Phone: '.$center->phone,
            } : null,
            $center->email ? match ($language) {
                'fr' => 'E-mail : '.$center->email,
                'ar' => 'البريد الإلكتروني: '.$center->email,
                default => 'Email: '.$center->email,
            } : null,
        ])->filter()->values();

        if ($contacts->isEmpty()) {
            $noContact = match ($language) {
                'fr' => "Aucune coordonnée publique n'est actuellement renseignée pour ce centre.",
                'ar' => 'لا توجد حالياً معلومات تواصل عامة منشورة لهذا المركز.',
                default => 'No public contact details are currently listed for this center.',
            };

            return $intro."\n".$noContact;
        }

        return $intro."\n".$contacts->implode("\n");
    }
}
