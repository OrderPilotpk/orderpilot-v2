<?php

namespace Tests\Feature;

use App\Domain\AI\Statements\BillingStatementException;
use App\Domain\AI\Statements\BusinessAiBillingStatementService;
use App\Domain\AI\Statements\BusinessAiStatementCollectionService;
use App\Models\AiProviderCall;
use App\Models\AiSpendReservation;
use App\Models\Business;
use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessAiBillingStatement;
use App\Models\BusinessAiBudgetEntry;
use App\Models\BusinessAiStatementCollection;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class AiBillingStatementsTest extends TestCase
{
    use RefreshDatabase;

    public function test_postpaid_statement_aggregates_managed_calls_and_excludes_period_end_and_byok(): void
    {
        $business = $this->business();
        $this->setting($business, 'postpaid', 100000, 1);
        $start = Carbon::parse('2026-08-01');
        $end = Carbon::parse('2026-09-01');
        $this->providerCall($business, '1.100000000000', '2.200000000000', '3.300000000000', $start->copy()->addDays(2));
        $this->providerCall($business, '2.000000000000', '0.500000000000', '2.500000000000', $end->copy());
        $this->providerCall($business, '99.000000000000', '0.000000000000', '0.000000000000', $start->copy()->addDays(3), 'business_api', 'not_billable');

        $statement = app(BusinessAiBillingStatementService::class)->generateDraft($business->id, $start, $end);
        $this->assertSame('1.100000000000', $statement->provider_cost_pkr);
        $this->assertSame('2.200000000000', $statement->managed_service_fee_pkr);
        $this->assertSame('3.300000000000', $statement->billable_ai_total_pkr);
        $this->assertSame(1, $statement->usage_summary['provider_calls']);
        $this->assertSame('postpaid_statement', $statement->statement_type);
    }

    public function test_prepaid_summary_is_not_a_receivable(): void
    {
        $business = $this->business();
        $this->setting($business, 'prepaid');
        $this->providerCall($business, '10.000000000000', '2.000000000000', '12.000000000000', Carbon::parse('2026-08-10'));
        $service = app(BusinessAiBillingStatementService::class);
        $statement = $service->generateDraft($business->id, Carbon::parse('2026-08-01'), Carbon::parse('2026-09-01'));
        $finalized = $service->finalize($statement);

        $this->assertSame('prepaid_summary', $finalized->statement_type);
        $this->assertSame(BusinessAiBillingStatement::COLLECTION_NOT_APPLICABLE, $finalized->collection_status);
        $this->assertSame(0, $finalized->outstanding_amount_minor);
    }

    public function test_high_precision_totals_sum_before_half_up_rounding(): void
    {
        $business = $this->business();
        $this->setting($business, 'postpaid', 100000, 1);
        $start = Carbon::parse('2026-08-01');
        $end = Carbon::parse('2026-09-01');
        foreach (['0.004900000000', '0.004900000000', '0.004900000000'] as $amount) {
            $this->providerCall($business, '0.004000000000', '0.000900000000', $amount, $start->copy()->addDays(1));
        }
        $statement = app(BusinessAiBillingStatementService::class)->finalize(app(BusinessAiBillingStatementService::class)->generateDraft($business->id, $start, $end));

        $this->assertSame('0.014700000000', $statement->billable_ai_total_pkr);
        $this->assertSame(1, $statement->outstanding_amount_minor);
    }

    public function test_failed_billable_usage_is_included_but_failed_no_usage_is_not_faked(): void
    {
        $business = $this->business();
        $this->setting($business, 'postpaid', 100000, 1);
        $start = Carbon::parse('2026-08-01');
        $billable = $this->providerCall($business, '1.000000000000', '0.100000000000', '1.100000000000', $start->copy()->addDay());
        $billable->forceFill(['status' => AiProviderCall::STATUS_FAILED])->save();
        $failed = $this->providerCall($business, '0.000000000000', '0.000000000000', '0.000000000000', $start->copy()->addDays(2));
        $failed->forceFill(['status' => AiProviderCall::STATUS_FAILED, 'financial_status' => 'no_provider_cost', 'cost_status' => 'unresolved', 'billable_ai_total_pkr' => null])->save();

        $statement = app(BusinessAiBillingStatementService::class)->generateDraft($business->id, $start, Carbon::parse('2026-09-01'));
        $this->assertSame('1.100000000000', $statement->billable_ai_total_pkr);
        $this->assertSame(1, $statement->usage_summary['failed_billable_calls']);
        $this->assertSame(1, $statement->usage_summary['failed_no_usage_calls']);
    }

    public function test_draft_regenerates_but_finalized_statement_is_immutable(): void
    {
        $business = $this->business();
        $this->setting($business, 'postpaid', 100000, 1);
        $start = Carbon::parse('2026-08-01');
        $end = Carbon::parse('2026-09-01');
        $service = app(BusinessAiBillingStatementService::class);
        $draft = $service->generateDraft($business->id, $start, $end);
        $this->providerCall($business, '1.000000000000', '0.000000000000', '1.000000000000', $start->copy()->addDay());
        $regenerated = $service->generateDraft($business->id, $start, $end);
        $this->assertSame('1.000000000000', $regenerated->billable_ai_total_pkr);
        $finalized = $service->finalize($regenerated);
        $this->providerCall($business, '5.000000000000', '0.000000000000', '5.000000000000', $start->copy()->addDays(2));
        $again = $service->generateDraft($business->id, $start, $end);

        $this->assertSame($finalized->id, $again->id);
        $this->assertSame('1.000000000000', $again->billable_ai_total_pkr);
        $this->assertSame(1, $service->reconciliation($finalized)['late_financialized_calls']);
    }

    public function test_unresolved_calls_block_finalization_but_drafts_are_available(): void
    {
        $business = $this->business();
        $this->setting($business, 'postpaid', 100000, 1);
        $start = Carbon::parse('2026-08-01');
        $end = Carbon::parse('2026-09-01');
        AiProviderCall::create(['business_id' => $business->id, 'provider' => 'gemini', 'provider_mode' => 'managed', 'call_type' => 'generate_content', 'status' => 'success', 'requested_model' => 'gemini-test', 'cost_status' => 'unresolved', 'financial_status' => 'pending', 'started_at' => $start->copy()->addDay()]);
        $service = app(BusinessAiBillingStatementService::class);
        $draft = $service->generateDraft($business->id, $start, $end);

        $this->assertSame(1, $draft->diagnostics['unresolved_calls_at_finalization']);
        $this->expectException(BillingStatementException::class);
        $service->finalize($draft);
    }

    public function test_active_reservation_linked_to_period_blocks_finalization(): void
    {
        $business = $this->business();
        $this->setting($business, 'postpaid', 100000, 1);
        $start = Carbon::parse('2026-08-01');
        $end = Carbon::parse('2026-09-01');
        $reservation = AiSpendReservation::create(['business_id' => $business->id, 'provider' => 'gemini', 'provider_mode' => 'managed', 'billing_type' => 'postpaid', 'reserved_amount_pkr' => '10.000000000000', 'expires_at' => now()->addDay()]);
        $this->providerCall($business, '1.000000000000', '0.000000000000', '1.000000000000', $start->copy()->addDay(), 'managed', 'calculated', $reservation->id);
        $service = app(BusinessAiBillingStatementService::class);
        $draft = $service->generateDraft($business->id, $start, $end);

        $this->expectException(BillingStatementException::class);
        $service->finalize($draft);
    }

    public function test_open_period_cannot_be_finalized_and_zero_due_postpaid_is_paid(): void
    {
        Carbon::setTestNow('2026-09-20');
        $business = $this->business();
        $this->setting($business, 'postpaid', 100000, 1);
        $service = app(BusinessAiBillingStatementService::class);
        $open = $service->generateDraft($business->id, Carbon::parse('2026-09-01'), Carbon::parse('2026-10-01'));
        try {
            $service->finalize($open);
            $this->fail('Expected open-period rejection.');
        } catch (BillingStatementException $exception) {
            $this->assertStringContainsString('closed', $exception->getMessage());
        }
        $closedBusiness = $this->business();
        $this->setting($closedBusiness, 'postpaid', 100000, 1);
        $zero = $service->finalize($service->generateDraft($closedBusiness->id, Carbon::parse('2026-08-01'), Carbon::parse('2026-09-01')));
        $this->assertSame(BusinessAiBillingStatement::COLLECTION_PAID, $zero->collection_status);
        Carbon::setTestNow();
    }

    public function test_collections_support_partial_full_reversal_and_reject_overpayment(): void
    {
        $statement = $this->finalizedPostpaid('100.000000000000');
        $service = app(BusinessAiStatementCollectionService::class);
        $partial = $service->recordCollection($statement->id, 4000, 'bank_transfer', 'REF-1');
        $this->assertSame(BusinessAiBillingStatement::COLLECTION_PARTIALLY_PAID, $partial->collection_status);
        $collectionId = $partial->collections()->first()->id;
        try {
            $service->recordCollection($statement->id, 7001, 'bank_transfer', 'REF-OVERPAY');
            $this->fail('Expected overpayment rejection.');
        } catch (BillingStatementException $exception) {
            $this->assertStringContainsString('exceed', $exception->getMessage());
        }
        $service->reverseCollection($collectionId, 'Bank correction');
        $this->assertSame(BusinessAiBillingStatement::COLLECTION_UNPAID, $statement->refresh()->collection_status);
    }

    public function test_full_payment_waiver_and_void_rules_are_auditable(): void
    {
        $statement = $this->finalizedPostpaid('100.000000000000');
        $collections = app(BusinessAiStatementCollectionService::class);
        $paid = $collections->recordCollection($statement->id, 10000, 'cash', 'FULL');
        $this->assertSame(BusinessAiBillingStatement::COLLECTION_PAID, $paid->collection_status);
        $this->expectException(BillingStatementException::class);
        $collections->waiveOutstanding($statement->id, 'Already paid');
    }

    public function test_waiver_and_void_without_collections_preserve_usage_history(): void
    {
        $statement = $this->finalizedPostpaid('100.000000000000');
        $collections = app(BusinessAiStatementCollectionService::class);
        $waived = $collections->waiveOutstanding($statement->id, 'Commercial waiver', 'super_admin', null);
        $this->assertSame(BusinessAiBillingStatement::COLLECTION_WAIVED, $waived->collection_status);
        $this->assertSame('100.000000000000', $waived->billable_ai_total_pkr);

        $other = $this->finalizedPostpaid('100.000000000000');
        $void = $collections->voidStatement($other->id, 'Duplicate period correction');
        $this->assertSame(BusinessAiBillingStatement::STATUS_VOID, $void->statement_status);
        $this->assertSame('Duplicate period correction', $void->void_reason);
    }

    public function test_prepaid_topups_are_not_statement_collections_and_command_is_idempotent(): void
    {
        $business = $this->business();
        $this->setting($business, 'prepaid');
        BusinessAiBudgetEntry::create(['business_id' => $business->id, 'entry_type' => 'top_up', 'amount_minor' => 10000]);
        $args = ['--business' => $business->id, '--period-start' => '2026-08-01', '--period-end' => '2026-09-01'];
        Artisan::call('ai:generate-billing-statements', $args);
        Artisan::call('ai:generate-billing-statements', $args);

        $this->assertSame(1, BusinessAiBillingStatement::where('business_id', $business->id)->count());
        $this->assertSame(0, BusinessAiStatementCollection::whereHas('statement', fn ($query) => $query->where('business_id', $business->id))->count());
    }

    public function test_statement_number_is_unique_and_duplicate_period_reuses_active_statement(): void
    {
        $business = $this->business();
        $this->setting($business, 'prepaid');
        $service = app(BusinessAiBillingStatementService::class);
        $first = $service->generateDraft($business->id, Carbon::parse('2026-08-01'), Carbon::parse('2026-09-01'));
        $second = $service->generateDraft($business->id, Carbon::parse('2026-08-01'), Carbon::parse('2026-09-01'));
        $other = $this->business();
        $this->setting($other, 'prepaid');
        $otherStatement = $service->generateDraft($other->id, Carbon::parse('2026-08-01'), Carbon::parse('2026-09-01'));

        $this->assertSame($first->id, $second->id);
        $this->assertNotSame($first->statement_number, $otherStatement->statement_number);
    }

    public function test_void_with_active_collection_is_rejected(): void
    {
        $statement = $this->finalizedPostpaid('100.000000000000');
        $collections = app(BusinessAiStatementCollectionService::class);
        $collections->recordCollection($statement->id, 1000, 'cash', 'REF-VOID-TEST');

        $this->expectException(BillingStatementException::class);
        $collections->voidStatement($statement->id, 'Cannot void collected statement');
    }

    private function business(): Business
    {
        return Business::create(['name' => 'Statement Test', 'slug' => 'statement-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567']);
    }

    private function setting(Business $business, string $type, ?int $limit = null, ?int $anchor = null): BusinessAiBillingSetting
    {
        return BusinessAiBillingSetting::create(['business_id' => $business->id, 'billing_type' => $type, 'postpaid_spend_limit_minor' => $limit, 'billing_cycle_anchor' => $anchor]);
    }

    private function providerCall(Business $business, string $provider, string $fee, string $total, Carbon $startedAt, string $mode = 'managed', string $financialStatus = 'calculated', ?string $reservationId = null): AiProviderCall
    {
        return AiProviderCall::create(['business_id' => $business->id, 'spend_reservation_id' => $reservationId, 'provider' => 'gemini', 'provider_mode' => $mode, 'call_type' => 'generate_content', 'requested_model' => 'gemini-test', 'actual_model' => 'gemini-test', 'status' => AiProviderCall::STATUS_SUCCESS, 'cost_status' => $financialStatus === 'calculated' ? 'calculated' : 'unresolved', 'financial_status' => $financialStatus, 'provider_cost_pkr' => $provider, 'managed_service_fee_pkr' => $fee, 'billable_ai_total_pkr' => $total, 'input_tokens' => 10, 'output_tokens' => 4, 'started_at' => $startedAt]);
    }

    private function finalizedPostpaid(string $total): BusinessAiBillingStatement
    {
        $business = $this->business();
        $this->setting($business, 'postpaid', 10000, 1);
        $start = Carbon::parse('2026-08-01');
        $end = Carbon::parse('2026-09-01');
        $this->providerCall($business, $total, '0.000000000000', $total, $start->copy()->addDay());
        $service = app(BusinessAiBillingStatementService::class);

        return $service->finalize($service->generateDraft($business->id, $start, $end));
    }
}
