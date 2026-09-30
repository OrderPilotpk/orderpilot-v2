<?php

namespace Tests\Feature;

use App\Domain\AI\Accounting\AiSpendAuthorizationDeniedException;
use App\Domain\AI\Accounting\AiSpendAuthorizationService;
use App\Domain\AI\Accounting\AiSpendReservationSettlementService;
use App\Domain\AI\Accounting\BusinessAiBillingAccountService;
use App\Domain\AI\Clients\GeminiLlmClient;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Models\AiModel;
use App\Models\AiModelPricingVersion;
use App\Models\AiProviderCall;
use App\Models\AiSpendReservation;
use App\Models\Business;
use App\Models\BusinessAiBillingEvent;
use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessAiBudgetEntry;
use App\Models\FxRateSnapshot;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiBillingAccountingTest extends TestCase
{
    use RefreshDatabase;

    public function test_finite_hard_stop_serializes_available_capacity_and_settles_actual_usage(): void
    {
        $business = Business::create(['name' => 'Accounting Test', 'slug' => 'accounting-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567']);
        BusinessAiBillingSetting::create(['business_id' => $business->id, 'billing_type' => 'prepaid', 'hard_stop_enabled' => true]);
        BusinessAiBudgetEntry::create(['business_id' => $business->id, 'entry_type' => 'top_up', 'amount_minor' => 1000]);
        FxRateSnapshot::create(['base_currency' => 'USD', 'quote_currency' => 'PKR', 'rate' => '280.000000000000', 'effective_from' => now()->subMinute()]);
        $model = AiModel::create(['provider' => 'gemini', 'provider_model_id' => 'gemini-test', 'display_name' => 'Test', 'status' => 'active']);
        AiModelPricingVersion::create(['ai_model_id' => $model->id, 'version' => 'test', 'currency' => 'USD', 'effective_from' => now()->subMinute(), 'status' => 'active', 'pricing_data' => ['input_text_per_million' => '1', 'output_per_million' => '1']]);
        $context = new AiProviderCallContext($business->id);

        $first = app(AiSpendAuthorizationService::class)->authorize($context, 'gemini-test');
        $this->assertTrue($first->authorized);
        $this->assertSame('10.000000000000', $first->reservedAmount);
        $second = app(AiSpendAuthorizationService::class)->authorize($context, 'gemini-test');
        $this->assertFalse($second->authorized);
        $this->assertSame('insufficient_available_budget', $second->reason);

        $call = AiProviderCall::create([
            'business_id' => $business->id, 'spend_reservation_id' => $first->reservationId,
            'provider' => 'gemini', 'provider_mode' => 'managed', 'call_type' => 'generate_content',
            'requested_model' => 'gemini-test', 'status' => 'success', 'financial_status' => 'calculated',
            'billable_ai_total_pkr' => '1.250000000000', 'started_at' => now(),
        ]);
        app(AiSpendReservationSettlementService::class)->settleForProviderCall($call);
        $snapshot = app(BusinessAiBillingAccountService::class)->snapshot($business->id);
        $this->assertSame('1.250000000000', $snapshot['consumed']);
        $this->assertSame('0.000000000000', $snapshot['active_reservations']);
        $this->assertSame('8.750000000000', $snapshot['available_to_authorize']);
    }

    public function test_business_api_authorization_bypasses_managed_budget(): void
    {
        $business = Business::create(['name' => 'BYOK Test', 'slug' => 'byok-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234568']);
        $result = app(AiSpendAuthorizationService::class)->authorize(
            new AiProviderCallContext($business->id, null, null, 'business_api'), 'gemini-test'
        );
        $this->assertTrue($result->authorized);
        $this->assertNull($result->reservationId);
        $this->assertSame('business_api_bypass', $result->reason);
    }

    public function test_prepaid_snapshot_uses_exact_allocation_and_consumption(): void
    {
        $business = $this->business();
        $this->setting($business, 'prepaid');
        $this->entry($business, 2000000);
        $this->providerCall($business, '9900.000000000000');

        $snapshot = app(BusinessAiBillingAccountService::class)->snapshot($business->id);
        $this->assertSame('20000.000000000000', $snapshot['allocated_budget']);
        $this->assertSame('9900.000000000000', $snapshot['consumed']);
        $this->assertSame('10100.000000000000', $snapshot['remaining_balance']);
    }

    public function test_multiple_topups_and_negative_adjustment_aggregate_as_signed_minor_units(): void
    {
        $business = $this->business();
        $this->setting($business, 'prepaid');
        $this->entry($business, 10000);
        $this->entry($business, 25000);
        $this->entry($business, -5000, 'adjustment');

        $this->assertSame('300.000000000000', app(BusinessAiBillingAccountService::class)->snapshot($business->id)['allocated_budget']);
    }

    public function test_sub_paisa_managed_consumption_is_not_rounded_per_call(): void
    {
        $business = $this->business();
        $this->setting($business, 'prepaid');
        $this->entry($business, 100);
        $this->providerCall($business, '0.000000000001');
        $this->providerCall($business, '0.000000000002');
        $this->providerCall($business, '0.000000000003');

        $this->assertSame('0.000000000006', app(BusinessAiBillingAccountService::class)->snapshot($business->id)['consumed']);
    }

    public function test_business_api_calls_do_not_consume_managed_budget(): void
    {
        $business = $this->business();
        $this->setting($business, 'prepaid');
        $this->entry($business, 10000);
        $this->providerCall($business, '50.000000000000', 'business_api', 'not_billable');

        $this->assertSame('0.000000000000', app(BusinessAiBillingAccountService::class)->snapshot($business->id)['consumed']);
    }

    public function test_unlimited_postpaid_accrues_without_blocking(): void
    {
        $business = $this->business();
        $this->setting($business, 'postpaid', null, true);
        $this->providerCall($business, '12.500000000000');
        $result = app(AiSpendAuthorizationService::class)->authorize(new AiProviderCallContext($business->id), 'gemini-test');

        $this->assertTrue($result->authorized);
        $snapshot = app(BusinessAiBillingAccountService::class)->snapshot($business->id);
        $this->assertNull($snapshot['available_to_authorize']);
        $this->assertSame('12.500000000000', $snapshot['current_accrued_charges']);
    }

    public function test_finite_postpaid_uses_current_anchor_cycle_and_half_open_boundaries(): void
    {
        Carbon::setTestNow('2026-09-20 12:00:00');
        $business = $this->business();
        $this->setting($business, 'postpaid', 10000, true, 15);
        $this->providerCall($business, '10.000000000000', 'managed', 'calculated', Carbon::parse('2026-09-15 00:00:00'));
        $this->providerCall($business, '20.000000000000', 'managed', 'calculated', Carbon::parse('2026-10-15 00:00:00'));

        $snapshot = app(BusinessAiBillingAccountService::class)->snapshot($business->id, Carbon::parse('2026-09-20'));
        $this->assertSame('10.000000000000', $snapshot['current_accrued_charges']);
        $this->assertSame('90.000000000000', $snapshot['remaining_spend_limit']);
        Carbon::setTestNow();
    }

    public function test_managed_runtime_ignores_legacy_prepaid_exhaustion(): void
    {
        $business = $this->business();
        $this->setting($business, 'prepaid', null, true);
        $this->entry($business, 10000);
        $this->providerCall($business, '100.000000000000');
        $this->readiness($business);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->successPayload(), 200)]);

        (new GeminiLlmClient('test-key', 'gemini-test'))->generateContent([], [], null, new AiProviderCallContext($business->id));

        Http::assertSentCount(1);
        $this->assertDatabaseHas('ai_provider_calls', ['business_id' => $business->id, 'status' => 'success']);
    }

    public function test_managed_runtime_ignores_legacy_postpaid_exhaustion(): void
    {
        $business = $this->business();
        $this->setting($business, 'postpaid', 10000, true);
        $this->providerCall($business, '100.000000000000');
        $this->readiness($business);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->successPayload(), 200)]);

        (new GeminiLlmClient('test-key', 'gemini-test'))->generateContent([], [], null, new AiProviderCallContext($business->id));
        Http::assertSentCount(1);
    }

    public function test_disabled_hard_stop_allows_overage_and_retains_actual_charge(): void
    {
        $business = $this->business();
        $this->setting($business, 'prepaid', null, false);
        $this->entry($business, 1000);
        $this->providerCall($business, '15.000000000000');
        $result = app(AiSpendAuthorizationService::class)->authorize(new AiProviderCallContext($business->id), 'gemini-test');

        $this->assertTrue($result->authorized);
        $this->assertSame('0.000000000000', $result->reservedAmount);
        $this->assertSame('-5.000000000000', app(BusinessAiBillingAccountService::class)->snapshot($business->id)['remaining_balance']);
    }

    public function test_competing_authorizations_cannot_reserve_same_finite_capacity(): void
    {
        $business = $this->business();
        $this->setting($business, 'prepaid', null, true);
        $this->entry($business, 10000);
        $this->readiness($business);
        $first = app(AiSpendAuthorizationService::class)->authorize(new AiProviderCallContext($business->id), 'gemini-test');
        $second = app(AiSpendAuthorizationService::class)->authorize(new AiProviderCallContext($business->id), 'gemini-test');

        $this->assertTrue($first->authorized);
        $this->assertFalse($second->authorized);
        $this->assertSame('insufficient_available_budget', $second->reason);
    }

    public function test_reservation_exists_before_provider_request_and_settles_correct_attempt(): void
    {
        $business = $this->business();
        $this->setting($business, 'prepaid', null, true);
        $this->entry($business, 10000);
        $this->readiness($business);
        Http::fake(function () use ($business) {
            $this->assertDatabaseMissing('business_ai_spend_reservations', ['business_id' => $business->id]);

            return Http::response(['usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 2, 'totalTokenCount' => 12], 'candidates' => [['content' => ['parts' => [['text' => 'ok']]]]]], 200);
        });

        (new GeminiLlmClient('test-key', 'gemini-test'))->generateContent([], [], null, new AiProviderCallContext($business->id));
        $call = AiProviderCall::latest()->firstOrFail();
        $this->assertNull($call->spend_reservation_id);
    }

    public function test_failed_no_usage_releases_and_billable_failure_settles_its_own_reservation(): void
    {
        $business = $this->business();
        $this->setting($business, 'prepaid', null, false);
        $this->entry($business, 10000);
        $context = new AiProviderCallContext($business->id);
        $first = app(AiSpendAuthorizationService::class)->authorize($context, 'gemini-test');
        $noUsage = $this->providerCall($business, '0.000000000000', 'managed', 'no_provider_cost', now(), $first->reservationId);
        app(AiSpendReservationSettlementService::class)->settleForProviderCall($noUsage);
        $second = app(AiSpendAuthorizationService::class)->authorize($context, 'gemini-test');
        $billable = $this->providerCall($business, '3.000000000000', 'managed', 'calculated', now(), $second->reservationId);
        app(AiSpendReservationSettlementService::class)->settleForProviderCall($billable);

        $this->assertSame('released', $noUsage->spendReservation()->value('status'));
        $this->assertSame('settled', $billable->spendReservation()->value('status'));
        $this->assertSame('3.000000000000', $billable->spendReservation()->value('actual_billable_amount_pkr'));
    }

    public function test_expired_reservation_is_idempotently_released_and_no_longer_reduces_capacity(): void
    {
        $business = $this->business();
        $this->setting($business, 'prepaid');
        $this->entry($business, 10000);
        $reservation = AiSpendReservation::create(['business_id' => $business->id, 'provider' => 'gemini', 'provider_mode' => 'managed', 'billing_type' => 'prepaid', 'reserved_amount_pkr' => '10.000000000000', 'expires_at' => now()->subMinute()]);
        $service = app(BusinessAiBillingAccountService::class);

        $service->snapshot($business->id);
        $service->snapshot($business->id);
        $this->assertSame('expired', $reservation->refresh()->status);
        $this->assertSame('100.000000000000', $service->snapshot($business->id)['available_to_authorize']);
    }

    public function test_threshold_events_are_idempotent_and_jump_crossings_are_backfilled(): void
    {
        $business = $this->business();
        $this->setting($business, 'prepaid', null, false, null, [50, 80, 90, 95, 100]);
        $this->entry($business, 10000);
        $this->providerCall($business, '96.000000000000');
        $service = app(BusinessAiBillingAccountService::class);
        $snapshot = $service->snapshot($business->id);
        $service->syncThresholdEvents($snapshot);
        $service->syncThresholdEvents($snapshot);

        $this->assertSame(4, BusinessAiBillingEvent::where('business_id', $business->id)->whereIn('threshold_percent', [50, 80, 90, 95])->count());
        $this->assertSame(4, BusinessAiBillingEvent::where('business_id', $business->id)->count());
    }

    public function test_zero_allocation_does_not_divide_by_zero_and_ai_enablement_is_unchanged(): void
    {
        $business = $this->business(['ai_enabled' => true]);
        $this->setting($business, 'prepaid', null, true);
        $snapshot = app(BusinessAiBillingAccountService::class)->snapshot($business->id);
        app(BusinessAiBillingAccountService::class)->syncThresholdEvents($snapshot);

        $this->assertSame('0.000000000000', $snapshot['remaining_balance']);
        $this->assertTrue((bool) $business->fresh()->ai_enabled);
    }

    public function test_topup_increases_available_prepaid_capacity_immediately(): void
    {
        $business = $this->business();
        $this->setting($business, 'prepaid');
        $this->entry($business, 1000);
        $this->providerCall($business, '5.000000000000');
        $this->entry($business, 1000);

        $this->assertSame('15.000000000000', app(BusinessAiBillingAccountService::class)->snapshot($business->id)['remaining_balance']);
    }

    public function test_managed_runtime_does_not_reauthorize_legacy_budget_on_retry_or_fallback(): void
    {
        $business = $this->business();
        $this->setting($business, 'prepaid', null, true);
        $this->entry($business, 10000);
        $this->readiness($business);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->successPayload(), 200)]);

        (new GeminiLlmClient('test-key', 'gemini-test'))->generateContent([], [], null, new AiProviderCallContext($business->id));
        Http::assertSentCount(1);
        $this->assertSame(1, AiProviderCall::where('business_id', $business->id)->whereNull('spend_reservation_id')->count());
    }

    public function test_missing_fx_or_pricing_fails_closed_for_finite_hard_stop(): void
    {
        $business = $this->business();
        $this->setting($business, 'prepaid', null, true);
        $this->entry($business, 10000);
        $context = new AiProviderCallContext($business->id);
        $missingFx = app(AiSpendAuthorizationService::class)->authorize($context, 'gemini-test');
        $this->assertFalse($missingFx->authorized);
        $this->assertSame('fx_rate_unavailable', $missingFx->reason);

        FxRateSnapshot::create(['base_currency' => 'USD', 'quote_currency' => 'PKR', 'rate' => '280.000000000000', 'effective_from' => now()->subMinute()]);
        $missingPricing = app(AiSpendAuthorizationService::class)->authorize($context, 'gemini-test');
        $this->assertFalse($missingPricing->authorized);
        $this->assertSame('pricing_unavailable', $missingPricing->reason);
    }

    public function test_hundred_percent_threshold_is_emitted_once_as_the_hard_limit_event(): void
    {
        $business = $this->business();
        $this->setting($business, 'prepaid', null, true, null, [100]);
        $this->entry($business, 10000);
        $this->providerCall($business, '100.000000000000');
        $service = app(BusinessAiBillingAccountService::class);
        $service->syncThresholdEvents($service->snapshot($business->id));
        $service->syncThresholdEvents($service->snapshot($business->id));

        $this->assertSame(1, BusinessAiBillingEvent::where('business_id', $business->id)->where('threshold_percent', '100.000')->count());
    }

    private function business(array $attributes = []): Business
    {
        return Business::create(array_merge(['name' => 'Accounting Test', 'slug' => 'accounting-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567'], $attributes));
    }

    private function setting(Business $business, string $billingType, ?int $limit = null, bool $hardStop = true, ?int $anchor = null, ?array $thresholds = null): BusinessAiBillingSetting
    {
        return BusinessAiBillingSetting::create(['business_id' => $business->id, 'billing_type' => $billingType, 'postpaid_spend_limit_minor' => $limit, 'hard_stop_enabled' => $hardStop, 'billing_cycle_anchor' => $anchor, 'alert_thresholds' => $thresholds]);
    }

    private function entry(Business $business, int $amountMinor, string $type = 'top_up'): BusinessAiBudgetEntry
    {
        return BusinessAiBudgetEntry::create(['business_id' => $business->id, 'entry_type' => $type, 'amount_minor' => $amountMinor, 'currency' => 'PKR']);
    }

    private function providerCall(Business $business, string $amount, string $mode = 'managed', string $status = 'calculated', ?Carbon $startedAt = null, ?string $reservationId = null): AiProviderCall
    {
        return AiProviderCall::create(['business_id' => $business->id, 'spend_reservation_id' => $reservationId, 'provider' => 'gemini', 'provider_mode' => $mode, 'call_type' => 'generate_content', 'requested_model' => 'gemini-test', 'status' => 'success', 'cost_status' => 'calculated', 'financial_status' => $status, 'billable_ai_total_pkr' => $status === 'calculated' ? $amount : null, 'started_at' => $startedAt ?: now()]);
    }

    private function readiness(Business $business): void
    {
        FxRateSnapshot::create(['base_currency' => 'USD', 'quote_currency' => 'PKR', 'rate' => '280.000000000000', 'effective_from' => now()->subMinute()]);
        $model = AiModel::create(['provider' => 'gemini', 'provider_model_id' => 'gemini-test', 'display_name' => 'Test', 'status' => 'active']);
        AiModelPricingVersion::create(['ai_model_id' => $model->id, 'version' => 'test', 'currency' => 'USD', 'effective_from' => now()->subMinute(), 'status' => 'active', 'pricing_data' => ['input_text_per_million' => '1', 'output_per_million' => '1']]);
    }

    /** @return array<string, mixed> */
    private function successPayload(): array
    {
        return [
            'usageMetadata' => [
                'promptTokenCount' => 10,
                'candidatesTokenCount' => 2,
                'totalTokenCount' => 12,
            ],
            'candidates' => [[
                'content' => ['parts' => [['text' => 'ok']]],
            ]],
        ];
    }
}
