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
 * Regression tests for the FAQ publish/unpublish/update endpoints.
 * Their controller signatures typed the route parameter as int, but
 * Laravel route parameters are strings — under the framework's
 * strict dispatcher that threw a TypeError and turned every call
 * into a 500. These tests exercise the endpoints over HTTP so the
 * mismatch cannot come back unnoticed.
 */
class CenterAdminAssistantFaqPublicationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_center_admin_can_publish_and_unpublish_a_faq(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $faq = $this->createFaq($center, CenterFaq::STATUS_DRAFT);

        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/assistant/faqs/{$faq->id}/publish"))
            ->assertOk()
            ->assertJsonPath('data.status', CenterFaq::STATUS_PUBLISHED);

        $this->assertDatabaseHas('center_faqs', [
            'id' => $faq->id,
            'status' => CenterFaq::STATUS_PUBLISHED,
        ]);
        self::assertNotNull($faq->fresh()->published_at);

        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/assistant/faqs/{$faq->id}/unpublish"))
            ->assertOk()
            ->assertJsonPath('data.status', CenterFaq::STATUS_DRAFT);

        $this->assertDatabaseHas('center_faqs', [
            'id' => $faq->id,
            'status' => CenterFaq::STATUS_DRAFT,
            'published_at' => null,
        ]);
    }

    public function test_updating_a_published_faq_returns_it_to_draft(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $faq = $this->createFaq($center, CenterFaq::STATUS_PUBLISHED);

        $this->patchJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/assistant/faqs/{$faq->id}"), [
            'question' => 'Where exactly are you located?',
        ])
            ->assertOk()
            ->assertJsonPath('data.question', 'Where exactly are you located?')
            ->assertJsonPath('data.status', CenterFaq::STATUS_DRAFT);
    }

    public function test_faq_endpoints_never_touch_another_centers_faq(): void
    {
        [$centerA, $adminA] = $this->createCenterWithRole('center_admin');
        [$centerB] = $this->createCenterWithRole('center_admin');
        $foreignFaq = $this->createFaq($centerB, CenterFaq::STATUS_PUBLISHED);

        $this->postJson($this->asUser($adminA, "/api/centers/{$centerA->slug}/admin/assistant/faqs/{$foreignFaq->id}/unpublish"))
            ->assertNotFound();

        $this->assertDatabaseHas('center_faqs', [
            'id' => $foreignFaq->id,
            'status' => CenterFaq::STATUS_PUBLISHED,
        ]);
    }

    public function test_non_numeric_faq_id_is_a_404_not_a_500(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');

        $this->patchJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/assistant/faqs/not-a-number"), [
            'question' => 'Where exactly are you located?',
        ])->assertNotFound();
    }

    private function createFaq(Center $center, string $status): CenterFaq
    {
        return CenterFaq::query()->create([
            'center_id' => $center->id,
            'locale' => 'en',
            'question' => 'Where are you located?',
            'answer' => 'We are located in Casablanca, near the train station.',
            'keywords' => ['location', 'address'],
            'status' => $status,
            'published_at' => $status === CenterFaq::STATUS_PUBLISHED ? now() : null,
        ]);
    }

    /** @return array{Center, User} */
    private function createCenterWithRole(string $roleKey, ?Center $center = null): array
    {
        $center ??= Center::factory()->create(['status' => 'active']);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::create([
            'center_id' => $center->id,
            'user_id' => $user->id,
            'status' => 'active',
        ]);
        $membership->roles()->attach(Role::where('key', $roleKey)->firstOrFail()->id);

        return [$center, $user];
    }

    private function asUser(User $user, string $url): string
    {
        $token = auth('api')->login($user);
        $this->withHeader('Authorization', "Bearer {$token}");

        return $url;
    }
}
