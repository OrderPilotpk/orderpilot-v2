<?php

namespace App\Domain\AI\Runtime;

use App\Domain\AI\Contracts\AiLlmClient;
use App\Domain\AI\DTOs\AiMessage;
use App\Domain\AI\DTOs\AiMessagePart;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Services\AiResponseQualityGuard;
use App\Domain\AI\Services\AiResponseSanitizer;
use App\Domain\AI\Services\CatalogFactualValidator;
use App\Domain\AI\Services\CheckoutSummaryFacts;
use App\Domain\AI\Services\CustomerLanguageResolver;
use App\Domain\AI\Tools\AiToolRegistry;
use App\Services\SensitiveDataRedactor;
use Illuminate\Support\Facades\Log;

class AgentRuntime
{
    private const MAX_TURNS = 5;

    public function __construct(
        private readonly AiLlmClient $client,
        private readonly AiToolRegistry $toolRegistry,
        private readonly AiResponseQualityGuard $qualityGuard = new AiResponseQualityGuard(),
        private readonly CustomerLanguageResolver $languageResolver = new CustomerLanguageResolver(),
        private readonly CatalogFactualValidator $catalogValidator = new CatalogFactualValidator()
    ) {}

    /**
     * Execute an agentic conversational turn with tool-calling loop.
     *
     * @param string $systemInstruction
     * @param array<int, array{role: string, text: string}> $history
     * @param string $incomingText
     * @param array<string, mixed> $context
     * @param array<int, string>|null $allowedTools
     * @param AiProviderCallContext|null $meteringContext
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
        $isVoice = (isset($meteringContext->inputModality) && $meteringContext->inputModality === 'voice') || ! empty($context['audio_base64']);

        $targetLanguage = $context['target_language'] ?? ($isVoice ? null : $this->languageResolver->resolve($incomingText));
        // 1. Build initial contents
        $messages = [];

        foreach ($history as $msg) {
            $role = in_array(strtolower($msg['role']), ['customer', 'user', 'client']) ? 'user' : 'assistant';
            $text = trim((string) ($msg['text'] ?? ''));
            if ($text !== '') {
                $messages[] = new AiMessage($role, [AiMessagePart::text($text)]);
            }
        }

        $userParts = [];
        if (! empty($context['audio_base64'])) {
            $rawMime = (string) ($context['audio_mime_type'] ?? 'audio/ogg');
            $cleanMime = str_contains($rawMime, ';') ? trim(explode(';', $rawMime)[0]) : $rawMime;
            if (empty($cleanMime) || str_contains($cleanMime, 'opus')) {
                $cleanMime = 'audio/ogg';
            }
            $userParts[] = AiMessagePart::audio($cleanMime, (string) $context['audio_base64']);
        }
        if (! empty($context['image_base64']) && ! empty($context['image_mime_type'])) {
            $userParts[] = AiMessagePart::image((string) $context['image_mime_type'], (string) $context['image_base64']);
        }

        $userText = !empty($incomingText) ? $incomingText : ($isVoice
            ? '🎤 [Customer sent a WhatsApp voice note. Listen to the audio and process their request/order.]'
            : (($context['input_media_type'] ?? null) === 'document'
                ? '[Customer sent a document whose contents are not visible.]'
                : '[Customer sent an image. Inspect it before deciding what it represents.]'));
        $userParts[] = AiMessagePart::text($userText);

        $messages[] = AiMessage::user($userParts);

        $tools = $this->toolRegistry->getDefinitions($allowedTools);
        $toolTraces = (array) ($context['preexecuted_tool_traces'] ?? []);
        $usedTools = array_values(array_filter(array_map(
            fn ($trace) => (string) ($trace['tool'] ?? ''),
            $toolTraces
        )));
        $finalReply = '';
        $turns = 0;
        $lastHttpStatus = 200;
        $lastProvider = null;
        $lastModel = null;
        $executedCalls = [];
        $lastSuccessfulMutation = null;
        $lastBrowseCatalogResult = null;

        $toolFailureCounts = [];

        while ($turns < self::MAX_TURNS) {
            $turns++;

            try {
                $response = $meteringContext === null
                    ? $this->client->generateContent($messages, $tools, $systemInstruction)
                    : $this->client->generateContent($messages, $tools, $systemInstruction, $meteringContext->forTurn($turns));
                $lastHttpStatus = $response->httpStatus;
                $lastProvider = $response->provider ?? $lastProvider;
                $lastModel = $response->model ?? $lastModel;
            } catch (\Throwable $e) {
                $sanitizedError = SensitiveDataRedactor::redact($e->getMessage());
                Log::error("AgentRuntime generation failed on turn {$turns}: {$sanitizedError}");

                // If a mutation already succeeded in this run, do NOT fail or re-run mutations.
                // Return authoritative, customer-safe response generated from the real Laravel tool result.
                if ($lastSuccessfulMutation !== null) {
                    $mTool = $lastSuccessfulMutation['tool'];
                    $mRes = $lastSuccessfulMutation['result'];

                    $finalReply = $this->formatFallbackMutationReply($mTool, $mRes, $targetLanguage);
                    $lastHttpStatus = 200;
                    break;
                }

                throw $e;
            }

            if ($response->hasToolCalls()) {
                // Model requested one or more tool calls
                if ($response->assistantMessage !== null) {
                    $messages[] = $response->assistantMessage;
                } else {
                    $assistantParts = [];
                    foreach ($response->toolCalls as $call) {
                        $assistantParts[] = AiMessagePart::toolCall($call->name, $call->args, $call->id);
                    }
                    $messages[] = AiMessage::assistant($assistantParts);
                }

                $toolResultParts = [];

                foreach ($response->toolCalls as $call) {
                    $toolName = $call->name;
                    $usedTools[] = $toolName;

                    // Break only retries of the same action. Independent lines
                    // in a multi-item order must not be suppressed because a
                    // sibling needs clarification.
                    $failureKey = $toolName . ':' . md5(json_encode($call->args));
                    if (($toolFailureCounts[$failureKey] ?? 0) >= 2) {
                        Log::warning("Native AI: breaking retry loop for repeatedly failing tool {$toolName}");
                        $result = [
                            'success' => false,
                            'error' => 'REPEATED_TOOL_FAILURE_BREAKER',
                            'message' => "Tool {$toolName} has failed multiple times in this conversation. STOP calling {$toolName}. Please answer the customer directly, explain why this action could not be completed, and ask for needed details or suggest an alternative.",
                        ];
                    } else {
                        // Per-turn idempotency protection: do not execute identical tool call twice in same turn
                        $callSignature = $toolName . ':' . md5(json_encode($call->args));
                        if (isset($executedCalls[$callSignature])) {
                            Log::info("Native AI idempotency: reusing result for {$toolName}");
                            $result = $executedCalls[$callSignature];
                        } else {
                            Log::info("Native AI executing tool: {$toolName}", [
                                'args' => $call->args,
                                'context' => ['business_id' => $context['business_id'] ?? null],
                            ]);

                            $result = $this->toolRegistry->execute($toolName, $call->args, $context, $allowedTools);
                            $executedCalls[$callSignature] = $result;
                        }
                    }

                    // Track tool failure counts
                    $isFailure = ! empty($result['error']) || (isset($result['success']) && $result['success'] === false);
                    if ($isFailure) {
                        $toolFailureCounts[$failureKey] = ($toolFailureCounts[$failureKey] ?? 0) + 1;
                        if ($toolFailureCounts[$failureKey] >= 2) {
                            $result['system_guidance'] = "Tool {$toolName} has failed multiple times. Do NOT call {$toolName} again in this turn. Explain the issue to the customer and ask for clarification.";
                        }
                    }

                    if ($toolName === 'Browse_Catalog') {
                        $lastBrowseCatalogResult = $result;
                    }

                    // Track mutation tools for transactional safety
                    if (in_array($toolName, ['Add_To_Cart', 'Add_Deal_To_Cart', 'Update_Quantity', 'Update_Cart_Addons', 'Remove_From_Cart', 'Reset_Session', 'Set_Customer_Name', 'Submit_Payment_Receipt', 'Create_Order', 'Decline_Order', 'Resolve_Item_Proposal'], true)) {
                        if (! empty($result['success'])) {
                            $lastSuccessfulMutation = [
                                'tool' => $toolName,
                                'result' => $result,
                            ];
                        }
                    }

                    $toolTraces[] = [
                        'tool' => $toolName,
                        'args' => $call->args,
                        'result' => $result,
                    ];

                    $toolResultParts[] = AiMessagePart::toolResult($toolName, empty($result) ? [] : $result, $call->id);
                }

                $messages[] = AiMessage::tool($toolResultParts);

                // Continue loop to let model synthesize final answer from tool output
                continue;
            }

            // Model returned textual response without further tool calls
            $finalReply = (string) ($response->text ?? '');
            break;
        }

        if (empty(trim($finalReply))) {
            if ($lastSuccessfulMutation !== null) {
                $finalReply = $this->formatFallbackMutationReply(
                    $lastSuccessfulMutation['tool'],
                    $lastSuccessfulMutation['result'],
                    $targetLanguage
                );
            } elseif ($lastBrowseCatalogResult !== null) {
                $isEmpty = ($lastBrowseCatalogResult['catalog_status'] ?? '') === 'empty'
                    || (empty($lastBrowseCatalogResult['has_flyer_images'])
                        && ($lastBrowseCatalogResult['total_items'] ?? 0) === 0
                        && ($lastBrowseCatalogResult['total_deals'] ?? 0) === 0);

                if ($isEmpty) {
                    $finalReply = match ($targetLanguage) {
                        CustomerLanguageResolver::LANG_ENGLISH => 'Maazrat! Our menu is currently unavailable.',
                        CustomerLanguageResolver::LANG_URDU => 'معذرت! ہمارا مینو فی الحال دستیاب نہیں ہے۔',
                        CustomerLanguageResolver::LANG_SINDHI => 'معذرت! اسان جو مينو في الحال دستياب ناهي.',
                        default => 'Maazrat! Hamara menu filhal available nahi hai.',
                    };
                } elseif (! empty($lastBrowseCatalogResult['has_flyer_images'])) {
                    $finalReply = match ($targetLanguage) {
                        CustomerLanguageResolver::LANG_ENGLISH => 'Here is our menu! 📜',
                        CustomerLanguageResolver::LANG_URDU => 'یہ رہا ہمارا مینو! 📜',
                        CustomerLanguageResolver::LANG_SINDHI => 'هي رهيو اسان جو مينو! 📜',
                        default => 'Yeh raha hamara menu! 📜',
                    };
                } else {
                    $defaultFallback = match ($targetLanguage) {
                        CustomerLanguageResolver::LANG_ENGLISH => 'Sorry! Menu info is unavailable.',
                        CustomerLanguageResolver::LANG_URDU => 'معذرت! مینو کی معلومات دستیاب نہیں ہیں۔',
                        CustomerLanguageResolver::LANG_SINDHI => 'معذرت! مينو جي معلومات دستياب ناهي.',
                        default => 'Maazrat! Menu info available nahi hai.',
                    };
                    $finalReply = (string) ($lastBrowseCatalogResult['text_menu'] ?? $defaultFallback);
                }
            } elseif (! empty($toolTraces)) {
                $lastTrace = end($toolTraces);
                $lastTool = strtolower(str_replace('_', '', (string) ($lastTrace['tool'] ?? '')));
                if ($lastTool === 'proposeitem' && ! empty($lastTrace['result']['success'])) {
                    $finalReply = '';
                } else {
                    $err = $lastTrace['result']['message'] ?? ($lastTrace['result']['error'] ?? null);
                    if ($err) {
                        $finalReply = is_string($err) ? "Maazrat, request process nahi ho saki: {$err}" : "Maazrat, aap ki request process nahi ho saki. Please check kar ke dobara bataiye.";
                    } else {
                        $finalReply = 'Ji batayein, main aapki kya madad kar sakta hoon?';
                    }
                }
            } elseif (empty($usedTools)) {
                $finalReply = 'Ji batayein, main aapki kya madad kar sakta hoon?';
            }
        }

        // Determine intent based on tools and text
        $intent = 'general';
        if (in_array('Reset_Session', $usedTools, true)) {
            $intent = 'reset_session';
        } elseif (in_array('Submit_Payment_Receipt', $usedTools, true)) {
            $intent = 'payment_receipt';
        } elseif (in_array('Search_Catalog', $usedTools, true) || in_array('Browse_Catalog', $usedTools, true)) {
            $intent = 'catalog_query';
        }

        $sanitizedReply = \App\Domain\AI\Services\AiResponseSanitizer::sanitize($finalReply) ?? '';

        $echoRes = $this->qualityGuard->removeQuestionEcho($sanitizedReply, $incomingText);
        $candidateReply = $echoRes['clean_text'];
        $questionEchoRemoved = $echoRes['echo_removed'];

        $qualityRepairAttempted = false;
        $qualityRepairSucceeded = false;
        $qualityFailureReason = null;
        $handoffRequired = false;

        $isValidLanguage = $isVoice || (! $echoRes['is_empty'] && $this->qualityGuard->validateLanguage($candidateReply, $targetLanguage));

        if ($isValidLanguage) {
            $finalReply = $candidateReply;
        } else {
            // Attempt maximum ONE same-provider presentation repair
            $qualityRepairAttempted = true;
            $repairReason = $echoRes['is_empty'] ? 'empty_after_echo_removal' : 'language_mismatch';

            try {
                $targetLangName = strtoupper((string) $targetLanguage);
                $repairInstruction = "Rewrite the candidate response in {$targetLangName} only.\nPreserve all factual claims and numbers exactly.\nDo not introduce any new information.\nDo not remove operational qualifications.\nDo not repeat or quote the customer's question.\nReturn only the rewritten customer-facing answer.";

                $repairInput = $candidateReply !== '' ? $candidateReply : $sanitizedReply;
                $repairMessages = [
                    new AiMessage('user', [AiMessagePart::text("Candidate response to rewrite:\n".$repairInput)]),
                ];

                $repairTurn = $turns + 1;
                $repairMetering = $meteringContext !== null ? $meteringContext->forTurn($repairTurn) : null;

                $repairResponse = $this->client->generateContent($repairMessages, [], $repairInstruction, $repairMetering);
                $lastHttpStatus = $repairResponse->httpStatus;
                $lastProvider = $repairResponse->provider ?? $lastProvider;
                $lastModel = $repairResponse->model ?? $lastModel;

                $repairedRaw = (string) ($repairResponse->text ?? '');
                $repairedSanitized = \App\Domain\AI\Services\AiResponseSanitizer::sanitize($repairedRaw) ?? '';
                $repairedEchoRes = $this->qualityGuard->removeQuestionEcho($repairedSanitized, $incomingText);
                $repairedClean = $repairedEchoRes['clean_text'];

                if ($repairedEchoRes['echo_removed']) {
                    $questionEchoRemoved = true;
                }

                if (! $repairedEchoRes['is_empty'] && $this->qualityGuard->validateLanguage($repairedClean, $targetLanguage)) {
                    $finalReply = $repairedClean;
                    $qualityRepairSucceeded = true;
                    $qualityFailureReason = null;
                    $handoffRequired = false;
                } elseif ($lastSuccessfulMutation !== null) {
                    $qualityRepairSucceeded = false;
                    $qualityFailureReason = 'authoritative_mutation_reply_preserved';
                    $finalReply = $candidateReply !== '' ? $candidateReply : $sanitizedReply;
                    $handoffRequired = false;
                } elseif ($lastBrowseCatalogResult !== null) {
                    $qualityRepairSucceeded = false;
                    $qualityFailureReason = 'authoritative_catalog_reply_preserved';
                    $finalReply = $candidateReply !== '' ? $candidateReply : $sanitizedReply;
                    $handoffRequired = false;
                } else {
                    $qualityRepairSucceeded = false;
                    $qualityFailureReason = $repairedEchoRes['is_empty'] ? 'empty_after_echo_removal' : 'language_mismatch';
                    if ($candidateReply !== '') {
                        $finalReply = $candidateReply;
                        $handoffRequired = false;
                    } else {
                        $finalReply = $this->getFailSafeMessage($targetLanguage ?? CustomerLanguageResolver::LANG_ROMAN_URDU);
                        $handoffRequired = true;
                    }
                }
            } catch (\Throwable $e) {
                Log::error('Language quality repair failed: '.SensitiveDataRedactor::redact($e->getMessage()));
                $qualityRepairSucceeded = false;
                if ($lastSuccessfulMutation !== null) {
                    $qualityFailureReason = 'authoritative_mutation_reply_preserved';
                    $finalReply = $candidateReply !== '' ? $candidateReply : $sanitizedReply;
                    $handoffRequired = false;
                } elseif ($lastBrowseCatalogResult !== null) {
                    $qualityFailureReason = 'authoritative_catalog_reply_preserved';
                    $finalReply = $candidateReply !== '' ? $candidateReply : $sanitizedReply;
                    $handoffRequired = false;
                } else {
                    $qualityFailureReason = $repairReason;
                    if ($candidateReply !== '') {
                        $finalReply = $candidateReply;
                        $handoffRequired = false;
                    } else {
                        $finalReply = $this->getFailSafeMessage($targetLanguage ?? CustomerLanguageResolver::LANG_ROMAN_URDU);
                        $handoffRequired = true;
                    }
                }
            }
        }

        $validationRes = $this->catalogValidator->validate($finalReply, $incomingText, $context, $toolTraces);
        if ($validationRes['status'] === 'proposal_facts_mismatch') {
            $facts = $validationRes['evidence_summary'];
            try {
                $repairInstruction = 'Write one short customer-facing question asking permission to add the proposed catalog item. '
                    .'Use only the supplied item, variant, and quantity. Do not claim it was added. '
                    .'Do not add prices or other numbers. Match the customer language. Return only the question.';
                $repairMessages = [AiMessage::user([AiMessagePart::text(json_encode([
                    'customer_message' => $incomingText,
                    'proposal' => $facts,
                ]))])];
                $repairTurn = $turns + 1;
                $repairMetering = $meteringContext !== null ? $meteringContext->forTurn($repairTurn) : null;
                $repairResponse = $this->client->generateContent($repairMessages, [], $repairInstruction, $repairMetering);
                $repairText = AiResponseSanitizer::sanitize((string) ($repairResponse->text ?? '')) ?? '';
                $validationRes = $this->catalogValidator->validate($repairText, $incomingText, $context, $toolTraces);
            } catch (\Throwable $e) {
                Log::warning('Proposal wording repair failed: '.SensitiveDataRedactor::redact($e->getMessage()));
            }
            if ($validationRes['status'] === 'proposal_facts_mismatch') {
                $validationRes['reply'] = $this->getFailSafeMessage($targetLanguage ?? CustomerLanguageResolver::LANG_ROMAN_URDU);
                $handoffRequired = true;
            }
        }
        $finalReply = $validationRes['reply'];
        $checkoutSummaryReady = null;
        foreach (array_reverse($toolTraces) as $trace) {
            if (strtolower(str_replace('_', '', (string) ($trace['tool'] ?? ''))) !== 'createorder') {
                continue;
            }
            $facts = $trace['result'] ?? [];
            if (empty($facts['confirmation_required'])) {
                break;
            }
            $verifier = new CheckoutSummaryFacts();
            $missing = $verifier->missing($finalReply, $facts);
            if ($missing !== []) {
                try {
                    $repairInstruction = 'Compose a complete customer-facing order summary and one final consent question in the customer language. '
                        .'Use ONLY the JSON tool facts. Include each item with quantity and variant, subtotal, delivery fee and address for delivery, payment method, and total. '
                        .'Do not say the order is already placed. Return only the summary and question.';
                    $repairMessages = [AiMessage::user([AiMessagePart::text(json_encode([
                        'customer_message' => $incomingText,
                        'checkout_facts' => $facts,
                    ]))])];
                    $repairTurn = $turns + 1;
                    $repairMetering = $meteringContext !== null ? $meteringContext->forTurn($repairTurn) : null;
                    $repairResponse = $this->client->generateContent($repairMessages, [], $repairInstruction, $repairMetering);
                    $candidate = AiResponseSanitizer::sanitize((string) ($repairResponse->text ?? '')) ?? '';
                    $candidateValidation = $this->catalogValidator->validate($candidate, $incomingText, $context, $toolTraces);
                    $candidateMissing = $verifier->missing((string) $candidateValidation['reply'], $facts);
                    if ($candidateMissing === []) {
                        $validationRes = $candidateValidation;
                        $finalReply = (string) $candidateValidation['reply'];
                        $missing = [];
                    }
                } catch (\Throwable $e) {
                    Log::warning('Checkout summary wording repair failed: '.SensitiveDataRedactor::redact($e->getMessage()));
                }
            }
            $checkoutSummaryReady = $missing === [];
            if (! $checkoutSummaryReady) {
                $canonicalSummary = $this->formatAuthoritativeSummary($facts, $targetLanguage ?? CustomerLanguageResolver::LANG_ROMAN_URDU);
                $finalReply = $canonicalSummary;
                $checkoutSummaryReady = true;
                $validationRes['status'] = 'valid';
                $validationRes['reply'] = $canonicalSummary;
                $validationRes['violations'] = [];
                $handoffRequired = false;
            }
            break;
        }
        $factualValidationStatus = $validationRes['status'];
        $factualViolations = $validationRes['violations'];

        // Calibrated confidence and explicit provenance (Stage 2B / F15)
        $isFactualViolation = in_array($factualValidationStatus, ['rejected', 'unsupported_facts'], true) || ! empty($factualViolations);
        $isFactualRepaired = in_array($factualValidationStatus, ['repaired', 'claims_repaired'], true);
        $isBypassedNonMenu = $factualValidationStatus === 'bypassed_non_menu';

        $calibratedConfidence = match (true) {
            $handoffRequired => 0.20,
            $isFactualViolation => 0.35,
            $isFactualRepaired => 0.75,
            $qualityFailureReason !== null => 0.65,
            ! empty($usedTools) => 0.95,
            $isBypassedNonMenu => 0.88,
            default => 0.85,
        };

        $provenance = [
            'confidence_type' => 'heuristic_calibrated',
            'grounded' => ! $isFactualViolation && (! empty($usedTools) || $isBypassedNonMenu),
            'tool_count' => count($usedTools),
            'factual_validation_status' => $factualValidationStatus,
            'factual_violations_count' => count($factualViolations),
            'quality_repair_attempted' => $qualityRepairAttempted,
            'quality_repair_succeeded' => $qualityRepairSucceeded,
            'language_degraded' => $qualityFailureReason !== null,
            'clarification_requested' => str_contains($finalReply, '?') || str_contains($finalReply, 'specify') || str_contains($finalReply, 'bata'),
        ];

        return [
            'reply' => trim($finalReply),
            'used_tools' => array_values(array_unique($usedTools)),
            'intent' => $intent,
            'confidence' => $calibratedConfidence,
            'confidence_type' => 'heuristic_calibrated',
            'provenance' => $provenance,
            'handoff_required' => $handoffRequired,
            'provider' => $lastProvider ?? 'unknown',
            'model' => $lastModel ?? $this->client->getModel(),
            'http_status' => $lastHttpStatus,
            'tool_traces' => $toolTraces,
            'target_language' => $targetLanguage,
            'question_echo_removed' => $questionEchoRemoved,
            'quality_repair_attempted' => $qualityRepairAttempted,
            'quality_repair_succeeded' => $qualityRepairSucceeded,
            'quality_failure_reason' => $qualityFailureReason,
            'quality_degraded' => $handoffRequired || ($qualityFailureReason !== null),
            'factual_validation_status' => $factualValidationStatus,
            'factual_violations' => $factualViolations,
            'checkout_summary_ready' => $checkoutSummaryReady,
        ];
    }

    private function getFailSafeMessage(string $targetLanguage): string
    {
        return match (strtolower($targetLanguage)) {
            CustomerLanguageResolver::LANG_URDU => 'آپ کے پیغام کا شکریہ۔ ہمارا عملہ اس سلسلے میں آپ کی مدد کر سکتا ہے۔',
            CustomerLanguageResolver::LANG_SINDHI => 'توهان جي پيغام جي مهرباني. اسان جو عملو ان سلسلي ۾ توهان جي مدد ڪري سگهي ٿو.',
            CustomerLanguageResolver::LANG_ROMAN_URDU => 'Aapke paigham ka shukriya. Hamare staff member is silsile mein aapki madad kar sakte hain.',
            default => 'Thank you for your message. A staff member can assist with this request.',
        };
    }

    protected function formatFallbackMutationReply(string $mTool, array $mRes, ?string $targetLanguage): string
    {
        $orderNum = ! empty($mRes['order_number']) ? 'Order #'.$mRes['order_number'] : 'Order';
        $status = $mRes['status'] ?? 'new';
        $itemName = $mRes['added_item']['name'] ?? ($mRes['deal_name'] ?? 'Item');
        $total = $mRes['total'] ?? '';
        $subtotal = $mRes['subtotal'] ?? '';
        $deliveryFee = $mRes['delivery_fee'] ?? '';

        if ($targetLanguage === CustomerLanguageResolver::LANG_ENGLISH) {
            $statusText = $status === 'confirmed' ? 'has been confirmed' : 'has been received';

            return match ($mTool) {
                'Create_Order' => ! empty($deliveryFee) && (float) $deliveryFee > 0
                    ? "{$orderNum} {$statusText}. Subtotal {$subtotal} PKR + Delivery {$deliveryFee} PKR = Total: {$total} PKR. Thank you!"
                    : "{$orderNum} {$statusText}. Total: {$total} PKR. Thank you!",
                'Add_To_Cart', 'Add_Deal_To_Cart' => "{$itemName} has been added to your cart. Current total: {$total} PKR.",
                'Update_Quantity' => "Item quantity updated. Current total: {$total} PKR.",
                'Update_Cart_Addons' => "Add-ons updated. Current total: {$total} PKR.",
                'Remove_From_Cart' => 'Item removed from your order.',
                'Reset_Session' => 'Your active order has been cleared. What would you like to order?',
                'Submit_Payment_Receipt' => 'Receipt received. Payment verification is pending with our team.',
                default => 'Your request has been processed.',
            };
        }

        if ($targetLanguage === CustomerLanguageResolver::LANG_URDU) {
            $statusText = $status === 'confirmed' ? 'کنفرم ہو گیا ہے' : 'موصول ہو گیا ہے';

            return match ($mTool) {
                'Create_Order' => ! empty($deliveryFee) && (float) $deliveryFee > 0
                    ? "{$orderNum} {$statusText}۔ سب ٹوٹل {$subtotal} PKR + ڈلیوری {$deliveryFee} PKR = کل: {$total} PKR۔ شکریہ!"
                    : "{$orderNum} {$statusText}۔ کل: {$total} PKR۔ شکریہ!",
                'Add_To_Cart', 'Add_Deal_To_Cart' => "{$itemName} کارٹ میں شامل کر دیا گیا ہے۔ اب تک کا ٹوٹل: {$total} PKR۔",
                'Update_Quantity' => "آئٹم کی تعداد اپ ڈیٹ کر دی گئی ہے۔ اب تک کا ٹوٹل: {$total} PKR۔",
                'Update_Cart_Addons' => "ایڈ آنز نوٹ کر لیے گئے ہیں۔ اب تک کا ٹوٹل: {$total} PKR۔",
                'Remove_From_Cart' => 'آئٹم آرڈر سے ہٹا دیا گیا ہے۔',
                'Reset_Session' => 'موجودہ آرڈر صاف کر دیا گیا ہے۔ اب آپ کیا منگوانا چاہیں گے؟',
                'Submit_Payment_Receipt' => 'رسید موصول ہوئی ہے۔ ادائیگی کی تصدیق ہماری ٹیم کرے گی۔',
                default => 'آپ کی درخواست پر عمل کر دیا گیا ہے۔',
            };
        }

        if ($targetLanguage === CustomerLanguageResolver::LANG_SINDHI) {
            $statusText = $status === 'confirmed' ? 'ڪنفرم ٿي ويو آهي' : 'موصول ٿي ويو آهي';

            return match ($mTool) {
                'Create_Order' => ! empty($deliveryFee) && (float) $deliveryFee > 0
                    ? "{$orderNum} {$statusText}۔ سب ٽوٽل {$subtotal} PKR + ڊليوري {$deliveryFee} PKR = ڪل: {$total} PKR۔ مهرباني!"
                    : "{$orderNum} {$statusText}۔ ڪل: {$total} PKR۔ مهرباني!",
                'Add_To_Cart', 'Add_Deal_To_Cart' => "{$itemName} ڪارٽ ۾ شامل ڪيو ويو آهي۔ هاڻي تائين جو ٽوٽل: {$total} PKR۔",
                'Update_Quantity' => "شين جو تعداد اپڊيٽ ڪيو ويو آهي۔ هاڻي تائين جو ٽوٽل: {$total} PKR۔",
                'Update_Cart_Addons' => "ايڊ آنز اپڊيٽ ڪيا ويا آهن۔ هاڻي تائين جو ٽوٽل: {$total} PKR۔",
                'Remove_From_Cart' => 'شيءَ آرڊر مان هٽائي وئي آهي۔',
                'Reset_Session' => 'موجوده آرڊر صاف ڪيو ويو آهي۔ هاڻي ڇا گهرائڻ چاهيو ٿا؟',
                'Submit_Payment_Receipt' => 'رسيد ملي وئي آهي۔ ادائيگي جي تصديق اسان جي ٽيم ڪندي۔',
                default => 'توهان جي درخواست تي عمل ڪيو ويو آهي۔',
            };
        }

        // Default to Roman Urdu
        $statusText = $status === 'confirmed' ? 'confirm ho gaya hai' : 'receive ho gaya hai';

        return match ($mTool) {
            'Create_Order' => ! empty($deliveryFee) && (float) $deliveryFee > 0
                ? "{$orderNum} {$statusText}. Subtotal {$subtotal} PKR + Delivery {$deliveryFee} PKR = Total: {$total} PKR. Shukriya!"
                : "{$orderNum} {$statusText}. Total: {$total} PKR. Shukriya!",
            'Add_To_Cart' => "{$itemName} note kar liya hai! Abhi tak ka total: {$total} PKR.",
            'Add_Deal_To_Cart' => "{$itemName} note kar li hai! Abhi tak ka total: {$total} PKR.",
            'Update_Quantity' => "Item ki quantity update kar di hai. Abhi tak ka total: {$total} PKR.",
            'Update_Cart_Addons' => "Add-ons note kar liye hain. Abhi tak ka total: {$total} PKR.",
            'Remove_From_Cart' => 'Item order se hata diya gaya hai.',
            'Reset_Session' => 'Maujooda order clear ho gaya hai. Ab kya mangwana chahenge?',
            'Submit_Payment_Receipt' => 'Receipt mil gayi hai. Payment verification team karegi.',
            default => 'Aap ki request process kar di gayi hai.',
        };
    }

    private function formatAuthoritativeSummary(array $facts, string $targetLanguage): string
    {
        $lines = ['Order Summary:'];
        foreach ($facts['items'] ?? [] as $it) {
            $itemLine = ($it['quantity'] ?? 1).'x '.($it['name'] ?? '');
            if (! empty($it['variant'])) {
                $itemLine .= ' ('.$it['variant'].')';
            }
            if (! empty($it['unit_price']) && ! empty($it['line_total'])) {
                $itemLine .= ' @ Rs '.number_format((float) $it['unit_price'], 0).' = Rs '.number_format((float) $it['line_total'], 0);
            }
            $lines[] = $itemLine;
        }
        $lines[] = 'Subtotal: Rs '.number_format((float) ($facts['subtotal'] ?? 0), 0);
        if (($facts['fulfillment_type'] ?? 'delivery') === 'delivery') {
            $lines[] = 'Delivery Fee: Rs '.number_format((float) ($facts['delivery_fee'] ?? 0), 0);
            if (! empty($facts['delivery_address'])) {
                $lines[] = 'Delivery Address: '.$facts['delivery_address'];
            }
        }
        $lines[] = 'Payment Method: '.strtoupper((string) ($facts['payment_method'] ?? 'COD'));
        $lines[] = 'Total Bill: Rs '.number_format((float) ($facts['total'] ?? 0), 0);
        $question = match (strtolower($targetLanguage)) {
            CustomerLanguageResolver::LANG_URDU => 'کیا میں آپ کا آرڈر کنفرم کر دوں؟',
            CustomerLanguageResolver::LANG_SINDHI => 'ڇا مان توهان جو آرڊر ڪنفرم ڪري ڇڏيان؟',
            CustomerLanguageResolver::LANG_ENGLISH => 'Would you like me to confirm this order?',
            default => 'Kya main aap ka order confirm kar doon?',
        };
        $lines[] = $question;

        return implode("\n", $lines);
    }
}
