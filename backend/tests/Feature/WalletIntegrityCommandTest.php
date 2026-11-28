<?php

namespace Tests\Feature;

use App\Domain\Agent\BusinessIncidentService;
use App\Models\Business;
use App\Models\BusinessIncident;
use App\Models\BusinessWallet;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/** FIN-002 / MON-004: a wallet that drifts from its ledger is found and reported. */
class WalletIntegrityCommandTest extends TestCase
{
    use RefreshDatabase;

    private function business(string $slug): Business
    {
        return Business::create(['name' => $slug, 'slug' => $slug, 'type' => 'restaurant']);
    }

    public function test_a_desynchronised_wallet_is_reported_and_a_clean_one_is_not(): void
    {
        $clean = $this->business('clean');
        $drift = $this->business('drift');
        BusinessWallet::create(['business_id' => $clean->id, 'currency' => 'PKR', 'balance_minor' => 0, 'reserved_minor' => 0]);
        // Balance with no ledger entries behind it: the ledger total is 0.
        BusinessWallet::create(['business_id' => $drift->id, 'currency' => 'PKR', 'balance_minor' => 999, 'reserved_minor' => 0]);
        Log::spy();

        $code = Artisan::call('wallet:verify-integrity');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Wallets checked: 2; mismatches: 1.', Artisan::output());
        Log::shouldHaveReceived('critical')->withArgs(fn ($m, $ctx = []) => $m === 'Wallet integrity mismatch' && $ctx['business_id'] === $drift->id)->once();
        $this->assertSame(1, BusinessIncident::where('kind', BusinessIncidentService::KIND_WALLET_INTEGRITY)->count());
        $this->assertSame($drift->id, BusinessIncident::where('kind', BusinessIncidentService::KIND_WALLET_INTEGRITY)->value('business_id'));

        // Running again counts the same open incident up instead of opening a second one.
        Artisan::call('wallet:verify-integrity');
        $this->assertSame(1, BusinessIncident::where('kind', BusinessIncidentService::KIND_WALLET_INTEGRITY)->count());
        $this->assertSame(2, (int) BusinessIncident::where('kind', BusinessIncidentService::KIND_WALLET_INTEGRITY)->value('occurrences'));

        // Once the wallet is consistent again the incident is closed.
        BusinessWallet::where('business_id', $drift->id)->update(['balance_minor' => 0]);
        $this->assertSame(0, Artisan::call('wallet:verify-integrity'));
        $this->assertNotNull(BusinessIncident::where('kind', BusinessIncidentService::KIND_WALLET_INTEGRITY)->value('resolved_at'));
    }

    public function test_it_is_scheduled_daily_on_one_server_without_overlap(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command ?? '', 'wallet:verify-integrity'));

        $this->assertNotNull($event);
        $this->assertSame('0 4 * * *', $event->expression);
        $this->assertTrue($event->onOneServer);
        $this->assertTrue($event->withoutOverlapping);
    }
}
