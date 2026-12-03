<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * A chat the team took over and then left quiet goes back to the assistant after 30 minutes; a chat the assistant handed over that
 * nobody opened yet keeps waiting for a person. The dashboard reminder (15 minutes) reads humanLastActivityAt from the API.
 */
class ConversationIdleTakeoverTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private string $token;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->business = Business::create(['name' => 'Grill Station', 'slug' => 'grill-station', 'type' => 'restaurant']);
        BusinessMember::create(['business_id' => $this->business->id, 'user_id' => $user->id, 'role' => 'owner']);
        $this->token = $user->createToken('test')->plainTextToken;
        $this->customer = Customer::create(['business_id' => $this->business->id, 'name' => 'Fahad', 'phone' => '+923001234567']);
    }

    private function chat(array $attributes = []): Conversation
    {
        return Conversation::create($attributes + [
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
            'ai_status' => 'normal',
        ]);
    }

    private function api(string $method, string $uri, array $data = [])
    {
        return $this->withHeader('Authorization', "Bearer {$this->token}")->json($method, $uri, $data);
    }

    public function test_taking_over_starts_the_clock_and_handing_back_clears_it(): void
    {
        $chat = $this->chat();

        $this->api('POST', "/api/v1/conversations/{$chat->id}/takeover")->assertOk();
        $this->assertNotNull($chat->fresh()->human_last_activity_at);

        $listed = collect($this->api('GET', '/api/v1/conversations')->assertOk()->json('data'))->firstWhere('id', $chat->id);
        $this->assertNotNull($listed['humanLastActivityAt'], 'the dashboard reads this to remind the team after 15 minutes');

        $this->api('POST', "/api/v1/conversations/{$chat->id}/return-to-ai")->assertOk();
        $this->assertNull($chat->fresh()->human_last_activity_at);
        $listed = collect($this->api('GET', '/api/v1/conversations')->assertOk()->json('data'))->firstWhere('id', $chat->id);
        $this->assertNull($listed['humanLastActivityAt']);
    }

    public function test_a_reply_from_the_team_keeps_the_chat_from_going_back(): void
    {
        Queue::fake();
        $chat = $this->chat(['handling_mode' => 'human', 'human_last_activity_at' => now()->subMinutes(40)]);

        $this->api('POST', "/api/v1/conversations/{$chat->id}/messages", ['content' => 'Yes please say', 'client_message_id' => 'c-1'])->assertSuccessful();

        $this->assertTrue($chat->fresh()->human_last_activity_at->greaterThan(now()->subMinute()));
        $this->artisan('conversations:return-idle-takeovers')->assertSuccessful();
        $this->assertSame('human', $chat->fresh()->handling_mode, 'the team just replied, so the chat stays with them');
    }

    public function test_a_chat_quiet_for_30_minutes_goes_back_to_the_assistant_and_says_so_in_the_chat(): void
    {
        $quiet = $this->chat(['handling_mode' => 'human', 'human_last_activity_at' => now()->subMinutes(31)]);
        $fresh = $this->chat(['handling_mode' => 'human', 'human_last_activity_at' => now()->subMinutes(10)]);

        $this->artisan('conversations:return-idle-takeovers')->assertSuccessful();

        $this->assertSame('ai', $quiet->fresh()->handling_mode);
        $this->assertNull($quiet->fresh()->human_last_activity_at);
        $this->assertSame('human', $fresh->fresh()->handling_mode);
        $this->assertTrue(Message::where('conversation_id', $quiet->id)->where('message_type', 'system_event')->where('content', 'like', '%No reply from the restaurant team for 30 minutes%')->exists());
        $this->assertFalse(Message::where('conversation_id', $fresh->id)->where('message_type', 'system_event')->exists());
    }

    public function test_a_chat_the_assistant_handed_over_and_nobody_opened_keeps_waiting_for_a_person(): void
    {
        $waiting = $this->chat(['handling_mode' => 'human', 'ai_status' => 'needs_attention', 'human_last_activity_at' => null]);
        Conversation::withoutGlobalScopes()->where('id', $waiting->id)->update(['updated_at' => now()->subHours(5)]);

        $this->artisan('conversations:return-idle-takeovers')->assertSuccessful();

        $this->assertSame('human', $waiting->fresh()->handling_mode);
        $this->assertSame('needs_attention', $waiting->fresh()->ai_status);
    }

    public function test_a_chat_taken_over_before_the_clock_existed_is_judged_by_its_last_change(): void
    {
        $old = $this->chat(['handling_mode' => 'human']);
        Conversation::withoutGlobalScopes()->where('id', $old->id)->update(['updated_at' => now()->subHours(3), 'human_last_activity_at' => null]);

        $this->artisan('conversations:return-idle-takeovers')->assertSuccessful();

        $this->assertSame('ai', $old->fresh()->handling_mode);
    }

    public function test_chats_the_assistant_is_handling_and_paused_chats_are_left_alone_and_a_dry_run_changes_nothing(): void
    {
        $ai = $this->chat();
        $paused = $this->chat(['handling_mode' => 'ai_paused']);
        $quiet = $this->chat(['handling_mode' => 'human', 'human_last_activity_at' => now()->subHour()]);

        $this->artisan('conversations:return-idle-takeovers', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame('human', $quiet->fresh()->handling_mode);

        $this->artisan('conversations:return-idle-takeovers')->assertSuccessful();
        $this->assertSame('ai', $ai->fresh()->handling_mode);
        $this->assertSame('ai_paused', $paused->fresh()->handling_mode);
        $this->assertSame('ai', $quiet->fresh()->handling_mode);
    }

    public function test_the_command_is_scheduled_every_five_minutes(): void
    {
        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'conversations:return-idle-takeovers'));

        $this->assertNotNull($event);
        $this->assertSame('*/5 * * * *', $event->expression);
    }
}
