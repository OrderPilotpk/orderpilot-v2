<?php

namespace Tests\PostgresConcurrency;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialModelScope;
use App\Models\Business;
use App\Models\BusinessBillingMode;
use App\Models\BusinessCommercialModel;
use App\Models\RestaurantOrder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Monthly billing Phase 1 on REAL PostgreSQL (disposable container only; run through scripts/disposable-pg-test.sh or the CI job):
 * the schema as designed, scope/resolver parity with real timestamps, and genuinely concurrent transactions on two database
 * connections (the unique history key and the business row lock the order pin relies on).
 */
class PostgresMonthlyPhase1Test extends TestCase
{
    private function business(): Business
    {
        return Business::create([
            'name' => 'PG Monthly '.uniqid(), 'slug' => 'pg-monthly-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved',
        ]);
    }

    private function second(): \Illuminate\Database\Connection
    {
        config(['database.connections.pgsql_second' => config('database.connections.pgsql')]);
        DB::purge('pgsql_second');

        return DB::connection('pgsql_second');
    }

    public function test_the_schema_is_as_designed(): void
    {
        $this->assertTrue(Schema::hasTable('business_commercial_models'));
        $this->assertTrue(Schema::hasColumn('restaurant_orders', 'commercial_model'));

        $column = DB::selectOne("select is_nullable, column_default from information_schema.columns where table_name = 'restaurant_orders' and column_name = 'commercial_model'");
        $this->assertSame('YES', $column->is_nullable, 'the pin is nullable (no backfill)');
        $this->assertNull($column->column_default, 'the pin has no default (metadata-only change)');

        $unique = collect(DB::select("select indexdef from pg_indexes where tablename = 'business_commercial_models' and indexdef ilike '%unique%'"))->pluck('indexdef')->implode(' | ');
        $this->assertStringContainsString('(business_id, sequence)', $unique);
        $this->assertStringContainsString('(business_id, effective_from)', $unique);
        $this->assertSame(0, (int) DB::table('business_commercial_models')->whereNull('business_id')->count());
    }

    public function test_the_scope_and_the_resolver_agree_on_real_postgresql(): void
    {
        $modes = app(BillingModeService::class);
        $now = now();
        $ids = [];
        $none = $this->business();
        $prepaid = $this->business();
        BusinessBillingMode::create(['business_id' => $prepaid->id, 'mode' => 'prepaid_payg', 'source' => 'switched', 'effective_from' => $now->copy()->addDays(2), 'reason' => 'pg']);
        $monthly = $this->business();
        BusinessCommercialModel::create(['business_id' => $monthly->id, 'sequence' => 1, 'model' => 'monthly_subscription', 'effective_from' => $now->copy()->subDay(), 'source' => 'pg']);
        $both = $this->business();
        BusinessBillingMode::create(['business_id' => $both->id, 'mode' => 'prepaid_payg', 'source' => 'switched', 'effective_from' => $now->copy()->subDays(9), 'reason' => 'pg']);
        BusinessCommercialModel::create(['business_id' => $both->id, 'sequence' => 1, 'model' => 'monthly_subscription', 'effective_from' => $now->copy()->subDays(5), 'source' => 'pg']);
        BusinessCommercialModel::create(['business_id' => $both->id, 'sequence' => 2, 'model' => 'payg', 'effective_from' => $now->copy()->subDay(), 'source' => 'pg']);
        BusinessCommercialModel::create(['business_id' => $both->id, 'sequence' => 3, 'model' => 'monthly_subscription', 'effective_from' => $now->copy()->addDay(), 'source' => 'pg']);
        $ids = [$none->id, $prepaid->id, $monthly->id, $both->id];

        foreach (BusinessCommercialModel::MODELS as $model) {
            $fromScope = CommercialModelScope::whereModel(DB::table('businesses')->select('businesses.id')->whereIn('businesses.id', $ids), 'businesses.id', $model)->pluck('id')->sort()->values()->all();
            $fromResolver = collect($ids)->filter(fn ($id) => $modes->modelOrNull($id) === $model)->sort()->values()->all();
            $this->assertSame($fromResolver, $fromScope, "scope and resolver disagree for {$model} on PostgreSQL");
        }
        $this->assertSame('payg', $modes->modelFor($both->id));
        $this->assertSame('monthly_subscription', $modes->modelFor($both->id, $now->copy()->addDays(2)));
    }

