<?php

namespace App\Console\Commands;

use App\Domain\CommercialBilling\Subscriptions\Invoices\SubscriptionInvoiceService;
use App\Domain\CommercialBilling\Subscriptions\Payments\SubscriptionPaymentService;
use App\Domain\CommercialBilling\Subscriptions\Invoices\InvoiceCoverageReader;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use App\Domain\CommercialBilling\Transitions\ModelTransitionService;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Models\Business;
use App\Models\BusinessAddonPurchase;
use App\Models\BusinessCommercialModel;
use App\Models\BusinessMember;
use App\Models\BusinessSubscription;
use App\Models\CommercialReceivingAccount;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * LOCAL ONLY. Seeds the restaurants the INTEGRATED real-backend browser journeys (frontend/e2e/integration) drive, on a disposable
 * development database. Refuses unless APP_ENV is exactly `local` or `testing`.
 *
 * Everything money- or period-shaped is built through the REAL services (SubscriptionService, SubscriptionInvoiceService,
 * SubscriptionPaymentService submit/verify, ModelTransitionService, RestaurantOrderService); no immutable ledger table (periods,
 * invoices, payments, audit, model history) is ever written directly. Time travel is done the only honest way available to a seeder:
 * the services are called with `Carbon::setTestNow()` at the past instant the event "happened" (SubscriptionService / invoice / payment
 * services read the clock internally), and the clock is restored before the command ends. The browser clock is never touched and the
 * server clock is real while the journeys run. The one non-service write is the purchased add-on row (no service can create one
 * without a funded wallet and the paid-add-on control; the Phase 4 transitions seeder does the same).
 *
 * Output: a JSON map {scenario: {business_id, owner, manager, slug, ...}} printed after `JSON: ` and written to --out when given.
 * Owner/manager e-mails are `owner-<scenario>-<tag>@example.test` / `manager-...`; the SuperAdmin is `verifier-<tag>@example.test`.
 */
class DevSeedMonthlyIntegrationCommand extends Command
{
    protected $signature = 'dev:seed-monthly-integration {--password=} {--tag=int} {--only= : comma list of scenarios} {--out= : write the JSON map to this file} {--addon-seconds=45}';

    protected $description = 'LOCAL ONLY: seed the integrated monthly-billing browser-journey restaurants (refused outside APP_ENV=local|testing)';

    private string $tag = 'int';

    private string $password = '';

    private User $admin;

    private string $account = '';

    private SubscriptionPlanVersion $basic;

    private SubscriptionPlanVersion $pro;

    private SubscriptionPlanVersion $proV2;

    /** @var array<string, array<string, mixed>> */
    private array $made = [];

    public function handle(): int
    {
        $env = (string) config('app.env');
        if (! in_array($env, ['local', 'testing'], true)) {
            $this->error("Refused: APP_ENV is '{$env}'. This command only runs against a local or testing environment.");

            return self::FAILURE;
        }
        // The seeding process (only) exercises the services of controls that are OFF by default.
        config(['commercial_billing.monthly.servicing_enabled' => true, 'commercial_billing.monthly.transitions_enabled' => true]);

        $this->password = (string) ($this->option('password') ?: 'E2e-local-'.bin2hex(random_bytes(6)));
        $this->tag = Str::slug((string) $this->option('tag')) ?: 'int';
        $this->ensureReceivingAccount();
        $this->admin = $this->makeUser('Integration Verifier', "verifier-{$this->tag}@example.test", true);
        $this->plans();

        $all = ['lock', 'entitled', 'payg', 'terms', 'expired', 'svc', 'svcpend', 'excactive', 'exctrial', 'renew', 'cancelme', 'cancelexc', 'schedup', 'scheddown',
            'switchready', 'switchaddon', 'switchmonthly', 'blocked'];
        $only = array_filter(array_map('trim', explode(',', (string) $this->option('only'))));
        $run = $only === [] ? $all : $only;
        foreach ($run as $scenario) {
            if (! in_array($scenario, $all, true) && $scenario !== 'addonshort') {
                $this->error("Unknown scenario {$scenario}");

                return self::FAILURE;
            }
            Carbon::setTestNow();
            $this->{'seed'.ucfirst($scenario)}();
            Carbon::setTestNow();
        }

        $json = json_encode($this->made, JSON_UNESCAPED_SLASHES);
        $this->line('PASSWORD='.$this->password);
        $this->line('JSON: '.$json);
        if ($out = (string) $this->option('out')) {
            file_put_contents($out, $json);
        }

        return self::SUCCESS;
    }

