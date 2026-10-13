<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InboxPaginationHardeningTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private User $user;

    private string $token;

    private Customer $customer;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::create([
            'name' => 'Pagination Hardened Cafe',
            'slug' => 'pagination-hardened-'.uniqid(),
            'type' => 'restaurant',
            'plan' => 'Pro',
            'is_active' => true,
            'capabilities' => ['inbox', 'menu', 'orders', 'customers', 'whatsapp_gateway'],
        ]);

        $this->user = User::factory()->create(['name' => 'Owner']);

        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->user->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $this->token = $this->user->createToken('test', ['*'])->plainTextToken;

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Inbox Customer',
            'phone' => '+923001234567',
        ]);

        $this->conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'channel' => 'whatsapp',
            'remote_jid' => '923001234567@s.whatsapp.net',
            'status' => 'open',
            'handling_mode' => 'human',
        ]);
    }

    /**
     * Requirement 4: Requesting page=1 on a 75+ message conversation returns the latest 50 messages
     * ordered chronologically ascending.
     */
    public function test_page_1_returns_latest_50_messages_in_chronological_ascending_order()
    {
        // Seed 80 messages into conversation
        $baseTime = now()->subHours(2);
        for ($i = 1; $i <= 80; $i++) {
            Message::create([
                'business_id' => $this->business->id,
                'conversation_id' => $this->conversation->id,
                'client_message_id' => "msg_seed_{$i}",
                'direction' => $i % 2 === 1 ? 'inbound' : 'outbound',
                'sender_type' => $i % 2 === 1 ? 'customer' : 'operator',
                'content' => "Message number {$i}",
                'message_type' => 'text',
                'status' => 'delivered',
                'created_at' => (clone $baseTime)->addMinutes($i),
            ]);
        }

        $response = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations/{$this->conversation->id}/messages?page=1&per_page=50");

        $response->assertStatus(200);
        $response->assertJsonPath('meta.total', 80);
        $response->assertJsonPath('meta.per_page', 50);
        $response->assertJsonPath('meta.current_page', 1);
        $response->assertJsonPath('meta.last_page', 2);

        $messages = $response->json('data');
        $this->assertCount(50, $messages);

        // Assert latest message (#80) is present
        $this->assertEquals('Message number 80', $messages[49]['content']);

        // Assert oldest message (#1) is NOT present in page 1
        $contents = collect($messages)->pluck('content')->all();
        $this->assertNotContains('Message number 1', $contents);

        // Assert response items are ordered chronologically ascending (31 through 80)
        $this->assertEquals('Message number 31', $messages[0]['content']);
        $this->assertEquals('Message number 80', $messages[49]['content']);
    }

    /**
     * Requirement 5: New inbound WhatsApp message appears on the next inbox polling cycle (page=1)
     */
    public function test_new_inbound_message_appears_on_next_page_1_polling_fetch()
    {
        // Seed 80 messages
        $baseTime = now()->subHours(2);
        for ($i = 1; $i <= 80; $i++) {
            Message::create([
                'business_id' => $this->business->id,
                'conversation_id' => $this->conversation->id,
                'client_message_id' => "msg_seed_{$i}",
                'direction' => 'inbound',
                'sender_type' => 'customer',
                'content' => "Message number {$i}",
                'message_type' => 'text',
                'status' => 'delivered',
                'created_at' => (clone $baseTime)->addMinutes($i),
            ]);
        }

        // Initial poll fetch
        $res1 = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations/{$this->conversation->id}/messages?page=1&per_page=50");
        $res1->assertStatus(200);
        $this->assertEquals('Message number 80', $res1->json('data.49.content'));

        // New inbound WhatsApp message arrives (#81)
        Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'msg_inbound_81',
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'NEW INBOUND MESSAGE 81',
            'message_type' => 'text',
            'status' => 'delivered',
            'created_at' => now(),
        ]);

        // Next poll fetch (page=1, per_page=50)
        $res2 = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations/{$this->conversation->id}/messages?page=1&per_page=50");
        $res2->assertStatus(200);
        $res2->assertJsonPath('meta.total', 81);

        $messages2 = $res2->json('data');
        $this->assertCount(50, $messages2);

        // Assert newly arrived message #81 is the last item in page 1 response
        $this->assertEquals('NEW INBOUND MESSAGE 81', $messages2[49]['content']);
        $this->assertEquals('Message number 32', $messages2[0]['content']);
    }

    /**
     * Requirement 3: Page 2 fetches remaining older history in chronological ascending order
     */
    public function test_page_2_fetches_older_history_in_chronological_ascending_order()
    {
        // Seed 80 messages
        $baseTime = now()->subHours(2);
        for ($i = 1; $i <= 80; $i++) {
            Message::create([
                'business_id' => $this->business->id,
                'conversation_id' => $this->conversation->id,
                'client_message_id' => "msg_seed_{$i}",
                'direction' => 'inbound',
                'sender_type' => 'customer',
                'content' => "Message number {$i}",
                'message_type' => 'text',
                'status' => 'delivered',
                'created_at' => (clone $baseTime)->addMinutes($i),
            ]);
        }

        $response = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations/{$this->conversation->id}/messages?page=2&per_page=50");

        $response->assertStatus(200);
        $response->assertJsonPath('meta.current_page', 2);
        $response->assertJsonPath('meta.total', 80);

        $messages = $response->json('data');
        $this->assertCount(30, $messages);

        // Oldest message (#1) IS present on page 2
        $this->assertEquals('Message number 1', $messages[0]['content']);
        $this->assertEquals('Message number 30', $messages[29]['content']);
    }

    /**
     * Requirement 1 & 3: Conversation listing is bounded and summaries exclude message history
     */
    public function test_conversation_list_bounded_loading_excludes_messages_and_includes_meta()
    {
        // Create 25 conversations
        for ($i = 1; $i <= 25; $i++) {
            $c = Customer::create([
                'business_id' => $this->business->id,
                'name' => "Customer {$i}",
                'phone' => "+9230011100{$i}",
                'delivery_area' => "Area {$i}",
            ]);
            $conv = Conversation::create([
                'business_id' => $this->business->id,
                'customer_id' => $c->id,
                'channel' => 'whatsapp',
                'status' => 'open',
                'handling_mode' => 'ai',
                'last_message_preview' => "Preview {$i}",
                'last_message_at' => now()->subMinutes(30 - $i),
            ]);
            Message::create([
                'business_id' => $this->business->id,
                'conversation_id' => $conv->id,
                'client_message_id' => "msg_{$i}",
                'direction' => 'inbound',
                'sender_type' => 'customer',
                'content' => "Historical message for conv {$i}",
                'status' => 'delivered',
            ]);
        }

        $res = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/conversations?page=1&per_page=20&filter=all');

        $res->assertStatus(200);
        $res->assertJsonPath('meta.current_page', 1);
        $res->assertJsonPath('meta.per_page', 20);
        $res->assertJsonPath('meta.last_page', 2);
        $this->assertGreaterThanOrEqual(26, $res->json('meta.total'));

        $items = $res->json('data');
        $this->assertCount(20, $items);

        // Crucial invariant: conversation summary must NOT contain messages array or eager-loaded message history
        foreach ($items as $item) {
            $this->assertArrayNotHasKey('messages', $item, 'Conversation summary must not include message history');
            $this->assertArrayHasKey('id', $item);
            $this->assertArrayHasKey('customerName', $item);
            $this->assertArrayHasKey('lastMessage', $item);
        }
    }

    /**
     * Requirement 2: Server-side search by customer name, phone, and delivery area
     */
    public function test_conversation_search_by_name_phone_and_area()
    {
        $custTarget = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Farhan Qureshi',
            'phone' => '+923459998877',
            'delivery_area' => 'Gulberg III',
            'delivery_address' => 'House 42 Street 12 Block B',
        ]);
        $convTarget = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $custTarget->id,
            'channel' => 'whatsapp',
            'status' => 'open',
            'handling_mode' => 'human',
            'last_message_preview' => 'Order inquiry',
            'last_message_at' => now(),
        ]);

        // 1. Search by name
        $resName = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/conversations?page=1&per_page=20&search=Farhan');
        $resName->assertStatus(200);
        $this->assertContains($convTarget->id, collect($resName->json('data'))->pluck('id')->all());

        // 2. Search by phone
        $resPhone = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/conversations?page=1&per_page=20&search=9998877');
        $resPhone->assertStatus(200);
        $this->assertContains($convTarget->id, collect($resPhone->json('data'))->pluck('id')->all());

        // 3. Search by delivery_area (canonical column)
        $resArea = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/conversations?page=1&per_page=20&search=Gulberg');
        $resArea->assertStatus(200);
        $this->assertContains($convTarget->id, collect($resArea->json('data'))->pluck('id')->all());

        // 4. Search by delivery_address (canonical column)
        $resAddress = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/conversations?page=1&per_page=20&search=Block+B');
        $resAddress->assertStatus(200);
        $this->assertContains($convTarget->id, collect($resAddress->json('data'))->pluck('id')->all());
    }

    /**
     * Requirement: Exact normalized phone lookup & preview isolation
     */
    public function test_exact_normalized_phone_lookup_and_tenant_isolation()
    {
        // Target customer with phone in canonical E.164
        $custExact = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Exact Phone Customer',
            'phone' => '+923007654321',
            'delivery_area' => 'Clifton',
        ]);
        $convExact = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $custExact->id,
            'channel' => 'whatsapp',
            'status' => 'open',
            'handling_mode' => 'ai',
            'last_message_preview' => 'Hello from exact customer',
            'last_message_at' => now(),
        ]);

        // Unrelated customer whose preview merely contains the target phone
        $custUnrelated = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Unrelated Customer',
            'phone' => '+923451112233',
            'delivery_area' => 'Defence',
        ]);
        $convUnrelated = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $custUnrelated->id,
            'channel' => 'whatsapp',
            'status' => 'open',
            'handling_mode' => 'human',
            'last_message_preview' => 'Please call my friend at 03007654321 or +923007654321',
            'last_message_at' => now()->addMinute(),
        ]);

        // 1. Phone lookup with local PK format (03007654321) matches only the exact customer, never the preview
        $resPhoneLocal = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/conversations?phone=03007654321&per_page=1');
        $resPhoneLocal->assertStatus(200);
        $this->assertCount(1, $resPhoneLocal->json('data'));
        $this->assertEquals($convExact->id, $resPhoneLocal->json('data.0.id'));
        $this->assertNotEquals($convUnrelated->id, $resPhoneLocal->json('data.0.id'));

        // 2. Phone lookup with E.164 format (+923007654321)
        $resPhoneE164 = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/conversations?phone=%2B923007654321&per_page=1');
        $resPhoneE164->assertStatus(200);
        $this->assertEquals($convExact->id, $resPhoneE164->json('data.0.id'));

        // 3. Partial phone number (0300765) does NOT return match
        $resPartial = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/conversations?phone=0300765&per_page=1');
        $resPartial->assertStatus(200);
        $this->assertCount(0, $resPartial->json('data'));

        // 4. Cross-tenant isolation: Foreign business has a customer with identical phone
        $foreignBiz = Business::create([
            'name' => 'Foreign Cafe',
            'slug' => 'foreign-cafe-'.uniqid(),
            'type' => 'restaurant',
            'is_active' => true,
        ]);
        $foreignCust = Customer::create([
            'business_id' => $foreignBiz->id,
            'name' => 'Foreign Customer',
            'phone' => '+923007654321',
        ]);
        $foreignConv = Conversation::create([
            'business_id' => $foreignBiz->id,
            'customer_id' => $foreignCust->id,
            'channel' => 'whatsapp',
            'status' => 'open',
            'handling_mode' => 'ai',
        ]);

        // When $this->business queries for this phone, it gets ONLY its own conversation, NEVER foreignConv
        $resPhoneInBiz = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/conversations?phone=03007654321&per_page=20');
        $resPhoneInBiz->assertStatus(200);
        $ids = collect($resPhoneInBiz->json('data'))->pluck('id')->all();
        $this->assertContains($convExact->id, $ids);
        $this->assertNotContains($foreignConv->id, $ids);
    }

    /**
     * Requirement 4: Deep-link summary lookup without loading messages & tenant isolation
     */
    public function test_conversation_summary_lookup_and_tenant_isolation()
    {
        Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'client_message_id' => 'msg_deep_link',
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Deep link test message',
            'status' => 'delivered',
        ]);

        // Summary lookup
        $res = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations/{$this->conversation->id}?summary=1");

        $res->assertStatus(200);
        $res->assertJsonPath('data.id', $this->conversation->id);
        $this->assertArrayNotHasKey('messages', $res->json('data'), 'Summary endpoint must not eager-load messages');

        // Lookup by customer_id filter
        $resCust = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations?customer_id={$this->customer->id}&per_page=1");
        $resCust->assertStatus(200);
        $this->assertEquals($this->conversation->id, $resCust->json('data.0.id'));

        // Tenant isolation: foreign business's conversation cannot be accessed
        $otherBusiness = Business::create([
            'name' => 'Other Cafe',
            'slug' => 'other-cafe-'.uniqid(),
            'type' => 'restaurant',
            'is_active' => true,
        ]);
        $otherCust = Customer::create([
            'business_id' => $otherBusiness->id,
            'name' => 'Other Cust',
            'phone' => '+923999999999',
        ]);
        $otherConv = Conversation::create([
            'business_id' => $otherBusiness->id,
            'customer_id' => $otherCust->id,
            'channel' => 'whatsapp',
            'status' => 'open',
            'handling_mode' => 'ai',
        ]);

        $resForeign = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/conversations/{$otherConv->id}?summary=1");

        $resForeign->assertStatus(404);
    }
}
