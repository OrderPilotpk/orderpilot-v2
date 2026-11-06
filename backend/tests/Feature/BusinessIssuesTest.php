<?php

namespace Tests\Feature;

use App\Domain\Agent\BusinessIncidentService;
use App\Mail\BotAlertMail;
use App\Models\Business;
use App\Models\BusinessIncident;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** The platform owner sees which restaurant has which problem, and is emailed straight away. */
class BusinessIssuesTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['alerts.enabled' => true, 'alerts.emails' => 'owner@example.com']);
        $this->business = Business::create(['name' => 'Kebab House', 'slug' => 'kebab-house', 'type' => 'restaurant', 'is_active' => true]);
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    public function test_a_problem_is_recorded_once_counted_up_and_emailed_once_per_hour(): void
    {
        Mail::fake();
        $service = app(BusinessIncidentService::class);

        $service->record((string) $this->business->id, BusinessIncidentService::KIND_AI_ERROR, 'Bedrock API request failed: AccessDenied');
        $service->record((string) $this->business->id, BusinessIncidentService::KIND_AI_ERROR, 'Bedrock API request failed: AccessDenied');

        $this->assertSame(1, BusinessIncident::count());
        $this->assertSame(2, BusinessIncident::first()->occurrences);
        Mail::assertSent(BotAlertMail::class, 1);

        $this->travel(2)->hours();
        $service->record((string) $this->business->id, BusinessIncidentService::KIND_AI_ERROR, 'Bedrock API request failed: AccessDenied');
        Mail::assertSent(BotAlertMail::class, 2);
    }

    public function test_a_successful_bot_answer_closes_the_bot_errors_of_that_restaurant_only(): void
    {
        $other = Business::create(['name' => 'Other', 'slug' => 'other-biz', 'type' => 'restaurant', 'is_active' => true]);
        $service = app(BusinessIncidentService::class);
        $service->record((string) $this->business->id, BusinessIncidentService::KIND_AI_ERROR, 'x');
        $service->record((string) $other->id, BusinessIncidentService::KIND_AI_ERROR, 'x');

        $service->resolve((string) $this->business->id, BusinessIncidentService::BOT_KINDS);

        $this->assertNotNull(BusinessIncident::where('business_id', $this->business->id)->first()->resolved_at);
        $this->assertNull(BusinessIncident::where('business_id', $other->id)->first()->resolved_at);
    }

    public function test_the_superadmin_sees_open_issues_with_the_restaurant_and_the_technical_detail(): void
    {
        Mail::fake();
        app(BusinessIncidentService::class)->record((string) $this->business->id, BusinessIncidentService::KIND_AI_ERROR, 'Bedrock API request failed: AccessDenied');

        $data = $this->actingAs($this->admin)->getJson('/api/v1/superadmin/business-issues')->assertOk()->json('data');

        $this->assertSame(1, $data['open_count']);
        $this->assertSame(1, $data['businesses_affected']);
        $this->assertSame('Kebab House', $data['open'][0]['business_name']);
        $this->assertStringContainsString('AccessDenied', $data['open'][0]['technical_detail']);

        $this->actingAs($this->admin)->getJson('/api/v1/superadmin/notifications')->assertOk()->assertJsonPath('data.open_issues', 1);
    }

    public function test_the_superadmin_can_mark_an_issue_resolved_and_a_restaurant_owner_cannot_see_any_of_it(): void
    {
        Mail::fake();
        $incident = app(BusinessIncidentService::class)->record((string) $this->business->id, BusinessIncidentService::KIND_AI_ERROR, 'x');

        $owner = User::factory()->create(['is_superadmin' => false]);
        $this->actingAs($owner)->getJson('/api/v1/superadmin/business-issues')->assertForbidden();

        $this->actingAs($this->admin)->postJson("/api/v1/superadmin/business-issues/{$incident->id}/resolve")->assertOk();
        $this->assertNotNull($incident->fresh()->resolved_at);
        $this->assertSame('admin', $incident->fresh()->resolved_by);
    }
}
