<?php

namespace Tests\Feature\Admin;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Course;
use App\Models\Language;
use App\Models\Level;
use App\Models\PlatformAdmin;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CenterAdminCourseManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_center_admin_lists_all_course_states_and_center_metadata(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $language = Language::factory()->for($center)->create();
        $level = Level::factory()->for($center)->create();
        $draft = $this->createCourse($center, $language, $level, ['slug' => 'draft-course']);
        $published = $this->createCourse($center, $language, $level, [
            'slug' => 'published-course', 'status' => 'published', 'published_at' => now(),
        ]);
        $archived = $this->createCourse($center, $language, $level, ['slug' => 'archived-course', 'status' => 'archived']);

        $response = $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/courses"));

        $response->assertOk()
            ->assertJsonPath('center.slug', $center->slug)
            ->assertJsonPath('courses.total', 3)
            ->assertJsonFragment(['slug' => $draft->slug, 'status' => 'draft'])
            ->assertJsonFragment(['slug' => $published->slug, 'status' => 'published'])
            ->assertJsonFragment(['slug' => $archived->slug, 'status' => 'archived']);
    }

    public function test_center_admin_course_search_matches_title_and_slug_and_status_filter(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $language = Language::factory()->for($center)->create();
        $level = Level::factory()->for($center)->create();
        $this->createCourse($center, $language, $level, ['title' => 'Business Conversation', 'slug' => 'business-conversation']);
        $this->createCourse($center, $language, $level, ['title' => 'French Basics', 'slug' => 'slug-search-target', 'status' => 'archived']);

        $byTitle = $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/courses?search=Business"));
        $byTitle->assertOk()->assertJsonPath('courses.total', 1)->assertJsonPath('courses.data.0.title', 'Business Conversation');

        $bySlug = $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/courses?search=slug-search-target"));
        $bySlug->assertOk()->assertJsonPath('courses.total', 1)->assertJsonPath('courses.data.0.slug', 'slug-search-target');

        $archived = $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/courses?status=archived"));
        $archived->assertOk()->assertJsonPath('courses.total', 1)->assertJsonPath('courses.data.0.status', 'archived');
    }

    public function test_center_admin_course_list_is_paginated(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $language = Language::factory()->for($center)->create();
        $level = Level::factory()->for($center)->create();
        foreach (range(1, 3) as $index) {
            $this->createCourse($center, $language, $level, ['slug' => "course-{$index}"]);
        }

        $response = $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/courses?per_page=2&page=2"));

        $response->assertOk()->assertJsonPath('courses.current_page', 2)
            ->assertJsonPath('courses.per_page', 2)
            ->assertJsonPath('courses.last_page', 2)
            ->assertJsonPath('courses.total', 3)
            ->assertJsonCount(1, 'courses.data');
    }

    public function test_course_list_orders_by_sort_order_then_updated_at_and_id_descending(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $language = Language::factory()->for($center)->create();
        $level = Level::factory()->for($center)->create();
        $oldest = $this->createCourse($center, $language, $level, ['slug' => 'oldest']);
        $tieFirst = $this->createCourse($center, $language, $level, ['slug' => 'tie-first']);
        $tieSecond = $this->createCourse($center, $language, $level, ['slug' => 'tie-second']);
        $newest = $this->createCourse($center, $language, $level, ['slug' => 'newest']);
        $higherSortOrder = $this->createCourse($center, $language, $level, [
            'slug' => 'higher-sort-order', 'sort_order' => 1,
        ]);

        foreach ([
            [$oldest, '2026-01-01 00:00:00'],
            [$tieFirst, '2026-01-02 00:00:00'],
            [$tieSecond, '2026-01-02 00:00:00'],
            [$newest, '2026-01-03 00:00:00'],
            [$higherSortOrder, '2030-01-01 00:00:00'],
        ] as [$course, $updatedAt]) {
            DB::table('courses')->where('id', $course->id)->update([
                'updated_at' => Carbon::parse($updatedAt),
            ]);
        }

        $response = $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/courses"));

        $response->assertOk()->assertJsonPath('courses.data.0.slug', 'newest')
            ->assertJsonPath('courses.data.1.slug', 'tie-second')
            ->assertJsonPath('courses.data.2.slug', 'tie-first')
            ->assertJsonPath('courses.data.3.slug', 'oldest')
            ->assertJsonPath('courses.data.4.slug', 'higher-sort-order');
    }

    public function test_inactive_languages_and_levels_are_not_returned_as_course_options(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $activeLanguage = Language::factory()->for($center)->create();
        Language::factory()->for($center)->inactive()->create(['code' => 'fr']);
        $activeLevel = Level::factory()->for($center)->create();
        Level::factory()->for($center)->inactive()->create();

        $response = $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/courses"));

        $response->assertOk()->assertJsonCount(1, 'language_options')
            ->assertJsonPath('language_options.0.id', $activeLanguage->id)
            ->assertJsonCount(1, 'level_options')
            ->assertJsonPath('level_options.0.id', $activeLevel->id);
    }

    public function test_center_admin_cannot_create_course_with_inactive_language(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $language = Language::factory()->for($center)->inactive()->create();
        $level = Level::factory()->for($center)->create();

        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/courses"), [
            'title' => 'Inactive Language Course', 'slug' => 'inactive-language-course',
            'language_id' => $language->id, 'level_id' => $level->id,
            'study_format' => 'online', 'source_locale' => 'en',
        ])->assertUnprocessable()->assertJsonValidationErrors(['language_id']);
    }

    public function test_center_admin_cannot_create_course_with_inactive_level(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $language = Language::factory()->for($center)->create();
        $level = Level::factory()->for($center)->inactive()->create();

        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/courses"), [
            'title' => 'Inactive Level Course', 'slug' => 'inactive-level-course',
            'language_id' => $language->id, 'level_id' => $level->id,
            'study_format' => 'online', 'source_locale' => 'en',
        ])->assertUnprocessable()->assertJsonValidationErrors(['level_id']);
    }

    public function test_existing_courses_remain_visible_after_language_and_level_are_deactivated(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $language = Language::factory()->for($center)->create();
        $level = Level::factory()->for($center)->create();
        $course = $this->createCourse($center, $language, $level, ['slug' => 'historical-course']);
        $language->update(['is_active' => false]);
        $level->update(['is_active' => false]);

        $response = $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/courses"));

        $response->assertOk()->assertJsonPath('courses.total', 1)
            ->assertJsonPath('courses.data.0.id', $course->id)
            ->assertJsonPath('courses.data.0.language.id', $language->id)
            ->assertJsonPath('courses.data.0.level.id', $level->id)
            ->assertJsonCount(0, 'language_options')
            ->assertJsonCount(0, 'level_options');
    }

    public function test_center_admin_creates_a_draft_course_using_current_center_and_safe_defaults(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $otherCenter = Center::factory()->create();
        $language = Language::factory()->for($center)->create();
        $level = Level::factory()->for($center)->create();

        $response = $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/courses"), [
            'center_id' => $otherCenter->id,
            'title' => 'New Course',
            'slug' => 'new-course',
            'language_id' => $language->id,
            'level_id' => $level->id,
            'study_format' => 'online',
            'source_locale' => 'en-US',
            'status' => 'published',
            'published_at' => now()->toIso8601String(),
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.published_at', null)
            ->assertJsonPath('data.enrollment_mode', 'individual')
            ->assertJsonPath('data.language.id', $language->id)
            ->assertJsonPath('data.level.id', $level->id);
        $this->assertDatabaseHas('courses', [
            'slug' => 'new-course',
            'center_id' => $center->id,
            'status' => 'draft',
            'published_at' => null,
            'pricing_mode' => 'upon_request',
        ]);
        $this->assertDatabaseMissing('courses', ['slug' => 'new-course', 'center_id' => $otherCenter->id]);
    }

    public function test_duplicate_center_slug_is_rejected(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $language = Language::factory()->for($center)->create();
        $level = Level::factory()->for($center)->create();
        $this->createCourse($center, $language, $level, ['slug' => 'existing-course']);

        $response = $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/courses"), [
            'title' => 'Another Course', 'slug' => 'existing-course',
            'language_id' => $language->id, 'level_id' => $level->id,
            'study_format' => 'hybrid', 'source_locale' => 'en',
        ]);

        $response->assertUnprocessable()->assertJsonValidationErrors(['slug']);
    }

    public function test_foreign_center_language_and_level_are_rejected(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $foreignCenter = Center::factory()->create();
        $foreignLanguage = Language::factory()->for($foreignCenter)->create();
        $foreignLevel = Level::factory()->for($foreignCenter)->create();
        $language = Language::factory()->for($center)->create();
        $level = Level::factory()->for($center)->create();
        $url = "/api/centers/{$center->slug}/admin/courses";
        $payload = [
            'title' => 'Scoped Course', 'slug' => 'scoped-course',
            'language_id' => $language->id, 'level_id' => $level->id,
            'study_format' => 'online', 'source_locale' => 'en',
        ];

        $this->postJson($this->asUser($admin, $url), [...$payload, 'language_id' => $foreignLanguage->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['language_id']);
        $this->postJson($this->asUser($admin, $url), [...$payload, 'level_id' => $foreignLevel->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['level_id']);
    }

    public function test_teacher_and_student_cannot_access_course_management(): void
    {
        [$center] = $this->createCenterWithRole('center_admin');
        $teacher = $this->createCenterWithRole('teacher', $center)[1];
        $student = $this->createCenterWithRole('student', $center)[1];
        $url = "/api/centers/{$center->slug}/admin/courses";

        $this->getJson($this->asUser($teacher, $url))->assertForbidden();
        $this->getJson($this->asUser($student, $url))->assertForbidden();
    }

    public function test_center_admin_can_open_tenant_curriculum_while_teacher_is_forbidden(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $teacher = $this->createCenterWithRole('teacher', $center)[1];
        $language = Language::factory()->for($center)->create();
        $level = Level::factory()->for($center)->create();
        $course = $this->createCourse($center, $language, $level, ['slug' => 'editor-course']);
        $url = "/api/centers/{$center->slug}/admin/courses/{$course->slug}/curriculum";

        $this->getJson($this->asUser($admin, $url))->assertOk();
        $this->getJson($this->asUser($teacher, $url))->assertForbidden();
    }

    public function test_center_a_admin_cannot_list_or_create_courses_in_center_b(): void
    {
        [$centerA, $adminA] = $this->createCenterWithRole('center_admin');
        $centerB = Center::factory()->create();
        $language = Language::factory()->for($centerB)->create();
        $level = Level::factory()->for($centerB)->create();
        $token = auth('api')->login($adminA);
        $headers = ['Authorization' => "Bearer {$token}"];

        $this->withHeaders($headers)->getJson("/api/centers/{$centerB->slug}/admin/courses")->assertForbidden();
        $this->withHeaders($headers)->postJson("/api/centers/{$centerB->slug}/admin/courses", [
            'title' => 'Foreign Course', 'slug' => 'foreign-course',
            'language_id' => $language->id, 'level_id' => $level->id,
            'study_format' => 'online', 'source_locale' => 'en',
        ])->assertForbidden();

        $this->assertDatabaseMissing('courses', ['center_id' => $centerB->id, 'slug' => 'foreign-course']);
    }

    public function test_platform_admin_course_api_remains_separate_and_available_to_platform_admins(): void
    {
        [$center, $centerAdmin] = $this->createCenterWithRole('center_admin');
        $language = Language::factory()->for($center)->create();
        $level = Level::factory()->for($center)->create();
        $course = $this->createCourse($center, $language, $level, ['slug' => 'platform-course']);

        $this->getJson($this->asUser($centerAdmin, "/api/platform-admin/centers/{$center->slug}/courses"))
            ->assertForbidden();

        $platformAdmin = User::factory()->create(['email_verified_at' => now()]);
        PlatformAdmin::create(['user_id' => $platformAdmin->id]);
        $this->getJson($this->asUser($platformAdmin, "/api/platform-admin/centers/{$center->slug}/courses"))
            ->assertOk()->assertJsonFragment(['slug' => $course->slug]);
    }

    /** @return array{Center, User} */
    private function createCenterWithRole(string $roleKey, ?Center $center = null): array
    {
        $center ??= Center::factory()->create();
        $user = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::create([
            'center_id' => $center->id,
            'user_id' => $user->id,
            'status' => 'active',
        ]);
        $membership->roles()->attach(Role::where('key', $roleKey)->firstOrFail()->id);

        return [$center, $user];
    }

    /** @param array<string, mixed> $attributes */
    private function createCourse(Center $center, Language $language, Level $level, array $attributes = []): Course
    {
        return $center->courses()->create(array_merge([
            'language_id' => $language->id,
            'level_id' => $level->id,
            'title' => 'Course Title',
            'slug' => 'course-title',
            'source_locale' => $center->default_locale,
            'study_format' => 'online',
            'enrollment_mode' => 'individual',
            'status' => 'draft',
            'pricing_mode' => 'upon_request',
            'currency' => 'MAD',
        ], $attributes));
    }

    private function asUser(User $user, string $url): string
    {
        $token = auth('api')->login($user);
        $this->withHeader('Authorization', "Bearer {$token}");

        return $url;
    }
}
