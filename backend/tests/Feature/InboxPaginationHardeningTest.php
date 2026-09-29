<?php

namespace Tests\Feature;

use App\Domain\MultiTenancy\CurrentBusinessResolver;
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
            'slug' => 'pagination-hardened-' . uniqid(),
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
}
