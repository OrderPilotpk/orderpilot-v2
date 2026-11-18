<?php

namespace Tests\Feature\Phase7;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\CommercialAuditRecord;
use App\Models\CommercialFinanceIncident;
use App\Models\User;
use App\Models\WalletTopUp;
use App\Models\WalletTransaction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Phase 7 review round 1 (PR #108):
 *  P1-a An outstanding negative balance can never disappear from SuperAdmin monitoring: resolution needs actual wallet
 *       clearance; acknowledgement while the debt remains is a separate action and keeps the incident outstanding.
 *  P1-b The incident's opening (and clearing) wallet transaction is traced from the ledger — the row that actually crossed
 *       zero — never taken from whichever callback ran; an ambiguous cause is recorded as `unresolved`.
 */
class FinanceIncidentLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['commercial_billing.prepaid_enabled' => true, 'commercial_billing.payg_commission_v2' => true]);
        $this->lifecycle('enforce');
        Carbon::setTestNow('2026-12-01 12:00:00');
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- P1-a: outstanding incidents stay visible ---------------------------------------------------------------------

    public function test_a_negative_incident_cannot_be_resolved_until_cleared_and_stays_in_the_queue_meanwhile(): void
    {
        $business = $this->restaurant();
        $reversal = $this->goNegative($business, 50_000, 30_000); // balance -30,000
        $incident = CommercialFinanceIncident::query()->where('business_id', $business->id)->sole();
        $this->assertSame(['open', true, (string) $reversal->id, CommercialFinanceIncident::CAUSE_IDENTIFIED], [$incident->status(), $incident->outstanding(), (string) $incident->opening_wallet_transaction_id, $incident->opening_cause]);
        $base = '/api/v1/superadmin/commercial-billing/finance-incidents';

        // Resolving while negative is refused (repeatedly), nothing changes, and it stays in every outstanding view.
        foreach (['Owner promised to pay', 'Owner promised to pay', 'Another reason'] as $reason) {
            $this->actingAs($this->admin)->postJson("{$base}/{$incident->id}/resolve", ['reason' => $reason])
                ->assertStatus(409)->assertJsonPath('error.code', 'FINANCE_INCIDENT_NOT_CLEARED');
        }
        $this->assertNull($incident->fresh()->resolved_at);
        $this->assertQueued($incident, ['unresolved', 'outstanding', 'open'], -30_000);

        // Acknowledgement is separate: recorded, replayable, and the incident stays outstanding.
        $ack = fn (string $note) => $this->actingAs($this->admin)->postJson("{$base}/{$incident->id}/acknowledge", ['note' => $note]);
        $ack('Called the owner; transfer recalled by the bank')->assertOk()->assertJsonPath('data.incident.status', 'acknowledged')->assertJsonPath('data.incident.outstanding', true)->assertJsonPath('data.replayed', false);
        $ack('Called the owner; transfer recalled by the bank')->assertOk()->assertJsonPath('data.replayed', true);
        $ack('A different note')->assertStatus(409)->assertJsonPath('error.code', 'FINANCE_INCIDENT_ALREADY_ACKNOWLEDGED');
        $this->assertQueued($incident, ['unresolved', 'outstanding', 'acknowledged'], -30_000);
        $this->actingAs($this->admin)->postJson("{$base}/{$incident->id}/resolve", ['reason' => 'Acknowledged is not cleared'])->assertStatus(409);

        // A partial top-up: still negative, still the same outstanding incident, nothing new opened.
        $this->tick();
        $this->fund($business, 10_000);
        $this->assertSame(-20_000, $this->wallet()->summary($business->id)['balance_minor']);
        $this->assertSame(['acknowledged', 1], [$incident->fresh()->status(), CommercialFinanceIncident::count()]);
        $this->assertQueued($incident, ['outstanding'], -20_000);

        // The covering top-up clears it (traced to that credit), and only then can it be resolved.
        $this->tick();
        $covering = $this->fund($business, 25_000);
        $cleared = $incident->fresh();
        $this->assertSame(['cleared', false, 5_000, (string) $covering->id, CommercialFinanceIncident::CAUSE_IDENTIFIED], [$cleared->status(), $cleared->outstanding(), $cleared->clearing_balance_minor, (string) $cleared->clearing_wallet_transaction_id, $cleared->clearing_cause]);
        $ack('Too late')->assertStatus(409)->assertJsonPath('error.code', 'FINANCE_INCIDENT_ALREADY_CLEARED');
        $this->actingAs($this->admin)->getJson("{$base}?status=outstanding")->assertOk()->assertJsonCount(0, 'data.incidents')->assertJsonPath('data.outstanding_total', 0);
        $resolve = fn (string $reason) => $this->actingAs($this->admin)->postJson("{$base}/{$incident->id}/resolve", ['reason' => $reason]);
        $resolve('Debt covered by later top-ups')->assertOk()->assertJsonPath('data.incident.status', 'resolved')->assertJsonPath('data.replayed', false);
        $resolve('Debt covered by later top-ups')->assertOk()->assertJsonPath('data.replayed', true);
        $resolve('Another reason')->assertStatus(409)->assertJsonPath('error.code', 'FINANCE_INCIDENT_ALREADY_RESOLVED');
        $this->assertSame([1, 1, 1], array_map(fn (string $a) => CommercialAuditRecord::withoutGlobalScopes()->where('action', $a)->count(),
            ['finance_incident_acknowledged', 'finance_incident_cleared', 'finance_incident_resolved']));

        // A later negative episode opens a NEW outstanding incident (the resolved one was cleared first, so nothing blocks it).
        $this->tick();
        $this->goNegative($business, 0, 0, reverse: $covering);
        $this->assertSame(2, CommercialFinanceIncident::count());
        $this->assertSame(1, CommercialFinanceIncident::query()->whereNull('cleared_at')->count());
    }

    public function test_resolution_without_clearance_is_refused_even_below_the_service(): void
    {
        $business = $this->restaurant();
        $this->goNegative($business, 50_000, 30_000);
        $incident = CommercialFinanceIncident::query()->sole();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('FINANCE_INCIDENT_NOT_CLEARED');
        $incident->update(['resolved_at' => now(), 'resolved_by_id' => $this->admin->id, 'resolution_reason' => 'bypass']);
    }

    public function test_only_a_superadmin_acknowledges_with_a_real_note(): void
    {
        $business = $this->restaurant();
        $this->goNegative($business, 50_000, 30_000);
        $incident = CommercialFinanceIncident::query()->sole();
        $url = "/api/v1/superadmin/commercial-billing/finance-incidents/{$incident->id}/acknowledge";

        $this->actingAs(User::factory()->create())->postJson($url, ['note' => 'not an admin'])->assertForbidden();
        $this->actingAs($this->admin)->postJson($url, ['note' => 'x'])->assertStatus(422);
        $this->actingAs($this->admin)->postJson('/api/v1/superadmin/commercial-billing/finance-incidents/'.Str::uuid().'/acknowledge', ['note' => 'missing one'])->assertNotFound();
        $this->assertSame('open', $incident->fresh()->status());
    }

    // ---- P1-b: the cause is traced from the ledger --------------------------------------------------------------------

    public function test_a_missed_reversal_callback_is_attributed_to_the_reversal_not_to_later_zero_amount_activity(): void
    {
        $business = $this->restaurant(trialActive: true); // a 0 % trial: zero holds are normal activity
        $this->lifecycle('off');                          // the reversal's after-commit evaluation does not happen
        $reversal = $this->goNegative($business, 50_000, 30_000);
        $this->assertSame(0, CommercialFinanceIncident::count(), 'missed');

        $this->lifecycle('enforce');
        $this->tick();
        $zero = $this->wallet()->reserve($business->id, 0, WalletService::SOURCE_ORDER, (string) Str::uuid(), 'zero-hold-1')['transaction'];
        $this->tick();
        $this->wallet()->release($business->id, WalletService::SOURCE_ORDER, (string) $zero->source_id, 'zero-release-1');

        $incident = CommercialFinanceIncident::query()->sole();
        $this->assertSame([(string) $reversal->id, CommercialFinanceIncident::CAUSE_IDENTIFIED, -30_000, -30_000],
            [(string) $incident->opening_wallet_transaction_id, $incident->opening_cause, $incident->opening_balance_minor, $incident->detected_balance_minor]);
        $this->assertNotSame((string) $zero->id, (string) $incident->opening_wallet_transaction_id, 'the zero hold that triggered the evaluation is not the cause');
        $audit = CommercialAuditRecord::withoutGlobalScopes()->where('action', 'finance_incident_opened')->sole();
        $this->assertSame([(string) $zero->id, false], [$audit->new_values['reported_wallet_transaction_id'], $audit->new_values['reported_matches']]);
    }

    public function test_the_scheduler_recovers_missed_callbacks_with_the_true_opening_and_clearing_transactions(): void
    {
        $business = $this->restaurant(trialActive: true);
        $this->lifecycle('off');
        $reversal = $this->goNegative($business, 50_000, 30_000);
        $this->lifecycle('enforce');
        $this->tick();
        Artisan::call('commercial:reconcile-access-lifecycle');
        $incident = CommercialFinanceIncident::query()->sole();
        $this->assertSame([(string) $reversal->id, CommercialFinanceIncident::CAUSE_IDENTIFIED], [(string) $incident->opening_wallet_transaction_id, $incident->opening_cause]);
        $this->assertNull(CommercialAuditRecord::withoutGlobalScopes()->where('action', 'finance_incident_opened')->sole()->new_values['reported_wallet_transaction_id'], 'the scheduler reports no transaction');

        // The covering credit's callback is missed too; later zero-amount activity and the scheduler clear it with that credit.
        $this->lifecycle('off');
        $this->tick();
        $covering = $this->fund($business, 40_000);
        $this->lifecycle('enforce');
        $this->tick();
        $this->wallet()->reserve($business->id, 0, WalletService::SOURCE_ORDER, (string) Str::uuid(), 'zero-hold-2');
        Artisan::call('commercial:reconcile-access-lifecycle');
        $cleared = $incident->fresh();
        $this->assertSame(['cleared', (string) $covering->id, CommercialFinanceIncident::CAUSE_IDENTIFIED, 10_000],
            [$cleared->status(), (string) $cleared->clearing_wallet_transaction_id, $cleared->clearing_cause, $cleared->clearing_balance_minor]);
    }

    public function test_an_ambiguous_cause_is_recorded_as_unresolved_never_guessed(): void
    {
        $business = $this->restaurant();
        $this->lifecycle('off');
        // Within ONE second: below zero, back above, below again. Timestamps cannot order the two downward crossings.
        $this->goNegative($business, 50_000, 30_000);            // -30,000
        $second = $this->fund($business, 40_000);                  // +10,000
        $this->wallet()->reverseTopUpCredit($business->id, WalletTopUp::withoutGlobalScopes()->where('business_id', $business->id)->where('amount_minor', 40_000)->sole(), 'recall', (string) $this->admin->id);
        $this->assertSame(-30_000, $this->wallet()->summary($business->id)['balance_minor']);
        $this->assertNotNull($second);

        $this->lifecycle('enforce');
        Artisan::call('commercial:reconcile-access-lifecycle');
        $incident = CommercialFinanceIncident::query()->sole();
        $this->assertSame([null, CommercialFinanceIncident::CAUSE_UNRESOLVED, -30_000, -30_000],
            [$incident->opening_wallet_transaction_id, $incident->opening_cause, $incident->opening_balance_minor, $incident->detected_balance_minor]);
        $this->actingAs($this->admin)->getJson('/api/v1/superadmin/commercial-billing/finance-incidents')->assertOk()
            ->assertJsonPath('data.incidents.0.opening_cause', 'unresolved')->assertJsonPath('data.incidents.0.opening_wallet_transaction_id', null);

        // A clearing in its own second is identified.
        $this->tick();
        $covering = $this->fund($business, 30_000);
        $this->assertSame([(string) $covering->id, CommercialFinanceIncident::CAUSE_IDENTIFIED], [(string) $incident->fresh()->clearing_wallet_transaction_id, $incident->fresh()->clearing_cause]);
    }

    public function test_on_the_normal_path_the_reported_transaction_is_the_traced_cause(): void
    {
        $business = $this->restaurant();
        $reversal = $this->goNegative($business, 50_000, 30_000);
        $audit = CommercialAuditRecord::withoutGlobalScopes()->where('action', 'finance_incident_opened')->sole();
        $this->assertSame([(string) $reversal->id, (string) $reversal->id, true],
            [$audit->new_values['wallet_transaction_id'], $audit->new_values['reported_wallet_transaction_id'], $audit->new_values['reported_matches']]);
    }

    // ---- helpers ------------------------------------------------------------------------------------------------------

    private function lifecycle(string $mode): void
    {
        config(['commercial_billing.access_lifecycle.mode' => $mode, 'commercial_billing.access_lifecycle.grace_hours' => $mode === 'off' ? null : 72]);
    }

    private function tick(): void
    {
        Carbon::setTestNow(now()->addSecond());
    }

    private function wallet(): WalletService
    {
        return app(WalletService::class);
    }

    private function restaurant(bool $trialActive = false): Business
    {
        $business = Business::create([
            'name' => 'Incident '.uniqid(), 'slug' => 'incident-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved',
        ]);
        $end = $trialActive ? now()->addDays(5) : now()->subDays(5);
        $this->assertSame(CommercialPricingProvisioner::APPLIED, app(CommercialPricingProvisioner::class)->applyPlatformTemplate($business, $end->copy()->subDays(14), $end));
        $business->forceFill(['trial_started_at' => $end->copy()->subDays(14), 'trial_ends_at' => $end])->save();
        $this->assertTrue(app(BillingModeService::class)->isPrepaid($business->id));

        return $business->fresh();
    }

    /**
     * Funds, spends (synthetic ledger hold + settle) and reverses a top-up, each step in its own second, so the balance goes
     * below zero by exactly the spent amount. With $reverse, only that existing credit is reversed. Returns the reversal row.
     */
    private function goNegative(Business $business, int $fund, int $spend, ?WalletTransaction $reverse = null): WalletTransaction
    {
        if ($reverse === null) {
            $this->fund($business, $fund);
            $source = (string) Str::uuid();
            $this->wallet()->reserve($business->id, $spend, WalletService::SOURCE_ORDER, $source, 'spend-hold-'.$source);
            $this->wallet()->settle($business->id, WalletService::SOURCE_ORDER, $source, $spend, 'spend-settle-'.$source);
        }
        $topUp = $reverse
            ? WalletTopUp::withoutGlobalScopes()->findOrFail($reverse->source_id)
            : WalletTopUp::withoutGlobalScopes()->where('business_id', $business->id)->where('amount_minor', $fund)->latest('created_at')->firstOrFail();

        return $this->wallet()->reverseTopUpCredit($business->id, $topUp, 'bank recall', (string) $this->admin->id)['transaction'];
    }

    private function fund(Business $business, int $amountMinor): WalletTransaction
    {
        $u = Str::lower(Str::random(12));
        $topUp = WalletTopUp::withoutGlobalScopes()->create([
            'business_id' => $business->id, 'amount_minor' => $amountMinor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'reference' => 'fund-'.$u,
            'reference_key' => 'bank_transfer:FUND'.strtoupper($u), 'status' => WalletTopUp::STATUS_VERIFIED, 'idempotency_key' => 'fund-'.$u,
            'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => 'p/'.$u.'.png', 'proof_mime_type' => 'image/png', 'proof_size_bytes' => 1,
            'proof_sha256' => hash('sha256', $u), 'proof_key' => hash('sha256', $u), 'submitted_at' => now()->subHour(), 'submitted_by_type' => 'user',
            'submitted_by_id' => (string) User::factory()->create()->id, 'verified_at' => now(), 'verified_by_type' => 'user', 'verified_by_id' => (string) $this->admin->id,
        ]);

        return $this->wallet()->creditVerifiedTopUp($business->id, $topUp)['transaction'];
    }

    /** @param  list<string>  $views */
    private function assertQueued(CommercialFinanceIncident $incident, array $views, int $balance): void
    {
        foreach ($views as $view) {
            $response = $this->actingAs($this->admin)->getJson("/api/v1/superadmin/commercial-billing/finance-incidents?status={$view}")->assertOk();
            $row = collect($response->json('data.incidents'))->firstWhere('id', (string) $incident->id);
            $this->assertNotNull($row, "the outstanding incident must be listed in '{$view}'");
            $this->assertSame([true, $balance], [$row['outstanding'], $row['current_balance_minor']]);
            $this->assertGreaterThanOrEqual(1, $response->json('data.outstanding_total'));
        }
        $this->assertGreaterThanOrEqual(1, count($this->actingAs($this->admin)->getJson('/api/v1/superadmin/commercial-billing/finance-incidents')->json('data.incidents')), 'default queue');
    }
}
