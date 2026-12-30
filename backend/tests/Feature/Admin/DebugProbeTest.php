<?php

namespace Tests\Feature\Admin;

use App\Models\Center;
use App\Models\CenterFaq;
use App\Models\CenterUser;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * TEMPORARY probe: fails on purpose with diagnostics in the message.
 * Delete after diagnosis.
 */
class DebugProbeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_probe_ip_and_faq_publish(): void
    {
        // --- IP / XFF probe ---
        $publicCenter = Center::factory()->create(['default_locale' => 'en']);
        $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9']);
        $this->withHeaders(['X-Forwarded-For' => '198.51.100.10']);
        $this->postJson("/api/public/centers/{$publicCenter->slug}/assistant/messages", [
            'message' => 'Hello, I need course information.',
            'locale' => 'en',
        ]);
        $ip = (string) ($this->app['request']->ip() ?? 'null');
        $cookieNames = implode(',', array_keys($this->app['request']->cookies->all()));

        // --- FAQ publish probe ---
        $center = Center::factory()->create(['status' => 'active']);
        $admin = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::create([
            'center_id' => $center->id,
            'user_id' => $admin->id,
            'status' => 'active',
        ]);
        $membership->roles()->attach(Role::where('key', 'center_admin')->firstOrFail()->id);

        $faq = CenterFaq::query()->create([
            'center_id' => $center->id,
            'locale' => 'en',
            'question' => 'Where are you located?',
            'answer' => 'Casablanca.',
            'keywords' => ['location'],
            'status' => CenterFaq::STATUS_DRAFT,
            'published_at' => null,
        ]);

        $faqIdInDb = CenterFaq::query()->whereKey($faq->id)->exists();
        $faqCountForCenter = CenterFaq::query()->where('center_id', $center->id)->count();

        $token = auth('api')->login($admin);
        $this->withHeader('Authorization', "Bearer {$token}");
        $url = "/api/centers/{$center->slug}/admin/assistant/faqs/{$faq->id}/publish";
        $response = $this->postJson($url);

        self::fail(sprintf(
            'PROBE ip=%s requestCookies=[%s] faqId=%s faqExists=%s faqCountForCenter=%s centerId=%s faqStatus=%s body=%s',
            $ip,
            $cookieNames,
            var_export($faq->id, true),
            $faqIdInDb ? 'yes' : 'no',
            $faqCountForCenter,
            $center->id,
            $response->status(),
            substr($response->getContent(), 0, 400)
        ));
    }
}
