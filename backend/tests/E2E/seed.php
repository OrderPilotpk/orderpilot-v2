<?php

/**
 * Phase 10 seeded browser E2E: creates the fixtures in the DISPOSABLE PostgreSQL container (the guarded connector refuses anything
 * else). Run only through scripts/disposable-pg-test.sh --exec scripts/e2e-run.sh. Writes the ids/credentials to stdout as JSON.
 * No real person, number, price or payment: every value is synthetic.
 */

use App\Domain\CommercialBilling\Access\CommercialFinanceIncidentService;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialPricingProvisioner;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Domain\CommercialBilling\Wallet\WalletTopUpService;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use App\Models\WalletTopUp;
use Carbon\Carbon;
use Database\Seeders\PlanSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (app()->environment() !== 'pgsql.testing' || config('database.connections.pgsql.database') !== 'orderpilot_concurrency_test') {
    fwrite(STDERR, "Refusing to seed outside the disposable PostgreSQL environment.\n");
    exit(2);
}
config(['commercial_billing.prepaid_enabled' => true, 'commercial_billing.payg_commission_v2' => true, 'commercial_billing.access_lifecycle.mode' => 'observe']);

// The legacy plans catalogue exists in every real database (decision D4 keeps a compatibility subscription row at approval).
(new PlanSeeder)->run();

const PASSWORD = 'E2e-Pass-123!';
$wallet = app(WalletService::class);

$user = function (string $name, string $email, bool $super = false): User {
    $u = new User;
    $u->forceFill(['name' => $name, 'email' => $email, 'password' => PASSWORD, 'is_superadmin' => $super, 'email_verified_at' => now()])->save();

    return $u;
};
$admin = $user('E2E SuperAdmin', 'admin@e2e.test', true);

$restaurant = function (string $name, int $approvedDaysAgo) {
    $business = Business::create([
        'name' => $name, 'slug' => Str::slug($name).'-'.Str::lower(Str::random(4)), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR',
        'timezone' => 'Asia/Karachi', 'is_active' => true, 'approval_status' => 'approved',
    ]);
    $approved = Carbon::now()->subDays($approvedDaysAgo)->startOfSecond();
    $business->forceFill(['trial_started_at' => $approved, 'trial_ends_at' => $approved->copy()->addDays(14)])->save();
    app(CommercialPricingProvisioner::class)->applyPlatformTemplate($business, $approved, $approved->copy()->addDays(14));

    return $business->fresh();
};
$member = function (Business $business, string $role, string $email) use ($user) {
    $u = $user(ucfirst($role).' '.$business->name, $email);
    BusinessMember::create(['business_id' => $business->id, 'user_id' => $u->id, 'role' => $role, 'is_active' => true]);

    return $u;
};
$claim = function (Business $business, int $amount, bool $verify) use ($admin, $user) {
    $u = Str::lower(Str::random(12));
    $submitter = $user('Submitter '.$u, "sub{$u}@e2e.test");
    $topUp = WalletTopUp::withoutGlobalScopes()->create([
        'business_id' => $business->id, 'amount_minor' => $amount, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'reference' => 'ref-'.$u,
        'reference_key' => 'bank_transfer:REF'.strtoupper($u), 'status' => WalletTopUp::STATUS_PENDING, 'idempotency_key' => 'k-'.$u,
        'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => 'p/'.$u.'.png', 'proof_mime_type' => 'image/png', 'proof_size_bytes' => 1,
        'proof_sha256' => hash('sha256', $u), 'proof_key' => hash('sha256', $u), 'submitted_at' => now(), 'submitted_by_type' => 'user', 'submitted_by_id' => (string) $submitter->id,
    ]);
    if ($verify) {
        app(WalletTopUpService::class)->verify((string) $topUp->id, (string) $admin->id);
    }

    return $topUp->fresh();
};

// A funded, post-trial restaurant with an owner and a manager and one claim waiting for verification.
$paid = $restaurant('E2E Paid Kitchen', 30);
$member($paid, 'owner', 'owner.paid@e2e.test');
$member($paid, 'manager', 'manager.paid@e2e.test');
$claim($paid, 100_000, true);
$pending = $claim($paid, 60_000, false);

// A restaurant whose recalled top-up left the wallet negative: an open finance incident.
$negative = $restaurant('E2E Negative Cafe', 30);
$member($negative, 'owner', 'owner.negative@e2e.test');
$recalled = $claim($negative, 50_000, true);
$source = (string) Str::uuid();
$wallet->reserve((string) $negative->id, 30_000, WalletService::SOURCE_ORDER, $source, 'seed-hold-'.$source);
$wallet->settle((string) $negative->id, WalletService::SOURCE_ORDER, $source, 30_000, 'seed-settle-'.$source);
$wallet->reverseTopUpCredit((string) $negative->id, $recalled, 'bank recall (seed)', (string) $admin->id);
$incident = app(CommercialFinanceIncidentService::class)->syncNegativeBalance((string) $negative->id);

// A legacy weekly restaurant (never prepaid).
$weekly = Business::create([
    'name' => 'E2E Weekly Legacy', 'slug' => 'e2e-weekly-'.Str::lower(Str::random(4)), 'type' => 'restaurant', 'phone' => '+923001234569', 'currency' => 'PKR',
    'timezone' => 'Asia/Karachi', 'is_active' => true, 'approval_status' => 'approved',
]);
$member($weekly, 'owner', 'owner.weekly@e2e.test');

echo json_encode([
    'password' => PASSWORD,
    'paid' => ['id' => (string) $paid->id, 'name' => $paid->name], 'negative' => ['id' => (string) $negative->id, 'name' => $negative->name, 'incident' => (string) ($incident?->id ?? '')],
    'weekly' => ['id' => (string) $weekly->id, 'name' => $weekly->name], 'pending_claim' => (string) $pending->id,
    'weekly_is_prepaid' => app(BillingModeService::class)->isPrepaid((string) $weekly->id),
], JSON_THROW_ON_ERROR)."\n";
