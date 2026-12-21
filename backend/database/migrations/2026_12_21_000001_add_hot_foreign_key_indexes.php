<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for foreign keys the hot reads filter on (QA-PERF-3). `foreignUuid()->constrained()` adds a constraint but no index on
 * PostgreSQL, so the orders poll scanned every tenant's order lines. Adds only what is missing (safe to re-run); never drops or
 * changes an existing index. On PostgreSQL these are plain CREATE INDEX statements (the tables are small today).
 */
return new class extends Migration
{
    /** @var array<string, array<string, list<string>>> table => index name => columns */
    private const INDEXES = [
        'restaurant_order_items' => ['restaurant_order_items_restaurant_order_id_index' => ['restaurant_order_id']],
        'menu_items' => ['menu_items_business_id_sort_order_index' => ['business_id', 'sort_order']],
        'restaurant_orders' => [
            'restaurant_orders_customer_id_index' => ['customer_id'],
            'restaurant_orders_conversation_id_index' => ['conversation_id'],
        ],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            foreach ($indexes as $name => $columns) {
                if (Schema::hasIndex($table, $name) || Schema::hasIndex($table, $columns)) {
                    continue;
                }
                Schema::table($table, function (Blueprint $blueprint) use ($columns, $name) {
                    $blueprint->index($columns, $name);
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            foreach ($indexes as $name => $columns) {
                if (Schema::hasIndex($table, $name)) {
                    Schema::table($table, function (Blueprint $blueprint) use ($name) {
                        $blueprint->dropIndex($name);
                    });
                }
            }
        }
    }
};
