<?php

namespace App\Domain\AI\Runtime;

use App\Domain\AI\Clients\GeminiLlmClient;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Tools\AiToolRegistry;
use Illuminate\Support\Facades\Log;

class AgentRuntime
{
    private const MAX_TURNS = 5;

    public function __construct(
        private readonly GeminiLlmClient $client,
        private readonly AiToolRegistry $toolRegistry
    ) {}

    /**
     * Execute an agentic conversational turn with tool-calling loop.
     *
     * @param string $systemInstruction
     * @param array<int, array{role: string, text: string}> $history
     * @param string $incomingText
     * @param array<string, mixed> $context
     * @return array{reply: string, used_tools: array<int, string>, intent: string, confidence: float, handoff_required: bool, provider: string, model: string, http_status: int, tool_traces: array<int, array<string, mixed>>}
     */
    public function run(
        string $systemInstruction,
        array $history,
        string $incomingText,
        array $context,
        ?array $allowedTools = null,
        ?AiProviderCallContext $meteringContext = null,
    ): array {
        // 1. Build initial contents
        $contents = [];

        foreach ($history as $msg) {
            $role = in_array(strtolower($msg['role']), ['customer', 'user', 'client']) ? 'user' : 'model';
            $text = trim((string) ($msg['text'] ?? ''));
            if ($text !== '') {
                $contents[] = [
                    'role' => $role,
                    'parts' => [
                        ['text' => $text],
                    ],
                ];
            }
        }

        $userParts = [];
        if (!empty($context['audio_base64'])) {
            $rawMime = (string) ($context['audio_mime_type'] ?? 'audio/ogg');
            $cleanMime = str_contains($rawMime, ';') ? trim(explode(';', $rawMime)[0]) : $rawMime;
            if (empty($cleanMime) || str_contains($cleanMime, 'opus')) {
                $cleanMime = 'audio/ogg';
            }
            $userParts[] = [
                'inlineData' => [
                    'mimeType' => $cleanMime,
                    'data' => (string) $context['audio_base64'],
                ],
            ];
        }

        $userText = !empty($incomingText) ? $incomingText : '🎤 [Customer sent a WhatsApp voice note. Listen to the audio and process their request/order.]';
        $userParts[] = ['text' => $userText];

        $contents[] = [
            'role' => 'user',
            'parts' => $userParts,
        ];

        $tools = $this->toolRegistry->getGeminiDeclarations($allowedTools);
        $usedTools = [];
        $toolTraces = [];
        $finalReply = '';
        $turns = 0;
        $lastHttpStatus = 200;
        $executedCalls = [];
        $lastSuccessfulMutation = null;
        $lastBrowseCatalogResult = null;

        while ($turns < self::MAX_TURNS) {
            $turns++;

            try {
                $response = $meteringContext === null
                    ? $this->client->generateContent($contents, $tools, $systemInstruction)
                    : $this->client->generateContent($contents, $tools, $systemInstruction, $meteringContext->forTurn($turns));
                $lastHttpStatus = $response['http_status'] ?? 200;
            } catch (\Throwable $e) {
                $sanitizedError = \App\Services\SensitiveDataRedactor::redact($e->getMessage());
                Log::error("AgentRuntime Gemini generation failed on turn {$turns}: {$sanitizedError}");

                // If a mutation already succeeded in this run, do NOT fail or re-run mutations.
                // Return authoritative, customer-safe response generated from the real Laravel tool result.
                if ($lastSuccessfulMutation !== null) {
                    $mTool = $lastSuccessfulMutation['tool'];
                    $mRes = $lastSuccessfulMutation['result'];

                    $orderNum = !empty($mRes['order_number']) ? "Order #" . $mRes['order_number'] : "Order";
                    $status = $mRes['status'] ?? 'new';
                    $statusText = $status === 'confirmed' ? 'confirm ho gaya hai' : 'receive ho gaya hai';

                    $itemName = $mRes['added_item']['name'] ?? ($mRes['deal_name'] ?? 'Item');
                    $total = $mRes['total'] ?? '';

                    $finalReply = match ($mTool) {
                        'Create_Order' => !empty($mRes['delivery_fee']) && (float) $mRes['delivery_fee'] > 0
                            ? "{$orderNum} {$statusText}. Subtotal " . ($mRes['subtotal'] ?? '') . " PKR + Delivery " . ($mRes['delivery_fee'] ?? '') . " PKR = Total: {$total} PKR. Shukriya!"
                            : "{$orderNum} {$statusText}. Total: {$total} PKR. Shukriya!",
                        'Add_To_Cart' => "{$itemName} note kar liya hai! Abhi tak ka total: {$total} PKR.",
                        'Add_Deal_To_Cart' => "{$itemName} note kar li hai! Abhi tak ka total: {$total} PKR.",
                        'Update_Quantity' => "Item ki quantity update kar di hai. Abhi tak ka total: {$total} PKR.",
                        'Update_Cart_Addons' => "Add-ons note kar liye hain. Abhi tak ka total: {$total} PKR.",
                        'Remove_From_Cart' => "Item order se hata diya gaya hai.",
                        default => "Aap ki request process kar di gayi hai.",
                    };
                    $lastHttpStatus = 200;
                    break;
                }

                throw $e;
            }

            if (!empty($response['function_calls'])) {
                // Model requested one or more tool calls
                $rawModelContent = $response['raw_content'] ?? null;
                if (!empty($rawModelContent)) {
                    if (!empty($rawModelContent['parts'])) {
                        foreach ($rawModelContent['parts'] as &$p) {
                            if (isset($p['functionCall'])) {
                                if (empty($p['functionCall']['args'])) {
                                    $p['functionCall']['args'] = (object) [];
                                } elseif (is_array($p['functionCall']['args'])) {
                                    $p['functionCall']['args'] = (object) $p['functionCall']['args'];
                                }
                            }
                        }
                        unset($p);
                    }
                    $contents[] = $rawModelContent;
                }

                $toolResponseParts = [];

                foreach ($response['function_calls'] as $call) {
                    $toolName = $call['name'];
                    $usedTools[] = $toolName;

                    // Per-turn idempotency protection: do not execute identical tool call twice in same turn
                    $callSignature = $toolName . ':' . md5(json_encode($call['args']));
                    if (isset($executedCalls[$callSignature])) {
                        Log::info("Native AI idempotency: reusing result for {$toolName}");
                        $result = $executedCalls[$callSignature];
                    } else {
                        Log::info("Native AI executing tool: {$toolName}", [
                            'args' => $call['args'],
                            'context' => ['business_id' => $context['business_id'] ?? null],
                        ]);

                        $result = $this->toolRegistry->execute($toolName, $call['args'], $context, $allowedTools);
                        $executedCalls[$callSignature] = $result;
                    }

                    if ($toolName === 'Browse_Catalog') {
                        $lastBrowseCatalogResult = $result;
                    }

                    // Track mutation tools for transactional safety
                    if (in_array($toolName, ['Add_To_Cart', 'Add_Deal_To_Cart', 'Update_Quantity', 'Update_Cart_Addons', 'Remove_From_Cart', 'Create_Order'], true)) {
                        if (!empty($result['success'])) {
                            $lastSuccessfulMutation = [
                                'tool' => $toolName,
                                'result' => $result,
                            ];
                        }
                    }

                    $toolTraces[] = [
                        'tool' => $toolName,
                        'args' => $call['args'],
                        'result' => $result,
                    ];

                    $toolResponseParts[] = [
                        'functionResponse' => [
                            'name' => $toolName,
                            'response' => empty($result) ? (object) [] : $result,
                        ],
                    ];
                }

                if ($lastBrowseCatalogResult !== null) {
                    $isEmpty = ($lastBrowseCatalogResult['catalog_status'] ?? '') === 'empty'
                        || (empty($lastBrowseCatalogResult['has_flyer_images'])
                            && ($lastBrowseCatalogResult['total_items'] ?? 0) === 0
                            && ($lastBrowseCatalogResult['total_deals'] ?? 0) === 0);

                    if ($isEmpty) {
                        $finalReply = "Maazrat! Hamara menu filhal available nahi hai.";
                    } elseif (!empty($lastBrowseCatalogResult['has_flyer_images'])) {
                        $finalReply = "Yeh raha hamara menu! 📜";
                    } else {
                        $finalReply = (string) ($lastBrowseCatalogResult['text_menu'] ?? "Maazrat! Menu info available nahi hai.");
                    }
                    break;
                }

                $contents[] = [
                    'role' => 'user',
                    'parts' => $toolResponseParts,
                ];

                // Continue loop to let model synthesize final answer from tool output
                continue;
            }

            // Model returned textual response without further tool calls
            $finalReply = (string) ($response['text'] ?? '');
            break;
        }

        if ($lastSuccessfulMutation !== null) {
            $mTool = $lastSuccessfulMutation['tool'];
            $mRes = $lastSuccessfulMutation['result'];
            $itemName = $mRes['added_item']['name'] ?? ($mRes['deal_name'] ?? 'Item');
            $total = $mRes['total'] ?? '';
            $finalReply = match ($mTool) {
                'Create_Order' => !empty($mRes['delivery_fee']) && (float) $mRes['delivery_fee'] > 0
                    ? "Order #" . ($mRes['order_number'] ?? '') . " receive ho gaya hai. Subtotal " . ($mRes['subtotal'] ?? '') . " PKR + Delivery " . ($mRes['delivery_fee'] ?? '') . " PKR = Total: {$total} PKR. Shukriya!"
                    : "Order #" . ($mRes['order_number'] ?? '') . " receive ho gaya hai. Total: {$total} PKR. Shukriya!",
                'Add_To_Cart' => "{$itemName} note kar liya hai! Abhi tak ka total: {$total} PKR.",
                'Add_Deal_To_Cart' => "{$itemName} note kar liya hai! Abhi tak ka total: {$total} PKR.",
                'Update_Quantity' => "Item ki quantity update kar di hai. Abhi tak ka total: {$total} PKR.",
                'Update_Cart_Addons' => "Add-ons note kar liye hain. Abhi tak ka total: {$total} PKR.",
                'Remove_From_Cart' => "Item order se hata diya gaya hai.",
                default => "Aap ki request process kar di gayi hai.",
            };
        }

        if (empty($finalReply) && empty($usedTools)) {
            $finalReply = "Ji batayein, main aapki kya madad kar sakta hoon?";
        }

        // Determine intent based on tools and text
        $intent = 'general';
        if (in_array('Search_Catalog', $usedTools, true) || in_array('Browse_Catalog', $usedTools, true)) {
            $intent = 'catalog_query';
        }

        $confidence = !empty($usedTools) ? 0.98 : 0.90;

        return [
            'reply' => trim($finalReply),
            'used_tools' => array_values(array_unique($usedTools)),
            'intent' => $intent,
            'confidence' => $confidence,
            'handoff_required' => false,
            'provider' => 'Gemini',
            'model' => $meteringContext?->requestedModel ?? $this->client->getModel(),
            'http_status' => $lastHttpStatus,
            'tool_traces' => $toolTraces,
        ];
    }
}
