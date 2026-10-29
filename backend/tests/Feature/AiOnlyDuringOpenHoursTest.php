<?php

namespace Tests\Feature;

use App\Domain\Agent\ConversationLanguage;
use App\Domain\Agent\Integration\AgentKernelRouting;
use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Evaluation\FixtureContext;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Jobs\ProcessConversationMessage;
use App\Models\Business;
use App\Models\BusinessHour;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\ConversationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ScriptedLlm;
use Tests\TestCase;

/**
 * Optional owner setting "bot only while open". Off by default; when on and the business is closed the
 * bot does not run and the customer gets the owner's fallback message (at most once an hour per chat).
 */
class AiOnlyDuringOpenHoursTest extends TestCase
{
    use RefreshDatabase;

    private const CLOSED_AT = '2026-10-29 03:00:00'; // Asia/Karachi, outside 10:00-22:00

    private const OPEN_AT = '2026-10-29 15:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Config::set('agent.kernel.enabled', true);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function at(string $localTime): void
    {
        Carbon::setTestNow(Carbon::parse($localTime, 'Asia/Karachi'));
    }

    private function restaurant(array $metadata = [], bool $withHours = true): FixtureContext
    {
        $fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        AgentKernelRouting::pin($fixture->conversation);

        $business = $fixture->business;
        $business->update(['metadata' => array_merge($business->metadata ?? [], $metadata)]);
        BusinessHour::where('business_id', $business->id)->delete();
        if ($withHours) {
            foreach (range(0, 6) as $day) {
                BusinessHour::create(['business_id' => $business->id, 'day_of_week' => $day, 'open_time' => '10:00:00', 'close_time' => '22:00:00', 'is_closed' => false]);
            }
        }

        return $fixture;
    }

    /** @return array{0: ?Message, 1: ScriptedLlm} */
    private function turn(Conversation $conversation, string $text, ?ScriptedLlm $llm = null): array
    {
        $llm ??= new ScriptedLlm([ScriptedLlm::text('Bot answer.')]);
        $this->app->instance(AiLlmClient::class, $llm);
        $engine = $this->createMock(ChatbotEngine::class);
        $engine->method('respond')->willReturn(['success' => true, 'reply' => 'legacy reply', 'used_tools' => []]);

        $conversation = $conversation->fresh();
        $inbound = app(ConversationService::class)->simulateCustomerMessage($conversation, $text);
        (new ProcessConversationMessage($conversation->id, $inbound->id))->handle($engine);

        $reply = Message::where('conversation_id', $conversation->id)->where('direction', 'outbound')
            ->where('metadata->source_message_id', (string) $inbound->id)->latest('created_at')->first();

        return [$reply, $llm];
    }

    public function test_default_is_off_so_a_closed_restaurant_is_still_answered_by_the_bot(): void
    {
        $fixture = $this->restaurant();
        $this->at(self::CLOSED_AT);

        [$reply, $llm] = $this->turn($fixture->conversation, 'Do you have pizza?');

        $this->assertSame('Bot answer.', $reply->content);
        $this->assertCount(1, $llm->requests);
    }

    public function test_when_on_and_closed_the_owners_fallback_message_is_sent_and_the_bot_does_not_run(): void
    {
        $fixture = $this->restaurant(['ai_only_during_open_hours' => true, 'fallback_message' => 'We are closed, back at 10 AM!']);
        $this->at(self::CLOSED_AT);

        [$reply, $llm] = $this->turn($fixture->conversation, 'Do you have pizza?');

        $this->assertSame('We are closed, back at 10 AM!', $reply->content);
        $this->assertSame('closed_hours_notice', $reply->metadata['error_type']);
        $this->assertSame([], $llm->requests, 'No model call, so no AI cost, while closed.');
    }

    public function test_without_a_fallback_message_a_default_notice_with_todays_hours_is_sent_in_the_chat_language(): void
    {
        $fixture = $this->restaurant(['ai_only_during_open_hours' => true]);
        $this->at(self::CLOSED_AT);

        [$reply] = $this->turn($fixture->conversation, 'Do you have pizza?');
        $this->assertStringContainsString('Hum abhi band hain', $reply->content);
        $this->assertStringContainsString('10:00 AM', $reply->content);
        $this->assertStringContainsString('10:00 PM', $reply->content);

        $english = $this->restaurant(['ai_only_during_open_hours' => true]);
        $english->conversation->update(['metadata' => array_merge($english->conversation->metadata ?? [], [ConversationLanguage::METADATA_KEY => ['language' => 'english', 'message_id' => 'x']])]);
        [$reply] = $this->turn($english->conversation, 'Are you open?');
        $this->assertStringStartsWith('We are closed right now.', $reply->content);
    }

