<?php

namespace Tests\Feature\Phase5;

use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Domain\WhatsApp\Billing\WhatsAppUsageLedger;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppMessageBillingEvent;
use App\Models\WhatsAppNumberBillingOwner;
use Carbon\Carbon;
use Illuminate\Support\Str;

/** Shared Phase 5 fixtures: restaurants with Meta numbers, captured facts, signed webhooks. Uses the class's SECRET, OCT, $admin, $seq. */
trait WhatsAppMeteringFixtures
{
    /** @return array{0: Business, 1: WhatsAppConnection} */
    private function restaurant(string $phoneNumberId, string $wabaId): array
    {
        $business = app(FixtureRegistry::class)->make('restaurant_default')->build()->business;
        $business->forceFill(['name' => 'P5 '.(++$this->seq)])->save();
        $business->setFeatureOverride('meta_cloud_api', true);
        $business->save();
        $connection = WhatsAppConnection::create([
            'business_id' => $business->id, 'session_id' => (string) $business->id, 'transport' => 'meta_cloud', 'meta_waba_id' => $wabaId,
            'meta_phone_number_id' => $phoneNumberId, 'phone_number_id' => $phoneNumberId, 'meta_access_token' => 'token_'.$this->seq,
            'display_phone_number' => '+9200000'.$this->seq, 'status' => 'connected',
        ]);

        return [$business, $connection];
    }

    private function owner(Business $business, string $phoneNumberId, string $owner, string $from): void
    {
        WhatsAppNumberBillingOwner::query()->create([ // a historical record (the API is forward-only)
            'phone_number_id' => $phoneNumberId, 'business_id' => $business->id, 'owner' => $owner, 'effective_from' => $from,
            'reason' => 'Test fixture', 'set_by_id' => (string) $this->admin->id, 'created_at' => $from,
        ]);
    }

    /** A captured delivered status, as the recorder writes it. */
    private function fact(Business $business, string $phoneNumberId, string $messageId, string $at, ?string $category, ?bool $billable, ?string $type, ?string $country = '92', string $status = 'delivered'): void
    {
        $row = [
            'business_id' => $business->id, 'phone_number_id' => $phoneNumberId, 'provider_message_id' => $messageId, 'status' => $status,
            'provider_status_at' => $at, 'billable' => $billable, 'pricing_model' => 'PMP', 'pricing_category' => $category, 'pricing_type' => $type,
            'recipient_country_code' => $country, 'capture_version' => 'v1', 'received_at' => $at,
        ];
        WhatsAppMessageBillingEvent::withoutGlobalScopes()->create($row + ['evidence_hash' => WhatsAppMessageBillingEvent::evidenceHash($row)]);
    }

    /** Capture has been running since $at: the oldest retained fact (a `sent`-only status, which never counts as usage). */
    private function evidenceSince(Business $business, string $at): void
    {
        $this->fact($business, 'pn-capture-start', 'capture-start-'.Str::random(6), $at, null, null, null, null, 'sent');
    }

    /** @return array<string, mixed> */
    private function ledger(array $period): array
    {
        return app(WhatsAppUsageLedger::class)->summarize(Carbon::parse($period[0]), Carbon::parse($period[1]));
    }

    /** @return array<string, mixed> */
    private function number(Business $business, string $phoneNumberId): array
    {
        return collect($this->ledger(self::OCT)[(string) $business->id]['numbers'])->firstWhere('phone_number_id', $phoneNumberId);
    }

    private function webhook(string $phoneNumberId, string $wabaId, array $statuses): void
    {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => $wabaId, 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '15550000000', 'phone_number_id' => $phoneNumberId], 'statuses' => $statuses,
        ]]]]]]);
        $this->call('POST', '/api/v1/whatsapp/meta-webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, self::SECRET),
        ], $body)->assertOk();
    }

    /** @return array<string, mixed> */
    private function statusPayload(string $wamid, string $status, int $timestamp, ?array $pricing): array
    {
        return array_filter(['id' => $wamid, 'status' => $status, 'timestamp' => (string) $timestamp, 'recipient_id' => '923001112233', 'pricing' => $pricing], fn ($v) => $v !== null);
    }

    private function conversationId(Business $business): string
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'C '.Str::random(4), 'phone' => '+92300'.random_int(1000000, 9999999)]);

        return (string) Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'status' => 'active', 'channel' => 'whatsapp'])->id;
    }
}
