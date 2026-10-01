<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $legacyItems = $this->validatedLegacyFinalizedItems();

        Schema::table('business_billing_statements', function (Blueprint $table): void {
            $table->timestamp('due_at')->nullable()->after('finalized_at')->index();
        });

        Schema::create('business_billing_statement_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_billing_statement_id')->constrained('business_billing_statements')->cascadeOnDelete();
            $table->foreignUuid('order_billing_entry_id')->constrained('order_billing_entries')->restrictOnDelete();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('restaurant_order_id')->constrained('restaurant_orders')->restrictOnDelete();
            $table->string('order_number_snapshot', 64);
            $table->unsignedBigInteger('eligible_value_minor');
            $table->unsignedBigInteger('fee_amount_minor');
            $table->string('currency', 3);
            $table->timestamps();

            // Membership rows are created only while atomically finalizing a
            // statement. This unique key is the database double-billing guard.
            $table->unique('order_billing_entry_id');
            $table->index(['business_billing_statement_id', 'created_at'], 'statement_items_statement_created_index');
            $table->index(['business_id', 'restaurant_order_id'], 'statement_items_business_order_index');
        });

        if ($legacyItems !== []) {
            DB::table('business_billing_statement_items')->insert($legacyItems);
        }

        $paymentTermsDays = max(0, (int) config('commercial_billing.payment_terms_days', 7));
        DB::table('business_billing_statements')
            ->where('statement_status', 'finalized')
            ->whereNull('due_at')
            ->orderBy('id')
            ->eachById(function ($statement) use ($paymentTermsDays): void {
                DB::table('business_billing_statements')->where('id', $statement->id)->update([
                    'due_at' => Carbon::parse($statement->period_end)->addDays($paymentTermsDays),
                ]);
            }, 100, 'id', 'id');
    }

    public function down(): void
    {
        Schema::dropIfExists('business_billing_statement_items');

        Schema::table('business_billing_statements', function (Blueprint $table): void {
            $table->dropIndex('business_billing_statements_due_at_index');
            $table->dropColumn('due_at');
        });
    }

    /** @return array<int, array<string, mixed>> */
    private function validatedLegacyFinalizedItems(): array
    {
        $claims = [];
        $items = [];
        $now = now();

        DB::table('business_billing_statements')
            ->where('statement_status', 'finalized')
            ->orderBy('id')
            ->eachById(function ($statement) use (&$claims, &$items, $now): void {
                $snapshot = is_string($statement->entry_snapshot)
                    ? json_decode($statement->entry_snapshot, true)
                    : $statement->entry_snapshot;

                foreach (is_array($snapshot) ? $snapshot : [] as $entryId) {
                    if (! is_string($entryId) || $entryId === '') {
                        throw new RuntimeException("Finalized commercial statement {$statement->id} contains an invalid entry snapshot.");
                    }
                    if (isset($claims[$entryId])) {
                        throw new RuntimeException("Order billing entry {$entryId} is already present in finalized statement {$claims[$entryId]} and cannot also belong to {$statement->id}.");
                    }

                    $entry = DB::table('order_billing_entries')->where('id', $entryId)->first();
                    if (! $entry || $entry->business_id !== $statement->business_id) {
                        throw new RuntimeException("Finalized commercial statement {$statement->id} references a missing or cross-business order billing entry {$entryId}.");
                    }

                    $claims[$entryId] = $statement->id;
                    $items[] = [
                        'id' => (string) Str::uuid(),
                        'business_billing_statement_id' => $statement->id,
                        'order_billing_entry_id' => $entry->id,
                        'business_id' => $entry->business_id,
                        'restaurant_order_id' => $entry->restaurant_order_id,
                        'order_number_snapshot' => $entry->order_number_snapshot,
                        'eligible_value_minor' => $entry->eligible_value_minor,
                        'fee_amount_minor' => $entry->fee_amount_minor,
                        'currency' => $entry->currency,
                        'created_at' => $statement->finalized_at ?? $now,
                        'updated_at' => $statement->finalized_at ?? $now,
                    ];
                }
            }, 100, 'id', 'id');

        return $items;
    }
};
