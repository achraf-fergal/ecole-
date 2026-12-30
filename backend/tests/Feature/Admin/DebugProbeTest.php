<?php

namespace Tests\Feature\Admin;

use App\Models\Center;
use App\Models\CenterFaq;
use App\Models\CenterUser;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Tests\TestCase;

/**
 * TEMPORARY probe round 2: FAQ query variants + trusted-proxy state.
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

    public function test_probe_faq_query_and_trusted_proxies(): void
    {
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

        $token = auth('api')->login($admin);
        $this->withHeader('Authorization', "Bearer {$token}");

        // What center does the tenant middleware resolve for this slug?
        $context = $this->getJson("/api/centers/{$center->slug}/context");
        $resolvedCenterId = $context->json('center.id');

        $publish = $this->postJson("/api/centers/{$center->slug}/admin/assistant/faqs/{$faq->id}/publish");

        $variants = [
            'forCenter+whereKey(string)' => CenterFaq::query()->forCenter((int) $center->id)->whereKey((string) $faq->id)->exists(),
            'forCenter+whereKey(int)' => CenterFaq::query()->forCenter((int) $center->id)->whereKey((int) $faq->id)->exists(),
            'whereKey(string)' => CenterFaq::query()->whereKey((string) $faq->id)->exists(),
            'where(id=string)' => CenterFaq::query()->where('id', (string) $faq->id)->exists(),
            'where(id=int)' => CenterFaq::query()->where('id', (int) $faq->id)->exists(),
        ];

        $trusted = Request::getTrustedProxies();
        $checkStar = IpUtils::checkIp('10.9.9.9', '*') ? 'yes' : 'no';
        $checkStarArray = IpUtils::checkIp('10.9.9.9', ['*']) ? 'yes' : 'no';

        self::fail(sprintf(
            'PROBE2 centerId=%s resolvedCenterId=%s publishStatus=%s variants=%s trustedProxies=%s checkIp(*)=%s checkIp([*])=%s checkIpCIDR=%s body=%s',
            $center->id,
            var_export($resolvedCenterId, true),
            $publish->status(),
            json_encode($variants),
            json_encode($trusted),
            $checkStar,
            $checkStarArray,
            IpUtils::checkIp('10.9.9.9', ['0.0.0.0/0', '::/0']) ? 'yes' : 'no',
            substr($publish->getContent(), 0, 1200)
        ));
    }
}
