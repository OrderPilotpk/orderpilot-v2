<?php

namespace Tests\Feature;

use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\WhatsAppConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * An authenticated Meta event is attributed to a tenant only by the exact phone number it names.
 * A WABA can hold numbers this platform never linked (both ids are unique per connection), so it must
 * not stand in for the number, and a stored identifier is never rewritten from an inbound event.
 */
class MetaWebhookConnectionRoutingTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'routing_test_app_secret';

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([ProcessConversationMessage::class, SendWhatsAppMessage::class]);
        Http::preventStrayRequests();
        Config::set('services.meta.app_secret', self::SECRET);
    }

    private function tenant(string $name, ?string $phoneNumberId, ?string $wabaId, string $status = 'connected'): WhatsAppConnection
    {
        $business = app(FixtureRegistry::class)->make('restaurant_default')->build()->business;
        $business->forceFill(['name' => $name])->save();
        $business->setFeatureOverride('meta_cloud_api', true);
        $business->save();

        return WhatsAppConnection::create([
            'business_id' => $business->id,
            'session_id' => (string) $business->id,
            'transport' => 'meta_cloud',
            'meta_waba_id' => $wabaId,
            'meta_phone_number_id' => $phoneNumberId,
            'phone_number_id' => $phoneNumberId,
            'meta_access_token' => 'token_'.$name,
            'display_phone_number' => '+9200000'.crc32($name),
            'status' => $status,
        ]);
    }

    private function postWebhook(array $value, ?string $wabaId, array $headers = []): \Illuminate\Testing\TestResponse
    {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => $wabaId, 'changes' => [['field' => 'messages', 'value' => $value]]]]]);

        return $this->call('POST', '/api/v1/whatsapp/meta-webhook', [], [], [], $headers + [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, self::SECRET),
        ], $body);
    }

    /** Sends one inbound text addressed to $phoneNumberId in $wabaId and returns its wamid. */
    private function inbound(?string $phoneNumberId, ?string $wabaId, string $from = '923001112233', ?string $wamid = null): string
    {
        $wamid ??= 'wamid.route.'.(++$this->seq);
        $this->postWebhook([
            'messaging_product' => 'whatsapp',
            'metadata' => ['display_phone_number' => '15550000000', 'phone_number_id' => $phoneNumberId],
            'contacts' => [['profile' => ['name' => 'Customer'], 'wa_id' => $from]],
            'messages' => [['from' => $from, 'id' => $wamid, 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'menu']]],
        ], $wabaId)->assertOk();

        return $wamid;
    }

    private function statusCallback(string $wamid, string $status, ?string $phoneNumberId, ?string $wabaId): void
    {
        $this->postWebhook(array_filter([
            'messaging_product' => 'whatsapp',
            'metadata' => $phoneNumberId ? ['display_phone_number' => '15550000000', 'phone_number_id' => $phoneNumberId] : null,
            'statuses' => [['id' => $wamid, 'status' => $status, 'timestamp' => (string) now()->timestamp, 'recipient_id' => '923001112233']],
        ]), $wabaId)->assertOk();
    }

    private function lifecycle(?string $phoneNumberId, ?string $wabaId): void
    {
        $this->postWebhook(array_filter([
            'event' => 'PARTNER_REMOVED',
            'metadata' => $phoneNumberId ? ['phone_number_id' => $phoneNumberId] : null,
        ]), $wabaId)->assertOk();
    }

    private function storedFor(string $wamid): ?Message
    {
        return Message::where('whatsapp_message_id', $wamid)->first();
    }

    private function ids(WhatsAppConnection $connection): array
    {
        $fresh = $connection->fresh();

        return [$fresh->meta_phone_number_id, $fresh->meta_waba_id, $fresh->phone_number_id, $fresh->status];
    }

    // ---- Routing: the exact number decides

    public function test_each_number_routes_to_its_own_tenant_and_keeps_its_identifiers(): void
    {
        $a = $this->tenant('alpha', 'pn_A', 'waba_X');
        $b = $this->tenant('bravo', 'pn_B', 'waba_Y');

        $wamidA = $this->inbound('pn_A', 'waba_X', '923001110001');
        $wamidB = $this->inbound('pn_B', 'waba_Y', '923001110002');

        $this->assertSame((string) $a->business_id, (string) $this->storedFor($wamidA)->business_id);
        $this->assertSame((string) $b->business_id, (string) $this->storedFor($wamidB)->business_id);
        $this->assertSame(1, $this->customerConversations($a));
        $this->assertSame(1, $this->customerConversations($b));
        $this->assertSame(['pn_A', 'waba_X', 'pn_A', 'connected'], $this->ids($a));
        $this->assertSame(['pn_B', 'waba_Y', 'pn_B', 'connected'], $this->ids($b));
    }

    /** A WABA can hold numbers this platform never linked (the ids are unique per connection). */
    public function test_an_unlinked_number_in_a_linked_waba_is_ignored_and_does_not_repoint_the_tenant(): void
    {
        $a = $this->tenant('alpha', 'pn_A', 'waba_X');

        $wamid = $this->inbound('pn_SIBLING', 'waba_X');

        $this->assertNull($this->storedFor($wamid), 'The WABA alone must not claim another number.');
        $this->assertSame(0, $this->customerConversations($a));
        $this->assertSame(['pn_A', 'waba_X', 'pn_A', 'connected'], $this->ids($a));

        // The tenant's own number keeps working afterwards.
        $this->assertNotNull($this->storedFor($this->inbound('pn_A', 'waba_X')));
        $this->assertSame(['pn_A', 'waba_X', 'pn_A', 'connected'], $this->ids($a));
    }

    public function test_one_tenants_number_with_another_tenants_waba_is_ignored(): void
    {
        $a = $this->tenant('alpha', 'pn_A', 'waba_X');
        $b = $this->tenant('bravo', 'pn_B', 'waba_Y');

        $this->assertNull($this->storedFor($this->inbound('pn_B', 'waba_X')), 'Mismatched identifiers match two rows; neither may be guessed.');
        $this->assertNull($this->storedFor($this->inbound('pn_A', 'waba_Y')));
        $this->assertSame(0, $this->customerConversations($a) + $this->customerConversations($b));
        $this->assertSame(['pn_A', 'waba_X', 'pn_A', 'connected'], $this->ids($a));
        $this->assertSame(['pn_B', 'waba_Y', 'pn_B', 'connected'], $this->ids($b));
    }

    public function test_an_unknown_number_and_waba_is_ignored(): void
    {
        $a = $this->tenant('alpha', 'pn_A', 'waba_X');

        $this->assertNull($this->storedFor($this->inbound('pn_NONE', 'waba_NONE')));
        $this->assertSame(['pn_A', 'waba_X', 'pn_A', 'connected'], $this->ids($a));
    }

    public function test_a_disconnected_connection_receives_nothing(): void
    {
        $this->tenant('alpha', 'pn_A', 'waba_X', 'disconnected');

        $this->assertNull($this->storedFor($this->inbound('pn_A', 'waba_X')));
    }

    // ---- Identifiers are fill-only

    public function test_a_missing_waba_is_filled_once_and_never_rewritten_afterwards(): void
    {
        $a = $this->tenant('alpha', 'pn_A', null);

        $this->assertNotNull($this->storedFor($this->inbound('pn_A', 'waba_X')));
        $this->assertSame('waba_X', $a->fresh()->meta_waba_id);

        $this->assertNull($this->storedFor($this->inbound('pn_A', 'waba_Y')), 'A conflicting WABA no longer matches.');
        $this->assertSame('waba_X', $a->fresh()->meta_waba_id);
        $this->assertSame('pn_A', $a->fresh()->meta_phone_number_id);
    }

    // ---- Events without a phone number

    public function test_a_waba_only_status_is_attributed_to_the_connection_that_owns_that_waba(): void
    {
        $a = $this->tenant('alpha', 'pn_A', 'waba_X');
        $b = $this->tenant('bravo', 'pn_B', 'waba_Y');
        $aMessage = $this->outboundMessage($a, 'wamid.out.alpha');
        $bMessage = $this->outboundMessage($b, 'wamid.out.bravo');

        $this->statusCallback('wamid.out.alpha', 'delivered', null, 'waba_X');
        $this->assertSame('delivered', $aMessage->fresh()->status, 'Unambiguous: exactly one connection owns the WABA.');

        $this->statusCallback('wamid.out.bravo', 'delivered', null, 'waba_X');
        $this->assertSame('sent', $bMessage->fresh()->status, "Another WABA's event cannot update this tenant's message.");

        $this->statusCallback('wamid.out.bravo', 'delivered', null, 'waba_UNKNOWN');
        $this->assertSame('sent', $bMessage->fresh()->status);
    }

    // ---- Status callbacks and tenant isolation

    public function test_a_status_updates_only_the_tenant_that_owns_the_number_in_the_event(): void
    {
        $a = $this->tenant('alpha', 'pn_A', 'waba_X');
        $b = $this->tenant('bravo', 'pn_B', 'waba_Y');
        $message = $this->outboundMessage($a, 'wamid.out.alpha');

        $this->statusCallback('wamid.out.alpha', 'read', 'pn_B', 'waba_Y');
        $this->assertSame('sent', $message->fresh()->status, "Another tenant's number cannot update this tenant's message.");

        $this->statusCallback('wamid.out.alpha', 'read', 'pn_SIBLING', 'waba_X');
        $this->assertSame('sent', $message->fresh()->status, 'An unlinked number in this tenant\'s WABA is ignored.');

        $this->statusCallback('wamid.out.alpha', 'delivered', 'pn_A', 'waba_X');
        $this->assertSame('delivered', $message->fresh()->status);
        $this->statusCallback('wamid.out.alpha', 'read', 'pn_A', 'waba_X');
        $this->statusCallback('wamid.out.alpha', 'delivered', 'pn_A', 'waba_X');
        $this->assertSame('read', $message->fresh()->status, 'Valid callbacks still apply, and a late delivered does not downgrade read.');
        $this->assertSame('connected', $b->fresh()->status);
    }

    // ---- Connection lifecycle events

    public function test_a_lifecycle_event_disconnects_only_the_number_it_names(): void
    {
        $a = $this->tenant('alpha', 'pn_A', 'waba_X');
        $b = $this->tenant('bravo', 'pn_B', 'waba_Y');

        $this->lifecycle('pn_SIBLING', 'waba_X');
        $this->assertSame('connected', $a->fresh()->status, 'An unlinked number being removed must not disconnect the tenant.');

        $this->lifecycle('pn_B', 'waba_X');
        $this->assertSame('connected', $a->fresh()->status, 'Mismatched identifiers disconnect nobody.');
        $this->assertSame('connected', $b->fresh()->status);

        $this->lifecycle('pn_A', 'waba_X');
        $this->assertSame('disconnected', $a->fresh()->status);
        $this->assertNull($a->fresh()->meta_access_token);
        $this->assertSame(['pn_B', 'waba_Y', 'pn_B', 'connected'], $this->ids($b));
    }

    public function test_a_waba_level_lifecycle_event_disconnects_the_sole_owner_of_that_waba_only(): void
    {
        $a = $this->tenant('alpha', 'pn_A', 'waba_X');
        $b = $this->tenant('bravo', 'pn_B', 'waba_Y');

        $this->lifecycle(null, 'waba_UNKNOWN');
        $this->assertSame('connected', $a->fresh()->status);
        $this->assertSame('connected', $b->fresh()->status);

        $this->lifecycle(null, 'waba_X');
        $this->assertSame('disconnected', $a->fresh()->status);
        $this->assertSame('connected', $b->fresh()->status);
    }

    // ---- Existing valid behaviour

    public function test_a_valid_event_is_stored_once_and_a_repeat_is_idempotent(): void
    {
        $a = $this->tenant('alpha', 'pn_A', 'waba_X');

        $wamid = $this->inbound('pn_A', 'waba_X', '923001119999', 'wamid.repeat.1');
        $this->inbound('pn_A', 'waba_X', '923001119999', 'wamid.repeat.1');

        $this->assertSame(1, Message::where('whatsapp_message_id', $wamid)->count());
        $this->assertSame(1, $this->customerConversations($a));
        Queue::assertPushed(ProcessConversationMessage::class, 1);
    }

    public function test_signature_checks_still_apply(): void
    {
        $this->tenant('alpha', 'pn_A', 'waba_X');
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => []]);

        $this->call('POST', '/api/v1/whatsapp/meta-webhook', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)->assertStatus(403);
        $this->call('POST', '/api/v1/whatsapp/meta-webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=bad'], $body)->assertStatus(403);
    }

    private function customerConversations(WhatsAppConnection $connection): int
    {
        return Conversation::where('business_id', $connection->business_id)->where('channel', '!=', 'test')->count();
    }

    private function outboundMessage(WhatsAppConnection $connection, string $wamid): Message
    {
        $customer = Customer::create(['business_id' => $connection->business_id, 'name' => 'Customer', 'phone' => '+923001110000']);
        $conversation = Conversation::create([
            'business_id' => $connection->business_id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
            'remote_jid' => '923001110000@s.whatsapp.net',
        ]);

        return Message::create([
            'business_id' => $connection->business_id,
            'conversation_id' => $conversation->id,
            'direction' => 'outbound',
            'sender_type' => 'ai',
            'content' => 'hello',
            'status' => 'sent',
            'whatsapp_message_id' => $wamid,
        ]);
    }
}
