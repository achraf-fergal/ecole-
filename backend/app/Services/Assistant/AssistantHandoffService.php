<?php

namespace App\Services\Assistant;

use App\Models\Center;
use App\Models\CenterUser;
use App\Notifications\AssistantHandoffNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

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

        // "human" only counts when it is the requested person, not when it
        // modifies a following noun ("human resources course", "human
        // biology"). A polite trailing "please" must not turn a course
        // question into a handoff: the token after "human" has to be the
        // end of the message or a request word, never another noun.
        $humanIndex = array_search('human', $tokens, true);
        if (
            $humanIndex !== false
            && array_intersect($tokens, ['please', 'help', 'support', 'representative', 'can', 'could', 'get', 'need', 'want', 'call']) !== []
            && $this->isStandaloneRoleToken($tokens, $humanIndex)
        ) {
            return true;
        }

        $agentIndex = array_search('agent', $tokens, true);

        return $agentIndex !== false
            && array_intersect($tokens, ['please', 'call', 'speak', 'talk', 'want', 'need']) !== []
            && $this->isStandaloneRoleToken($tokens, $agentIndex, ['please', 'help', 'support']);
    }

    /**
     * A role word ("human", "agent") is a handoff request only when it
     * stands alone as the person being asked for: it ends the message or
     * is followed by a request word. When another noun follows instead
     * ("human resources", "agent course"), the role word is part of a
     * topic noun phrase and the message is a normal question.
     *
     * @param  array<int, string>  $tokens
     * @param  array<int, string>  $allowedNext
     */
    private function isStandaloneRoleToken(array $tokens, int $index, array $allowedNext = ['please', 'help', 'support', 'agent', 'representative']): bool
    {
        $next = $tokens[$index + 1] ?? null;

        return $next === null || in_array($next, $allowedNext, true);
    }

    /**
     * Alert active center administrators by e-mail that a conversation was
     * handed to a human. The handoff inbox remains the system of record;
     * this notification only makes sure staff learn about it promptly.
     * Delivery problems must never break the visitor-facing reply, so
     * failures are logged and swallowed here.
     */
    public function notifyCenterAdmins(Center $center, string $channel): void
    {
        try {
            $admins = CenterUser::query()
                ->where('center_id', $center->id)
                ->where('status', 'active')
                ->whereHas('roles', fn ($query) => $query->where('key', 'center_admin'))
                ->with('user')
                ->get()
                ->pluck('user')
                ->filter();

            if ($admins->isEmpty()) {
                Log::warning('Assistant handoff has no active center administrator to notify.', [
                    'center_id' => $center->id,
                    'channel' => $channel,
                ]);

                return;
            }

            Notification::send($admins, new AssistantHandoffNotification(
                $center->name,
                $center->slug,
                $channel,
            ));
        } catch (Throwable $exception) {
            Log::warning('Assistant handoff notification failed.', [
                'center_id' => $center->id,
                'channel' => $channel,
                'exception' => $exception::class,
            ]);
        }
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