    // ---- scenarios ---------------------------------------------------------------------------------------------------------------

    /** Monthly, active, plan WITHOUT table_ordering. */
    private function seedLock(): void
    {
        [$b] = $this->monthly('lock', 'Lock');
        $this->activeFor($b, $this->basic, 5);
    }

    /** Monthly, active, plan WITH table_ordering and the owner setting on. */
    private function seedEntitled(): void
    {
        [$b] = $this->monthly('entitled', 'Entitled');
        $this->activeFor($b, $this->pro, 5);
        $b->forceFill(['metadata' => array_merge((array) $b->metadata, ['table_ordering' => ['enabled' => true]])])->save();
    }

    private function seedPayg(): void
    {
        [$b] = $this->business('payg', 'Payg', BusinessCommercialModel::MODEL_PAYG);
    }

    /** Renewal invoice for a scheduled Basic -> Pro change: terms_changed, new version and price. */
    private function seedTerms(): void
    {
        [$b, $owner] = $this->monthly('terms', 'Terms');
        // The period ends in 5 days, so the 7-day renewal window is open in any month ("started 24 days ago" missed it in 31-day months).
        $sub = $this->activeFor($b, $this->basic, null, 5);
        $subs = app(SubscriptionService::class);
        $covered = app(InvoiceCoverageReader::class)->coveredUntil($sub);
        $subs->schedulePlanChange((string) $sub->id, (string) $this->pro->id, $covered, 'Integration: owner agreed to the Pro plan', (string) $this->admin->id, 'consent-recorded-by-support', null, CarbonImmutable::now());
        app(SubscriptionInvoiceService::class)->issueDue((string) $sub->id, CarbonImmutable::now());
        $this->note('terms', ['pro_price_minor' => (int) $this->pro->price_minor]);
    }

    /** Monthly Pro restaurant whose coverage ended months ago (grace long over), with a menu, an existing order and an open reactivation invoice. */
    private function seedExpired(): void
    {
        [$b, $owner] = $this->monthly('expired', 'Expired');
        $this->menu($b);
        $now = CarbonImmutable::now('UTC');
        $startedAt = $now->subMonthsNoOverflow(3)->subDays(2);
        $subs = app(SubscriptionService::class);
        Carbon::setTestNow($startedAt);
        $sub = $subs->start($b->fresh(), $this->pro, $startedAt, (string) $this->admin->id);
        $inv = app(SubscriptionInvoiceService::class)->issueDue((string) $sub->id, $startedAt);
        $this->payAndVerify($b, $owner, $inv, $startedAt);
        // An order accepted while the subscription was still paid: it must stay visible and workable afterwards.
        Carbon::setTestNow($startedAt->addDays(3));
        $this->order($b, 'pickup');
        Carbon::setTestNow();
        app(SubscriptionInvoiceService::class)->issueDue((string) $sub->id, CarbonImmutable::now());   // reactivation invoice
    }

    /** Active, renewal invoice open: owner Pay must be disabled while servicing is off. */
    private function seedSvc(): void
    {
        [$b] = $this->monthly('svc', 'Svc');
        $sub = $this->activeFor($b, $this->basic, null, 5);
        app(SubscriptionInvoiceService::class)->issueDue((string) $sub->id, CarbonImmutable::now());
    }

    /** Active, renewal invoice open AND a payment waiting for verification (the SuperAdmin queue has something to act on). */
    private function seedSvcpend(): void
    {
        [$b, $owner] = $this->monthly('svcpend', 'Svcpend');
        $sub = $this->activeFor($b, $this->basic, null, 5);
        $inv = app(SubscriptionInvoiceService::class)->issueDue((string) $sub->id, CarbonImmutable::now());
        $this->submit($b, $owner, $inv, CarbonImmutable::now());
    }

    private function seedExcactive(): void
    {
        [$b] = $this->monthly('excactive', 'Excactive');
        $this->activeFor($b, $this->basic, 5);
    }

    /** TRIALING on the Basic plan (trial still running, plan excludes analytics/knowledge/flyers/table QR). */
    private function seedExctrial(): void
    {
        [$b] = $this->monthly('exctrial', 'Exctrial', ['trial_started_at' => now()->subDays(4), 'trial_ends_at' => now()->addDays(10)]);
        app(SubscriptionService::class)->start($b->fresh(), $this->basic, CarbonImmutable::now(), (string) $this->admin->id);
    }

    /** Active, covered until ~5 days from now, no renewal invoice yet (the journey runs the invoice job). */
    private function seedRenew(): void
    {
        [$b] = $this->monthly('renew', 'Renew');
        $this->activeFor($b, $this->basic, null, 5);
    }

