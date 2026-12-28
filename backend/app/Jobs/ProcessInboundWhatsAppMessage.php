<?php

namespace App\Jobs;

use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\Center;
use App\Services\Assistant\AssistantEngine;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class ProcessInboundWhatsAppMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [10, 30];

    public function __construct(
        public readonly int $messageId,
    ) {}

    public function handle(AssistantEngine $engine): void
    {
        $message = AssistantMessage::query()
            ->with(['conversation.center'])
            ->find($this->messageId);

        if (! $message || $message->direction !== AssistantMessage::DIRECTION_INBOUND) {
            return;
        }

        $shouldProcess = DB::transaction(function () use ($message): bool {
            $locked = AssistantMessage::query()->whereKey($message->id)->lockForUpdate()->first();

            if (! $locked || $locked->processing_status === AssistantMessage::PROCESSING_PROCESSED) {
                return false;
            }

            if (
                $locked->processing_status === AssistantMessage::PROCESSING
                && $locked->processing_started_at?->greaterThan(now()->subMinutes(10))
            ) {
                return false;
            }

            $locked->update([
                'processing_status' => AssistantMessage::PROCESSING,
                'processing_started_at' => now(),
            ]);

            return true;
        });

        if (! $shouldProcess) {
            return;
        }

        $conversation = $message->conversation;
        $center = $conversation?->center;

        if (! $conversation || ! $center instanceof Center) {
            $message->update(['processing_status' => AssistantMessage::PROCESSING_FAILED]);
            return;
        }

        try {
            if ($conversation->status === AssistantConversation::STATUS_HUMAN_HANDOFF) {
                $message->update(['processing_status' => AssistantMessage::PROCESSING_PROCESSED]);

                return;
            }

            $locale = $this->detectLocale($message->text ?? '', $conversation->locale ?: $center->default_locale);
            $conversation->update(['locale' => $locale]);

            if ($message->message_type !== 'text' || ! is_string($message->text) || trim($message->text) === '') {
                $answer = $this->unsupportedMessageAnswer($locale);
                $status = 'unsupported_message';
                $sources = [];
            } elseif ($this->isHumanHandoffRequest($message->text)) {
                $conversation->update(['status' => AssistantConversation::STATUS_HUMAN_HANDOFF]);
                $answer = $this->humanHandoffAnswer($center, $locale);
                $status = 'human_handoff';
                $sources = [];
            } else {
                $history = AssistantMessage::query()
                    ->where('conversation_id', $conversation->id)
                    ->where('id', '<', $message->id)
                    ->latest('id')
                    ->limit(6)
                    ->get(['direction', 'text'])
                    ->reverse()
                    ->map(fn (AssistantMessage $item): array => [
                        'direction' => $item->direction,
                        'text' => $item->text,
                    ])
                    ->values()
                    ->all();

                $result = $engine->answer($center, $message->text, $locale, $history);
                $answer = $result['answer'];
                $status = $result['status'];
                $sources = $result['sources'];
            }

            $outbound = DB::transaction(function () use ($message, $conversation, $center, $answer, $status, $sources): AssistantMessage {
                $outbound = AssistantMessage::query()->firstOrCreate(
                    ['reply_to_message_id' => $message->id],
                    [
                        'center_id' => $center->id,
                        'conversation_id' => $conversation->id,
                        'direction' => AssistantMessage::DIRECTION_OUTBOUND,
                        'message_type' => 'text',
                        'text' => $answer,
                        'status' => AssistantMessage::STATUS_QUEUED,
                        'processing_status' => AssistantMessage::PROCESSING_PENDING,
                        'metadata' => [
                            'answer_status' => $status,
                            'sources' => $sources,
                        ],
                    ]
                );

                $message->update([
                    'processing_status' => AssistantMessage::PROCESSING_PROCESSED,
                    'processing_started_at' => null,
                ]);

                return $outbound;
            });

            if ($outbound->status === AssistantMessage::STATUS_QUEUED) {
                SendWhatsAppMessage::dispatch($outbound->id)->onQueue('whatsapp')->afterCommit();
            }
        } catch (Throwable $exception) {
            $message->update([
                'processing_status' => AssistantMessage::PROCESSING_PENDING,
                'processing_started_at' => null,
            ]);

            throw $exception;
        }
    }

    public function failed(?Throwable $exception): void
    {
        AssistantMessage::query()
            ->whereKey($this->messageId)
            ->where('direction', AssistantMessage::DIRECTION_INBOUND)
            ->update([
                'processing_status' => AssistantMessage::PROCESSING_FAILED,
                'failure_code' => 'assistant_processing_failed',
                'failure_reason' => 'Automatic assistant processing failed after the configured retry attempts.',
                'failed_at' => now(),
                'processing_started_at' => null,
            ]);
    }

    private function detectLocale(string $text, string $fallback): string
    {
        if (preg_match('/\p{Arabic}/u', $text) === 1) {
            return 'ar';
        }

        $lower = Str::lower($text);
        foreach (['bonjour', 'merci', 'cours', 'prix', 'horaire', 'inscription', 'niveau', 'je voudrais'] as $needle) {
            if (Str::contains($lower, $needle)) {
                return 'fr';
            }
        }

        return $fallback ?: 'en';
    }

    private function isHumanHandoffRequest(string $text): bool
    {
        $lower = Str::lower($text);

        foreach ([
            'human', 'person', 'agent', 'staff', 'employee', 'talk to someone',
            'parler à un conseiller', 'un agent', 'un employé',
            'موظف', 'شخص حقيقي', 'التحدث مع شخص', 'التواصل مع الإدارة',
        ] as $needle) {
            if (Str::contains($lower, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function unsupportedMessageAnswer(string $locale): string
    {
        return match (Str::lower(Str::substr($locale, 0, 2))) {
            'fr' => 'Pour le moment, veuillez envoyer votre question sous forme de texte.',
            'ar' => 'يرجى إرسال سؤالك كنص في الوقت الحالي.',
            default => 'Please send your question as a text message for now.',
        };
    }

    private function humanHandoffAnswer(Center $center, string $locale): string
    {
        $contacts = collect([
            $center->phone ? 'WhatsApp/Phone: '.$center->phone : null,
            $center->email ? 'Email: '.$center->email : null,
        ])->filter()->implode("\n");

        return match (Str::lower(Str::substr($locale, 0, 2))) {
            'fr' => 'Pour parler à l’équipe du centre, veuillez utiliser les coordonnées suivantes :'.($contacts !== '' ? "\n".$contacts : ''),
            'ar' => 'للتواصل مع فريق المركز، يرجى استخدام معلومات الاتصال التالية:'.($contacts !== '' ? "\n".$contacts : ''),
            default => 'To contact the center team, please use these contact details:'.($contacts !== '' ? "\n".$contacts : ''),
        };
    }
}
