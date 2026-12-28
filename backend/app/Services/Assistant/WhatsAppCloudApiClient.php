<?php

namespace App\Services\Assistant;

use App\Models\CenterWhatsAppChannel;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class WhatsAppCloudApiClient
{
    public function registerPhoneNumber(CenterWhatsAppChannel $channel, string $pin): array
    {
        $response = Http::withToken($channel->access_token)
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(15)
            ->post($this->phoneNumberUrl($channel).'/register', [
                'messaging_product' => 'whatsapp',
                'pin' => $pin,
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('WhatsApp phone-number registration failed with status '.$response->status().'.');
        }

        $result = $response->json();

        if (! is_array($result) || ($result['success'] ?? null) !== true) {
            throw new RuntimeException('Meta did not confirm WhatsApp phone-number registration.');
        }

        return ['success' => true];
    }

    public function verifyPhoneNumber(CenterWhatsAppChannel $channel): array
    {
        $response = Http::withToken($channel->access_token)
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(10)
            ->get($this->phoneNumberUrl($channel), [
                'fields' => 'display_phone_number,verified_name,quality_rating',
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('WhatsApp phone-number verification failed with status '.$response->status().'.');
        }

        return $response->json() ?? [];
    }

    /**
     * Send one text message. Do not automatically retry this POST: a timeout can occur
     * after Meta accepted the message, and retrying could deliver it twice.
     *
     * @return array{message_id: string}
     */
    public function sendTextMessage(
        CenterWhatsAppChannel $channel,
        string $recipient,
        string $text
    ): array {
        $response = Http::withToken($channel->access_token)
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(15)
            ->post($this->phoneNumberUrl($channel).'/messages', [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $recipient,
                'type' => 'text',
                'text' => [
                    'preview_url' => false,
                    'body' => $text,
                ],
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('WhatsApp message request failed with status '.$response->status().'.');
        }

        $messageId = $response->json('messages.0.id');

        if (! is_string($messageId) || $messageId === '') {
            throw new RuntimeException('WhatsApp accepted the request without returning a message ID.');
        }

        return ['message_id' => $messageId];
    }

    private function phoneNumberUrl(CenterWhatsAppChannel $channel): string
    {
        $version = trim((string) config('services.whatsapp.graph_version', 'v27.0'), '/');

        return 'https://graph.facebook.com/'.$version.'/'.$channel->phone_number_id;
    }
}
