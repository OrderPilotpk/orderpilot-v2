<?php

namespace Tests\Feature;

use App\Domain\Billing\BillingContractService;
use App\Domain\SubscriptionBilling\BusinessSubscriptionService;
use App\Domain\SubscriptionBilling\BusinessStaffSeatService;
use App\Domain\SubscriptionBilling\CalendarBillingAnchor;
use App\Domain\SubscriptionBilling\SubscriptionInvoiceService;
use App\Domain\SubscriptionBilling\SubscriptionLifecycleService;
use App\Domain\SubscriptionBilling\SubscriptionPaymentService;
use App\Domain\SubscriptionBilling\SubscriptionPlanVersionService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessMember;
use App\Models\CommercialReceivingAccount;
use App\Models\Plan;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPlanChange;
use App\Models\SubscriptionPaymentProof;
use App\Models\SubscriptionPayment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SubscriptionPlanChangeTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void { CarbonImmutable::setTestNow(); parent::tearDown(); }

    public function test_scheduled_upgrade_uses_target_renewal_snapshot_and_activates_only_after_verified_boundary(): void
    {
        [$business, $sub, $target, $admin] = $this->fixture();
        $path = "/api/v1/superadmin/subscription-billing/businesses/{$business->id}/plan-change";
        $preview = $this->actingAs($admin, 'sanctum')->postJson($path.'/preview', ['target_version_id' => $target->id])->assertOk()->assertJsonPath('data.financially_safe', true);
        $this->postJson($path.'/confirm', ['target_version_id' => $target->id, 'reason' => 'Approved upgrade', 'idempotency_key' => Str::uuid(), 'state_version' => $preview->json('data.state_version')])->assertOk();
        $this->assertNotSame($target->id, $sub->fresh()->plan_version_id);
        $boundary = CarbonImmutable::instance($sub->current_period_end);
        CarbonImmutable::setTestNow($boundary->subDays(3));
        $end = app(CalendarBillingAnchor::class)->nextBoundary($boundary, (int) $sub->billing_anchor_day, $business->timezone);
        $renewal = app(SubscriptionInvoiceService::class)->issueRenewal($sub, CarbonImmutable::now(), $end);
        $this->assertSame(1, $sub->invoices()->where('period_start', $boundary)->count());
        $this->assertSame($target->id, $renewal->plan_version_id);
        $this->assertSame(2000, (int) $renewal->plan_snapshot['price_minor']);
        $this->assertNotSame($target->id, $sub->fresh()->plan_version_id);
        CarbonImmutable::setTestNow($boundary->addSecond());
        app(SubscriptionLifecycleService::class)->evaluate($sub->id, CarbonImmutable::now());
        $this->assertNotSame($target->id, $sub->fresh()->plan_version_id);
        CommercialReceivingAccount::create(['method' => 'bank_transfer', 'label' => 'Bank', 'provider_name' => 'Test Bank', 'account_title' => 'OrderPilot', 'account_number' => '123456', 'is_active' => true, 'display_order' => 1]);
        $payment = app(SubscriptionPaymentService::class)->submit($business->id, ['amount_minor' => (int) $renewal->final_payable_minor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'external_reference' => 'PLAN-'.Str::random(8), 'idempotency_key' => (string) Str::uuid()], $admin->id);
        $this->assertNotSame($target->id, $sub->fresh()->plan_version_id);
        SubscriptionPaymentProof::create(['subscription_payment_id' => $payment->id, 'business_id' => $business->id, 'storage_disk' => 'local', 'file_path' => 'private/test/'.$payment->id.'.pdf', 'original_name' => 'receipt.pdf', 'mime_type' => 'application/pdf', 'file_size_bytes' => 1024, 'sha256' => hash('sha256', $payment->id), 'uploaded_at' => now(), 'uploaded_by_type' => 'user', 'uploaded_by_id' => $admin->id]);
        app(SubscriptionPaymentService::class)->verify($payment->id, [['invoice_id' => $renewal->id, 'amount_minor' => (int) $renewal->final_payable_minor]], $admin->id);
        app(SubscriptionLifecycleService::class)->evaluate($sub->id, CarbonImmutable::now());
        $this->assertSame($target->id, $sub->fresh()->plan_version_id);
        $this->assertSame('applied', SubscriptionPlanChange::query()->where('subscription_id', $sub->id)->sole()->status);
    }

    public function test_existing_finalized_renewal_blocks_scheduling(): void
    {
        [$business, $sub, $target, $admin] = $this->fixture();
        $boundary = CarbonImmutable::instance($sub->current_period_end);
        CarbonImmutable::setTestNow($boundary->subDays(3));
        $end = app(CalendarBillingAnchor::class)->nextBoundary($boundary, (int) $sub->billing_anchor_day, $business->timezone);
        app(SubscriptionInvoiceService::class)->issueRenewal($sub, CarbonImmutable::now(), $end);
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/superadmin/subscription-billing/businesses/{$business->id}/plan-change/preview", ['target_version_id' => $target->id])
            ->assertOk()->assertJsonPath('data.financially_safe', false);
    }

    public function test_scheduled_change_cannot_be_cancelled_after_target_invoice_is_finalized(): void
    {
        [$business, $sub, $target, $admin] = $this->fixture();
        $path = "/api/v1/superadmin/subscription-billing/businesses/{$business->id}/plan-change";
        $preview = $this->actingAs($admin, 'sanctum')->postJson($path.'/preview', ['target_version_id' => $target->id])->assertOk();
        $change = $this->postJson($path.'/confirm', ['target_version_id' => $target->id, 'reason' => 'Scheduled', 'idempotency_key' => (string) Str::uuid(), 'state_version' => $preview->json('data.state_version')])->assertOk();
        $boundary = CarbonImmutable::instance($sub->current_period_end);
        CarbonImmutable::setTestNow($boundary->subDays(3));
        app(SubscriptionInvoiceService::class)->issueRenewal($sub, CarbonImmutable::now(), app(CalendarBillingAnchor::class)->nextBoundary($boundary, (int) $sub->billing_anchor_day, $business->timezone));
        $this->postJson($path.'/'.$change->json('data.id').'/cancel', ['reason' => 'Too late'])->assertUnprocessable();
        $this->assertSame('pending', SubscriptionPlanChange::query()->sole()->status);
    }

    public function test_downgrade_keeps_staff_and_restricts_new_seats_only_after_paid_activation(): void
    {
        [$business, $sub, $target, $admin] = $this->fixture(2);
        foreach (range(1, 3) as $seat) BusinessMember::create(['business_id' => $business->id, 'user_id' => User::factory()->create()->id, 'role' => 'operator', 'is_active' => true]);
        $path = "/api/v1/superadmin/subscription-billing/businesses/{$business->id}/plan-change";
        $preview = $this->actingAs($admin, 'sanctum')->postJson($path.'/preview', ['target_version_id' => $target->id])->assertOk()->assertJsonPath('data.financially_safe', true)->assertJsonPath('data.staff_over_target_limit', 1);
        $this->postJson($path.'/confirm', ['target_version_id' => $target->id, 'reason' => 'Approved downgrade', 'idempotency_key' => Str::uuid(), 'state_version' => $preview->json('data.state_version')])->assertOk();
        $this->assertSame(5, app(BusinessStaffSeatService::class)->getStaffLimit($business));
        $boundary = CarbonImmutable::instance($sub->current_period_end);
        CarbonImmutable::setTestNow($boundary->subDays(3));
        $renewal = app(SubscriptionInvoiceService::class)->issueRenewal($sub, CarbonImmutable::now(), app(CalendarBillingAnchor::class)->nextBoundary($boundary, (int) $sub->billing_anchor_day, $business->timezone));
        $renewal->update(['settled_minor' => (int) $renewal->final_payable_minor, 'outstanding_minor' => 0, 'collection_status' => 'paid']);
        CarbonImmutable::setTestNow($boundary->addSecond());
        app(SubscriptionLifecycleService::class)->evaluate($sub->id, CarbonImmutable::now());
        $this->assertSame(2, app(BusinessStaffSeatService::class)->getStaffLimit($business));
        $this->assertSame(3, app(BusinessStaffSeatService::class)->getActiveStaffCount($business));
        $this->expectException(\LogicException::class);
        app(BusinessStaffSeatService::class)->addMember($business, User::factory()->create());
    }

    public function test_idempotent_replay_and_cancellation_leave_current_version_unchanged(): void
    {
        [$business, $sub, $target, $admin] = $this->fixture();
        $path = "/api/v1/superadmin/subscription-billing/businesses/{$business->id}/plan-change";
        $preview = $this->actingAs($admin, 'sanctum')->postJson($path.'/preview', ['target_version_id' => $target->id])->assertOk();
        $payload = ['target_version_id' => $target->id, 'reason' => 'Review', 'idempotency_key' => (string) Str::uuid(), 'state_version' => $preview->json('data.state_version')];
        $first = $this->postJson($path.'/confirm', $payload)->assertOk();
        $this->postJson($path.'/confirm', $payload)->assertOk()->assertJsonPath('data.id', $first->json('data.id'));
        $this->postJson($path.'/confirm', array_replace($payload, ['idempotency_key' => (string) Str::uuid()]))->assertStatus(409);
        $this->postJson($path.'/'.$first->json('data.id').'/cancel', ['reason' => 'Founder changed direction'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(1, SubscriptionPlanChange::query()->where('subscription_id', $sub->id)->count());
        $this->assertNotSame($target->id, $sub->fresh()->plan_version_id);
    }

    public function test_unpublished_target_and_stale_preview_are_blocked(): void
    {
        [$business, , $target, $admin] = $this->fixture();
        $path = "/api/v1/superadmin/subscription-billing/businesses/{$business->id}/plan-change";
        $preview = $this->actingAs($admin, 'sanctum')->postJson($path.'/preview', ['target_version_id' => $target->id])->assertOk();
        $target->plan->update(['is_public' => false]);
        $this->postJson($path.'/preview', ['target_version_id' => $target->id])->assertOk()->assertJsonPath('data.financially_safe', false);
        $this->postJson($path.'/confirm', ['target_version_id' => $target->id, 'reason' => 'Outdated choice', 'idempotency_key' => Str::uuid(), 'state_version' => $preview->json('data.state_version')])->assertStatus(409);
        $this->assertDatabaseCount('subscription_plan_changes', 0);
    }

    public function test_trialing_and_pending_payment_claim_block_scheduling(): void
    {
        [$business, $sub, $target, $admin] = $this->fixture();
        $path = "/api/v1/superadmin/subscription-billing/businesses/{$business->id}/plan-change/preview";
        $sub->update(['status' => 'trialing']);
        $this->actingAs($admin, 'sanctum')->postJson($path, ['target_version_id' => $target->id])->assertOk()->assertJsonPath('data.financially_safe', false);
        $sub->update(['status' => 'active']);
        SubscriptionPayment::create(['business_id' => $business->id, 'amount_minor' => 100, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'external_reference' => 'PENDING', 'status' => 'pending_verification', 'submitted_at' => now(), 'submitted_by_type' => 'user', 'submitted_by_id' => $admin->id, 'idempotency_key' => (string) Str::uuid()]);
        $this->postJson($path, ['target_version_id' => $target->id])->assertOk()->assertJsonPath('data.financially_safe', false);
    }

    public function test_late_reanchor_requires_reconciliation_when_change_is_pending(): void
    {
        [$business, $sub, $target, $admin] = $this->fixture();
        $path = "/api/v1/superadmin/subscription-billing/businesses/{$business->id}/plan-change";
        $preview = $this->actingAs($admin, 'sanctum')->postJson($path.'/preview', ['target_version_id' => $target->id])->assertOk();
        $this->postJson($path.'/confirm', ['target_version_id' => $target->id, 'reason' => 'Scheduled', 'idempotency_key' => Str::uuid(), 'state_version' => $preview->json('data.state_version')])->assertOk();
        $invoice = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->sole();
        try {
            app(SubscriptionInvoiceService::class)->supersedeForLateReanchor($invoice, CarbonImmutable::parse('2026-02-05 UTC'), CarbonImmutable::parse('2026-03-05 UTC'), $admin->id, CarbonImmutable::now());
            $this->fail('Pending plan change must block reanchor.');
        } catch (\LogicException $exception) {
            $this->assertStringContainsString('PLAN_CHANGE_RECONCILIATION_REQUIRED', $exception->getMessage());
        }
        $this->assertSame('finalized', $invoice->fresh()->invoice_status);
    }

    public function test_only_superadmin_can_schedule_and_other_business_preview_cannot_confirm(): void
    {
        [$business, , $target, $admin] = $this->fixture();
        $path = "/api/v1/superadmin/subscription-billing/businesses/{$business->id}/plan-change";
        $owner = User::factory()->create();
        $this->actingAs($owner, 'sanctum')->postJson($path.'/preview', ['target_version_id' => $target->id])->assertForbidden();
        $this->postJson($path.'/confirm', ['target_version_id' => $target->id, 'reason' => 'Attempt', 'idempotency_key' => (string) Str::uuid(), 'state_version' => str_repeat('a', 64)])->assertForbidden();
        $preview = $this->actingAs($admin, 'sanctum')->postJson($path.'/preview', ['target_version_id' => $target->id])->assertOk();
        [$other] = $this->fixture();
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/superadmin/subscription-billing/businesses/{$other->id}/plan-change/confirm", ['target_version_id' => $target->id, 'reason' => 'Wrong business', 'idempotency_key' => (string) Str::uuid(), 'state_version' => $preview->json('data.state_version')])->assertStatus(409);
        $this->assertDatabaseCount('subscription_plan_changes', 0);
    }

    public function test_suspended_expired_cancelled_and_ppo_businesses_cannot_schedule(): void
    {
        [$business, $sub, $target, $admin] = $this->fixture();
        $path = "/api/v1/superadmin/subscription-billing/businesses/{$business->id}/plan-change/preview";
        $this->actingAs($admin, 'sanctum');
        foreach (['suspended', 'expired', 'cancelled'] as $status) {
            $sub->update(['status' => $status]);
            $this->postJson($path, ['target_version_id' => $target->id])->assertOk()->assertJsonPath('data.financially_safe', false);
        }
        $sub->update(['status' => 'active']);
        $business->update(['is_active' => false]);
        $this->postJson($path, ['target_version_id' => $target->id])->assertOk()->assertJsonPath('data.financially_safe', false);
        $business->update(['is_active' => true]);
        BusinessBillingContract::query()->where('business_id', $business->id)->update(['billing_model' => BusinessBillingContract::MODEL_PAY_PER_ORDER]);
        $this->postJson($path, ['target_version_id' => $target->id])->assertOk()->assertJsonPath('data.financially_safe', false);
    }

    public function test_month_end_boundary_uses_business_timezone_and_keeps_original_invoice_history(): void
    {
        [$business, $sub, $target, $admin] = $this->fixture();
        $monthEnd = app(CalendarBillingAnchor::class)->nextBoundary(CarbonImmutable::parse('2026-01-30 19:00:00 UTC'), 31, $business->timezone);
        $this->assertSame('2026-02-27T19:00:00+00:00', $monthEnd->toIso8601String());
        $path = "/api/v1/superadmin/subscription-billing/businesses/{$business->id}/plan-change";
        $original = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->sole();
        $preview = $this->actingAs($admin, 'sanctum')->postJson($path.'/preview', ['target_version_id' => $target->id])->assertOk();
        $boundary = CarbonImmutable::instance($sub->current_period_end);
        $this->assertSame($boundary->toIso8601String(), $preview->json('data.effective_at'));
        $this->postJson($path.'/confirm', ['target_version_id' => $target->id, 'reason' => 'Month-end plan change', 'idempotency_key' => (string) Str::uuid(), 'state_version' => $preview->json('data.state_version')])->assertOk();
        CarbonImmutable::setTestNow($boundary->subDays(3));
        $end = app(CalendarBillingAnchor::class)->nextBoundary($boundary, (int) $sub->billing_anchor_day, $business->timezone);
        $renewal = app(SubscriptionInvoiceService::class)->issueRenewal($sub, CarbonImmutable::now(), $end);
        $this->assertSame($original->id, SubscriptionInvoice::query()->where('subscription_id', $sub->id)->orderBy('period_start')->first()->id);
        $this->assertSame(1000, (int) $original->fresh()->plan_snapshot['price_minor']);
        $this->assertSame($target->id, $renewal->plan_version_id);
        $this->assertSame(2, SubscriptionInvoice::query()->where('subscription_id', $sub->id)->count());
        $this->assertSame($end->toIso8601String(), $renewal->period_end->toIso8601String());
    }

    private function fixture(int $targetLimit = 10): array
    {
        CarbonImmutable::setTestNow('2026-01-20 12:00:00 UTC');
        $business = Business::create(['name' => 'Plan change test', 'slug' => 'plan-change-'.Str::random(8), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'Asia/Karachi', 'is_active' => true, 'approval_status' => 'approved']);
        app(BillingContractService::class)->create($business->id, BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, CarbonImmutable::parse('2026-01-01 UTC'), 'Monthly');
        $first = Plan::create(['id' => 'plan-'.Str::random(8), 'name' => 'Base', 'slug' => 'base-'.Str::random(8), 'price_monthly' => 0, 'currency' => 'PKR', 'max_staff_users' => 5, 'features' => [], 'is_public' => true, 'is_active' => true]);
        $second = Plan::create(['id' => 'plan-'.Str::random(8), 'name' => 'Plus', 'slug' => 'plus-'.Str::random(8), 'price_monthly' => 0, 'currency' => 'PKR', 'max_staff_users' => 10, 'features' => [], 'is_public' => true, 'is_active' => true]);
        $versions = app(SubscriptionPlanVersionService::class);
        $base = $versions->create($first->id, ['price_minor' => 1000, 'currency' => 'PKR', 'staff_limit' => 5, 'features_snapshot' => []], CarbonImmutable::parse('2026-01-01 UTC'), 'Base', null);
        $target = $versions->create($second->id, ['price_minor' => 2000, 'currency' => 'PKR', 'staff_limit' => $targetLimit, 'features_snapshot' => []], CarbonImmutable::parse('2026-01-01 UTC'), 'Plus', null);
        $sub = app(BusinessSubscriptionService::class)->startTrial($business->id, $base->id, CarbonImmutable::parse('2026-01-01 UTC'));
        $current = SubscriptionInvoice::query()->where('subscription_id', $sub->id)->sole();
        $current->update(['settled_minor' => (int) $current->final_payable_minor, 'outstanding_minor' => 0, 'collection_status' => 'paid']);
        $sub->update(['status' => 'active']);
        return [$business, $sub, $target, User::factory()->create(['is_superadmin' => true])];
    }
}
