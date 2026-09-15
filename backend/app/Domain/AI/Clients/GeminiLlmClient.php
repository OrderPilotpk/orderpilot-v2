<?php

namespace App\Domain\AI\Clients;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GeminiLlmClient
{
    private string $apiKey;
    private string $model;
    private float $temperature;
    private int $timeout;

    public function __construct(
        ?string $apiKey = null,
        ?string $model = null,
        ?float $temperature = null,
        ?int $timeout = null
    ) {
        $this->apiKey = $apiKey ?: (string) (Config::get('ai.gemini.api_key') ?: env('GEMINI_API_KEY', ''));
        $this->model = $model ?: (string) Config::get('ai.gemini.model', 'gemini-3.6-flash');
        $this->temperature = $temperature !== null ? $temperature : (float) Config::get('ai.gemini.temperature', 0.2);
        $this->timeout = $timeout ?: (int) Config::get('ai.gemini.timeout', 30);
    }

    public function getModel(): string
    {
        return $this->model;
    }

    public static ?int $simulateStatusOnce = null;

    /**
     * Send chat completion request with tools and system instructions directly to live Gemini API.
     *
     * @param array<int, array<string, mixed>> $contents
     * @param array<int, array<string, mixed>> $tools
     * @param string|null $systemInstruction
     * @return array{text: ?string, function_calls: array<int, array{name: string, args: array<string, mixed>}>, raw_content: ?array<string, mixed>, raw_response: array<string, mixed>, http_status: int, latency_ms: int}
     */
    public function generateContent(
        array $contents,
        array $tools = [],
        ?string $systemInstruction = null
    ): array {
        if (empty($this->apiKey)) {
            throw new \RuntimeException('GEMINI_API_KEY is missing or empty. Live Gemini execution requires a valid API key.');
        }

        $candidateModels = array_values(array_unique([$this->model, 'gemini-3.1-flash-lite', 'gemini-3.5-flash-lite', 'gemini-3.5-flash', 'gemini-3.6-flash', 'gemini-flash-lite-latest']));
        $candidateIndex = 0;
        $activeModel = $candidateModels[$candidateIndex];

        $payload = [
            'contents' => $contents,
            'generationConfig' => [
                'temperature' => $this->temperature,
            ],
        ];

        if (!empty($systemInstruction)) {
            $payload['systemInstruction'] = [
                'parts' => [
                    ['text' => $systemInstruction],
                ],
            ];
        }

        if (!empty($tools)) {
            $payload['tools'] = $tools;
        }

        $maxRetries = 3;
        $attempt = 0;
        $retryStatuses = [429, 500, 502, 503, 504];
        $totalStartTime = microtime(true);
        $response = null;
        $httpStatus = 0;

        do {
            $attempt++;
            $url = "https://generativelanguage.googleapis.com/v1beta/models/{$activeModel}:generateContent?key={$this->apiKey}";

            // Check simulation hook for testing resilience
            if (self::$simulateStatusOnce !== null) {
                $simulated = self::$simulateStatusOnce;
                self::$simulateStatusOnce = null; // Clear after firing once
                $httpStatus = $simulated;
                Log::warning("GeminiLlmClient: Simulated status {$simulated} on attempt {$attempt}.");
                if ($attempt < $maxRetries) {
                    $delayMs = (int) (pow(2, $attempt - 1) * 300 + rand(50, 150));
                    Log::info("GeminiLlmClient: Retrying after simulated {$simulated} in {$delayMs}ms...");
                    usleep($delayMs * 1000);
                    continue;
                }
                throw new \RuntimeException("Gemini API request failed with simulated status {$simulated}.");
            }

            try {
                $response = Http::timeout($this->timeout)
                    ->withHeaders([
                        'Content-Type' => 'application/json',
                        'Accept' => 'application/json',
                    ])
                    ->post($url, $payload);

                $httpStatus = $response->status();

                if ($response->successful()) {
                    break;
                }

                // If 429 quota limit or 404 model deprecated, try falling back to next candidate model if available
                if (($httpStatus === 429 || $httpStatus === 404) && $candidateIndex < count($candidateModels) - 1) {
                    $candidateIndex++;
                    $activeModel = $candidateModels[$candidateIndex];
                    Log::warning("Gemini API returned status {$httpStatus} for previous model. Switching to candidate model: {$activeModel}");
                    continue;
                }

                if (in_array($httpStatus, $retryStatuses, true) && $attempt < $maxRetries) {
                    $delayMs = (int) (pow(2, $attempt - 1) * 500 + rand(50, 200));
                    Log::warning("Gemini API transient failure [{$httpStatus}]. Retrying attempt {$attempt}/{$maxRetries} after {$delayMs}ms...");
                    usleep($delayMs * 1000);
                    continue;
                }

                $body = $response->body();
                $sanitizedBody = preg_replace('/key=[A-Za-z0-9_-]+/', 'key=REDACTED', $body);
                Log::error("Gemini API error [{$httpStatus}]: {$sanitizedBody}");
                throw new \RuntimeException("Gemini API request failed with status {$httpStatus}: {$sanitizedBody}");
            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                if ($attempt < $maxRetries) {
                    $delayMs = (int) (pow(2, $attempt - 1) * 500 + rand(50, 200));
                    Log::warning("Gemini API connection exception. Retrying attempt {$attempt}/{$maxRetries} after {$delayMs}ms: " . $e->getMessage());
                    usleep($delayMs * 1000);
                    continue;
                }
                throw $e;
            }
        } while ($attempt < $maxRetries);

        $callLatencyMs = (int) ((microtime(true) - $totalStartTime) * 1000);

        $data = $response->json();
        $candidate = $data['candidates'][0] ?? null;
        $content = $candidate['content'] ?? null;
        $parts = $content['parts'] ?? [];

        $textParts = [];
        $functionCalls = [];

        foreach ($parts as $part) {
            if (isset($part['text'])) {
                $textParts[] = $part['text'];
            }
            if (isset($part['functionCall'])) {
                $functionCalls[] = [
                    'name' => (string) ($part['functionCall']['name'] ?? ''),
                    'args' => (array) ($part['functionCall']['args'] ?? []),
                ];
            }
        }

        $text = !empty($textParts) ? implode("\n", $textParts) : null;

        return [
            'text' => $text,
            'function_calls' => $functionCalls,
            'raw_content' => $content,
            'raw_response' => $data,
            'http_status' => $httpStatus,
            'latency_ms' => $callLatencyMs,
        ];
    }
}
