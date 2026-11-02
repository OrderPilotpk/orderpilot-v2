<?php

namespace Tests\Feature;

use App\Console\Commands\ScrubOldMessagesCommand;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppGatewayEvent;
use App\Services\SensitiveDataRedactor;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Customer data in the audit trail and logs: no message text, names, raw Meta objects or full phone
 * numbers; old audit events and old message text are removed on a schedule.
 */
class CustomerDataPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->business = Business::create(['name' => 'Burger Bar', 'slug' => 'burger-bar', 'type' => 'restaurant', 'plan' => 'Pro', 'ai_enabled' => true]);
        $customer = Customer::create(['business_id' => $this->business->id, 'name' => 'Hamza Tariq', 'phone' => '+923001239988']);
        $this->conversation = Conversation::create(['business_id' => $this->business->id, 'customer_id' => $customer->id, 'channel' => 'whatsapp', 'handling_mode' => 'human']);
        WhatsAppConnection::create(['business_id' => $this->business->id, 'session_id' => $this->business->id, 'status' => 'connected', 'transport' => 'baileys']);
    }

    private function sendEvent(array $payload, string $eventId): void
    {
        $secret = (string) (config('services.whatsapp_gateway.secret') ?: 'testing_gateway_secret_key_12345');
        $this->withHeader('X-Gateway-Secret', $secret)->postJson('/api/internal/v1/whatsapp/events', [
            'event_id' => $eventId,
            'event_type' => 'message.received',
            'session_id' => $this->business->id,
            'occurred_at' => now()->toISOString(),
            'payload' => $payload,
        ])->assertStatus(200);
    }

    private function auditEvent(string $id, string $status, array $payload = [], int $daysOld = 0): WhatsAppGatewayEvent
    {
        $event = WhatsAppGatewayEvent::create([
            'business_id' => $this->business->id, 'event_id' => $id, 'event_type' => 'message.received',
            'gateway_message_id' => $id, 'status' => $status, 'payload' => $payload,
        ]);
        $event->forceFill(['created_at' => now()->subDays($daysOld)])->saveQuietly();

        return $event;
    }

    public function test_the_audit_trail_keeps_ids_and_types_but_not_text_names_raw_objects_or_full_phones(): void
    {
        $this->sendEvent([
            'whatsapp_message_id' => 'wamid_priv_1',
            'from_phone' => '+923001239988',
            'remote_jid' => '923001239988@s.whatsapp.net',
            'push_name' => 'Hamza Tariq',
            'message_type' => 'text',
            'text' => 'Mera address house 5, call 03001239988',
            'content' => 'Mera address house 5, call 03001239988',
            'timestamp' => 1730550000,
            'raw' => ['key' => ['remoteJid' => '923001239988@s.whatsapp.net'], 'message' => ['conversation' => 'secret text']],
        ], 'evt_priv_1');

        $payload = WhatsAppGatewayEvent::where('event_id', 'evt_priv_1')->firstOrFail()->payload;
        $stored = json_encode($payload);

        $this->assertSame('wamid_priv_1', $payload['whatsapp_message_id']);
        $this->assertSame('text', $payload['message_type']);
        $this->assertSame(1730550000, $payload['timestamp']);
        $this->assertSame('[removed]', $payload['text']);
        $this->assertSame('[removed]', $payload['content']);
        $this->assertSame('[removed]', $payload['push_name']);
        $this->assertSame('[removed]', $payload['raw']);
        $this->assertSame('9230******88', $payload['from_phone']);
        foreach (['923001239988', '03001239988', 'Hamza', 'house 5', 'secret text'] as $leak) {
            $this->assertStringNotContainsString($leak, $stored, "audit payload leaks: {$leak}");
        }
    }

    public function test_the_real_message_and_customer_are_stored_in_full_so_the_bot_and_dashboard_keep_working(): void
    {
        $this->sendEvent([
            'whatsapp_message_id' => 'wamid_priv_2',
            'from_phone' => '+923001239988',
            'remote_jid' => '923001239988@s.whatsapp.net',
            'push_name' => 'Hamza Tariq',
            'message_type' => 'text',
            'content' => 'Zinger available hai?',
        ], 'evt_priv_2');

        $message = Message::where('whatsapp_message_id', 'wamid_priv_2')->firstOrFail();
        $this->assertSame('Zinger available hai?', $message->content);
        $this->assertSame('+923001239988', Customer::where('business_id', $this->business->id)->value('phone'));
    }

    public function test_logs_show_a_masked_phone_and_jid(): void
    {
        Log::spy();

        $this->sendEvent(['whatsapp_message_id' => 'wamid_priv_3', 'from_phone' => '+923001239988', 'remote_jid' => '120363000000000000@g.us', 'message_type' => 'text', 'text' => 'hi'], 'evt_priv_3');

        Log::shouldHaveReceived('info')->withArgs(function ($message, $context = []) {
            if ($message !== 'Gateway event ignored: non-person JID or broadcast received') {
                return false;
            }
            $json = json_encode($context);

            return ($context['phone'] ?? null) === '9230******88' && ! str_contains($json, '03001239988') && ! str_contains($json, '923001239988');
        })->once();
    }

    public function test_the_masking_helpers(): void
    {
        $this->assertSame('9230******67@s.whatsapp.net', SensitiveDataRedactor::maskPhone('923001234567@s.whatsapp.net'));
        $this->assertSame('9230******67', SensitiveDataRedactor::maskPhone('+92 300 1234567'));
        $this->assertSame('[phone]', SensitiveDataRedactor::maskPhone('12'));
        $this->assertSame('', SensitiveDataRedactor::maskPhone(null));
        $this->assertSame('9230******67', SensitiveDataRedactor::maskPhone('9230******67'), 'masking twice changes nothing');
        $this->assertSame('ts 1730550000 id wamid.HBgM123', SensitiveDataRedactor::maskPhonesIn('ts 1730550000 id wamid.HBgM123'), 'timestamps and ids are not phones');
    }

    public function test_a_database_error_message_with_the_customers_number_is_redacted_before_it_is_logged(): void
    {
        $error = new \RuntimeException('UNIQUE constraint failed: insert into "customers" (name, phone) values (Hamza, +923001239988)');

        $this->assertStringNotContainsString('923001239988', SensitiveDataRedactor::redactException($error));
    }

    public function test_events_saved_before_the_fix_are_scrubbed_once_and_the_second_run_changes_nothing(): void
    {
        $old = $this->auditEvent('evt_old_1', 'processed', [
            'whatsapp_message_id' => 'wamid_old', 'from_phone' => '+923001239988', 'text' => 'my private message', 'push_name' => 'Hamza', 'raw' => ['x' => 'y'],
        ]);

        $this->assertSame(0, Artisan::call('whatsapp:scrub-gateway-events', ['--dry-run' => true]));
        $this->assertSame('my private message', $old->fresh()->payload['text'], 'dry run changes nothing');

        Artisan::call('whatsapp:scrub-gateway-events');
        $payload = $old->fresh()->payload;
        $this->assertSame('[removed]', $payload['text']);
        $this->assertSame('9230******88', $payload['from_phone']);
        $this->assertSame('wamid_old', $payload['whatsapp_message_id']);

        Artisan::call('whatsapp:scrub-gateway-events');
        $this->assertStringContainsString('Scrubbed 0 of 1', Artisan::output());
    }

    public function test_pruning_removes_old_events_and_failed_events_only_after_90_days(): void
    {
        $this->auditEvent('p_old', 'processed', [], 20);
        $this->auditEvent('p_new', 'processed', [], 5);
        $this->auditEvent('f_mid', 'failed', [], 30);
        $this->auditEvent('f_old', 'failed', [], 100);

        Artisan::call('whatsapp:prune-gateway-events');

        $left = WhatsAppGatewayEvent::pluck('event_id')->sort()->values()->all();
        $this->assertSame(['f_mid', 'p_new'], $left);
    }

    public function test_old_message_text_and_voice_data_are_removed_but_the_rows_stay(): void
    {
        $make = function (string $content, int $daysOld, array $metadata = []) {
            $message = Message::create([
                'business_id' => $this->business->id, 'conversation_id' => $this->conversation->id, 'client_message_id' => (string) Str::uuid(),
                'direction' => 'inbound', 'sender_type' => 'customer', 'content' => $content, 'status' => 'delivered', 'metadata' => $metadata,
            ]);
            $message->forceFill(['created_at' => now()->subDays($daysOld)])->saveQuietly();

            return $message;
        };
        $old = $make('my old private message', 120, ['audio_base64' => 'AAAA', 'voice_file_path' => '/tmp/x.ogg', 'media_path' => 'whatsapp_media/b/image_1.jpg', 'media_type' => 'image']);
        $recent = $make('recent message', 10, ['audio_base64' => 'BBBB']);
        $count = Message::count();

        $this->assertSame(0, Artisan::call('messages:scrub-old', ['--dry-run' => true]));
        $this->assertSame('my old private message', $old->fresh()->content);

        Artisan::call('messages:scrub-old');

        $old = $old->fresh();
        $this->assertSame(ScrubOldMessagesCommand::PLACEHOLDER, $old->content);
        $this->assertArrayNotHasKey('audio_base64', $old->metadata);
        $this->assertArrayNotHasKey('voice_file_path', $old->metadata);
        $this->assertSame('whatsapp_media/b/image_1.jpg', $old->metadata['media_path'], 'a receipt image stays reachable for its order');
        $this->assertArrayHasKey('retention_scrubbed', $old->metadata);
        $this->assertSame('recent message', $recent->fresh()->content);
        $this->assertSame('BBBB', $recent->fresh()->metadata['audio_base64']);
        $this->assertSame($count, Message::count(), 'rows are kept');

        Artisan::call('messages:scrub-old');
        $this->assertStringContainsString('Scrubbed 0 messages', Artisan::output());
    }

    public function test_retention_can_be_switched_off_and_is_scheduled_daily(): void
    {
        config(['services.whatsapp_gateway.message_retention_days' => 0]);
        Artisan::call('messages:scrub-old');
        $this->assertStringContainsString('switched off', Artisan::output());

        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'messages:scrub-old'));
        $this->assertNotNull($event);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->onOneServer);
    }
}
