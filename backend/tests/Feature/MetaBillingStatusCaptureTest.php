<?php

namespace Tests\Feature;

use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppMessageBillingEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Plan V1.1 §21.2 D7: the billing facts of signed Meta Cloud status webhooks are kept durably — capture only, no charges.
 * Facts are attributed to the one connection the event names, deduplicated, kept for statuses whose message is not stored
 * yet, never removed by the gateway-audit cleanup, and hold no message content or recipient number. A capture failure never
 * changes how the webhook is processed.
 */
class MetaBillingStatusCaptureTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'billing_capture_test_app_secret';

    private const RECIPIENT = '923001112233';

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([ProcessConversationMessage::class, SendWhatsAppMessage::class]);
        Http::preventStrayRequests();
        Config::set('services.meta.app_secret', self::SECRET);
        Config::set('services.meta.billing_capture_enabled', true);
    }

    private function tenant(string $phoneNumberId, string $wabaId): WhatsAppConnection
    {
        $business = app(FixtureRegistry::class)->make('restaurant_default')->build()->business;
        $business->forceFill(['name' => 'Capture '.(++$this->seq)])->save();
        $business->setFeatureOverride('meta_cloud_api', true);
        $business->save();

        return WhatsAppConnection::create([
            'business_id' => $business->id, 'session_id' => (string) $business->id, 'transport' => 'meta_cloud',
            'meta_waba_id' => $wabaId, 'meta_phone_number_id' => $phoneNumberId, 'phone_number_id' => $phoneNumberId,
            'meta_access_token' => 'token_'.$this->seq, 'display_phone_number' => '+92000000'.$this->seq, 'status' => 'connected',
        ]);
    }

    /** @param  list<array<string, mixed>>  $statuses */
    private function postStatuses(array $statuses, string $phoneNumberId, string $wabaId, ?string $signature = null): TestResponse
    {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => $wabaId, 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp',
            'metadata' => ['display_phone_number' => '15550000000', 'phone_number_id' => $phoneNumberId],
            'statuses' => $statuses,
        ]]]]]]);

        return $this->call('POST', '/api/v1/whatsapp/meta-webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature ?? 'sha256='.hash_hmac('sha256', $body, self::SECRET),
        ], $body);
    }

    /** @return array<string, mixed> */
    private function statusPayload(string $wamid, string $status, array $extra = []): array
    {
        return $extra + [
            'id' => $wamid, 'status' => $status, 'timestamp' => '1794441600', 'recipient_id' => self::RECIPIENT,
            'conversation' => ['id' => 'conv-1', 'expiration_timestamp' => '1794528000', 'origin' => ['type' => 'service']],
            'pricing' => ['billable' => false, 'pricing_model' => 'PMP', 'category' => 'service', 'type' => 'free_customer_service'],
        ];
    }

    private function events()
    {
        return WhatsAppMessageBillingEvent::withoutGlobalScopes()->orderBy('status')->get();
    }

    public function test_a_signed_status_keeps_its_pricing_facts_and_no_customer_data(): void
    {
        $connection = $this->tenant('pn-100', 'waba-100');

        $this->postStatuses([$this->statusPayload('wamid.cap.1', 'delivered')], 'pn-100', 'waba-100')->assertOk();

        $event = $this->events()->sole();
        $this->assertSame((string) $connection->business_id, (string) $event->business_id);
        $this->assertSame((string) $connection->id, (string) $event->whatsapp_connection_id);
        $this->assertSame(['pn-100', 'wamid.cap.1', 'delivered'], [$event->phone_number_id, $event->provider_message_id, $event->status]);
        $this->assertSame([false, 'PMP', 'service', 'free_customer_service'], [$event->billable, $event->pricing_model, $event->pricing_category, $event->pricing_type]);
        $this->assertSame(['conv-1', 'service'], [$event->conversation_id, $event->conversation_origin_type]);
        $this->assertSame('2026-11-12 00:00:00', $event->provider_status_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-13 00:00:00', $event->conversation_expires_at->format('Y-m-d H:i:s'));
        $this->assertSame(WhatsAppMessageBillingEvent::CAPTURE_VERSION, $event->capture_version);

        $this->assertSame(64, strlen((string) $event->recipient_hash));
        $this->assertSame('92', $event->recipient_country_code, 'Phase 5: the market (calling code) is kept, never the number');
        $this->assertStringNotContainsString(self::RECIPIENT, json_encode($event->getAttributes()));
        // The set of columns, not their order (an added column lands last on SQLite, which ignores ->after()).
        $expected = ['id', 'business_id', 'whatsapp_connection_id', 'phone_number_id', 'provider_message_id', 'status', 'provider_status_at', 'billable', 'pricing_model',
            'pricing_category', 'pricing_type', 'conversation_id', 'conversation_origin_type', 'conversation_expires_at', 'recipient_hash', 'recipient_country_code', 'error_codes',
            'capture_version', 'evidence_hash', 'received_at'];
        $actual = Schema::getColumnListing('whatsapp_message_billing_events');
        sort($expected);
        sort($actual);
        $this->assertSame($expected, $actual, 'no column may hold message content, names or amounts');
    }

    public function test_retries_are_deduplicated_and_each_status_is_kept_once(): void
    {
        $this->tenant('pn-200', 'waba-200');
        $sent = $this->statusPayload('wamid.cap.2', 'sent');
        $delivered = $this->statusPayload('wamid.cap.2', 'delivered', ['pricing' => ['billable' => true, 'pricing_model' => 'PMP', 'category' => 'utility', 'type' => 'regular']]);

        $this->postStatuses([$delivered], 'pn-200', 'waba-200')->assertOk(); // out of order: delivered first
        $this->postStatuses([$sent], 'pn-200', 'waba-200')->assertOk();
        $this->postStatuses([$delivered, $delivered], 'pn-200', 'waba-200')->assertOk(); // Meta retry, duplicated in one payload
        $this->postStatuses([$this->statusPayload('wamid.cap.2', 'read')], 'pn-200', 'waba-200')->assertOk();

        $this->assertSame(['delivered', 'read', 'sent'], $this->events()->pluck('status')->all());
        $this->assertTrue($this->events()->firstWhere('status', 'delivered')->billable);
        $this->assertSame('utility', $this->events()->firstWhere('status', 'delivered')->pricing_category);
    }

    public function test_a_status_for_a_message_not_stored_yet_is_still_captured(): void
    {
        $connection = $this->tenant('pn-300', 'waba-300');
        $this->assertFalse(Message::withoutGlobalScopes()->where('whatsapp_message_id', 'wamid.cap.orphan')->exists());

        $this->postStatuses([$this->statusPayload('wamid.cap.orphan', 'delivered')], 'pn-300', 'waba-300')->assertOk();

        $this->assertSame('wamid.cap.orphan', $this->events()->sole()->provider_message_id);
        $this->assertSame((string) $connection->business_id, (string) $this->events()->sole()->business_id);
    }

    public function test_failed_statuses_keep_error_codes_but_not_error_text(): void
    {
        $this->tenant('pn-400', 'waba-400');

        $this->postStatuses([$this->statusPayload('wamid.cap.4', 'failed', [
            'errors' => [['code' => 131026, 'title' => 'Message undeliverable', 'message' => 'Customer said: secret text', 'error_data' => ['details' => 'x']]],
        ])], 'pn-400', 'waba-400')->assertOk();

        $event = $this->events()->sole();
        $this->assertSame([131026], $event->error_codes);
        $this->assertStringNotContainsString('secret text', json_encode($event->getAttributes()));
        $this->assertStringNotContainsString('undeliverable', json_encode($event->getAttributes()));
    }

    public function test_an_unsigned_or_unattributable_status_is_not_captured(): void
    {
        $this->tenant('pn-500', 'waba-500');

        $this->postStatuses([$this->statusPayload('wamid.cap.5', 'delivered')], 'pn-500', 'waba-500', 'sha256=forged')->assertStatus(403);
        $this->postStatuses([$this->statusPayload('wamid.cap.6', 'delivered')], 'pn-unknown', 'waba-500')->assertOk();

        $this->assertCount(0, $this->events());
    }

    public function test_facts_are_attributed_only_to_the_tenant_that_owns_the_number(): void
    {
        $a = $this->tenant('pn-600', 'waba-600');
        $b = $this->tenant('pn-601', 'waba-601');

        $this->postStatuses([$this->statusPayload('wamid.cap.7', 'delivered')], 'pn-600', 'waba-600')->assertOk();

        $this->assertSame([(string) $a->business_id], $this->events()->pluck('business_id')->map(fn ($id) => (string) $id)->all());
        $this->assertSame(0, WhatsAppMessageBillingEvent::withoutGlobalScopes()->where('business_id', $b->business_id)->count());
    }

    public function test_nothing_is_captured_while_the_switch_is_off(): void
    {
        Config::set('services.meta.billing_capture_enabled', false);
        $this->tenant('pn-700', 'waba-700');

        $this->postStatuses([$this->statusPayload('wamid.cap.8', 'delivered')], 'pn-700', 'waba-700')->assertOk();

        $this->assertCount(0, $this->events());
    }

    public function test_a_capture_failure_does_not_change_webhook_processing(): void
    {
        $connection = $this->tenant('pn-800', 'waba-800');
        $inbound = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => 'waba-800', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '15550000000', 'phone_number_id' => 'pn-800'],
            'contacts' => [['profile' => ['name' => 'Customer'], 'wa_id' => self::RECIPIENT]],
            'messages' => [['from' => self::RECIPIENT, 'id' => 'wamid.cap.in', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'menu']]],
        ]]]]]]);
        $this->call('POST', '/api/v1/whatsapp/meta-webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $inbound, self::SECRET),
        ], $inbound)->assertOk();
        $conversationId = Message::withoutGlobalScopes()->where('whatsapp_message_id', 'wamid.cap.in')->value('conversation_id');
        $this->assertNotNull($conversationId);
        $message = Message::withoutGlobalScopes()->forceCreate([
            'business_id' => $connection->business_id, 'conversation_id' => $conversationId, 'direction' => 'outbound', 'sender_type' => 'bot',
            'message_type' => 'text', 'content' => 'Your order is ready', 'status' => 'sent', 'whatsapp_message_id' => 'wamid.cap.9',
        ]);
        Schema::drop('whatsapp_message_billing_events'); // e.g. switch turned on before the migration ran
        Log::spy();

        $this->postStatuses([$this->statusPayload('wamid.cap.9', 'delivered')], 'pn-800', 'waba-800')->assertOk();

        $this->assertSame('delivered', $message->fresh()->status);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $msg, array $context = []) => str_starts_with($msg, 'META_BILLING_CAPTURE_FAILED')
            && ! str_contains(json_encode($context), self::RECIPIENT))->once();
    }

    public function test_the_gateway_audit_cleanup_does_not_remove_billing_facts(): void
    {
        $this->tenant('pn-900', 'waba-900');
        $this->postStatuses([$this->statusPayload('wamid.cap.10', 'delivered')], 'pn-900', 'waba-900')->assertOk();
        WhatsAppMessageBillingEvent::withoutGlobalScopes()->update(['received_at' => now()->subDays(200)]);

        $this->artisan('whatsapp:prune-gateway-events')->assertSuccessful();

        $this->assertCount(1, $this->events());
    }
}
