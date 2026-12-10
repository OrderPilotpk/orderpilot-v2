<?php

namespace Tests\Feature\MonthlyPhase3\Notifications;

use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent as E;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Raw builders for the Phase 3 notice tests: subscription rows are written directly (no lifecycle service exists in this stream). */
trait NoticeFixtures
{
    protected CarbonImmutable $now;

    protected function freezeClock(): void
    {
        $this->now = CarbonImmutable::parse('2026-12-20 10:00:00', 'UTC');
        \Illuminate\Support\Carbon::setTestNow($this->now);
    }

    protected function makeBusiness(): Business
    {
        return Business::create([
            'name' => 'Notice '.uniqid(), 'slug' => 'notice-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved',
        ]);
    }

    protected function makeMember(Business $business, string $role, bool $verified = true): User
    {
        $user = User::factory()->create(['email_verified_at' => $verified ? now() : null]);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);

        return $user;
    }

    /** @return array{plan: string, v1: string, v2: string} */
    protected function makePlan(): array
    {
        $plan = (string) Str::uuid();
        DB::table('subscription_plans')->insert(['id' => $plan, 'slug' => 'p-'.uniqid(), 'internal_name' => 'Plan', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        $versions = [];
        foreach ([1, 2] as $n) {
            $id = (string) Str::uuid();
            DB::table('subscription_plan_versions')->insert(['id' => $id, 'plan_id' => $plan, 'version' => $n, 'name' => 'V'.$n, 'price_minor' => 500000, 'currency' => 'PKR',
                'features' => '{}', 'limits' => '{}', 'status' => $n === 2 ? 'published' : 'superseded', 'created_at' => now(), 'updated_at' => now()]);
            $versions['v'.$n] = $id;
        }

        return ['plan' => $plan] + $versions;
    }

    /** @param array<string, mixed> $attributes @return array{id: string, business: Business, plan: array} */
    protected function makeSubscription(?Business $business = null, array $attributes = []): array
    {
        $business ??= $this->makeBusiness();
        $plan = $this->makePlan();
        $id = (string) Str::uuid();
        DB::table('business_subscriptions')->insert($attributes + [
            'id' => $id, 'business_id' => $business->id, 'plan_id' => $plan['plan'], 'plan_version_id' => $plan['v1'], 'started_at' => $this->now->subDays(60),
            'anchor_day' => 1, 'timezone' => 'UTC', 'current_guard' => 'current', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['id' => $id, 'business' => $business, 'plan' => $plan];
    }

    protected function makeInvoice(array $sub, ?CarbonImmutable $dueAt = null, string $status = 'open', array $extra = []): string
    {
        $id = (string) Str::uuid();
        DB::table('subscription_invoices')->insert([
            'id' => $id, 'invoice_number' => 'OPS-'.Str::upper(Str::random(10)), 'business_id' => $sub['business']->id, 'subscription_id' => $sub['id'], 'plan_version_id' => $sub['plan']['v1'],
            'plan_snapshot' => '{}', 'amount_minor' => 500000, 'currency' => 'PKR', 'kind' => 'renewal', 'expected_period_start' => $this->now->addDays(10)->addSeconds(random_int(1, 9999999))->toDateTimeString(),
            'issued_at' => $this->now->subDay()->toDateTimeString(), 'due_at' => ($dueAt ?? $this->now->addDays(2))->toDateTimeString(), 'status' => 'open', 'issue_key' => 'k-'.$id,
            'created_at' => now(), 'updated_at' => now(),
        ] + $extra);
        if ($status !== 'open') {
            DB::table('subscription_invoices')->where('id', $id)->update(['status' => $status]);
        }

        return $id;
    }

    /** A payment moved through its valid transitions to the wanted status. */
    protected function makePayment(array $sub, string $invoiceId, string $status = 'pending_verification'): string
    {
        $id = (string) Str::uuid();
        $submitter = (string) Str::uuid();
        DB::table('subscription_payments')->insert([
            'id' => $id, 'business_id' => $sub['business']->id, 'subscription_invoice_id' => $invoiceId, 'amount_minor' => 500000, 'currency' => 'PKR', 'payment_method' => 'bank',
            'external_reference' => 'ref-'.$id, 'reference_key' => 'rk-'.$id, 'status' => 'pending_verification', 'accepted_plan_version_id' => $sub['plan']['v1'], 'accepted_amount_minor' => 500000,
            'accepted_at' => now(), 'submitted_by_id' => $submitter, 'submitted_at' => now(), 'proof_disk' => 'local', 'proof_path' => 'secret/proof-'.$id.'.jpg', 'idempotency_key' => 'i-'.$id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->movePayment($id, $status);

        return $id;
    }

    protected function movePayment(string $id, string $status): void
    {
        if ($status === 'rejected') {
            DB::table('subscription_payments')->where('id', $id)->update(['status' => 'rejected', 'rejected_at' => now(), 'rejected_by_id' => (string) Str::uuid()]);
        } elseif (in_array($status, ['verified', 'reversed'], true)) {
            DB::table('subscription_payments')->where('id', $id)->update(['status' => 'verified', 'verified_at' => now(), 'verified_by_id' => (string) Str::uuid(), 'verified_amount_minor' => 500000]);
            if ($status === 'reversed') {
                DB::table('subscription_payments')->where('id', $id)->update(['status' => 'reversed', 'reversed_at' => now(), 'reversed_by_id' => (string) Str::uuid()]);
            }
        }
    }

    protected function makePeriod(array $sub, CarbonImmutable $starts, CarbonImmutable $ends): string
    {
        $id = (string) Str::uuid();
        DB::table('subscription_periods')->insert(['id' => $id, 'business_id' => $sub['business']->id, 'subscription_id' => $sub['id'], 'plan_version_id' => $sub['plan']['v1'],
            'starts_at' => $starts->toDateTimeString(), 'ends_at' => $ends->toDateTimeString(), 'source' => 'complimentary', 'reason' => 'test', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    protected function lifecycle(string $kind, array $sub, string $entityId, string $dedupe, array $facts = []): E
    {
        return new E($kind, (string) $sub['business']->id, $sub['id'], $entityId, $dedupe, $this->now, $facts);
    }

    protected function eventRows(): \Illuminate\Support\Collection
    {
        return DB::table('commercial_notification_events')->get();
    }
}