    public function test_two_connections_cannot_both_append_the_same_history_position(): void
    {
        $business = $this->business();
        $other = $this->second();
        $row = fn (string $model) => ['id' => (string) Str::uuid(), 'business_id' => $business->id, 'sequence' => 1, 'model' => $model, 'effective_from' => now()->subHour(),
            'source' => 'pg', 'created_at' => now(), 'updated_at' => now()];

        DB::beginTransaction();
        try {
            DB::table('business_commercial_models')->insert($row('monthly_subscription'));

            // The second connection's insert of the same (business, sequence) must WAIT for the first, not slip past it.
            $other->beginTransaction();
            $other->statement("set local lock_timeout = '400ms'");
            try {
                $other->table('business_commercial_models')->insert($row('payg'));
                $this->fail('the second append must not succeed while the first is uncommitted');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('lock timeout', strtolower($exception->getMessage()), 'it waited on the first transaction');
            }
            $other->rollBack();

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        // Once the first has committed, the second is refused by the unique key: exactly one row exists.
        try {
            $other->table('business_commercial_models')->insert($row('payg'));
            $this->fail('a duplicate position must be refused');
        } catch (QueryException $exception) {
            $this->assertSame('23505', (string) $exception->getCode());
        }
        $this->assertSame(1, DB::table('business_commercial_models')->where('business_id', $business->id)->count());
        $this->assertSame('monthly_subscription', DB::table('business_commercial_models')->where('business_id', $business->id)->value('model'));
    }

    public function test_the_business_row_lock_serialises_a_switch_against_order_creation(): void
    {
        $business = $this->business();
        $other = $this->second();

        // A "switch" holds the business row lock; an order creation (which locks the same row first) must not read around it.
        DB::beginTransaction();
        try {
            DB::table('businesses')->where('id', $business->id)->lockForUpdate()->first();

            $other->beginTransaction();
            try {
                $other->selectOne('select id from businesses where id = ? for update nowait', [$business->id]);
                $this->fail('the second transaction must not obtain the business lock while the first holds it');
            } catch (QueryException $exception) {
                $this->assertSame('55P03', (string) $exception->getCode(), 'lock_not_available');
            }
            $other->rollBack();
        } finally {
            DB::rollBack();
        }

        // After release, the second connection gets it.
        $other->beginTransaction();
        $this->assertNotNull($other->selectOne('select id from businesses where id = ? for update nowait', [$business->id]));
        $other->rollBack();
    }

    public function test_an_order_created_on_postgresql_is_pinned_and_the_pin_never_changes(): void
    {
        $business = $this->business();
        BusinessBillingMode::create(['business_id' => $business->id, 'mode' => 'prepaid_payg', 'source' => 'switched', 'effective_from' => now()->subDay(), 'reason' => 'pg']);
        $customer = \App\Models\Customer::create(['business_id' => $business->id, 'name' => 'PG', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'PG-'.uniqid(), 'status' => 'new', 'fulfillment_type' => 'delivery', 'subtotal' => '10.00', 'delivery_fee' => '0.00',
            'discount' => '0.00', 'total' => '10.00', 'payment_method' => 'cod', 'payment_status' => 'pending', 'source' => 'whatsapp_ai', 'is_test' => false, 'placed_at' => now(),
        ]);
        $this->assertSame('payg', DB::table('restaurant_orders')->where('id', $order->id)->value('commercial_model'));

        BusinessCommercialModel::create(['business_id' => $business->id, 'sequence' => 1, 'model' => 'monthly_subscription', 'effective_from' => now(), 'source' => 'pg']);
        $this->assertSame('payg', DB::table('restaurant_orders')->where('id', $order->id)->value('commercial_model'), 'a later switch leaves the order alone');
        $this->assertSame('payg', app(\App\Domain\CommercialBilling\OrderCommercialModelResolver::class)->modelFor($order->fresh()));
    }

    public function test_the_database_itself_refuses_to_change_a_pin_or_the_history(): void
    {
        $business = $this->business();
        $customer = \App\Models\Customer::create(['business_id' => $business->id, 'name' => 'PG', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'customer_id' => $customer->id, 'order_number' => 'PGI-'.uniqid(), 'status' => 'new', 'fulfillment_type' => 'delivery', 'subtotal' => '10.00',
            'delivery_fee' => '0.00', 'discount' => '0.00', 'total' => '10.00', 'payment_method' => 'cod', 'payment_status' => 'pending', 'source' => 'whatsapp_ai', 'is_test' => false, 'placed_at' => now(),
        ]);
        $history = BusinessCommercialModel::create(['business_id' => $business->id, 'sequence' => 1, 'model' => 'payg', 'effective_from' => now()->subDay(), 'source' => 'pg']);

        $refused = function (callable $write, string $why): void {
            DB::beginTransaction();
            try {
                $write();
                $this->fail("{$why}: accepted");
            } catch (QueryException $e) {
                $this->assertStringContainsString('immutable', strtolower($e->getMessage()), $why);
            } finally {
                DB::rollBack();
            }
        };
        $refused(fn () => DB::table('restaurant_orders')->where('id', $order->id)->update(['commercial_model' => 'monthly_subscription']), 'query-builder pin change');
        $refused(fn () => RestaurantOrder::query()->whereKey($order->id)->update(['commercial_model' => null]), 'bulk pin clear');
        $refused(fn () => DB::update('update restaurant_orders set commercial_model = ? where id = ?', ['payg', $order->id]), 'raw pin change');
        $refused(fn () => DB::table('business_commercial_models')->where('id', $history->id)->update(['model' => 'monthly_subscription']), 'history update');
        $refused(fn () => DB::table('business_commercial_models')->where('id', $history->id)->delete(), 'history delete');
        $refused(fn () => DB::statement('truncate table business_commercial_models'), 'history truncate');

        // Everything else still works, and a same-value write is harmless.
        DB::table('restaurant_orders')->where('id', $order->id)->update(['status' => 'completed', 'commercial_model' => $order->commercial_model]);
        $this->assertSame('completed', DB::table('restaurant_orders')->where('id', $order->id)->value('status'));
    }
}