    private function seedCancelme(): void
    {
        [$b] = $this->monthly('cancelme', 'Cancelme');
        $sub = app(SubscriptionService::class)->start($b->fresh(), $this->basic, CarbonImmutable::now(), (string) $this->admin->id);
        app(SubscriptionService::class)->grantComplimentary((string) $sub->id, 2, 'Seeded coverage for the cancellation journey', (string) $this->admin->id);
    }

    /** A payment is waiting for verification when the SuperAdmin cancels immediately: it must become an exception automatically. */
    private function seedCancelexc(): void
    {
        [$b, $owner] = $this->monthly('cancelexc', 'Cancelexc');
        $sub = $this->activeFor($b, $this->basic, null, 5);
        $inv = app(SubscriptionInvoiceService::class)->issueDue((string) $sub->id, CarbonImmutable::now());
        $this->submit($b, $owner, $inv, CarbonImmutable::now());
    }

    private function seedSchedup(): void
    {
        [$b] = $this->monthly('schedup', 'Schedup');
        $sub = app(SubscriptionService::class)->start($b->fresh(), $this->basic, CarbonImmutable::now(), (string) $this->admin->id);
        app(SubscriptionService::class)->grantComplimentary((string) $sub->id, 2, 'Seeded coverage for the plan-change journey', (string) $this->admin->id);
    }

    private function seedScheddown(): void
    {
        [$b] = $this->monthly('scheddown', 'Scheddown');
        $sub = app(SubscriptionService::class)->start($b->fresh(), $this->pro, CarbonImmutable::now(), (string) $this->admin->id);
        app(SubscriptionService::class)->grantComplimentary((string) $sub->id, 2, 'Seeded coverage for the plan-change journey', (string) $this->admin->id);
    }

    private function seedSwitchready(): void
    {
        $this->business('switchready', 'Switchready', BusinessCommercialModel::MODEL_PAYG);
    }

    /** PAYG with a purchased add-on that is still running (blocks PAYG -> monthly until it ends). */
    private function seedSwitchaddon(): void
    {
        [$b] = $this->business('switchaddon', 'Switchaddon', BusinessCommercialModel::MODEL_PAYG);
        $this->addon($b, 40 * 86400, 'long');
    }

    /** Same, but the add-on ends `--addon-seconds` after seeding, so the journey can watch the blocker go away. */
    private function seedAddonshort(): void
    {
        [$b] = $this->business('addonshort', 'Addonshort', BusinessCommercialModel::MODEL_PAYG);
        $this->addon($b, max(10, (int) $this->option('addon-seconds')), 'short');
    }

    /** Monthly, covered, no open invoice: can be scheduled to PAYG at the end of the paid period. */
    private function seedSwitchmonthly(): void
    {
        [$b] = $this->monthly('switchmonthly', 'Switchmonthly');
        $this->activeFor($b, $this->basic, 5);
    }

    /**
     * A monthly -> PAYG transition scheduled for a boundary that has since passed, with an order still in progress: the real executor
     * job blocks it (IN_PROGRESS_ORDERS). Recovery: finish or cancel the order, then retry from the SuperAdmin panel.
     */
    private function seedBlocked(): void
    {
        [$b, $owner] = $this->monthly('blocked', 'Blocked');
        $this->menu($b);
        $now = CarbonImmutable::now('UTC');
        $startedAt = $now->subDays(36);
        Carbon::setTestNow($startedAt);
        $sub = app(SubscriptionService::class)->start($b->fresh(), $this->basic, $startedAt, (string) $this->admin->id);
        $inv = app(SubscriptionInvoiceService::class)->issueDue((string) $sub->id, $startedAt);
        $this->payAndVerify($b, $owner, $inv, $startedAt);
        $when = $startedAt->addDays(10);
        Carbon::setTestNow($when);
        $this->order($b, 'pickup');
        app(ModelTransitionService::class)->schedule((string) $b->id, (string) $this->admin->id, 'Integration: leaving at the end of the paid period', 'seed-blocked-'.Str::uuid(), 'payg_terms', $when);
        Carbon::setTestNow();
        $this->note('blocked', ['boundary_passed' => true]);
    }

    // ---- building blocks ---------------------------------------------------------------------------------------------------------

