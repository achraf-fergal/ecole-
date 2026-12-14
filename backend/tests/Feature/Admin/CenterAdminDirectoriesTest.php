<?php

namespace Tests\Feature\Admin;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CenterAdminDirectoriesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_center_admin_can_open_center_wide_enrollment_and_certificate_directories(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');

        $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/enrollments?active_at=1"))
            ->assertOk()
            ->assertJsonPath('center.slug', $center->slug)
            ->assertJsonPath('enrollments.total', 0)
            ->assertJsonCount(0, 'enrollments.data');

        $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/certificates?status=issued"))
            ->assertOk()
            ->assertJsonPath('center.slug', $center->slug)
            ->assertJsonPath('certificates.total', 0)
            ->assertJsonCount(0, 'certificates.data');
    }

    public function test_non_admin_center_member_cannot_open_center_wide_directories(): void
    {
        [$center, $teacher] = $this->createCenterWithRole('teacher');

        $this->getJson($this->asUser($teacher, "/api/centers/{$center->slug}/admin/enrollments"))
            ->assertForbidden();

        $this->getJson($this->asUser($teacher, "/api/centers/{$center->slug}/admin/certificates"))
            ->assertForbidden();
    }

    /** @return array{Center, User} */
    private function createCenterWithRole(string $roleKey): array
    {
        $center = Center::factory()->create();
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
