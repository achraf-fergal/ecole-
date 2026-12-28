<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Center;
use App\Models\CenterWhatsAppChannel;
use App\Services\Assistant\WhatsAppCloudApiClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Throwable;

class CenterAdminWhatsAppController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $center = $this->center($request);
        $channel = CenterWhatsAppChannel::query()
            ->where('center_id', $center->id)
            ->first();

        return response()->json([
            'data' => $channel ? [
                'waba_id' => $channel->waba_id,
                'phone_number_id' => $channel->phone_number_id,
                'display_phone_number' => $channel->display_phone_number,
                'status' => $channel->status === CenterWhatsAppChannel::STATUS_PAUSED
                    ? CenterWhatsAppChannel::STATUS_PAUSED
                    : ($channel->isActive() ? CenterWhatsAppChannel::STATUS_ACTIVE : CenterWhatsAppChannel::STATUS_PENDING),
                'registered_at' => $channel->registered_at,
                'verified_at' => $channel->verified_at,
                'subscribed_at' => $channel->subscribed_at,
                'subscribed_app_id' => $channel->subscribed_app_id,
                'webhook_setup_confirmed_at' => $channel->webhook_setup_confirmed_at,
            ] : null,
        ]);
    }

    public function save(Request $request): JsonResponse
    {
        $center = $this->center($request);
        abort_unless($center->isActive(), 423, 'Inactive centers are read-only.');

        $existing = CenterWhatsAppChannel::query()
            ->where('center_id', $center->id)
            ->first();

        $validated = $request->validate([
            'waba_id' => ['required', 'string', 'max:64'],
            'phone_number_id' => [
                'required',
                'string',
                'max:64',
                Rule::unique('center_whatsapp_channels', 'phone_number_id')->ignore($existing?->id),
            ],
            'display_phone_number' => ['nullable', 'string', 'max:40'],
            'access_token' => [$existing ? 'nullable' : 'required', 'string', 'min:20', 'max:5000'],
        ]);

        $channel = $existing ?? new CenterWhatsAppChannel();
        $previousPhoneNumberId = $channel->exists ? $channel->phone_number_id : null;
        $previousWabaId = $channel->exists ? $channel->waba_id : null;
        $previousAccessToken = $channel->exists ? (string) $channel->access_token : null;
        $phoneNumberChanged = $previousPhoneNumberId !== null
            && $previousPhoneNumberId !== $validated['phone_number_id'];
        $wabaChanged = $previousWabaId !== null
            && $previousWabaId !== $validated['waba_id'];
        $tokenChanged = filled($validated['access_token'] ?? null)
            && ($previousAccessToken === null || ! hash_equals($previousAccessToken, $validated['access_token']));

        $channel->center_id = $center->id;
        $channel->waba_id = $validated['waba_id'];
        $channel->phone_number_id = $validated['phone_number_id'];
        $channel->display_phone_number = $validated['display_phone_number'] ?? $channel->display_phone_number;

        if (filled($validated['access_token'] ?? null)) {
            $channel->access_token = $validated['access_token'];
        }

        if ($phoneNumberChanged || $wabaChanged) {
            $channel->registered_at = null;
            $channel->verified_at = null;
            $channel->status = CenterWhatsAppChannel::STATUS_PENDING;
        }

        if ($wabaChanged || $tokenChanged) {
            $channel->subscribed_at = null;
            $channel->subscribed_app_id = null;
            $channel->webhook_setup_confirmed_at = null;
            $channel->status = CenterWhatsAppChannel::STATUS_PENDING;
        }

        $channel->save();

        return response()->json([
            'data' => [
                'waba_id' => $channel->waba_id,
                'phone_number_id' => $channel->phone_number_id,
                'display_phone_number' => $channel->display_phone_number,
                'status' => $channel->status,
                'registered_at' => $channel->registered_at,
                'verified_at' => $channel->verified_at,
                'subscribed_at' => $channel->subscribed_at,
                'subscribed_app_id' => $channel->subscribed_app_id,
                'webhook_setup_confirmed_at' => $channel->webhook_setup_confirmed_at,
            ],
        ], $existing ? 200 : 201);
    }

    public function register(Request $request, WhatsAppCloudApiClient $client): JsonResponse
    {
        $center = $this->center($request);
        abort_unless($center->isActive(), 423, 'Inactive centers are read-only.');

        $validated = $request->validate([
            'pin' => ['required', 'digits:6'],
        ]);

        $channel = CenterWhatsAppChannel::query()
            ->where('center_id', $center->id)
            ->firstOrFail();

        try {
            $result = $client->registerPhoneNumber($channel, $validated['pin']);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'message' => 'Meta could not register this phone number. Check the number, access token, and two-step verification PIN.',
                'code' => 'whatsapp_channel_registration_failed',
            ], 422);
        }

        if (($result['success'] ?? null) !== true) {
            return response()->json([
                'message' => 'Meta did not confirm phone-number registration.',
                'code' => 'whatsapp_channel_registration_unconfirmed',
            ], 422);
        }

        $channel->update([
            'registered_at' => now(),
            'verified_at' => null,
            'status' => CenterWhatsAppChannel::STATUS_PENDING,
        ]);

        return response()->json([
            'message' => 'Meta confirmed phone-number registration. Verify the number before activating the channel.',
            'data' => [
                'registered' => true,
                'status' => $channel->fresh()->status,
                'registered_at' => $channel->fresh()->registered_at,
            ],
        ]);
    }

    public function verify(Request $request, WhatsAppCloudApiClient $client): JsonResponse
    {
        $center = $this->center($request);
        abort_unless($center->isActive(), 423, 'Inactive centers are read-only.');

        $channel = CenterWhatsAppChannel::query()
            ->where('center_id', $center->id)
            ->firstOrFail();

        abort_unless($channel->registered_at !== null, 409, 'Register the phone number with Meta before verifying it.');

        try {
            $details = $client->verifyPhoneNumber($channel);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'message' => 'Meta could not verify this phone number. Check the phone number ID and access token.',
                'code' => 'whatsapp_channel_verification_failed',
            ], 422);
        }

        $channel->update([
            'display_phone_number' => $details['display_phone_number'] ?? $channel->display_phone_number,
            'verified_at' => now(),
        ]);

        $channel->refresh();
        $channel->update([
            'status' => $this->canActivate($channel)
                ? CenterWhatsAppChannel::STATUS_ACTIVE
                : CenterWhatsAppChannel::STATUS_PENDING,
        ]);
        $channel->refresh();

        return response()->json([
            'data' => [
                'waba_id' => $channel->waba_id,
                'phone_number_id' => $channel->phone_number_id,
                'display_phone_number' => $channel->display_phone_number,
                'status' => $channel->status,
                'registered_at' => $channel->registered_at,
                'verified_at' => $channel->verified_at,
                'subscribed_at' => $channel->subscribed_at,
                'subscribed_app_id' => $channel->subscribed_app_id,
                'webhook_setup_confirmed_at' => $channel->webhook_setup_confirmed_at,
            ],
        ]);
    }

    public function verifySubscription(Request $request, WhatsAppCloudApiClient $client): JsonResponse
    {
        $center = $this->center($request);
        abort_unless($center->isActive(), 423, 'Inactive centers are read-only.');

        $channel = CenterWhatsAppChannel::query()
            ->where('center_id', $center->id)
            ->firstOrFail();

        abort_unless(
            $channel->registered_at !== null && $channel->verified_at !== null,
            409,
            'Register and verify the phone number before checking the WABA app subscription.'
        );

        if (trim((string) config('services.whatsapp.app_id')) === '') {
            return response()->json([
                'message' => 'Set WHATSAPP_APP_ID on the backend before checking the WABA app subscription.',
                'code' => 'whatsapp_app_id_not_configured',
            ], 503);
        }

        try {
            $client->subscribeAppToWaba($channel);
            // Read-after-write verification confirms this specific Meta app ID is present.
            $isSubscribed = $client->isAppSubscribedToWaba($channel);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'message' => 'Meta could not subscribe or verify this app on the WABA. Check the access token and whatsapp_business_management permission.',
                'code' => 'whatsapp_app_subscription_failed',
            ], 422);
        }

        if (! $isSubscribed) {
            $channel->update([
                'subscribed_at' => null,
                'subscribed_app_id' => null,
                'webhook_setup_confirmed_at' => null,
                'status' => CenterWhatsAppChannel::STATUS_PENDING,
            ]);

            return response()->json([
                'message' => 'Meta did not return this app in the WABA subscribed-app list after the subscribe request. Check the WABA ID, app ID, and access token.',
                'code' => 'whatsapp_app_not_subscribed_to_waba',
            ], 409);
        }

        $channel->update([
            'subscribed_at' => now(),
            'subscribed_app_id' => (string) config('services.whatsapp.app_id'),
            // Rechecking the WABA link deliberately requires a fresh operator confirmation.
            'webhook_setup_confirmed_at' => null,
            'status' => CenterWhatsAppChannel::STATUS_PENDING,
        ]);

        $channel = $channel->fresh();

        return response()->json([
            'message' => 'Meta confirmed that this app is subscribed to the WABA.',
            'data' => [
                'waba_id' => $channel->waba_id,
                'phone_number_id' => $channel->phone_number_id,
                'display_phone_number' => $channel->display_phone_number,
                'status' => $channel->status,
                'registered_at' => $channel->registered_at,
                'verified_at' => $channel->verified_at,
                'subscribed_at' => $channel->subscribed_at,
                'subscribed_app_id' => $channel->subscribed_app_id,
                'webhook_setup_confirmed_at' => $channel->webhook_setup_confirmed_at,
            ],
        ]);
    }

    public function confirmWebhookSetup(Request $request): JsonResponse
    {
        $center = $this->center($request);
        abort_unless($center->isActive(), 423, 'Inactive centers are read-only.');

        $channel = CenterWhatsAppChannel::query()
            ->where('center_id', $center->id)
            ->firstOrFail();

        abort_unless(
            $this->canConfirmWebhookSetup($channel),
            409,
            'Register and verify the phone, and verify the WABA app subscription before confirming webhook setup.'
        );

        $channel->update([
            'webhook_setup_confirmed_at' => now(),
            'status' => CenterWhatsAppChannel::STATUS_ACTIVE,
        ]);

        $channel = $channel->fresh();

        return response()->json([
            'message' => 'The center administrator confirmed the Meta App Dashboard webhook callback and messages-field setup.',
            'data' => [
                'waba_id' => $channel->waba_id,
                'phone_number_id' => $channel->phone_number_id,
                'display_phone_number' => $channel->display_phone_number,
                'status' => $channel->status,
                'registered_at' => $channel->registered_at,
                'verified_at' => $channel->verified_at,
                'subscribed_at' => $channel->subscribed_at,
                'subscribed_app_id' => $channel->subscribed_app_id,
                'webhook_setup_confirmed_at' => $channel->webhook_setup_confirmed_at,
            ],
        ]);
    }

    private function canActivate(CenterWhatsAppChannel $channel): bool
    {
        return $this->canConfirmWebhookSetup($channel)
            && $channel->webhook_setup_confirmed_at !== null;
    }

    private function canConfirmWebhookSetup(CenterWhatsAppChannel $channel): bool
    {
        $appId = trim((string) config('services.whatsapp.app_id'));

        return $channel->registered_at !== null
            && $channel->verified_at !== null
            && $channel->subscribed_at !== null
            && $appId !== ''
            && is_string($channel->subscribed_app_id)
            && hash_equals($appId, $channel->subscribed_app_id);
    }

    private function center(Request $request): Center
    {
        $center = $request->attributes->get('current_center');
        abort_unless($center instanceof Center, 404, 'Center context missing.');

        return $center;
    }
}
