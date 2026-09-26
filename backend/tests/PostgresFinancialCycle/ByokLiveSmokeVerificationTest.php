<?php

namespace Tests\PostgresFinancialCycle;

use App\Domain\AI\Clients\GeminiLlmClient;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Metering\GeminiProviderCallRecorder;
use App\Domain\AI\Pricing\DecimalMath;
use App\Domain\AI\Pricing\OfficialGeminiPricingCatalog;
use App\Domain\AI\Runtime\BusinessAiCredentialResolver;
use App\Domain\AI\Runtime\BusinessApiCredentialRequiredException;
use App\Models\AiModel;
use App\Models\AiModelPricingVersion;
use App\Models\AiProviderCall;
use App\Models\Business;
use App\Models\BusinessAiCredential;
use App\Models\BusinessAiSetting;
use App\Models\FxRateSnapshot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class ByokLiveSmokeVerificationTest extends TestCase
{
    private const SMOKE_MODEL_ID = 'gemini-3.1-flash-lite';

    protected function setUp(): void
    {
        parent::setUp();

        // 1. Strict Database Invariant Check
        $this->assertSame('pgsql', config('database.default'), 'Database connection MUST be pgsql.');
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'), 'Database MUST be orderpilot_concurrency_test.');

        // 2. Ensure system tables and models exist
        $this->ensureBaseSchemaAndPricing();
    }

    public function test_real_byok_live_gemini_smoke_verification(): void
    {
        $testApiKey = $this->resolveTestApiKey();
        if (empty($testApiKey)) {
            $this->markTestSkipped('Dedicated BYOK smoke credential required.');
            return;
        }

        $this->assertGreaterThan(10, strlen($testApiKey), 'Key length is too short: '.strlen($testApiKey));

        // Setup disposable test business
        $business = Business::create([
            'name' => 'BYOK Live Smoke Test Business',
            'slug' => 'byok-live-smoke-'.uniqid(),
            'type' => 'restaurant',
            'currency' => 'PKR',
            'is_active' => true,
        ]);
        $businessId = $business->id;

        $model = AiModel::where('provider_model_id', self::SMOKE_MODEL_ID)->firstOrFail();

        BusinessAiSetting::create([
            'business_id' => $businessId,
            'ai_enabled' => true,
            'provider_mode' => BusinessAiSetting::PROVIDER_MODE_BUSINESS_API,
            'selected_model_id' => $model->id,
            'model' => self::SMOKE_MODEL_ID,
        ]);

        // Store credential via real encrypted flow
        $lastFour = substr($testApiKey, -4);
        BusinessAiCredential::create([
            'business_id' => $businessId,
            'provider' => BusinessAiCredential::PROVIDER_GEMINI,
            'credential_type' => BusinessAiCredential::TYPE_API_KEY,
            'encrypted_secret' => $testApiKey,
            'key_last_four' => $lastFour,
            'status' => BusinessAiCredential::STATUS_VALID,
            'verified_at' => now(),
        ]);

        // Verify credential is stored encrypted in raw DB
        $rawSecret = DB::table('business_ai_credentials')->where('business_id', $businessId)->value('encrypted_secret');
        $this->assertNotNull($rawSecret);
        $this->assertNotSame($testApiKey, $rawSecret, 'Raw secret in DB must be encrypted ciphertext.');

        // Prepare metering context
        $context = new AiProviderCallContext(
            businessId: $businessId,
            aiRunId: null,
            conversationId: null,
            requestedModel: self::SMOKE_MODEL_ID,
            turnIndex: 1,
            providerMode: BusinessAiSetting::PROVIDER_MODE_BUSINESS_API,
            spendReservationId: null
        );

        // Execute ONE real live Gemini request (Tiny token prompt)
        $client = app(GeminiLlmClient::class);
        $contents = [
            [
                'role' => 'user',
                'parts' => [
                    ['text' => 'Reply with exactly: OK'],
                ],
            ],
        ];

        $response = $client->generateContent(
            contents: $contents,
            tools: [],
            systemInstruction: null,
            meteringContext: $context
        );

        // 1. Verify live response
        $this->assertNotEmpty($response['text']);
        $this->assertSame(200, $response['http_status']);

        // 2. Verify durable provider call record
        $providerCall = AiProviderCall::where('business_id', $businessId)->latest('id')->first();

        $this->assertNotNull($providerCall, 'Durable provider call row must exist.');
        $this->assertSame('gemini', $providerCall->provider);
        $this->assertSame(BusinessAiSetting::PROVIDER_MODE_BUSINESS_API, $providerCall->provider_mode);
        $this->assertSame(AiProviderCall::METERING_STATE_FINALIZED, $providerCall->metering_state);
        $this->assertSame(AiProviderCall::STATUS_SUCCESS, $providerCall->status);
        $this->assertSame(200, $providerCall->http_status);
        $this->assertNull($providerCall->spend_reservation_id);

        // 3. Verify token usage metadata captured
        $this->assertGreaterThan(0, $providerCall->input_tokens);
        $this->assertGreaterThan(0, $providerCall->output_tokens);
        $this->assertGreaterThan(0, $providerCall->total_tokens);
        $this->assertNotNull($providerCall->raw_usage_metadata);

        // 4. Verify Financial Zeroing (Non-billable isolation)
        $this->assertSame(0, bccomp(DecimalMath::normalize((string) ($providerCall->managed_service_fee_pkr ?? '0')), '0.000000000000', 4));
        $this->assertSame(0, bccomp(DecimalMath::normalize((string) ($providerCall->billable_ai_total_pkr ?? '0')), '0.000000000000', 4));

        // 5. Verify provider costing
        $this->assertSame('calculated', $providerCall->cost_status);
        $this->assertNotNull($providerCall->provider_cost_usd);
        $this->assertGreaterThan(0, (float) $providerCall->provider_cost_usd);

        // 6. Verify Secret Absence / Redaction
        $this->assertStringNotContainsString($testApiKey, json_encode($providerCall->raw_usage_metadata));
        $this->assertStringNotContainsString($testApiKey, json_encode($providerCall->raw_response_metadata));
        $this->assertNull($providerCall->provider_error_message);

        // Output structured diagnostic proof for the report
        fwrite(STDOUT, "\n=== REAL LIVE BYOK SMOKE PROOF ===\n");
        fwrite(STDOUT, "Live HTTP Status: {$response['http_status']}\n");
        fwrite(STDOUT, "Requested Model: {$providerCall->requested_model}\n");
        fwrite(STDOUT, "Live Model Version: {$providerCall->actual_model}\n");
        fwrite(STDOUT, "Provider Response Text: ".trim($response['text'] ?? '')."\n");
        fwrite(STDOUT, "Input Tokens: {$providerCall->input_tokens}\n");
        fwrite(STDOUT, "Output Tokens: {$providerCall->output_tokens}\n");
        fwrite(STDOUT, "Total Tokens: {$providerCall->total_tokens}\n");
        fwrite(STDOUT, "Provider Cost USD: {$providerCall->provider_cost_usd}\n");
        fwrite(STDOUT, "Managed Service Fee PKR: {$providerCall->managed_service_fee_pkr}\n");
        fwrite(STDOUT, "Billable AI Total PKR: {$providerCall->billable_ai_total_pkr}\n");
        fwrite(STDOUT, "Spend Reservation ID: ".($providerCall->spend_reservation_id ?? 'null')."\n");
        fwrite(STDOUT, "==================================\n");

        // 7. Cleanup disposable credential
        BusinessAiCredential::where('business_id', $businessId)->update(['status' => BusinessAiCredential::STATUS_REVOKED]);
        $credAfter = BusinessAiCredential::where('business_id', $businessId)->first();
        $this->assertSame(BusinessAiCredential::STATUS_REVOKED, $credAfter->status);

        // Subsequent call must throw BusinessApiCredentialRequiredException
        $this->expectException(BusinessApiCredentialRequiredException::class);
        $client->generateContent(
            contents: $contents,
            tools: [],
            systemInstruction: null,
            meteringContext: $context
        );
    }

    private function resolveTestApiKey(): ?string
    {
        $filePath = base_path('.env.byok.smoke');
        if (file_exists($filePath)) {
            $content = file_get_contents($filePath);
            if (str_starts_with($content, "\xFF\xFE")) {
                $content = mb_convert_encoding(substr($content, 2), 'UTF-8', 'UTF-16LE');
            }
            $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
            if (preg_match('/BYOK_SMOKE_GEMINI_API_KEY\s*=\s*([^\r\n]+)/', $content, $matches)) {
                $val = trim($matches[1], " \t\n\r\0\x0B\"'");
                if ($val !== '') {
                    return $val;
                }
            }
            $val = trim($content, " \t\n\r\0\x0B\"'");
            if ($val !== '') {
                return $val;
            }
        }

        $key = getenv('BYOK_SMOKE_GEMINI_API_KEY');
        if (! empty($key) && trim($key) !== '') {
            return trim($key);
        }

        return null;
    }

    private function ensureBaseSchemaAndPricing(): void
    {
        // FX Rate snapshot
        FxRateSnapshot::firstOrCreate(
            ['base_currency' => 'USD', 'quote_currency' => 'PKR'],
            [
                'rate' => '280.000000000000',
                'effective_from' => '2026-01-01 00:00:00',
                'source' => 'test-manual',
            ]
        );

        // Ensure official pricing catalog definitions are seeded
        $definitions = OfficialGeminiPricingCatalog::definitions();
        foreach ($definitions as $entry) {
            $modelData = $entry['model'];
            $model = AiModel::query()->firstOrCreate(
                ['provider' => 'gemini', 'provider_model_id' => $modelData['provider_model_id']],
                $modelData
            );
            foreach ($entry['pricing_versions'] as $versionData) {
                AiModelPricingVersion::query()->firstOrCreate(
                    ['ai_model_id' => $model->id, 'version' => $versionData['version']],
                    $versionData
                );
            }
        }
    }
}
