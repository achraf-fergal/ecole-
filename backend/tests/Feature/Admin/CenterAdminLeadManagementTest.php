<?php

namespace Tests\Feature\Admin;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Course;
use App\Models\Language;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Level;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CenterAdminLeadManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_center_admin_lists_leads_in_their_own_center(): void
    {
        [$centerA, $adminA] = $this->createCenterWithRole('center_admin');
        $centerB = Center::factory()->create();

        $leadA = Lead::factory()->create(['center_id' => $centerA->id, 'name' => 'Amina Lead']);
        Lead::factory()->create(['center_id' => $centerB->id, 'name' => 'Other Center Lead']);

        $response = $this->getJson($this->asUser($adminA, "/api/centers/{$centerA->slug}/admin/leads"));

        $response->assertOk()
            ->assertJsonPath('center.slug', $centerA->slug)
            ->assertJsonPath('leads.total', 1)
            ->assertJsonPath('leads.data.0.id', $leadA->id)
            ->assertJsonPath('leads.data.0.name', 'Amina Lead')
            ->assertJsonMissing(['name' => 'Other Center Lead']);
    }

    public function test_search_by_name_email_and_phone(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        Lead::factory()->create(['center_id' => $center->id, 'name' => 'Karim Bennani', 'email' => 'karim@example.com', 'phone' => '+212611111111']);
        Lead::factory()->create(['center_id' => $center->id, 'name' => 'Sara Alami', 'email' => 'sara@example.com', 'phone' => '+212622222222']);

        $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads?search=Karim"))
            ->assertOk()
            ->assertJsonPath('leads.total', 1)
            ->assertJsonPath('leads.data.0.name', 'Karim Bennani');

        $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads?search=sara@example.com"))
            ->assertOk()
            ->assertJsonPath('leads.total', 1)
            ->assertJsonPath('leads.data.0.name', 'Sara Alami');

        $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads?search=611111111"))
            ->assertOk()
            ->assertJsonPath('leads.total', 1)
            ->assertJsonPath('leads.data.0.name', 'Karim Bennani');
    }

    public function test_filtering_by_status_and_course(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $course1 = $this->createCourse($center, ['title' => 'English B1', 'slug' => 'english-b1']);
        $course2 = $this->createCourse($center, ['title' => 'French A2', 'slug' => 'french-a2']);

        Lead::factory()->forCourse($course1)->create(['status' => Lead::STATUS_CONTACTED, 'name' => 'Target Lead']);
        Lead::factory()->forCourse($course1)->create(['status' => Lead::STATUS_NEW, 'name' => 'Wrong Status']);
        Lead::factory()->forCourse($course2)->create(['status' => Lead::STATUS_CONTACTED, 'name' => 'Wrong Course']);

        $response = $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads?status=contacted&course_id={$course1->id}"));

        $response->assertOk()
            ->assertJsonPath('leads.total', 1)
            ->assertJsonPath('leads.data.0.name', 'Target Lead')
            ->assertJsonPath('leads.data.0.course.title', 'English B1');
    }

    public function test_follow_up_due_filtering(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');

        Lead::factory()->create([
            'center_id' => $center->id,
            'name' => 'Due Follow Up',
            'status' => Lead::STATUS_FOLLOW_UP,
            'next_follow_up_at' => now()->subHour(),
        ]);
        Lead::factory()->create([
            'center_id' => $center->id,
            'name' => 'Future Follow Up',
            'status' => Lead::STATUS_FOLLOW_UP,
            'next_follow_up_at' => now()->addDay(),
        ]);
        Lead::factory()->create([
            'center_id' => $center->id,
            'name' => 'Closed Past Due',
            'status' => Lead::STATUS_LOST,
            'lost_reason' => 'No budget',
            'next_follow_up_at' => now()->subDay(),
        ]);

        $response = $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads?follow_up_due=1"));

        $response->assertOk()
            ->assertJsonPath('leads.total', 1)
            ->assertJsonPath('leads.data.0.name', 'Due Follow Up')
            ->assertJsonPath('counts.follow_up_due', 1);
    }

    public function test_needs_follow_up_filter_includes_new_and_follow_up_statuses_only(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        Lead::factory()->create(['center_id' => $center->id, 'name' => 'New lead', 'status' => Lead::STATUS_NEW]);
        Lead::factory()->create(['center_id' => $center->id, 'name' => 'Follow up lead', 'status' => Lead::STATUS_FOLLOW_UP]);
        Lead::factory()->create(['center_id' => $center->id, 'name' => 'Contacted lead', 'status' => Lead::STATUS_CONTACTED]);

        $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads?needs_follow_up=1"))
            ->assertOk()
            ->assertJsonPath('leads.total', 2)
            ->assertJsonFragment(['name' => 'New lead'])
            ->assertJsonFragment(['name' => 'Follow up lead'])
            ->assertJsonMissing(['name' => 'Contacted lead']);
    }

    public function test_pagination(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        Lead::factory()->count(3)->create(['center_id' => $center->id]);

        $response = $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads?per_page=2&page=2"));

        $response->assertOk()
            ->assertJsonPath('leads.current_page', 2)
            ->assertJsonPath('leads.per_page', 2)
            ->assertJsonPath('leads.last_page', 2)
            ->assertJsonPath('leads.total', 3)
            ->assertJsonCount(1, 'leads.data');
    }

    public function test_center_admin_views_lead_details(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $course = $this->createCourse($center, ['title' => 'Spanish A1', 'slug' => 'spanish-a1']);
        $lead = Lead::factory()->forCourse($course)->create([
            'name' => 'Nadia Lead',
            'phone' => '+212633333333',
            'email' => 'nadia@example.com',
            'message' => 'Interested in evening classes.',
            'source' => Lead::SOURCE_WEBSITE,
        ]);

        $response = $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}"));

        $response->assertOk()
            ->assertJsonPath('lead.id', $lead->id)
            ->assertJsonPath('lead.name', 'Nadia Lead')
            ->assertJsonPath('lead.course.title', 'Spanish A1')
            ->assertJsonPath('lead.message', 'Interested in evening classes.')
            ->assertJsonPath('lead.source', Lead::SOURCE_WEBSITE);
    }

    public function test_center_a_cannot_access_center_b_lead(): void
    {
        [$centerA, $adminA] = $this->createCenterWithRole('center_admin');
        $centerB = Center::factory()->create();
        $leadB = Lead::factory()->create(['center_id' => $centerB->id]);

        $this->getJson($this->asUser($adminA, "/api/centers/{$centerB->slug}/admin/leads/{$leadB->id}"))
            ->assertForbidden();

        $this->getJson($this->asUser($adminA, "/api/centers/{$centerA->slug}/admin/leads/{$leadB->id}"))
            ->assertNotFound();

        $this->patchJson($this->asUser($adminA, "/api/centers/{$centerA->slug}/admin/leads/{$leadB->id}"), [
            'status' => Lead::STATUS_CONTACTED,
        ])->assertNotFound();
        $this->getJson($this->asUser($adminA, "/api/centers/{$centerB->slug}/admin/leads"))->assertForbidden();
        $this->patchJson($this->asUser($adminA, "/api/centers/{$centerB->slug}/admin/leads/{$leadB->id}"), [
            'status' => Lead::STATUS_CONTACTED,
        ])->assertForbidden();

        $this->postJson($this->asUser($adminA, "/api/centers/{$centerA->slug}/admin/leads/{$leadB->id}/activities"), [
            'body' => 'Unauthorized activity',
        ])->assertNotFound();

        $this->assertSame(Lead::STATUS_NEW, $leadB->fresh()->status);
        $this->assertDatabaseMissing('lead_activities', ['lead_id' => $leadB->id]);
    }

    public function test_teacher_cannot_access_admissions(): void
    {
        [$center, $teacher] = $this->createCenterWithRole('teacher');
        $lead = Lead::factory()->create(['center_id' => $center->id]);

        $this->getJson($this->asUser($teacher, "/api/centers/{$center->slug}/admin/leads"))->assertForbidden();
        $this->getJson($this->asUser($teacher, "/api/centers/{$center->slug}/admin/leads/{$lead->id}"))->assertForbidden();
        $this->patchJson($this->asUser($teacher, "/api/centers/{$center->slug}/admin/leads/{$lead->id}"), [
            'status' => Lead::STATUS_CONTACTED,
        ])->assertForbidden();
        $this->postJson($this->asUser($teacher, "/api/centers/{$center->slug}/admin/leads/{$lead->id}/activities"), [
            'body' => 'Note',
        ])->assertForbidden();
    }

    public function test_student_cannot_access_admissions(): void
    {
        [$center, $student] = $this->createCenterWithRole('student');
        $lead = Lead::factory()->create(['center_id' => $center->id]);

        $this->getJson($this->asUser($student, "/api/centers/{$center->slug}/admin/leads"))->assertForbidden();
        $this->getJson($this->asUser($student, "/api/centers/{$center->slug}/admin/leads/{$lead->id}"))->assertForbidden();
        $this->patchJson($this->asUser($student, "/api/centers/{$center->slug}/admin/leads/{$lead->id}"), [
            'status' => Lead::STATUS_CONTACTED,
        ])->assertForbidden();
        $this->postJson($this->asUser($student, "/api/centers/{$center->slug}/admin/leads/{$lead->id}/activities"), [
            'body' => 'Student note attempt',
        ])->assertForbidden();

        $this->assertSame(Lead::STATUS_NEW, $lead->fresh()->status);
        $this->assertDatabaseMissing('lead_activities', ['lead_id' => $lead->id]);
    }

    public function test_inactive_center_admin_membership_cannot_access_admissions(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $membership = CenterUser::query()
            ->where('center_id', $center->id)
            ->where('user_id', $admin->id)
            ->firstOrFail();
        $membership->update(['status' => 'inactive']);
        $lead = Lead::factory()->create(['center_id' => $center->id]);

        $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads"))->assertForbidden();
        $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}"))->assertForbidden();
        $this->patchJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}"), [
            'status' => Lead::STATUS_CONTACTED,
        ])->assertForbidden();
        $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}/activities"), [
            'body' => 'Inactive member note',
        ])->assertForbidden();

        $this->assertSame(Lead::STATUS_NEW, $lead->fresh()->status);
        $this->assertDatabaseMissing('lead_activities', ['lead_id' => $lead->id]);
    }

    public function test_assigning_a_user_outside_the_center_is_rejected(): void
    {
        [$centerA, $adminA] = $this->createCenterWithRole('center_admin');
        [, $adminB] = $this->createCenterWithRole('center_admin');
        $lead = Lead::factory()->create(['center_id' => $centerA->id]);

        $this->patchJson($this->asUser($adminA, "/api/centers/{$centerA->slug}/admin/leads/{$lead->id}"), [
            'assigned_to_user_id' => $adminB->id,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['assigned_to_user_id']);
    }

    public function test_assigning_an_inactive_member_is_rejected(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $inactiveStaff = User::factory()->create(['email_verified_at' => now()]);
        $membership = CenterUser::create([
            'center_id' => $center->id,
            'user_id' => $inactiveStaff->id,
            'status' => 'inactive',
        ]);
        $membership->roles()->attach(Role::where('key', 'center_admin')->firstOrFail()->id);

        $lead = Lead::factory()->create(['center_id' => $center->id]);

        $this->patchJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}"), [
            'assigned_to_user_id' => $inactiveStaff->id,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['assigned_to_user_id']);
    }

    public function test_invalid_status_transition_is_rejected(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $lead = Lead::factory()->create([
            'center_id' => $center->id,
            'status' => Lead::STATUS_NEW,
        ]);

        $this->patchJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}"), [
            'status' => Lead::STATUS_AWAITING_PAYMENT,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        $this->assertSame(Lead::STATUS_NEW, $lead->fresh()->status);
        $this->assertDatabaseMissing('lead_activities', ['lead_id' => $lead->id]);
    }

    public function test_lost_status_requires_a_lost_reason(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $lead = Lead::factory()->create(['center_id' => $center->id, 'status' => Lead::STATUS_CONTACTED]);

        $this->patchJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}"), [
            'status' => Lead::STATUS_LOST,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['lost_reason']);
    }

    public function test_follow_up_status_requires_a_due_date(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $lead = Lead::factory()->create(['center_id' => $center->id, 'status' => Lead::STATUS_CONTACTED]);

        $this->patchJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}"), [
            'status' => Lead::STATUS_FOLLOW_UP,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['next_follow_up_at']);
    }

    public function test_converted_status_cannot_be_set_through_ordinary_update(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $lead = Lead::factory()->create(['center_id' => $center->id, 'status' => Lead::STATUS_AWAITING_PAYMENT]);

        $this->patchJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}"), [
            'status' => Lead::STATUS_CONVERTED,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        $this->assertSame(Lead::STATUS_AWAITING_PAYMENT, $lead->fresh()->status);
    }

    public function test_internal_note_creates_a_lead_activity_without_overwriting_message(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $lead = Lead::factory()->create([
            'center_id' => $center->id,
            'message' => 'Original inquiry message.',
        ]);

        $response = $this->postJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}/activities"), [
            'body' => 'Called student, requested evening schedule.',
        ]);

        $response->assertCreated()
            ->assertJsonPath('activity.type', LeadActivity::TYPE_NOTE)
            ->assertJsonPath('activity.body', 'Called student, requested evening schedule.')
            ->assertJsonPath('activity.actor.id', $admin->id);

        $this->assertSame('Original inquiry message.', $lead->fresh()->message);
        $this->assertDatabaseHas('lead_activities', [
            'center_id' => $center->id,
            'lead_id' => $lead->id,
            'actor_user_id' => $admin->id,
            'type' => LeadActivity::TYPE_NOTE,
            'body' => 'Called student, requested evening schedule.',
        ]);
    }

    public function test_activity_timeline_is_center_scoped(): void
    {
        [$centerA, $adminA] = $this->createCenterWithRole('center_admin');
        [$centerB, $adminB] = $this->createCenterWithRole('center_admin');
        $leadB = Lead::factory()->create(['center_id' => $centerB->id]);

        $this->postJson($this->asUser($adminA, "/api/centers/{$centerA->slug}/admin/leads/{$leadB->id}/activities"), [
            'body' => 'Cross-tenant note attempt',
        ])->assertNotFound();

        $this->postJson($this->asUser($adminB, "/api/centers/{$centerB->slug}/admin/leads/{$leadB->id}/activities"), [
            'body' => 'Center B internal note',
        ])->assertCreated();

        $this->assertDatabaseMissing('lead_activities', ['body' => 'Cross-tenant note attempt']);
        $this->assertDatabaseHas('lead_activities', ['center_id' => $centerB->id, 'lead_id' => $leadB->id, 'body' => 'Center B internal note']);
    }

    public function test_status_changes_are_recorded_in_the_timeline(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $lead = Lead::factory()->create(['center_id' => $center->id, 'status' => Lead::STATUS_NEW]);

        $this->patchJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}"), [
            'status' => Lead::STATUS_CONTACTED,
        ])->assertOk()
            ->assertJsonPath('lead.status', Lead::STATUS_CONTACTED)
            ->assertJsonPath('lead.activities.0.type', LeadActivity::TYPE_STATUS_CHANGED)
            ->assertJsonPath('lead.activities.0.metadata.from', Lead::STATUS_NEW)
            ->assertJsonPath('lead.activities.0.metadata.to', Lead::STATUS_CONTACTED);
    }

    public function test_assignment_changes_are_recorded_in_the_timeline(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        [, $staff] = $this->createCenterWithRole('center_admin', $center);
        $lead = Lead::factory()->create(['center_id' => $center->id]);

        $this->patchJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}"), [
            'assigned_to_user_id' => $staff->id,
        ])->assertOk()
            ->assertJsonPath('lead.assigned_to.id', $staff->id)
            ->assertJsonPath('lead.activities.0.type', LeadActivity::TYPE_ASSIGNED)
            ->assertJsonPath('lead.activities.0.metadata.to_user_id', $staff->id);
    }

    public function test_leaving_follow_up_clears_the_date_and_records_its_cancellation(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $followUpAt = now()->addDay()->startOfMinute();
        $lead = Lead::factory()->create([
            'center_id' => $center->id,
            'status' => Lead::STATUS_FOLLOW_UP,
            'next_follow_up_at' => $followUpAt,
        ]);

        $response = $this->patchJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}"), [
            'status' => Lead::STATUS_CONTACTED,
        ])->assertOk();

        $this->assertSame(Lead::STATUS_CONTACTED, $lead->fresh()->status);
        $this->assertNull($lead->fresh()->next_follow_up_at);
        $this->assertDatabaseHas('lead_activities', [
            'center_id' => $center->id,
            'lead_id' => $lead->id,
            'actor_user_id' => $admin->id,
            'type' => LeadActivity::TYPE_FOLLOW_UP_CANCELLED,
            'body' => 'Cancelled scheduled follow-up.',
        ]);
        $this->assertSame($followUpAt->toIso8601String(), $response->json('lead.activities.0.metadata.from'));
    }

    public function test_reopening_lost_lead_clears_reason_and_preserves_it_in_history(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $lead = Lead::factory()->create([
            'center_id' => $center->id,
            'status' => Lead::STATUS_LOST,
            'lost_reason' => 'Could not attend weekdays',
        ]);

        $response = $this->patchJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}"), [
            'status' => Lead::STATUS_CONTACTED,
        ])->assertOk();

        $this->assertSame(Lead::STATUS_CONTACTED, $lead->fresh()->status);
        $this->assertNull($lead->fresh()->lost_reason);
        $this->assertSame('Could not attend weekdays', $response->json('lead.activities.0.metadata.previous_lost_reason'));
        $this->assertTrue($response->json('lead.activities.0.metadata.lost_reason_cleared'));
        $this->assertDatabaseHas('lead_activities', [
            'center_id' => $center->id,
            'lead_id' => $lead->id,
            'actor_user_id' => $admin->id,
            'type' => LeadActivity::TYPE_STATUS_CHANGED,
        ]);
    }

    public function test_clearing_a_scheduled_follow_up_records_the_cancellation(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $followUpAt = now()->addDay()->startOfMinute();
        $lead = Lead::factory()->create([
            'center_id' => $center->id,
            'status' => Lead::STATUS_CONTACTED,
            'next_follow_up_at' => $followUpAt,
        ]);

        $this->patchJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}"), [
            'next_follow_up_at' => null,
        ])->assertOk();

        $this->assertNull($lead->fresh()->next_follow_up_at);
        $this->assertDatabaseHas('lead_activities', [
            'center_id' => $center->id,
            'lead_id' => $lead->id,
            'actor_user_id' => $admin->id,
            'type' => LeadActivity::TYPE_FOLLOW_UP_CANCELLED,
            'metadata->from' => $followUpAt->toIso8601String(),
        ]);
    }

    public function test_activity_timeline_is_bounded_to_the_latest_fifty_entries(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $lead = Lead::factory()->create(['center_id' => $center->id]);
        $tiedTimestamp = now();

        foreach (range(1, 55) as $number) {
            LeadActivity::query()->create([
                'center_id' => $center->id,
                'lead_id' => $lead->id,
                'actor_user_id' => $admin->id,
                'type' => LeadActivity::TYPE_NOTE,
                'body' => "Timeline note {$number}",
                'created_at' => $tiedTimestamp,
            ]);
        }

        $response = $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}"))
            ->assertOk()
            ->assertJsonCount(50, 'lead.activities')
            ->assertJsonPath('lead.activities_has_more', true);

        $this->assertSame('Timeline note 55', $response->json('lead.activities.0.body'));
    }

    public function test_older_activity_pages_use_stable_created_at_and_id_ordering(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $lead = Lead::factory()->create(['center_id' => $center->id]);
        $tiedTimestamp = now()->startOfSecond();
        $expectedIds = [];

        foreach (range(1, 95) as $number) {
            $activity = LeadActivity::query()->create([
                'center_id' => $center->id,
                'lead_id' => $lead->id,
                'actor_user_id' => $admin->id,
                'type' => LeadActivity::TYPE_NOTE,
                'body' => "Paged timeline note {$number}",
                'created_at' => $tiedTimestamp,
            ]);
            $expectedIds[] = $activity->id;
        }

        $detail = $this->getJson($this->asUser($admin, "/api/centers/{$center->slug}/admin/leads/{$lead->id}"))
            ->assertOk()
            ->assertJsonCount(50, 'lead.activities')
            ->assertJsonPath('lead.activities_has_more', true);

        $firstPage = $detail->json('lead.activities');
        $cursor = $firstPage[array_key_last($firstPage)];
        $query = http_build_query([
            'before_created_at' => $cursor['created_at'],
            'before_id' => $cursor['id'],
        ]);

        $secondPage = $this->getJson($this->asUser(
            $admin,
            "/api/centers/{$center->slug}/admin/leads/{$lead->id}/activities/older?{$query}"
        ))
            ->assertOk()
            ->assertJsonCount(30, 'data')
            ->assertJsonPath('has_more', true);

        $lastOnSecondPage = $secondPage->json('data')[array_key_last($secondPage->json('data'))];
        $thirdPageQuery = http_build_query([
            'before_created_at' => $lastOnSecondPage['created_at'],
            'before_id' => $lastOnSecondPage['id'],
        ]);
        $thirdPage = $this->getJson($this->asUser(
            $admin,
            "/api/centers/{$center->slug}/admin/leads/{$lead->id}/activities/older?{$thirdPageQuery}"
        ))
            ->assertOk()
            ->assertJsonCount(15, 'data')
            ->assertJsonPath('has_more', false);

        $firstPageIds = array_column($firstPage, 'id');
        $secondPageIds = array_column($secondPage->json('data'), 'id');
        $thirdPageIds = array_column($thirdPage->json('data'), 'id');
        $this->assertSame(array_reverse(array_slice($expectedIds, 45)), $firstPageIds);
        $this->assertSame(array_reverse(array_slice($expectedIds, 15, 30)), $secondPageIds);
        $this->assertSame(array_reverse(array_slice($expectedIds, 0, 15)), $thirdPageIds);
        $this->assertCount(95, array_unique(array_merge($firstPageIds, $secondPageIds, $thirdPageIds)));
    }

    public function test_older_activity_endpoint_cannot_access_a_lead_from_another_center(): void
    {
        [$centerA, $adminA] = $this->createCenterWithRole('center_admin');
        $centerB = Center::factory()->create();
        $leadB = Lead::factory()->create(['center_id' => $centerB->id]);

        $this->getJson($this->asUser(
            $adminA,
            "/api/centers/{$centerA->slug}/admin/leads/{$leadB->id}/activities/older?before_created_at=".urlencode(now()->toIso8601String()).'&before_id=1'
        ))->assertNotFound();
    }

    public function test_audit_foreign_keys_restrict_lead_membership_and_center_deletion(): void
    {
        [$center, $admin] = $this->createCenterWithRole('center_admin');
        $lead = Lead::factory()->create(['center_id' => $center->id]);
        LeadActivity::query()->create([
            'center_id' => $center->id,
            'lead_id' => $lead->id,
            'actor_user_id' => $admin->id,
            'type' => LeadActivity::TYPE_NOTE,
            'body' => 'Retained audit record',
        ]);

        try {
            $lead->delete();
            self::fail('A lead with audit history must not be deletable.');
        } catch (QueryException) {
            $this->assertModelExists($lead);
        }

        try {
            DB::table('center_user')->where('center_id', $center->id)->where('user_id', $admin->id)->delete();
            self::fail('A center membership referenced by the audit actor must not be deletable.');
        } catch (QueryException) {
            $this->assertDatabaseHas('center_user', ['center_id' => $center->id, 'user_id' => $admin->id]);
        }

        try {
            $center->delete();
            self::fail('A center with retained leads and audit history must not be deletable.');
        } catch (QueryException) {
            $this->assertModelExists($center);
        }
    }

    public function test_public_lead_submission_remains_unaffected_and_does_not_expose_internal_notes(): void
    {
        $center = Center::factory()->create();
        $course = $this->createCourse($center, [
            'slug' => 'public-course',
            'status' => 'published',
            'published_at' => now(),
        ]);

        $response = $this->postJson("/api/public/centers/{$center->slug}/courses/{$course->slug}/leads", [
            'name' => 'Public Visitor',
            'phone' => '+212644444444',
            'email' => 'visitor@example.com',
            'message' => 'Hello!',
            'privacy_notice_accepted' => true,
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.status', Lead::STATUS_NEW)
            ->assertJsonMissingPath('data.activities');

        $this->assertDatabaseHas('leads', [
            'center_id' => $center->id,
            'course_id' => $course->id,
            'name' => 'Public Visitor',
        ]);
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
    private function createCourse(Center $center, array $attributes = []): Course
    {
        $language = $center->languages()->first() ?? Language::factory()->for($center)->create();
        $level = $center->levels()->first() ?? Level::factory()->for($center)->create();

        return Course::factory()->create(array_merge([
            'center_id' => $center->id,
            'language_id' => $language->id,
            'level_id' => $level->id,
            'source_locale' => $center->default_locale,
            'title' => 'Course Title',
            'slug' => 'course-title-'.uniqid(),
            'status' => 'draft',
        ], $attributes));
    }

    private function asUser(User $user, string $url): string
    {
        $token = auth('api')->login($user);
        $this->withHeader('Authorization', "Bearer {$token}");

        return $url;
    }
}