    private function plans(): void
    {
        $mk = function (string $name, int $order, array $features, int $price, array $limits) {
            $plan = SubscriptionPlan::query()->create(['slug' => 'int-'.$this->tag.'-'.Str::slug($name).'-'.Str::lower(Str::random(4)), 'internal_name' => 'INT '.$name, 'status' => 'published', 'visibility' => 'public', 'display_order' => $order, 'is_recommended' => false, 'ever_published' => true]);
            $v = SubscriptionPlanVersion::query()->create([
                'plan_id' => $plan->id, 'version' => 1, 'name' => $name, 'description' => 'Integration plan', 'price_minor' => $price, 'currency' => 'PKR', 'interval' => 'month',
                'features' => $features, 'limits' => $limits, 'status' => 'published', 'published_at' => now(),
            ]);
            $plan->update(['current_version_id' => $v->id]);

            return $v;
        };
        // Basic deliberately excludes analytics, knowledge_faqs, menu_flyer_processing and table_ordering.
        $this->basic = $mk('Basic', 1, ['ai_bot', 'order_placement', 'web_ordering'], 800000, ['ai_daily_runs' => 50]);
        $this->pro = $mk('Pro', 2, ['ai_bot', 'order_placement', 'web_ordering', 'analytics', 'knowledge_faqs', 'menu_flyer_processing', 'table_ordering'], 1500000, ['ai_daily_runs' => 200]);
    }

