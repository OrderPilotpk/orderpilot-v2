<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void { Schema::table('conversations', fn (Blueprint $t) => $t->unsignedBigInteger('next_inbound_sequence')->default(1)); Schema::table('messages', fn (Blueprint $t) => $t->unsignedBigInteger('turn_sequence')->nullable()->index()); }
 public function down(): void { Schema::table('messages', fn (Blueprint $t) => $t->dropColumn('turn_sequence')); Schema::table('conversations', fn (Blueprint $t) => $t->dropColumn('next_inbound_sequence')); }
};
