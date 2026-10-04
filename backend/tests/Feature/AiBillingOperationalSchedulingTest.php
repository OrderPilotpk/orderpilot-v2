<?php

namespace Tests\Feature;

use App\Models\AiProviderCall;
use App\Models\AiSpendReservation;
use App\Models\Business;
use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessAiBillingStatement;
use App\Models\FxRateSnapshot;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class AiBillingOperationalSchedulingTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_safe_internal_and_commercial_recovery_commands_are_scheduled_with_mutexes(): void
    {
        $events = collect(app(Schedule::class)->events());
        $scheduled = [
            'ai:financialize-provider-calls',
            'ai:release-stale-reservations',
            'commercial:reconcile-order-billing',
            'commercial:generate-statements',
        ];

        foreach ($scheduled as $command) {
            $event = $events->first(fn ($event) => str_contains($event->command, $command));
            $this->assertNotNull($event, "Expected {$command} to be scheduled.");
            $this->assertTrue($event->withoutOverlapping);
            $this->assertTrue($event->onOneServer);
            $this->assertSame(config('app.timezone'), (string) $event->timezone);
        }

        $statementEvent = $events->first(fn ($event) => str_contains($event->command, 'commercial:generate-statements'));
        $this->assertStringNotContainsString('--finalize', $statementEvent->command);
        $this->assertSame('15 0 * * *', $statementEvent->expression);
        $this->assertSame(1, $events->filter(fn ($event) => str_contains($event->command, 'commercial:generate-statements'))->count());
        $this->assertNull($events->first(fn ($event) => str_contains($event->command, 'ai:generate-billing-statements')), 'Legacy AI customer statement generation must remain unscheduled.');
        foreach (['fx:record-rate', 'ai:sync-pricing-catalog', 'ai:pricing-readiness', 'ai:list-incomplete-provider-calls', 'ai:billing-readiness'] as $manual) {
            $this->assertNull($events->first(fn ($event) => str_contains($event->command, $manual)), "{$manual} must remain unscheduled.");
        }
    }

    public function test_financialization_command_is_idempotent_and_skips_incomplete_attempts(): void
    {
        $business = $this->business();
        BusinessAiBillingSetting::create(['business_id' => $business->id, 'billing_type' => 'postpaid']);
        FxRateSnapshot::create(['base_currency' => 'USD', 'quote_currency' => 'PKR', 'rate' => '280.000000000000', 'effective_from' => now()->subMinute()]);
        $eligible = AiProviderCall::create([
            'business_id' => $business->id, 'provider' => 'gemini', 'provider_mode' => 'managed', 'call_type' => 'generate_content',
            'requested_model' => 'gemini-test', 'status' => 'success', 'metering_state' => 'finalized', 'cost_status' => 'calculated',
            'provider_cost_usd' => '1.000000000000', 'financial_status' => 'pending', 'managed_fee_mode_snapshot' => 'global',
            'managed_fee_percent_snapshot' => '10.000', 'started_at' => now(),
        ]);
        $incomplete = AiProviderCall::create([
            'business_id' => $business->id, 'provider' => 'gemini', 'provider_mode' => 'managed', 'call_type' => 'generate_content',
            'requested_model' => 'gemini-test', 'status' => 'prepared', 'metering_state' => 'incomplete', 'failure_stage' => 'finalize_failed',
            'cost_status' => 'calculated', 'provider_cost_usd' => '1.000000000000', 'financial_status' => 'pending', 'started_at' => now(),
        ]);

        $this->assertSame(0, Artisan::call('ai:financialize-provider-calls'));
        $first = $eligible->refresh()->only(['financial_status', 'billable_ai_total_pkr', 'financialized_at']);
        $this->assertSame('calculated', $first['financial_status']);
        $this->assertSame('pending', $incomplete->refresh()->financial_status);
        $this->assertSame(0, Artisan::call('ai:financialize-provider-calls'));
        $this->assertSame($first, $eligible->refresh()->only(['financial_status', 'billable_ai_total_pkr', 'financialized_at']));
    }

    public function test_stale_cleanup_is_idempotent_and_preserves_incomplete_attempt_reservations(): void
    {
        $business = $this->business();
        $expired = AiSpendReservation::create(['business_id' => $business->id, 'provider' => 'gemini', 'provider_mode' => 'managed', 'billing_type' => 'postpaid', 'reserved_amount_pkr' => '1.000000000000', 'expires_at' => now()->subMinute()]);
        $protected = AiSpendReservation::create(['business_id' => $business->id, 'provider' => 'gemini', 'provider_mode' => 'managed', 'billing_type' => 'postpaid', 'reserved_amount_pkr' => '1.000000000000', 'expires_at' => now()->subMinute()]);
        AiProviderCall::create(['business_id' => $business->id, 'spend_reservation_id' => $protected->id, 'provider' => 'gemini', 'provider_mode' => 'managed', 'call_type' => 'generate_content', 'requested_model' => 'gemini-test', 'status' => 'prepared', 'metering_state' => 'incomplete', 'failure_stage' => 'finalize_failed', 'started_at' => now()]);

        $this->assertSame(0, Artisan::call('ai:release-stale-reservations'));
        $this->assertSame(AiSpendReservation::STATUS_EXPIRED, $expired->refresh()->status);
        $this->assertSame(AiSpendReservation::STATUS_ACTIVE, $protected->refresh()->status);
        $this->assertSame(0, Artisan::call('ai:release-stale-reservations'));
        $this->assertSame(AiSpendReservation::STATUS_ACTIVE, $protected->refresh()->status);
    }

    public function test_draft_statement_generation_is_idempotent_and_never_finalizes_without_option(): void
    {
        $business = $this->business();
        BusinessAiBillingSetting::create(['business_id' => $business->id, 'billing_type' => 'postpaid']);

        $this->assertSame(0, Artisan::call('ai:generate-billing-statements'));
        $this->assertSame(0, Artisan::call('ai:generate-billing-statements'));

        $this->assertSame(1, BusinessAiBillingStatement::query()->where('business_id', $business->id)->count());
        $this->assertSame(BusinessAiBillingStatement::STATUS_DRAFT, BusinessAiBillingStatement::query()->where('business_id', $business->id)->value('statement_status'));
    }

    private function business(): Business
    {
        return Business::create(['name' => 'Scheduled Billing '.uniqid(), 'slug' => 'scheduled-billing-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567']);
    }
}
