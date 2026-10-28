<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialCutoffReconciliationService;
use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\CommercialPaymentService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Models\Business;
use App\Models\Customer;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessBillingStatementItem;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommercialCutoffReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_superadmin_cutoff_preview_and_reconciliation_routes_are_connected_without_a_close_route(): void
    {
        $business = $this->business('cutoff-admin-api');
        $payload = ['period_start' => '2026-03-09 00:00:00', 'cutoff' => '2026-03-11 17:00:00'];
        $url = '/api/v1/superadmin/commercial-billing/businesses/'.$business->id.'/ppo-cutoff';

        $owner = User::factory()->create(['is_superadmin' => false]);
        $this->actingAs($owner)->postJson($url.'/preview', $payload)->assertForbidden();

        $admin = User::factory()->create(['is_superadmin' => true]);
        $this->actingAs($admin)->postJson($url.'/preview', $payload)
            ->assertOk()->assertJsonPath('data.current_billing_model', 'pay_per_order')
            ->assertJsonPath('data.business_timezone', 'Asia/Karachi')->assertJsonPath('data.preview_is_advisory', true);

        $this->actingAs($admin)->postJson($url.'/reconcile', $payload + ['reason' => 'D2.04A route integration check'])
            ->assertOk()->assertJsonPath('data.statement_finalized', false)->assertJsonPath('data.contract_changed', false);
        $this->actingAs($admin)->postJson($url.'/close', $payload)->assertNotFound();
    }

    public function test_preview_and_reconciliation_use_half_open_cutoff_without_finalizing_history(): void
    {
        $business=$this->business('cutoff-primary');
        $cutoff='2026-03-11 12:00:00 UTC';
        $before=$this->order($business,'2026-03-11 11:59:59 UTC','before');
        $at=$this->order($business,$cutoff,'at');
        app(CommercialOrderBillingService::class)->process($at->id);
        $preview=app(CommercialCutoffReconciliationService::class)->preview($business,\Carbon\CarbonImmutable::parse('2026-03-09 00:00:00 Asia/Karachi'),\Carbon\CarbonImmutable::parse($cutoff));
        $this->assertSame(1,$preview['eligible_candidate_count']);
        $this->assertSame([$before->id],$preview['missing_entry_order_ids']);
        $this->assertTrue($preview['closure_barrier_available']);
        $this->assertTrue($preview['preview_is_advisory']);
        $result=app(CommercialCutoffReconciliationService::class)->reconcile($business,\Carbon\CarbonImmutable::parse('2026-03-09 00:00:00 Asia/Karachi'),\Carbon\CarbonImmutable::parse($cutoff),(string)\Illuminate\Support\Str::uuid(),'PPO cutoff review');
        $this->assertSame(1,$result['processed_orders']);
        $this->assertSame(OrderBillingEntry::STATUS_CHARGED,OrderBillingEntry::where('restaurant_order_id',$before->id)->sole()->billing_status);
        $this->assertSame(OrderBillingEntry::STATUS_CHARGED,OrderBillingEntry::where('restaurant_order_id',$at->id)->sole()->billing_status);
        $this->assertFalse($result['statement_finalized']);
        $this->assertFalse($result['contract_changed']);
        $this->assertSame(1,OrderBillingEntry::where('restaurant_order_id',$before->id)->count());
    }

    public function test_internal_close_reconciles_and_finalizes_only_the_half_open_segment(): void
    {
        $business=$this->business('cutoff-close');
        $start=\Carbon\CarbonImmutable::parse('2026-03-09 00:00:00 Asia/Karachi');
        $cutoff=\Carbon\CarbonImmutable::parse('2026-03-11 12:00:00 UTC');
        $before=$this->order($business,'2026-03-11 11:59:59 UTC','closing-before');
        $at=$this->order($business,'2026-03-11 12:00:00 UTC','closing-at');
        app(CommercialOrderBillingService::class)->process($at->id);

        $service=app(CommercialCutoffReconciliationService::class);
        $initial=$service->preview($business,$start,$cutoff);
        $this->assertSame([$before->id],$initial['missing_entry_order_ids']);
        $this->assertNull($initial['proposed_statement_payable_minor']);

        $statement=$service->closeInternally($business,$start,$cutoff,(string)\Illuminate\Support\Str::uuid(),'Close PPO before model switch');
        $this->assertSame(BusinessBillingStatement::STATUS_FINALIZED,$statement->statement_status);
        $this->assertSame(1,(int)$statement->billable_orders);
        $this->assertSame(1000,(int)$statement->gross_fee_minor);
        $this->assertSame(1,BusinessBillingStatementItem::where('business_billing_statement_id',$statement->id)->count());
        $this->assertSame(0,BusinessBillingStatementItem::where('restaurant_order_id',$at->id)->count());
        $this->assertSame(1,OrderBillingEntry::where('restaurant_order_id',$before->id)->count());

        $retried=$service->closeInternally($business,$start,$cutoff,(string)\Illuminate\Support\Str::uuid(),'Retry same cutoff');
        $this->assertSame($statement->id,$retried->id);
        $this->assertSame(1,BusinessBillingStatement::whereKey($statement->id)->count());
    }

    public function test_reconciliation_is_tenant_scoped_and_repeated_runs_do_not_duplicate_fees(): void
    {
        $business=$this->business('cutoff-own'); $other=$this->business('cutoff-other');
        $own=$this->order($business,'2026-03-10 12:00:00 UTC','own');
        $foreign=$this->order($other,'2026-03-10 12:00:00 UTC','foreign');
        $service=app(CommercialCutoffReconciliationService::class); $start=\Carbon\CarbonImmutable::parse('2026-03-09 00:00:00 Asia/Karachi'); $end=\Carbon\CarbonImmutable::parse('2026-03-11 12:00:00 UTC');
        $service->reconcile($business,$start,$end,(string)\Illuminate\Support\Str::uuid(),'First pass');
        $service->reconcile($business,$start,$end,(string)\Illuminate\Support\Str::uuid(),'Retry pass');
        $this->assertSame(1,OrderBillingEntry::where('restaurant_order_id',$own->id)->count());
        $this->assertSame(0,OrderBillingEntry::where('restaurant_order_id',$foreign->id)->count());
    }

    public function test_statement_finalization_waits_for_every_completed_ppo_order_disposition(): void
    {
        $business=$this->business('cutoff-finalize-barrier');
        $start=\Carbon\CarbonImmutable::parse('2026-03-09 00:00:00 Asia/Karachi');
        $cutoff=\Carbon\CarbonImmutable::parse('2026-03-11 12:00:00 UTC');
        $order=$this->order($business,'2026-03-11 11:00:00 UTC','missing-before-finalize');
        $service=app(CommercialStatementService::class);
        $statement=$service->generateDraft($business->id,$start,$cutoff,(string)\Illuminate\Support\Str::uuid());

        try {
            $service->finalize($statement,(string)\Illuminate\Support\Str::uuid(),'Attempt before billing recovery');
            $this->fail('A statement with an unbilled completed PPO order must not finalize.');
        } catch (CommercialAccountingException $exception) {
            $this->assertStringContainsString('COMMERCIAL_STATEMENT_BILLING_ENTRIES_INCOMPLETE',$exception->getMessage());
        }
        $this->assertSame(BusinessBillingStatement::STATUS_OPEN,$statement->fresh()->statement_status);

        app(CommercialOrderBillingService::class)->process($order->id);
        $closed=$service->finalize($statement,(string)\Illuminate\Support\Str::uuid(),'Finalize after billing recovery');
        $this->assertSame(BusinessBillingStatement::STATUS_FINALIZED,$closed->statement_status);
        $this->assertSame(1,(int)$closed->billable_orders);
        $this->assertSame(1,BusinessBillingStatementItem::where('business_billing_statement_id',$closed->id)->count());
    }

    public function test_late_billing_worker_cannot_add_a_fee_to_a_finalized_period(): void
    {
        $business=$this->business('cutoff-late-worker');
        $start=\Carbon\CarbonImmutable::parse('2026-03-09 00:00:00 Asia/Karachi');
        $cutoff=\Carbon\CarbonImmutable::parse('2026-03-11 12:00:00 UTC');
        $statements=app(CommercialStatementService::class);
        $closed=$statements->finalize($statements->generateDraft($business->id,$start,$cutoff),'admin','Empty period');
        $this->assertSame(0,(int)$closed->final_payable_minor);

        // Simulate a legacy/import writer that bypasses the canonical completion barrier.
        $late=$this->order($business,'2026-03-11 11:30:00 UTC','late-after-close');
        try {
            app(CommercialOrderBillingService::class)->process($late->id);
            $this->fail('A background billing retry must not silently add a fee to finalized history.');
        } catch (CommercialAccountingException $exception) {
            $this->assertStringContainsString('COMMERCIAL_ORDER_PERIOD_ALREADY_CLOSED',$exception->getMessage());
        }
        $this->assertSame(0,OrderBillingEntry::where('restaurant_order_id',$late->id)->count());
        $this->assertSame(0,(int)$closed->fresh()->final_payable_minor);
        $this->assertSame(0,BusinessBillingStatementItem::where('business_billing_statement_id',$closed->id)->count());
    }

    public function test_statement_cannot_finalize_before_its_exclusive_period_end(): void
    {
        $business=$this->business('cutoff-future-period');
        $start=\Carbon\CarbonImmutable::parse('2026-03-09 00:00:00 Asia/Karachi');
        $futureEnd=now()->addHour();
        $statements=app(CommercialStatementService::class);
        $statement=$statements->generateDraft($business->id,$start,$futureEnd);

        try {
            $statements->finalize($statement,'admin-test','Premature cutoff attempt');
            $this->fail('A PPO period must not finalize before its exclusive end.');
        } catch (CommercialAccountingException $exception) {
            $this->assertStringContainsString('COMMERCIAL_STATEMENT_PERIOD_NOT_ELAPSED',$exception->getMessage());
        }
        $this->assertSame(BusinessBillingStatement::STATUS_OPEN,$statement->fresh()->statement_status);
    }

    public function test_cutoff_exposure_keeps_historical_verified_debt_separate_and_unchanged(): void
    {
        $business=$this->business('cutoff-old-balance');
        $oldStart=\Carbon\CarbonImmutable::parse('2026-03-02 00:00:00 Asia/Karachi');
        $newStart=\Carbon\CarbonImmutable::parse('2026-03-09 00:00:00 Asia/Karachi');
        $cutoff=\Carbon\CarbonImmutable::parse('2026-03-11 12:00:00 UTC');
        $oldOrder=$this->order($business,'2026-03-03 12:00:00 UTC','old-debt');
        app(CommercialOrderBillingService::class)->process($oldOrder->id);
        $statements=app(CommercialStatementService::class);
        $old=$statements->finalize($statements->generateDraft($business->id,$oldStart->utc(),$newStart->utc()),'admin','Historical weekly PPO fee');
        $paymentService=app(CommercialPaymentService::class);
        $payment=$paymentService->submit($business->id,[
            'amount_minor'=>250,'currency'=>'PKR','payment_method'=>'bank_transfer','idempotency_key'=>(string)\Illuminate\Support\Str::uuid(),
        ],'owner-test');
        $paymentService->verify($payment->id,[['statement_id'=>$old->id,'amount_minor'=>250]],'admin-test');
        $newOrder=$this->order($business,'2026-03-10 12:00:00 UTC','new-cutoff-fee');
        app(CommercialOrderBillingService::class)->process($newOrder->id);

        $cutoffService=app(CommercialCutoffReconciliationService::class);
        $preview=$cutoffService->preview($business,$newStart->utc(),$cutoff);
        $oldExposure=collect($preview['existing_statements'])->firstWhere('id',$old->id);
        $this->assertSame(250,$oldExposure['verified_payment_allocations_minor']);
        $this->assertSame(750,$oldExposure['ledger_outstanding_minor']);
        $this->assertSame(1000,$preview['proposed_statement_payable_minor']);

        $closed=$cutoffService->closeInternally($business,$newStart->utc(),$cutoff,'admin-test','Close next PPO cutoff');
        $this->assertSame(1000,(int)$closed->final_payable_minor);
        $this->assertSame(750,(int)$old->fresh()->outstanding_minor);
        $this->assertSame(1,$payment->fresh()->allocations()->count());
    }

    private function business(string $slug): Business
    {
        $business=Business::create(['name'=>$slug,'slug'=>$slug,'type'=>'restaurant','phone'=>'+923001234567','is_active'=>true,'timezone'=>'Asia/Karachi']);
        $this->provisionPayPerOrderContract($business,now()->subYears(2));
        app(CommercialPricingVersionService::class)->create($business->id,['rate_basis_points'=>1000,'billable_sources'=>['web'],'eligible_value_components'=>['items'],'discount_treatment'=>'after_discount','currency'=>'PKR','effective_from'=>'2026-01-01 UTC']);
        return $business;
    }

    private function order(Business $business,string $completed,string $suffix): RestaurantOrder
    {
        $customer=Customer::create(['business_id'=>$business->id,'name'=>'Customer','phone'=>'+923001'.random_int(1000000,9999999)]);
        $order=RestaurantOrder::create(['business_id'=>$business->id,'customer_id'=>$customer->id,'order_number'=>"CUT-{$suffix}-".uniqid(),'status'=>'completed','fulfillment_type'=>'delivery','subtotal'=>'100.00','delivery_fee'=>'0','discount'=>'0','total'=>'100.00','payment_method'=>'cod','payment_status'=>'paid','source'=>'web','is_test'=>false,'placed_at'=>$completed,'completed_at'=>$completed]);
        RestaurantOrderItem::create(['restaurant_order_id'=>$order->id,'item_name_snapshot'=>'Meal','unit_price'=>'100','quantity'=>1,'line_total'=>'100']);
        return $order;
    }
}
