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

        if (! is_array($result) || ! in_array($result['success'] ?? null, [true, 'true'], true)) {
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
                'fields' => 'id,display_phone_number,verified_name,quality_rating',
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('WhatsApp phone-number verification failed with status '.$response->status().'.');
        }

        $details = $response->json();

        if (
            ! is_array($details)
            || ! is_string($details['id'] ?? null)
            || ! hash_equals((string) $channel->phone_number_id, $details['id'])
        ) {
            throw new RuntimeException('Meta returned a different phone-number ID than the one configured for this center.');
        }

        return $details;
    }

    /**
     * Subscribe this Meta app to receive WhatsApp webhook events for the WABA.
     * Meta's official Cloud API collection documents POST /{WABA_ID}/subscribed_apps.
     * The success value may be returned as the string "true".
     */
    public function subscribeAppToWaba(CenterWhatsAppChannel $channel): void
    {
        $response = Http::withToken($channel->access_token)
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(10)
            ->post($this->wabaUrl($channel).'/subscribed_apps');

        if (! $response->successful()) {
            throw new RuntimeException('WhatsApp WABA app-subscription request failed with status '.$response->status().'.');
        }

        $result = $response->json();

        if (! is_array($result) || ! in_array($result['success'] ?? null, [true, 'true'], true)) {
            throw new RuntimeException('Meta did not confirm the WhatsApp WABA app subscription.');
        }
    }

    /**
     * Read-after-write verification for the WABA subscription.
     */
    public function isAppSubscribedToWaba(CenterWhatsAppChannel $channel): bool
    {
        $appId = trim((string) config('services.whatsapp.app_id'));

        if ($appId === '') {
            throw new RuntimeException('WHATSAPP_APP_ID is required to verify the WABA app subscription.');
        }

        $response = Http::withToken($channel->access_token)
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(10)
            ->get($this->wabaUrl($channel).'/subscribed_apps');

        if (! $response->successful()) {
            throw new RuntimeException('WhatsApp WABA app-subscription lookup failed with status '.$response->status().'.');
        }

        $apps = $response->json('data');

        if (! is_array($apps)) {
            throw new RuntimeException('Meta returned an invalid WABA app-subscription response.');
        }

        foreach ($apps as $app) {
            $subscribedAppId = is_array($app) ? ($app['id'] ?? null) : null;

            if (is_string($subscribedAppId) && hash_equals($appId, $subscribedAppId)) {
                return true;
            }
        }

        return false;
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
            $message = 'WhatsApp message request returned status '.$response->status().'.';

            if ($response->serverError() || $response->status() === 408) {
                throw new WhatsAppSendOutcomeUnknown($message);
            }

            throw new RuntimeException($message);
        }

        $messageId = $response->json('messages.0.id');

        if (! is_string($messageId) || $messageId === '') {
            throw new WhatsAppSendOutcomeUnknown('Meta accepted the request without returning a message ID.');
        }

        return ['message_id' => $messageId];
    }

    private function phoneNumberUrl(CenterWhatsAppChannel $channel): string
    {
        $version = trim((string) config('services.whatsapp.graph_version', 'v27.0'), '/');

        return 'https://graph.facebook.com/'.$version.'/'.$channel->phone_number_id;
    }

    private function wabaUrl(CenterWhatsAppChannel $channel): string
    {
        $version = trim((string) config('services.whatsapp.graph_version', 'v27.0'), '/');

        return 'https://graph.facebook.com/'.$version.'/'.$channel->waba_id;
    }
}
