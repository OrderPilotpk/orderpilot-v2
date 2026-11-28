<?php

namespace Tests\Feature;

use App\Domain\AI\Accounting\BusinessAiBillingAccountService;
use App\Domain\AI\Clients\GeminiLlmClient;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Financial\AiProviderCallFinancializer;
use App\Domain\AI\Metering\AiMeteringUnavailableException;
use App\Domain\AI\Metering\AiProviderAttemptFinalizationException;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Metering\GeminiProviderCallRecorder;
use App\Domain\AI\Pricing\ProviderCallPricingService;
use App\Domain\AI\Statements\BillingStatementException;
use App\Domain\AI\Statements\BusinessAiBillingStatementService;
use App\Jobs\ProcessConversationMessage;
use App\Jobs\SendWhatsAppMessage;
use App\Models\AiModel;
use App\Models\AiModelPricingVersion;
use App\Models\AiProviderCall;
use App\Models\AiSpendReservation;
use App\Models\Business;
use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessAiBudgetEntry;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\FxRateSnapshot;
use App\Models\Message;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use PDOException;
use RuntimeException;
use Tests\TestCase;

class AiDurableMeteringLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_durable_prepared_row_exists_before_gemini_http_and_same_row_is_finalized(): void
    {
        $business = $this->readyBusiness();
        Http::fake(function () use ($business) {
            $call = AiProviderCall::query()->where('business_id', $business->id)->firstOrFail();
            $this->assertSame(AiProviderCall::STATUS_PREPARED, $call->status);
            $this->assertSame(AiProviderCall::METERING_STATE_PREPARED, $call->metering_state);

            return Http::response($this->successPayload(), 200);
        });

        $this->client()->generateContent([], [], null, new AiProviderCallContext($business->id));

        $call = AiProviderCall::query()->firstOrFail();
        $this->assertSame(AiProviderCall::METERING_STATE_FINALIZED, $call->metering_state);
        $this->assertSame(AiProviderCall::STATUS_SUCCESS, $call->status);
        $this->assertSame('durable-response', $call->response_id);
        Http::assertSentCount(1);
    }

    public function test_prepare_failure_blocks_http_without_creating_a_restaurant_reservation(): void
    {
        $business = $this->readyBusiness();
        $recorder = new class extends GeminiProviderCallRecorder
        {
            protected function createPreparedCall(AiProviderCallContext $context, string $requestedModel, int $attemptIndex, CarbonInterface $startedAt): AiProviderCall
            {
                throw new RuntimeException('simulated durable ledger outage');
            }
        };
        Http::fake();

        $this->expectException(AiMeteringUnavailableException::class);
        try {
            $this->client($recorder)->generateContent([], [], null, new AiProviderCallContext($business->id));
        } finally {
            Http::assertNothingSent();
            $this->assertSame(0, AiProviderCall::query()->count());
            $this->assertSame(0, AiSpendReservation::query()->count());
        }
    }

    public function test_successful_provider_response_with_finalize_failure_stays_incomplete_and_is_not_retried(): void
    {
        $business = $this->readyBusiness();
        $recorder = new class extends GeminiProviderCallRecorder
        {
            protected function persistFinalization(AiProviderCall $call, array $values): AiProviderCall
            {
                throw new RuntimeException('simulated finalization failure');
            }
        };
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->successPayload(), 200)]);

        try {
            $this->client($recorder)->generateContent([], [], null, new AiProviderCallContext($business->id));
            $this->fail('Expected finalization failure after the provider response.');
        } catch (AiProviderAttemptFinalizationException $exception) {
            $this->assertNotSame('', $exception->attemptId);
        }

        Http::assertSentCount(1);
        $call = AiProviderCall::query()->firstOrFail();
        $this->assertSame(AiProviderCall::METERING_STATE_INCOMPLETE, $call->metering_state);
        $this->assertSame('finalize_failed', $call->failure_stage);
        $this->assertNull($call->spend_reservation_id);
    }

    public function test_provider_failure_with_finalize_failure_does_not_fallback_or_retry_http(): void
    {
        $business = $this->readyBusiness();
        $recorder = new class extends GeminiProviderCallRecorder
        {
            protected function persistFinalization(AiProviderCall $call, array $values): AiProviderCall
            {
                throw new RuntimeException('simulated finalization failure');
            }
        };
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['status' => 'UNAVAILABLE', 'message' => 'busy']], 503)]);

        $this->expectException(AiProviderAttemptFinalizationException::class);
        try {
            $this->client($recorder)->generateContent([], [], null, new AiProviderCallContext($business->id));
        } finally {
            Http::assertSentCount(1);
            $this->assertSame(AiProviderCall::METERING_STATE_INCOMPLETE, AiProviderCall::query()->firstOrFail()->metering_state);
        }
    }

    public function test_transient_finalize_persistence_failure_is_retried_once_without_repeating_provider_http(): void
    {
        $business = $this->readyBusiness();
        $recorder = new class extends GeminiProviderCallRecorder
        {
            public int $finalizeWrites = 0;

            protected function persistFinalization(AiProviderCall $call, array $values): AiProviderCall
            {
                $this->finalizeWrites++;
                if ($this->finalizeWrites === 1) {
                    throw new QueryException('sqlite', 'update ai_provider_calls', [], new PDOException('database is locked'));
                }

                return parent::persistFinalization($call, $values);
            }
        };
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->successPayload(), 200)]);

        $this->client($recorder)->generateContent([], [], null, new AiProviderCallContext($business->id));

        $this->assertSame(2, $recorder->finalizeWrites);
        $this->assertSame(AiProviderCall::METERING_STATE_FINALIZED, AiProviderCall::query()->firstOrFail()->metering_state);
        Http::assertSentCount(1);
    }

    public function test_finalized_provider_failure_creates_a_distinct_fallback_attempt(): void
    {
        $business = $this->readyBusiness('postpaid');
        Http::fakeSequence()
            ->push(['error' => ['status' => 'NOT_FOUND', 'message' => 'missing']], 404)
            ->push($this->successPayload(), 200);

        $this->client()->generateContent([], [], null, new AiProviderCallContext($business->id));

        $calls = AiProviderCall::query()->orderBy('attempt_index')->get();
        $this->assertCount(2, $calls);
        $this->assertNotSame($calls[0]->id, $calls[1]->id);
        $this->assertSame(AiProviderCall::METERING_STATE_FINALIZED, $calls[0]->metering_state);
        $this->assertSame(AiProviderCall::METERING_STATE_FINALIZED, $calls[1]->metering_state);
        $this->assertSame(AiProviderCall::STATUS_FAILED, $calls[0]->status);
        $this->assertSame(AiProviderCall::STATUS_SUCCESS, $calls[1]->status);
    }

    public function test_incomplete_attempt_is_not_priced_financialized_statemented_or_stale_released(): void
    {
        $business = $this->readyBusiness('postpaid');
        $reservation = AiSpendReservation::create([
            'business_id' => $business->id, 'provider' => 'gemini', 'provider_mode' => 'managed',
            'billing_type' => 'postpaid', 'reserved_amount_pkr' => '10.000000000000', 'expires_at' => now()->subMinute(),
        ]);
        $call = AiProviderCall::create([
            'business_id' => $business->id, 'spend_reservation_id' => $reservation->id, 'provider' => 'gemini',
            'provider_mode' => 'managed', 'call_type' => 'generate_content', 'requested_model' => 'gemini-test',
            'status' => AiProviderCall::STATUS_PREPARED, 'metering_state' => AiProviderCall::METERING_STATE_INCOMPLETE,
            'failure_stage' => 'finalize_failed', 'cost_status' => 'pending', 'financial_status' => 'pending', 'started_at' => Carbon::parse('2026-08-10'),
        ]);

        $this->assertSame('pending', app(ProviderCallPricingService::class)->price($call)->cost_status);
        $this->assertSame('pending', app(AiProviderCallFinancializer::class)->financialize($call)->financial_status);
        app(BusinessAiBillingAccountService::class)->releaseExpired($business->id);
        Artisan::call('ai:release-stale-reservations');
        $this->assertSame(AiSpendReservation::STATUS_ACTIVE, $reservation->refresh()->status);

        $service = app(BusinessAiBillingStatementService::class);
        $draft = $service->generateDraft($business->id, Carbon::parse('2026-08-01'), Carbon::parse('2026-09-01'));
        $this->assertSame('0.000000000000', $draft->billable_ai_total_pkr);
        $this->assertSame(1, $draft->diagnostics['unresolved_calls_at_finalization']);
        $this->expectException(BillingStatementException::class);
        $service->finalize($draft);
    }

    public function test_incomplete_attempt_command_exposes_safe_reconciliation_fields_and_critical_logs_redact_secrets(): void
    {
        $business = $this->readyBusiness();
        $recorder = new class extends GeminiProviderCallRecorder
        {
            protected function persistFinalization(AiProviderCall $call, array $values): AiProviderCall
            {
                throw new RuntimeException('x-goog-api-key: secret-ledger-key');
            }
        };
        Log::spy();
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->successPayload(), 200)]);

        try {
            $this->client($recorder)->generateContent([], [], null, new AiProviderCallContext($business->id));
        } catch (AiProviderAttemptFinalizationException) {
            // Expected: the prepared row is intentionally retained for reconciliation.
        }

        $call = AiProviderCall::query()->firstOrFail();
        Artisan::call('ai:list-incomplete-provider-calls');
        $this->assertStringContainsString($call->id, Artisan::output());
        Log::shouldHaveReceived('critical')->once()->withArgs(function (string $message, array $context): bool {
            return $message === 'AI provider attempt finalization failed'
                && ! str_contains((string) ($context['error'] ?? ''), 'secret-ledger-key')
                && ! empty($context['attempt_id']);
        });
    }

    public function test_durable_metering_failure_sends_one_fallback_reply_and_records_one_incident(): void
    {
        $business = $this->readyBusiness();
        $business->update(['plan' => 'Business', 'ai_enabled' => true]);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Durable Customer', 'phone' => '+923008888888']);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'channel' => 'test', 'handling_mode' => 'ai']);
        $message = Message::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'hello']);
        Queue::fake([SendWhatsAppMessage::class]);
        $engine = new class implements ChatbotEngine
        {
            public function respond(Conversation $conversation, Message $message, array $options = []): array
            {
                return ['success' => false, 'error' => 'AI provider attempt finalization failed.', 'error_code' => AiProviderAttemptFinalizationException::ERROR_CODE];
            }
        };

        (new ProcessConversationMessage($conversation->id, $message->id))->handle($engine);

        // WA-005 (was: no customer reply at all): the customer gets the generic fallback once, the owner gets one incident,
        // and a retry of the same job neither answers nor records again.
        $this->assertSame('needs_attention', $conversation->fresh()->ai_status);
        $this->assertSame(1, Message::query()->where('conversation_id', $conversation->id)->where('direction', 'outbound')->count());
        $this->assertSame(1, \App\Models\BusinessIncident::where('business_id', $business->id)->count());
        (new ProcessConversationMessage($conversation->id, $message->id))->handle($engine);
        $this->assertSame(1, Message::query()->where('conversation_id', $conversation->id)->where('direction', 'outbound')->count());
        $this->assertSame(1, (int) \App\Models\BusinessIncident::where('business_id', $business->id)->value('occurrences'));
        Queue::assertNotPushed(SendWhatsAppMessage::class);
    }

    private function readyBusiness(string $billingType = 'prepaid'): Business
    {
        $business = Business::create(['name' => 'Durable Metering '.uniqid(), 'slug' => 'durable-metering-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567']);
        BusinessAiBillingSetting::create(['business_id' => $business->id, 'billing_type' => $billingType, 'hard_stop_enabled' => $billingType === 'prepaid']);
        BusinessAiBudgetEntry::create(['business_id' => $business->id, 'entry_type' => 'top_up', 'amount_minor' => 100000, 'currency' => 'PKR']);
        FxRateSnapshot::create(['base_currency' => 'USD', 'quote_currency' => 'PKR', 'rate' => '280.000000000000', 'effective_from' => now()->subDay()]);
        $model = AiModel::create(['provider' => 'gemini', 'provider_model_id' => 'gemini-test', 'display_name' => 'Gemini Test', 'status' => 'active']);
        AiModelPricingVersion::create(['ai_model_id' => $model->id, 'version' => 'test', 'currency' => 'USD', 'effective_from' => now()->subDay(), 'status' => 'active', 'pricing_data' => ['input_text_per_million' => '1', 'output_per_million' => '1']]);

        return $business;
    }

    private function client(?GeminiProviderCallRecorder $recorder = null): GeminiLlmClient
    {
        return new GeminiLlmClient('platform-managed-key', 'gemini-test', null, null, $recorder);
    }

    /** @return array<string, mixed> */
    private function successPayload(): array
    {
        return [
            'responseId' => 'durable-response', 'modelVersion' => 'gemini-test-001',
            'usageMetadata' => ['promptTokenCount' => 4, 'candidatesTokenCount' => 2, 'totalTokenCount' => 6],
            'candidates' => [['content' => ['parts' => [['text' => 'durable ok']]]]],
        ];
    }
}
