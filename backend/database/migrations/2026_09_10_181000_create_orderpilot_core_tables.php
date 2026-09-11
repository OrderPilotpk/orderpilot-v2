<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Businesses
        Schema::create('businesses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('type')->default('restaurant'); // restaurant, salon, ecommerce, clinic, agency, other
            $table->string('phone')->nullable();
            $table->string('currency', 3)->default('PKR');
            $table->string('timezone')->default('Asia/Karachi');
            $table->boolean('is_active')->default(true);
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        // 2. Business Members
        Schema::create('business_members', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('role')->default('operator'); // owner, manager, operator, platform_admin, platform_super_admin
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['business_id', 'user_id']);
        });

        // 3. Business Hours
        Schema::create('business_hours', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->unsignedTinyInteger('day_of_week'); // 0=Sunday..6=Saturday
            $table->time('open_time')->default('09:00:00');
            $table->time('close_time')->default('22:00:00');
            $table->boolean('is_closed')->default(false);
            $table->timestamps();

            $table->unique(['business_id', 'day_of_week']);
        });

        // 4. WhatsApp Connections
        Schema::create('whatsapp_connections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('phone_number_id')->nullable();
            $table->string('display_phone_number')->nullable();
            $table->string('status')->default('disconnected'); // disconnected, pairing, connected, suspended
            $table->string('transport')->default('baileys'); // baileys, metacloud
            $table->timestamp('last_connected_at')->nullable();
            $table->timestamps();
        });

        // 5. WhatsApp Session Secrets (encrypted credentials)
        Schema::create('whatsapp_session_secrets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('connection_id')->constrained('whatsapp_connections')->cascadeOnDelete();
            $table->text('encrypted_creds')->nullable();
            $table->text('encrypted_keys')->nullable();
            $table->timestamps();
        });

        // 6. WhatsApp Gateway Events (idempotency & debug log)
        Schema::create('whatsapp_gateway_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('event_type');
            $table->string('gateway_message_id')->nullable()->index();
            $table->json('payload');
            $table->string('status')->default('received'); // received, processed, failed
            $table->timestamps();
        });

        // 7. Customers
        Schema::create('customers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('name');
            $table->string('phone')->index();
            $table->string('email')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedInteger('total_orders')->default(0);
            $table->decimal('total_spend', 12, 2)->default(0.00);
            $table->timestamp('last_active_at')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'phone']);
        });

        // 8. Conversations
        Schema::create('conversations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->string('channel')->default('whatsapp');
            $table->string('status')->default('open'); // open, waiting, closed
            $table->unsignedInteger('unread_count')->default(0);
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'status']);
        });

        // 9. Messages
        Schema::create('messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->string('direction'); // inbound, outbound
            $table->string('sender_type'); // customer, agent, bot
            $table->text('content');
            $table->string('message_type')->default('text'); // text, image, audio, document
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        // 10. Menu Categories (Restaurant)
        Schema::create('menu_categories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // 11. Menu Items (Restaurant)
        Schema::create('menu_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('category_id')->constrained('menu_categories')->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->decimal('price', 10, 2)->default(0.00);
            $table->string('image_url')->nullable();
            $table->boolean('is_available')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        // 12. Menu Item Variants
        Schema::create('menu_item_variants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('item_id')->constrained('menu_items')->cascadeOnDelete();
            $table->string('name'); // Small, Medium, Large
            $table->decimal('price_override', 10, 2)->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        // 13. Menu Item Add-ons
        Schema::create('menu_item_add_ons', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('item_id')->constrained('menu_items')->cascadeOnDelete();
            $table->string('name'); // Extra Cheese, Fries
            $table->decimal('price', 10, 2)->default(0.00);
            $table->boolean('is_available')->default(true);
            $table->timestamps();
        });

        // 14. Knowledge Sources
        Schema::create('knowledge_sources', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('name');
            $table->string('type'); // faq, document, business_info, instructions, website
            $table->string('status')->default('ready'); // pending, indexing, ready, failed
            $table->json('config')->nullable();
            $table->timestamps();
        });

        // 15. Knowledge FAQs
        Schema::create('knowledge_faqs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('source_id')->nullable()->constrained('knowledge_sources')->cascadeOnDelete();
            $table->text('question');
            $table->text('answer');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // 16. Knowledge Chunks (vector embeddings storage)
        Schema::create('knowledge_chunks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('source_id')->constrained('knowledge_sources')->cascadeOnDelete();
            $table->text('content');
            $table->unsignedInteger('chunk_index')->default(0);
            $table->json('metadata')->nullable();
            $table->text('embedding')->nullable(); // Vector embedding stored as json or text, pgvector castable
            $table->timestamps();
        });

        // 17. AI Runs
        Schema::create('ai_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->foreignUuid('message_id')->nullable()->constrained('messages')->nullOnDelete();
            $table->string('status')->default('completed'); // running, completed, failed
            $table->unsignedInteger('prompt_tokens')->default(0);
            $table->unsignedInteger('completion_tokens')->default(0);
            $table->unsignedInteger('latency_ms')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamps();
        });

        // 18. AI Tool Calls
        Schema::create('ai_tool_calls', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('ai_run_id')->constrained('ai_runs')->cascadeOnDelete();
            $table->string('tool_name');
            $table->json('input')->nullable();
            $table->json('output')->nullable();
            $table->string('status')->default('success'); // success, failed
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_tool_calls');
        Schema::dropIfExists('ai_runs');
        Schema::dropIfExists('knowledge_chunks');
        Schema::dropIfExists('knowledge_faqs');
        Schema::dropIfExists('knowledge_sources');
        Schema::dropIfExists('menu_item_add_ons');
        Schema::dropIfExists('menu_item_variants');
        Schema::dropIfExists('menu_items');
        Schema::dropIfExists('menu_categories');
        Schema::dropIfExists('messages');
        Schema::dropIfExists('conversations');
        Schema::dropIfExists('customers');
        Schema::dropIfExists('whatsapp_gateway_events');
        Schema::dropIfExists('whatsapp_session_secrets');
        Schema::dropIfExists('whatsapp_connections');
        Schema::dropIfExists('business_hours');
        Schema::dropIfExists('business_members');
        Schema::dropIfExists('businesses');
    }
};
