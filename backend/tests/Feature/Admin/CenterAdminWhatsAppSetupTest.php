<?php

namespace Tests\Feature\Admin;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Role;
use App\Models\User;
use App\Models\CenterWhatsAppChannel;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CenterAdminWhatsAppSetupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        config()->set('services.whatsapp.graph_version', 'v27.0');
        config()->set('services.whatsapp.app_id', 'app-ecole-123');
    }

    public function test_channel_becomes_active_only_after_registration_phone_verification_and_waba_app_subscription(): void
    {
        [$center, $admin] = $this->createCenterAdmin();
        $this->authenticateAs($admin);

        Http::fake(function (ClientRequest $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            if (str_ends_with($path, '/register')) {
                return Http::response(['success' => 'true'], 200);
            }

            if (str_ends_with($path, '/subscribed_apps')) {
                if ($request->method() === 'POST') {
                    return Http::response(['success' => 'true'], 200);
                }

                return Http::response(['data' => [['id' => 'app-ecole-123']]], 200);
            }

            if (str_ends_with($path, '/987654321')) {
                return Http::response([
                    'id' => '987654321',
                    'display_phone_number' => '+212600000000',
                    'verified_name' => 'Ecole Test Center',
                ], 200);
            }

            return Http::response(['error' => ['message' => 'Unexpected request']], 404);
        });

        $base = "/api/centers/{$center->slug}/admin/assistant/whatsapp-channel";

        $this->putJson($base, [
            'waba_id' => '123456789',
            'phone_number_id' => '987654321',
            'display_phone_number' => '+212600000000',
            'access_token' => 'test-access-token-1234567890',
        ])->assertCreated()->assertJsonPath('data.status', CenterWhatsAppChannel::STATUS_PENDING);

        $this->postJson($base.'/register', ['pin' => '123456'])
            ->assertOk()
            ->assertJsonPath('data.registered', true)
            ->assertJsonPath('data.status', CenterWhatsAppChannel::STATUS_PENDING);

        $channel = CenterWhatsAppChannel::query()->where('center_id', $center->id)->firstOrFail();
        $this->assertNotNull($channel->registered_at);
        $this->assertNull($channel->verified_at);
        $this->assertNull($channel->subscribed_at);
        $this->assertFalse($channel->isActive());

        $this->postJson($base.'/verify')
            ->assertOk()
            ->assertJsonPath('data.status', CenterWhatsAppChannel::STATUS_PENDING);

        $channel->refresh();
        $this->assertNotNull($channel->verified_at);
        $this->assertNull($channel->subscribed_at);
        $this->assertFalse($channel->isActive());

        $this->postJson($base.'/verify-subscription')
            ->assertOk()
            ->assertJsonPath('data.status', CenterWhatsAppChannel::STATUS_PENDING);

        $channel->refresh();
        $this->assertNotNull($channel->subscribed_at);
        $this->assertSame('app-ecole-123', $channel->subscribed_app_id);
        $this->assertNull($channel->webhook_setup_confirmed_at);
        $this->assertFalse($channel->isActive());

        $this->postJson($base.'/verify')
            ->assertOk()
            ->assertJsonPath('data.status', CenterWhatsAppChannel::STATUS_PENDING);

        $channel->refresh();
        $this->assertNull($channel->webhook_setup_confirmed_at);
        $this->assertFalse($channel->isActive());

        $this->postJson($base.'/confirm-webhook-setup')
            ->assertOk()
            ->assertJsonPath('data.status', CenterWhatsAppChannel::STATUS_ACTIVE);

        $channel->refresh();
        $this->assertNotNull($channel->registered_at);
        $this->assertNotNull($channel->verified_at);
        $this->assertNotNull($channel->subscribed_at);
        $this->assertSame('app-ecole-123', $channel->subscribed_app_id);
        $this->assertNotNull($channel->webhook_setup_confirmed_at);
        $this->assertTrue($channel->isActive());

        Http::assertSent(fn (ClientRequest $request): bool =>
            str_contains($request->url(), '/v27.0/123456789/subscribed_apps')
            && $request->hasHeader('Authorization', 'Bearer test-access-token-1234567890')
            && $request->method() === 'POST'
        );
        Http::assertSent(fn (ClientRequest $request): bool =>
            str_contains($request->url(), '/v27.0/123456789/subscribed_apps')
            && $request->hasHeader('Authorization', 'Bearer test-access-token-1234567890')
            && $request->method() === 'GET'
        );
    }

    public function test_phone_verification_rejects_a_different_meta_phone_number_id(): void
    {
        [$center, $admin] = $this->createCenterAdmin();
        $this->authenticateAs($admin);

        Http::fake(function (ClientRequest $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            if (str_ends_with($path, '/register')) {
                return Http::response(['success' => 'true'], 200);
            }

            if (str_ends_with($path, '/987654321')) {
                return Http::response([
                    'id' => '111111111',
                    'display_phone_number' => '+212600000000',
                ], 200);
            }

            return Http::response([], 404);
        });

        $base = "/api/centers/{$center->slug}/admin/assistant/whatsapp-channel";

        $this->putJson($base, [
            'waba_id' => '123456789',
            'phone_number_id' => '987654321',
            'access_token' => 'test-access-token-1234567890',
        ])->assertCreated();

        $this->postJson($base.'/register', ['pin' => '123456'])->assertOk();

        $this->postJson($base.'/verify')
            ->assertUnprocessable()
            ->assertJsonPath('code', 'whatsapp_channel_verification_failed');

        $channel = CenterWhatsAppChannel::query()->where('center_id', $center->id)->firstOrFail();
        $this->assertNull($channel->verified_at);
        $this->assertNull($channel->subscribed_at);
        $this->assertSame(CenterWhatsAppChannel::STATUS_PENDING, $channel->status);
    }

    public function test_wrong_waba_app_subscription_does_not_activate_channel(): void
    {
        [$center, $admin] = $this->createCenterAdmin();
        $this->authenticateAs($admin);

        $channel = CenterWhatsAppChannel::query()->create([
            'center_id' => $center->id,
            'waba_id' => '123456789',
            'phone_number_id' => '987654321',
            'display_phone_number' => '+212600000000',
            'access_token' => 'test-access-token-1234567890',
            'status' => CenterWhatsAppChannel::STATUS_PENDING,
            'registered_at' => now()->subMinutes(3),
            'verified_at' => now()->subMinutes(2),
        ]);

        Http::fake(function (ClientRequest $request) {
            if ($request->method() === 'POST') {
                return Http::response(['success' => 'true'], 200);
            }

            return Http::response([
                'data' => [['id' => 'another-meta-app']],
            ], 200);
        });

        $this->postJson("/api/centers/{$center->slug}/admin/assistant/whatsapp-channel/verify-subscription")
            ->assertStatus(409)
            ->assertJsonPath('code', 'whatsapp_app_not_subscribed_to_waba');

        $channel->refresh();
        $this->assertNull($channel->subscribed_at);
        $this->assertSame(CenterWhatsAppChannel::STATUS_PENDING, $channel->status);
        $this->assertFalse($channel->isActive());
    }

    public function test_subscription_verification_is_blocked_when_meta_app_id_is_not_configured(): void
    {
        [$center, $admin] = $this->createCenterAdmin();
        $this->authenticateAs($admin);
        config()->set('services.whatsapp.app_id', null);

        CenterWhatsAppChannel::query()->create([
            'center_id' => $center->id,
            'waba_id' => '123456789',
            'phone_number_id' => '987654321',
            'display_phone_number' => '+212600000000',
            'access_token' => 'test-access-token-1234567890',
            'status' => CenterWhatsAppChannel::STATUS_PENDING,
            'registered_at' => now()->subMinutes(3),
            'verified_at' => now()->subMinutes(2),
        ]);

        Http::fake();

        $this->postJson("/api/centers/{$center->slug}/admin/assistant/whatsapp-channel/verify-subscription")
            ->assertStatus(503)
            ->assertJsonPath('code', 'whatsapp_app_id_not_configured');

        Http::assertNothingSent();
    }

    public function test_webhook_setup_confirmation_is_rejected_before_waba_subscription_is_verified(): void
    {
        [$center, $admin] = $this->createCenterAdmin();
        $this->authenticateAs($admin);

        CenterWhatsAppChannel::query()->create([
            'center_id' => $center->id,
            'waba_id' => '123456789',
            'phone_number_id' => '987654321',
            'display_phone_number' => '+212600000000',
            'access_token' => 'test-access-token-1234567890',
            'status' => CenterWhatsAppChannel::STATUS_PENDING,
            'registered_at' => now()->subMinutes(3),
            'verified_at' => now()->subMinutes(2),
        ]);

        $this->postJson("/api/centers/{$center->slug}/admin/assistant/whatsapp-channel/confirm-webhook-setup")
            ->assertStatus(409);
    }

    public function test_failed_waba_subscribe_response_does_not_record_a_subscription(): void
    {
        [$center, $admin] = $this->createCenterAdmin();
        $this->authenticateAs($admin);

        $channel = CenterWhatsAppChannel::query()->create([
            'center_id' => $center->id,
            'waba_id' => '123456789',
            'phone_number_id' => '987654321',
            'display_phone_number' => '+212600000000',
            'access_token' => 'test-access-token-1234567890',
            'status' => CenterWhatsAppChannel::STATUS_PENDING,
            'registered_at' => now()->subMinutes(3),
            'verified_at' => now()->subMinutes(2),
        ]);

        Http::fake([
            'graph.facebook.com/*/123456789/subscribed_apps' => Http::response([
                'success' => false,
            ], 200),
        ]);

        $this->postJson("/api/centers/{$center->slug}/admin/assistant/whatsapp-channel/verify-subscription")
            ->assertUnprocessable()
            ->assertJsonPath('code', 'whatsapp_app_subscription_failed');

        $channel->refresh();
        $this->assertNull($channel->subscribed_at);
        $this->assertNull($channel->subscribed_app_id);
        $this->assertNull($channel->webhook_setup_confirmed_at);
        $this->assertFalse($channel->isActive());

        Http::assertSent(fn (ClientRequest $request): bool =>
            $request->method() === 'POST'
            && str_contains($request->url(), '/v27.0/123456789/subscribed_apps')
        );
        Http::assertNotSent(fn (ClientRequest $request): bool =>
            $request->method() === 'GET'
            && str_contains($request->url(), '/v27.0/123456789/subscribed_apps')
        );
    }

    private function createCenterAdmin(): array
    {
        $center = Center::factory()->create();
        $user = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::create([
            'center_id' => $center->id,
            'user_id' => $user->id,
            'status' => 'active',
        ]);
        $membership->roles()->attach(Role::where('key', 'center_admin')->firstOrFail()->id);

        return [$center, $user];
    }

    private function authenticateAs(User $user): void
    {
        $token = auth('api')->login($user);
        $this->withHeader('Authorization', "Bearer {$token}");
    }
}
