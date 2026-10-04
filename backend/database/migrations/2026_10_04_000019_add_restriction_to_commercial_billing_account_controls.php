<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commercial_billing_account_controls', function (Blueprint $table): void {
            $table->boolean('is_restricted')->default(false);
            $table->timestamp('restricted_at')->nullable();
            $table->foreignUuid('restricted_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('restriction_reason', 500)->nullable();
            $table->index('is_restricted');
        });
    }

    public function down(): void
    {
        Schema::table('commercial_billing_account_controls', function (Blueprint $table): void {
            $table->dropForeign(['restricted_by_id']);
            $table->dropIndex(['is_restricted']);
            $table->dropColumn([
                'is_restricted',
                'restricted_at',
                'restricted_by_id',
                'restriction_reason',
            ]);
        });
    }
};