    /** @return array{0: Business, 1: User, 2: User} */
    private function business(string $scenario, string $label, string $model, array $extra = []): array
    {
        $now = CarbonImmutable::now('UTC');
        $b = Business::create(array_merge([
            'name' => "INT {$label} Kitchen {$this->tag}", 'slug' => "int-{$this->tag}-{$scenario}-".Str::lower(Str::random(5)), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'Asia/Karachi', 'is_active' => true, 'approval_status' => 'approved',
            'metadata' => ['accept_orders_when_closed' => true],
        ], $extra));
        BusinessCommercialModel::query()->create(['business_id' => $b->id, 'sequence' => 1, 'model' => $model, 'effective_from' => $now->subYears(2), 'source' => 'dev_seed', 'reason' => 'integration fixture']);
        $owner = $this->makeUser("Owner {$scenario}", "owner-{$scenario}-{$this->tag}@example.test");
        $manager = $this->makeUser("Manager {$scenario}", "manager-{$scenario}-{$this->tag}@example.test");
        BusinessMember::create(['business_id' => $b->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        BusinessMember::create(['business_id' => $b->id, 'user_id' => $manager->id, 'role' => 'manager', 'is_active' => true]);
        $this->made[$scenario] = ['business_id' => (string) $b->id, 'name' => $b->name, 'slug' => $b->slug, 'owner' => $owner->email, 'manager' => $manager->email, 'model' => $model];
        $this->info("Seeded {$scenario}: {$owner->email} ({$b->id})");

        return [$b, $owner, $manager];
    }

    /** @return array{0: Business, 1: User, 2: User} */
    private function monthly(string $scenario, string $label, array $extra = []): array
    {
        return $this->business($scenario, $label, BusinessCommercialModel::MODEL_MONTHLY, $extra);
    }

    private function note(string $scenario, array $more): void
    {
        $this->made[$scenario] = array_merge($this->made[$scenario], $more);
    }

    /**
     * Starts a subscription in the past, issues and pays its first invoice, and leaves it ACTIVE. Either `$daysAgo` (started that many days
     * ago) or `$endsInDays` (the first paid period ends that many days from now, so the renewal lead window is open) positions it.
     */
    private function activeFor(Business $b, SubscriptionPlanVersion $version, ?int $daysAgo = null, ?int $endsInDays = null): BusinessSubscription
    {
        $now = CarbonImmutable::now('UTC');
        $startedAt = $endsInDays !== null ? $now->addDays($endsInDays)->subMonthNoOverflow() : $now->subDays((int) $daysAgo);
        $owner = User::query()->whereIn('id', BusinessMember::query()->where('business_id', $b->id)->where('role', 'owner')->pluck('user_id'))->firstOrFail();
        $subs = app(SubscriptionService::class);
        Carbon::setTestNow($startedAt);
        $sub = $subs->start($b->fresh(), $version, $startedAt, (string) $this->admin->id);
        $inv = app(SubscriptionInvoiceService::class)->issueDue((string) $sub->id, $startedAt);
        $this->payAndVerify($b, $owner, $inv, $startedAt);
        Carbon::setTestNow();

        return $sub->fresh();
    }

    private function submit(Business $b, User $owner, SubscriptionInvoice $inv, CarbonImmutable $at): SubscriptionPayment
    {
        Carbon::setTestNow($at);
        [$payment] = app(SubscriptionPaymentService::class)->submit((string) $b->id, (string) $inv->id, [
            'amount_minor' => (int) $inv->amount_minor, 'receiving_account_id' => $this->account, 'reference' => 'SEED-'.Str::upper(Str::random(8)),
            'accepted_plan_version_id' => (string) $inv->plan_version_id, 'accepted_amount_minor' => (int) $inv->amount_minor, 'terms_acknowledged' => (bool) $inv->terms_changed,
            'idempotency_key' => 'seed-'.Str::uuid(),
        ], $this->proofFile(), (string) $owner->id);
        Carbon::setTestNow();

        return $payment;
    }

    private function payAndVerify(Business $b, User $owner, SubscriptionInvoice $inv, CarbonImmutable $startedAt): void
    {
        $payment = $this->submit($b, $owner, $inv->fresh(), $startedAt->addMinutes(5));
        Carbon::setTestNow($startedAt->addHours(2));
        app(SubscriptionPaymentService::class)->verify((string) $payment->id, (string) $this->admin->id, (int) $inv->amount_minor);
        Carbon::setTestNow();
    }

    private function menu(Business $b): void
    {
        $cat = MenuCategory::create(['business_id' => $b->id, 'name' => 'Mains', 'sort_order' => 1, 'is_active' => true]);
        foreach ([['Chicken Karahi', '1450.00'], ['Garlic Naan', '80.00']] as $i => [$name, $price]) {
            MenuItem::create(['business_id' => $b->id, 'category_id' => $cat->id, 'name' => $name, 'price' => $price, 'is_available' => true, 'sort_order' => $i + 1]);
        }
        $this->note(array_key_last($this->made), ['menu_item' => 'Chicken Karahi']);
    }

    private function order(Business $b, string $fulfilment): void
    {
        $item = MenuItem::query()->where('business_id', $b->id)->orderBy('sort_order')->firstOrFail();
        app(RestaurantOrderService::class)->createManualOrder((string) $b->id, [
            'customer_name' => 'Seed Customer', 'customer_phone' => '+923007654321', 'fulfillment_type' => $fulfilment, 'payment_method' => 'cod',
            'items' => [['menu_item_id' => $item->id, 'quantity' => 1]], 'override_operating_hours' => false,
        ]);
    }

    private function addon(Business $b, int $seconds, string $kind): void
    {
        $catalog = app(\App\Domain\CommercialBilling\Entitlements\AddonCatalogService::class);
        $sku = \App\Models\AddonCatalogVersion::query()->where('sku', 'table_qr')->first()
            ?? $catalog->recordVersion('table_qr', 'Table QR', ['table_ordering'], 100000, 30, 'approved', now()->subDays(40), 'LOCAL-SEED', null, (string) $this->admin->id);
        BusinessAddonPurchase::query()->create(['business_id' => $b->id, 'sku' => 'table_qr', 'catalog_version_id' => $sku->id, 'kind' => 'purchase', 'amount_minor' => 100000, 'currency' => 'PKR',
            'period_starts_at' => now()->subDays(1), 'period_ends_at' => now()->addSeconds($seconds), 'idempotency_key' => 'seed-'.Str::uuid(), 'created_at' => now()]);
        $this->note(array_key_last($this->made), ['addon' => $kind, 'addon_ends_at' => now()->addSeconds($seconds)->toIso8601String()]);
    }

    private function makeUser(string $name, string $email, bool $superadmin = false): User
    {
        $user = User::query()->where('email', $email)->first() ?? new User;
        $user->forceFill(['name' => $name, 'email' => $email, 'password' => $this->password, 'is_superadmin' => $superadmin, 'email_verified_at' => now()])->save();

        return $user;
    }

    private function ensureReceivingAccount(): void
    {
        $existing = CommercialReceivingAccount::query()->where('is_active', true)->value('id');
        if (! $existing) {
            $existing = CommercialReceivingAccount::query()->create([
                'method' => 'bank_transfer', 'label' => 'OrderPilot bank', 'provider_name' => 'Demo Bank', 'account_title' => 'OrderPilot (Pvt) Ltd', 'account_number' => '0011-2233445566',
                'iban' => 'PK00DEMO0000000000000001', 'instructions' => 'Use the invoice number as the payment note.', 'is_active' => true, 'display_order' => 0,
            ])->id;
        }
        $this->account = (string) $existing;
    }

    private function proofFile(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'proof');
        file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==').\Illuminate\Support\Str::uuid());   // a distinct screenshot per payment (QA-BILL-1)

        return new UploadedFile($path, 'proof.png', 'image/png', null, true);
    }
}