    public function test_the_default_notice_works_with_the_language_the_bot_itself_recorded(): void
    {
        $fixture = $this->restaurant(['ai_only_during_open_hours' => true]);
        $this->at(self::OPEN_AT);
        $this->turn($fixture->conversation, 'Do you have pizza and what are your timings please?');
        $this->assertIsArray($fixture->conversation->fresh()->metadata[ConversationLanguage::METADATA_KEY], 'The bot stores the language as an array.');

        Carbon::setTestNow(Carbon::parse(self::CLOSED_AT, 'Asia/Karachi')->addDay());
        [$reply, $llm] = $this->turn($fixture->conversation, 'Are you open now?');

        $this->assertSame('closed_hours_notice', $reply->metadata['error_type']);
        $this->assertStringStartsWith('We are closed right now.', $reply->content);
        $this->assertSame([], $llm->requests);
    }

    public function test_when_on_and_open_the_bot_answers_normally(): void
    {
        $fixture = $this->restaurant(['ai_only_during_open_hours' => true, 'fallback_message' => 'We are closed.']);
        $this->at(self::OPEN_AT);

        [$reply, $llm] = $this->turn($fixture->conversation, 'Do you have pizza?');

        $this->assertSame('Bot answer.', $reply->content);
        $this->assertCount(1, $llm->requests);
    }

    public function test_the_closed_notice_is_sent_once_an_hour_per_chat(): void
    {
        $fixture = $this->restaurant(['ai_only_during_open_hours' => true, 'fallback_message' => 'We are closed.']);
        $this->at(self::CLOSED_AT);

        [$first] = $this->turn($fixture->conversation, 'hello');
        [$second, $llm] = $this->turn($fixture->conversation, 'anyone there?');
        $this->assertNotNull($first);
        $this->assertNull($second, 'Same hour: stay silent instead of repeating the notice.');
        $this->assertSame([], $llm->requests);

        Carbon::setTestNow(Carbon::parse(self::CLOSED_AT, 'Asia/Karachi')->addMinutes(61));
        [$third] = $this->turn($fixture->conversation, 'still closed?');
        $this->assertSame('We are closed.', $third->content);
    }

    public function test_unknown_hours_never_block_the_bot(): void
    {
        $fixture = $this->restaurant(['ai_only_during_open_hours' => true, 'fallback_message' => 'We are closed.'], withHours: false);
        $this->at(self::CLOSED_AT);

        [$reply, $llm] = $this->turn($fixture->conversation, 'Do you have pizza?');

        $this->assertSame('Bot answer.', $reply->content);
        $this->assertCount(1, $llm->requests);
    }

    public function test_a_day_marked_closed_counts_as_closed(): void
    {
        $fixture = $this->restaurant(['ai_only_during_open_hours' => true, 'fallback_message' => 'We are closed.']);
        BusinessHour::where('business_id', $fixture->business->id)->update(['is_closed' => true]);
        $this->at(self::OPEN_AT);

        [$reply] = $this->turn($fixture->conversation, 'Do you have pizza?');

        $this->assertSame('We are closed.', $reply->content);
    }

    public function test_the_setting_is_saved_and_returned_through_the_workspace_api(): void
    {
        $user = User::factory()->create();
        $business = Business::create(['name' => 'Toggle Cafe', 'slug' => 'toggle-'.uniqid(), 'type' => 'restaurant']);
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => 'owner']);
        $token = $user->createToken('t')->plainTextToken;
        $api = fn () => $this->withHeader('Authorization', "Bearer {$token}")->withHeader('X-Business-Id', $business->id);

        $this->assertFalse($api()->getJson('/api/v1/workspace')->json('data.ai_only_during_open_hours'));

        $api()->patchJson('/api/v1/workspace', ['ai_only_during_open_hours' => true])->assertOk();
        $this->assertTrue($api()->getJson('/api/v1/workspace')->json('data.ai_only_during_open_hours'));

        $api()->patchJson('/api/v1/workspace', ['ai_only_during_open_hours' => false])->assertOk();
        $this->assertFalse($api()->getJson('/api/v1/workspace')->json('data.ai_only_during_open_hours'));

        $api()->patchJson('/api/v1/workspace', ['ai_only_during_open_hours' => 'maybe'])->assertStatus(422);
    }
}
