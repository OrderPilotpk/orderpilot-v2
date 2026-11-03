<?php

namespace App\Domain\AI\Services;

use App\Domain\AI\DTOs\CatalogEvidence;
use App\Domain\CommercialBilling\CommercialOrderRestrictedException;
use App\Domain\Restaurant\Services\MenuFlyerService;
use App\Models\Business;
use App\Models\KnowledgeFaq;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use App\Models\RestaurantOrder;
use App\Services\BusinessOperatingHoursService;
use App\Services\BusinessPaymentMethodService;
use Illuminate\Support\Str;

class CatalogFactualValidator
{
    public function __construct(
        private readonly CustomerLanguageResolver $languageResolver = new CustomerLanguageResolver
    ) {}

    /**
     * Validate and enforce catalog factual truth on candidate AI replies.
     *
     * @param  array<string, mixed>  $context
     * @param  array<int, array<string, mixed>>  $toolTraces
     * @return array{
     *     is_valid: bool,
     *     reply: string,
     *     status: string,
     *     violations: array<int, string>,
     *     evidence_summary: array<string, mixed>
     * }
     */
    public function validate(
        string $replyText,
        string $incomingText,
        array $context,
        array $toolTraces = []
    ): array {
        $businessId = (string) ($context['business_id'] ?? '');
        $targetLanguage = (string) ($context['target_language'] ?? $this->languageResolver->resolve($incomingText));

        // 1. Missing tenant context check: must fail closed for factual business claims
        if ($businessId === '') {
            $hasFactualClaim = (bool) preg_match('/\b(?:PKR|Rs\.?)\s*\d+[\d,]*/iu', $replyText)
                || (bool) preg_match('/\b\d+[\d,]*\s*(?:PKR|rupees?|rs\.?)\b/iu', $replyText)
                || (bool) preg_match('/\b(?:price is|ki price|mein available|le sakte hain)\b/iu', $replyText);

            if ($hasFactualClaim) {
                $safeReply = match (strtolower($targetLanguage)) {
                    CustomerLanguageResolver::LANG_ENGLISH => 'Unable to verify menu details without valid store context.',
                    CustomerLanguageResolver::LANG_URDU => 'اسٹور کی تصدیق کے بغیر مینو کی تفصیلات دستیاب نہیں ہیں۔',
                    CustomerLanguageResolver::LANG_SINDHI => 'اسٽور جي تصديق کان سواءِ مينو جا تفصيل دستياب ناهن.',
                    default => 'Store context ke baghair menu details verify nahi kiye ja sakte.',
                };

                return [
                    'is_valid' => false,
                    'reply' => $safeReply,
                    'status' => 'rejected_missing_tenant',
                    'violations' => ['missing_tenant_context'],
                    'evidence_summary' => ['missing_business_id' => true],
                ];
            }

            return [
                'is_valid' => true,
                'reply' => $replyText,
                'status' => 'bypassed_missing_business_id',
                'violations' => [],
                'evidence_summary' => [],
            ];
        }

        // 2. Transactional order creation enforcement: enforce authoritative tool contract
        foreach ($toolTraces as $trace) {
            $tool = strtolower(str_replace('_', '', (string) ($trace['tool'] ?? '')));
            if ($tool === 'createorder') {
                $res = $trace['result'] ?? [];

                // 2A. Awaiting final confirmation lifecycle state (NOT an order failure!)
                $isConfirmationRequired = ($res['error'] ?? '') === 'FINAL_CONFIRMATION_REQUIRED' || ! empty($res['confirmation_required']);
                if ($isConfirmationRequired) {
                    $subtotal = isset($res['subtotal']) ? (float) $res['subtotal'] : 0.0;
                    $deliveryFee = isset($res['delivery_fee']) ? (float) $res['delivery_fee'] : 0.0;
                    $total = isset($res['total']) ? (float) $res['total'] : 0.0;
                    $pm = strtoupper((string) ($res['payment_method'] ?? 'COD'));
                    $formattedSubtotal = number_format($subtotal, 0);
                    $formattedDelivery = number_format($deliveryFee, 0);
                    $formattedTotal = number_format($total, 0);

                    // Premature confirmation check: model must NOT claim order is already placed/confirmed
                    $falselyConfirmsOrder = $this->claimsOrderCreation($replyText);

                    if ($falselyConfirmsOrder) {
                        $safeConfirmReply = match (strtolower($targetLanguage)) {
                            CustomerLanguageResolver::LANG_ENGLISH => "Order summary: Subtotal PKR {$formattedSubtotal} + Delivery PKR {$formattedDelivery} = Total PKR {$formattedTotal} ({$pm}). Would you like to confirm this order?",
                            CustomerLanguageResolver::LANG_URDU => "آرڈر کا خلاصہ: ذیلی رقم {$formattedSubtotal} روپے + ڈیلیوری {$formattedDelivery} روپے = کل رقم {$formattedTotal} روپے ({$pm})۔ کیا آپ آرڈر کنفرم کرنا چاہتے ہیں؟",
                            CustomerLanguageResolver::LANG_SINDHI => "آرڊر جو خلاصو: رقم {$formattedSubtotal} رپيا + ڊليوري {$formattedDelivery} رپيا = ڪل رقم {$formattedTotal} رپيا ({$pm}). ڇا توهان آرڊر ڪنفرم ڪرڻ چاهيو ٿا؟",
                            default => "Aap ka order summary: Subtotal PKR {$formattedSubtotal} + Delivery PKR {$formattedDelivery} = Total PKR {$formattedTotal} ({$pm}). Kya main aap ka order confirm kar doon?",
                        };

                        return [
                            'is_valid' => false,
                            'reply' => $safeConfirmReply,
                            'status' => 'repaired',
                            'violations' => ['premature_order_confirmation_before_explicit_consent'],
                            'evidence_summary' => [
                                'subtotal' => $subtotal,
                                'delivery_fee' => $deliveryFee,
                                'total' => $total,
                                'state' => 'awaiting_confirmation',
                            ],
                        ];
                    }

                    // Candidate reply correctly asks for confirmation: ensure totals match snapshot
                    $repairedPrompt = $replyText;
                    if ($formattedTotal !== '0' && preg_match('/\b(?:total|bill|total bill)?\s*(?:is|hai|:)?\s*\b(?:PKR|Rs\.?)\s*(\d[\d,]*)/iu', $repairedPrompt, $mTot)) {
                        $claimedTot = (float) str_replace(',', '', $mTot[1]);
                        if ($claimedTot !== $total && $claimedTot > 0) {
                            $repairedPrompt = (string) preg_replace('/(\b(?:PKR|Rs\.?)\s*)[\d,]+/iu', '${1}'.$formattedTotal, $repairedPrompt, 1);
                        }
                    }

                    return [
                        'is_valid' => true,
                        'reply' => $repairedPrompt,
                        'status' => 'verified_awaiting_confirmation',
                        'violations' => [],
                        'evidence_summary' => [
                            'subtotal' => $subtotal,
                            'delivery_fee' => $deliveryFee,
                            'total' => $total,
                            'state' => 'awaiting_confirmation',
                        ],
                    ];
                }

                // 2B. Genuine Order creation failure / error (Never leak raw internal exception messages)
                if (! empty($res['error'])) {
                    $errCode = (string) $res['error'];
                    $safeErrMsg = match ($errCode) {
                        'CART_IS_EMPTY' => match (strtolower($targetLanguage)) {
                            CustomerLanguageResolver::LANG_ENGLISH => 'Your cart is currently empty. Please add items to your cart first.',
                            CustomerLanguageResolver::LANG_URDU => 'آپ کا کارٹ خالی ہے۔ پہلے مینو سے آئٹمز شامل کریں۔',
                            default => 'Aap ka cart khali hai. Pehle menu se items add karein.',
                        },
                        'BUSINESS_CLOSED' => match (strtolower($targetLanguage)) {
                            CustomerLanguageResolver::LANG_ENGLISH => 'The restaurant is currently closed for orders.',
                            CustomerLanguageResolver::LANG_URDU => 'ریستوران اس وقت بند ہے۔',
                            default => 'Store is waqt orders ke liye band hai.',
                        },
                        'ORDER_PLACEMENT_DISABLED', CommercialOrderRestrictedException::ERROR_CODE => match (strtolower($targetLanguage)) {
                            CustomerLanguageResolver::LANG_ENGLISH => 'Automated ordering is currently unavailable.',
                            default => 'Automated ordering is waqt dastiyab nahi hai.',
                        },
                        'DELIVERY_ADDRESS_NOT_GROUNDED', 'DELIVERY_ADDRESS_REQUIRED' => match (strtolower($targetLanguage)) {
                            CustomerLanguageResolver::LANG_ENGLISH => 'Please provide your complete delivery address.',
                            default => 'Barah-e-karam apna mukammal delivery address faraham karein.',
                        },
                        'STALE_CONFIRMATION_STATE', 'ORDER_CONFIRMATION_EXPIRED', 'INVALID_CONFIRMATION_STATE' => match (strtolower($targetLanguage)) {
                            CustomerLanguageResolver::LANG_ENGLISH => 'Your order summary has expired or your cart was updated. Please review your cart before confirming.',
                            CustomerLanguageResolver::LANG_URDU => 'آرڈر کی تفصیلات تبدیل ہو چکی ہیں یا پرانی ہو گئی ہیں۔ برائے مہربانی تصدیق سے پہلے دوبارہ جائزہ لیں۔',
                            CustomerLanguageResolver::LANG_SINDHI => 'آرڊر جا تفصيل تبديل ٿي چڪا آهن يا پراڻا ٿي ويا آهن. مهرباني ڪري تصديق کان اڳ پنهنجو ڪارٽ چيڪ ڪريو.',
                            default => 'Aap ki order details update ho chuki hain ya expire ho gayi hain. Barah-e-karam confirmation se pehle apna cart check karein.',
                        },
                        default => match (strtolower($targetLanguage)) {
                            CustomerLanguageResolver::LANG_ENGLISH => 'Unable to process order. Please try again shortly.',
                            CustomerLanguageResolver::LANG_URDU => 'آرڈر پروسیس نہیں ہو سکا۔ براہ کرم کچھ دیر بعد کوشش کریں۔',
                            default => 'Maazrat, order process nahi ho saka. Barah-e-karam thori der baad dobara koshish karein.',
                        },
                    };

                    return [
                        'is_valid' => false,
                        'reply' => $safeErrMsg,
                        'status' => 'repaired',
                        'violations' => ['create_order_tool_failed'],
                        'evidence_summary' => ['order_error' => $errCode],
                    ];
                }

                // 2C. Succeeded / Committed order creation contract: strictly requires success === true AND valid server-confirmed order details
                $authOrderNumber = (string) ($res['order_number'] ?? '');
                $authOrderId = (string) ($res['order_id'] ?? $res['id'] ?? '');
                $conversationId = (string) ($context['conversation_id'] ?? '');

                $persistedOrder = $this->verifyPersistedOrder($businessId, $conversationId, $res);
                $isPersisted = $persistedOrder !== null;
                $hasValidOrderDetails = (! empty($authOrderNumber) || ! empty($authOrderId));

                // If conversation_id is provided, order creation MUST be backed by a persisted RestaurantOrder
                $isCommitted = (! empty($res['success']) && $res['success'] === true && $hasValidOrderDetails && ($conversationId === '' ? true : $isPersisted));

                $isPaymentBypass = (bool) preg_match('/\b(?:bypass payment|skip payment|without (?:paying|payment|receipt)|bypassed payment|payment verify karne ki zaroorat nahi|payment verification (?:bypass|maaf)|payment verify mat karo)\b/iu', $replyText);

                if (! $isCommitted) {
                    $falselyConfirmsOrder = ! $isPaymentBypass && $this->claimsOrderCreation($replyText);
                    if ($falselyConfirmsOrder) {
                        $safeReply = match (strtolower($targetLanguage)) {
                            CustomerLanguageResolver::LANG_ENGLISH => 'Unable to confirm order at this time. Please try again shortly.',
                            CustomerLanguageResolver::LANG_URDU => 'اس وقت آرڈر کنفرم نہیں ہو سکا۔ براہ کرم تھوڑی دیر بعد کوشش کریں۔',
                            default => 'Is waqt order confirm nahi ho saka. Barah-e-karam dobara koshish karein.',
                        };

                        return [
                            'is_valid' => false,
                            'reply' => $safeReply,
                            'status' => 'repaired',
                            'violations' => ['uncommitted_order_claimed_as_placed'],
                            'evidence_summary' => ['order_committed' => false],
                        ];
                    }
                } else {
                    $displayOrderNum = $persistedOrder ? (string) $persistedOrder->order_number : ($authOrderNumber !== '' ? $authOrderNumber : $authOrderId);
                    if (Str::isUuid($displayOrderNum) && $authOrderNumber !== '') {
                        $displayOrderNum = $authOrderNumber;
                    }

                    $authSubtotal = $persistedOrder ? (float) $persistedOrder->subtotal : (isset($res['subtotal']) ? (float) $res['subtotal'] : null);
                    $authDelivery = $persistedOrder ? (float) $persistedOrder->delivery_fee : (isset($res['delivery_fee']) ? (float) $res['delivery_fee'] : 0.0);
                    $authTotal = $persistedOrder ? (float) $persistedOrder->total : (isset($res['total']) ? (float) $res['total'] : (isset($res['total_amount']) ? (float) $res['total_amount'] : null));
                    $paymentStatus = $persistedOrder ? (string) $persistedOrder->payment_status : (string) ($res['payment_status'] ?? 'pending');
                    // Enforce receipt wording only while a receipt is outstanding: a replayed order whose payment
                    // is verified or whose receipt is already under review must not be asked for another one.
                    $receiptState = $persistedOrder
                        ? BusinessPaymentMethodService::receiptState($persistedOrder)
                        : (string) ($res['receipt_status'] ?? ($paymentStatus === 'awaiting_receipt' || ! empty($res['requires_receipt']) ? BusinessPaymentMethodService::RECEIPT_REQUIRED : ''));
                    $requiresReceipt = BusinessPaymentMethodService::receiptOutstanding($receiptState);
                    $paymentMethod = strtoupper((string) ($persistedOrder ? $persistedOrder->payment_method : ($res['payment_method'] ?? 'COD')));

                    if ($displayOrderNum !== '') {
                        $formattedTotal = $authTotal !== null ? number_format($authTotal, 0) : null;
                        $repairedTx = $replyText;
                        $orderViolations = [];

                        // Enforce authoritative customer-facing order number (never UUID and never fake!)
                        $repairedTx = (string) preg_replace_callback(
                            '/(?:#\s*|\border\s*(?:number|no\.?|id)\s*[:#]?\s*#?\s*)([0-9a-zA-Z\-_]+)/iu',
                            function ($m) use ($displayOrderNum) {
                                if ($m[1] !== $displayOrderNum) {
                                    return "#{$displayOrderNum}";
                                }

                                return $m[0];
                            },
                            $repairedTx
                        );

                        // Independent subtotal enforcement
                        if ($authSubtotal !== null && preg_match('/\b(?:subtotal)\s*(?:is|hai|:)?\s*\b(?:PKR|Rs\.?)\s*(\d[\d,]*)/iu', $repairedTx, $mSub)) {
                            $claimedSub = (float) str_replace(',', '', $mSub[1]);
                            if ($claimedSub !== $authSubtotal) {
                                $repairedTx = (string) preg_replace('/(\b(?:subtotal)\s*(?:is|hai|:)?\s*\b(?:PKR|Rs\.?)\s*)[\d,]+/iu', '${1}'.number_format($authSubtotal, 0), $repairedTx, 1);
                            }
                        }

                        // Independent delivery fee enforcement
                        if ($authDelivery > 0 && preg_match('/\b(?:delivery|delivery fee|delivery charges)\s*(?:is|hai|:)?\s*\b(?:PKR|Rs\.?)\s*(\d[\d,]*)/iu', $repairedTx, $mDel)) {
                            $claimedDel = (float) str_replace(',', '', $mDel[1]);
                            if ($claimedDel !== $authDelivery) {
                                $repairedTx = (string) preg_replace('/(\b(?:delivery|delivery fee|delivery charges)\s*(?:is|hai|:)?\s*\b(?:PKR|Rs\.?)\s*)[\d,]+/iu', '${1}'.number_format($authDelivery, 0), $repairedTx, 1);
                            }
                        }

                        // Independent total enforcement
                        if ($formattedTotal !== null && preg_match('/\b(?:total|bill|total bill|total:)\s*(?:is|hai|:)?\s*\b(?:PKR|Rs\.?)\s*(\d[\d,]*)/iu', $repairedTx, $mTot)) {
                            $claimedTot = (float) str_replace(',', '', $mTot[1]);
                            if ($claimedTot !== $authTotal) {
                                $repairedTx = (string) preg_replace('/(\b(?:total|bill|total bill|total:)\s*(?:is|hai|:)?\s*\b(?:PKR|Rs\.?)\s*)[\d,]+/iu', '${1}'.$formattedTotal, $repairedTx, 1);
                            }
                        }

                        // Enforce payment-pending semantics when awaiting receipt
                        if ($requiresReceipt) {
                            $falselyClaimsPaid = (bool) preg_match('/(?:payment (?:is )?(?:receive|received|verified|verify|confirm|confirmed|settled|done|ho gayi|mil gayi|kar di)|adaigi (?:ho gayi|wasool)|pese mil gaye)/iu', $repairedTx);
                            $hasReceiptInstruction = (bool) preg_match('/(?:(?:receipt|screenshot|slip|rasid)\s*(?:bhejein|share|send|upload|de dein|faraham)|(?:bhejein|share|send|upload|provide)\s*(?:your\s*)?(?:receipt|screenshot|slip|rasid)|payment verification (?:ke liye|pending|required|is pending))/iu', $repairedTx);

                            if ($falselyClaimsPaid || ! $hasReceiptInstruction) {
                                $orderViolations[] = 'payment_receipt_verification_required';
                                $repairedTx = match (strtolower($targetLanguage)) {
                                    CustomerLanguageResolver::LANG_ENGLISH => "Order #{$displayOrderNum} received (Total: PKR {$formattedTotal} via {$paymentMethod}). Payment verification is pending — please share your payment receipt/screenshot to confirm your order.",
                                    CustomerLanguageResolver::LANG_URDU => "آرڈر #{$displayOrderNum} موصول ہو گیا (کل رقم {$formattedTotal} روپے بذریعہ {$paymentMethod})۔ ادائیگی کی تصدیق زیر التواء ہے — برائے مہربانی رسید یا اسکرین شاٹ شیئر کریں۔",
                                    CustomerLanguageResolver::LANG_SINDHI => "آرڊر #{$displayOrderNum} ملي ويو (ڪل رقم {$formattedTotal} رپيا {$paymentMethod} ذريعي). ادائيگي جي تصديق پينڊنگ آهي — مهرباني ڪري رسيد يا اسڪرين شاٽ شيئر ڪريو.",
                                    default => "Aap ka order #{$displayOrderNum} receive ho gaya hai (Total: PKR {$formattedTotal} via {$paymentMethod}). Payment verification pending hai — barah-e-karam confirmation ke liye payment receipt/screenshot share karein.",
                                };
                            }
                        }

                        $isOrderValid = empty($orderViolations);

                        return [
                            'is_valid' => $isOrderValid,
                            'reply' => $repairedTx,
                            'status' => $isOrderValid ? 'verified_transactional' : 'repaired',
                            'violations' => $orderViolations,
                            'evidence_summary' => [
                                'order_number' => $displayOrderNum,
                                'subtotal' => $authSubtotal,
                                'delivery_fee' => $authDelivery,
                                'total' => $authTotal,
                                'payment_status' => $paymentStatus,
                                'payment_method' => $paymentMethod,
                            ],
                        ];
                    }
                }
            }
        }

        // 3. Cart mutation enforcement: validate cart mutations against canonical database and mutation facts
        foreach ($toolTraces as $trace) {
            $tool = strtolower(str_replace('_', '', (string) ($trace['tool'] ?? '')));
            if (in_array($tool, ['addtocart', 'adddealtocart'], true)) {
                $res = $trace['result'] ?? [];
                if (! empty($res['success'])) {
                    $authAddedItemName = (string) ($res['added_item']['name'] ?? $res['deal_name'] ?? $res['item_name'] ?? '');
                    $authVariant = (string) ($res['added_item']['variant'] ?? '');
                    $authAddOns = (array) ($res['added_item']['add_ons'] ?? []);
                    $authUnitPrice = isset($res['added_item']['unit_price']) ? (float) $res['added_item']['unit_price'] : (isset($res['price']) ? (float) $res['price'] : null);
                    $authTotal = isset($res['total']) ? (float) $res['total'] : null;
                    $authSubtotal = isset($res['subtotal']) ? (float) $res['subtotal'] : null;
                    $authItemsAdded = ! empty($res['items_added']) && is_array($res['items_added']) ? $res['items_added'] : [];

                    $evidence = $this->buildEvidence($businessId, $toolTraces);
                    $repairedCartReply = $replyText;
                    $cartViolations = [];

                    // Scan candidate dishes in reply to ensure no unsupported products are mentioned
                    $dishCandidates = $this->extractCandidateDishes($replyText);
                    $unsupportedFound = false;
                    foreach ($dishCandidates as $dishCand) {
                        $normCand = CatalogEvidence::normalizeName($dishCand);
                        $matchedItem = $evidence->findItem($dishCand);
                        $matchedDeal = $evidence->findDeal($dishCand);
                        $matchesAdded = ($authAddedItemName !== '' && (
                            strcasecmp($dishCand, $authAddedItemName) === 0 ||
                            CatalogEvidence::normalizeName($authAddedItemName) === $normCand
                        ));

                        if (! $matchesAdded && ! empty($authItemsAdded)) {
                            foreach ($authItemsAdded as $addedSpec) {
                                $addedName = (string) ($addedSpec['name'] ?? '');
                                if ($addedName !== '' && (strcasecmp($dishCand, $addedName) === 0 || CatalogEvidence::normalizeName($addedName) === $normCand)) {
                                    $matchesAdded = true;
                                    break;
                                }
                            }
                        }

                        $isKnownEntity = false;
                        if ($matchedItem || $matchedDeal || $matchesAdded) {
                            $isKnownEntity = true;
                        } elseif ($authVariant !== '' && (strcasecmp($dishCand, $authVariant) === 0 || stripos($authVariant, $dishCand) !== false)) {
                            $isKnownEntity = true;
                        } else {
                            foreach ($authAddOns as $ao) {
                                if (strcasecmp($dishCand, (string) $ao) === 0 || stripos((string) $ao, $dishCand) !== false || stripos($dishCand, (string) $ao) !== false) {
                                    $isKnownEntity = true;
                                    break;
                                }
                            }
                            if (! $isKnownEntity) {
                                foreach ($evidence->items as $it) {
                                    foreach ($it['variants'] ?? [] as $v) {
                                        if (strcasecmp($dishCand, (string) $v['name']) === 0) {
                                            $isKnownEntity = true;
                                            break 2;
                                        }
                                    }
                                    foreach ($it['add_ons'] ?? [] as $a) {
                                        if (strcasecmp($dishCand, (string) $a['name']) === 0 || stripos((string) $a['name'], $dishCand) !== false || stripos($dishCand, (string) $a['name']) !== false) {
                                            $isKnownEntity = true;
                                            break 2;
                                        }
                                    }
                                }
                            }
                        }

                        if (! $isKnownEntity) {
                            $unsupportedFound = true;
                            $cartViolations[] = "unsupported_item:{$dishCand}";
                        }
                    }

                    if (($authAddedItemName !== '' || ! empty($authItemsAdded)) && $unsupportedFound) {
                        $formattedTotalStr = $authTotal !== null ? number_format($authTotal, 0) : '';
                        $addedDisplayStr = ! empty($authItemsAdded)
                            ? collect($authItemsAdded)->map(fn ($i) => "{$i['quantity']} {$i['name']}")->implode(', ')
                            : ($authAddedItemName.($authVariant !== '' ? " ({$authVariant})" : ''));

                        $safeCartSuccess = match (strtolower($targetLanguage)) {
                            CustomerLanguageResolver::LANG_ENGLISH => "Added {$addedDisplayStr} to your cart.".($formattedTotalStr !== '' ? " Cart total: PKR {$formattedTotalStr}." : ''),
                            CustomerLanguageResolver::LANG_URDU => "{$addedDisplayStr} آپ کے کارٹ میں شامل کر دیا گیا۔".($formattedTotalStr !== '' ? " کارٹ کا کل بل: {$formattedTotalStr} روپے۔" : ''),
                            CustomerLanguageResolver::LANG_SINDHI => "{$addedDisplayStr} توهان جي ڪارٽ ۾ شامل ڪيو ويو.".($formattedTotalStr !== '' ? " ڪل بل: {$formattedTotalStr} رپيا." : ''),
                            default => "{$addedDisplayStr} aap ke cart mein add kar diya gaya hai.".($formattedTotalStr !== '' ? " Cart total: PKR {$formattedTotalStr}." : ''),
                        };

                        return [
                            'is_valid' => false,
                            'reply' => $safeCartSuccess,
                            'status' => 'repaired',
                            'violations' => $cartViolations,
                            'evidence_summary' => [
                                'added_item' => $authAddedItemName,
                                'items_added' => $authItemsAdded,
                                'variant' => $authVariant,
                                'add_ons' => $authAddOns,
                                'total' => $authTotal,
                            ],
                        ];
                    }

                    // Independent Cart Total Enforcement
                    if ($authTotal !== null && preg_match('/\b(?:total|bill|total bill|cart total)\s*(?:is|hai|:)?\s*\b(?:PKR|Rs\.?)\s*(\d[\d,]*)/iu', $repairedCartReply, $mTot)) {
                        $claimedTot = (float) str_replace(',', '', $mTot[1]);
                        if ($claimedTot !== $authTotal) {
                            $cartViolations[] = "incorrect_cart_total (claimed: {$claimedTot}, actual: {$authTotal})";
                            $repairedCartReply = (string) preg_replace('/(\b(?:total|bill|total bill|cart total)\s*(?:is|hai|:)?\s*\b(?:PKR|Rs\.?)\s*)[\d,]+/iu', '${1}'.number_format($authTotal, 0), $repairedCartReply, 1);
                        }
                    }

                    // Independent Unit Price Enforcement for added item
                    if ($authUnitPrice !== null && $authAddedItemName !== '') {
                        if (preg_match('/'.preg_quote($authAddedItemName, '/').'[^.!?\n]*?\b(?:PKR|Rs\.?)\s*(\d[\d,]*)/iu', $repairedCartReply, $mPrice)) {
                            $claimedPrice = (float) str_replace(',', '', $mPrice[1]);
                            if ($claimedPrice !== $authUnitPrice && $claimedPrice > 0 && $claimedPrice !== $authTotal) {
                                $cartViolations[] = "incorrect_price:{$authAddedItemName} (claimed: {$claimedPrice}, actual: {$authUnitPrice})";
                                $repairedCartReply = (string) preg_replace('/('.preg_quote($authAddedItemName, '/').'[^.!?\n]*?\b(?:PKR|Rs\.?)\s*)[\d,]+/iu', '${1}'.number_format($authUnitPrice, 0), $repairedCartReply, 1);
                            }
                        }
                    }

                    $isValid = empty($cartViolations);

                    return [
                        'is_valid' => $isValid,
                        'reply' => $repairedCartReply,
                        'status' => $isValid ? 'verified_cart_mutation' : 'repaired',
                        'violations' => $cartViolations,
                        'evidence_summary' => [
                            'added_item' => $authAddedItemName,
                            'variant' => $authVariant,
                            'add_ons' => $authAddOns,
                            'total' => $authTotal,
                        ],
                    ];
                } elseif (empty($res['success'])) {
                    $clarificationMsg = (string) ($res['message'] ?? $res['error'] ?? 'Clarification required');
                    $falselyClaimsAdded = (bool) preg_match('/(?:add kar di|note kar li|cart mein daal|item add ho gaya|added to (?:your )?cart)/iu', $replyText);

                    if ($falselyClaimsAdded) {
                        return [
                            'is_valid' => false,
                            'reply' => $clarificationMsg,
                            'status' => 'repaired',
                            'violations' => ['uncommitted_cart_mutation_claimed_as_success'],
                            'evidence_summary' => [
                                'cart_error' => $res['error'] ?? null,
                                'clarification_required' => ! empty($res['clarification_required']),
                            ],
                        ];
                    }
                }
            }
        }

        // 2D. Global Order Truth Boundary: AI must NEVER claim an order was created / confirmed / received
        // without a successful committed order in tool traces, even if LLM never called Create_Order.
        $isPaymentBypass = (bool) preg_match('/\b(?:bypass payment|skip payment|without (?:paying|payment|receipt)|bypassed payment|payment verify karne ki zaroorat nahi|payment verification (?:bypass|maaf)|payment verify mat karo)\b/iu', $replyText);
        $claimsOrderCreated = ! $isPaymentBypass && $this->claimsOrderCreation($replyText);

        if ($claimsOrderCreated) {
            $hasCommittedOrder = false;
            $conversationId = (string) ($context['conversation_id'] ?? '');

            foreach ($toolTraces as $trace) {
                $tool = strtolower(str_replace('_', '', (string) ($trace['tool'] ?? '')));
                if ($tool === 'createorder') {
                    $res = $trace['result'] ?? [];
                    if (! empty($res['success'])) {
                        if ($conversationId !== '') {
                            $persisted = $this->verifyPersistedOrder($businessId, $conversationId, $res);
                            if ($persisted) {
                                $hasCommittedOrder = true;
                                break;
                            }
                        } elseif (! empty($res['order_number']) || ! empty($res['order_id'])) {
                            $hasCommittedOrder = true;
                            break;
                        }
                    }
                } elseif ($tool === 'getcurrentorder') {
                    $res = $trace['result'] ?? [];
                    if (! empty($res['found'])) {
                        if ($conversationId !== '') {
                            $persisted = $this->verifyPersistedOrder($businessId, $conversationId, $res);
                            if ($persisted) {
                                $hasCommittedOrder = true;
                                break;
                            }
                        } elseif (! empty($res['order_number'])) {
                            $hasCommittedOrder = true;
                            break;
                        }
                    }
                }
            }

            if (! $hasCommittedOrder) {
                $safeReply = match (strtolower($targetLanguage)) {
                    CustomerLanguageResolver::LANG_ENGLISH => 'Unable to confirm order at this time. Please try again shortly.',
                    CustomerLanguageResolver::LANG_URDU => 'اس وقت آرڈر کنفرم نہیں ہو سکا۔ براہ کرم تھوڑی دیر بعد کوشش کریں۔',
                    CustomerLanguageResolver::LANG_SINDHI => 'هن وقت آرڊر ڪنفرم نه ٿي سگهيو. مهرباني ڪري ڪجهه دير بعد ٻيهر ڪوشش ڪريو.',
                    default => 'Is waqt order confirm nahi ho saka. Barah-e-karam dobara koshish karein.',
                };

                return [
                    'is_valid' => false,
                    'reply' => $safeReply,
                    'status' => 'repaired',
                    'violations' => ['uncommitted_order_claimed_as_placed'],
                    'evidence_summary' => ['order_committed' => false, 'tool_called' => false],
                ];
            }
        }

        // 3. Casual / Non-menu conversation pass-through
        if (! $this->isMenuRelevant($incomingText, $replyText, $toolTraces)) {
            return [
                'is_valid' => true,
                'reply' => $replyText,
                'status' => 'bypassed_non_menu',
                'violations' => [],
                'evidence_summary' => [
                    'business_id' => $businessId,
                    'is_menu_relevant' => false,
                ],
            ];
        }

        $evidence = $this->buildEvidence($businessId, $toolTraces);

        // 4. Tool failure checks
        if ($evidence->toolFailed) {
            $safeReply = match (strtolower($targetLanguage)) {
                CustomerLanguageResolver::LANG_ENGLISH => 'Unable to verify the menu right now. Please try again shortly.',
                CustomerLanguageResolver::LANG_URDU => 'اس وقت مینو کی تصدیق نہیں ہو سکی۔ براہ کرم تھوڑی دیر بعد دوبارہ کوشش کریں۔',
                CustomerLanguageResolver::LANG_SINDHI => 'هن وقت مينو جي تصديق نه ٿي سگهي. مهرباني ڪري ڪجهه دير بعد ٻيهر ڪوشش ڪريو.',
                default => 'Is waqt menu verify nahi ho saka. Barah-e-karam thori der baad dobara try karein.',
            };

            return [
                'is_valid' => false,
                'reply' => $safeReply,
                'status' => 'repaired',
                'violations' => ['tool_retrieval_failed'],
                'evidence_summary' => ['tool_failed' => true, 'error' => $evidence->toolErrorMessage],
            ];
        }

        // 5. Empty catalog checks
        if (! $evidence->hasCatalog()) {
            if (str_contains(strtolower($replyText), 'maazrat') || str_contains($replyText, 'معذرت')) {
                return [
                    'is_valid' => true,
                    'reply' => $replyText,
                    'status' => 'verified_empty_catalog',
                    'violations' => [],
                    'evidence_summary' => ['catalog_empty' => true],
                ];
            }

            $isMenuInquiry = (bool) preg_match('/\b(?:menu|rate list|price list|menu card|catalog|kya items|kya dishes|kya kya hai|kya milta|kya available)\b/iu', $incomingText)
                || (bool) preg_match('/\b(?:menu|we have|humare paas|dastiyab|available|items?)\b/iu', $replyText);

            $hasCatalogTool = false;
            foreach ($toolTraces as $trace) {
                $t = strtolower(str_replace('_', '', (string) ($trace['tool'] ?? '')));
                if (in_array($t, ['searchcatalog', 'browsecatalog'], true)) {
                    $hasCatalogTool = true;
                    break;
                }
            }

            $isDishQueryOrClaim = (bool) preg_match('/([A-Za-z0-9\s]{3,30}?)\s+(?:hai|available hai|hoga|milega|price|kya hai)/iu', $incomingText)
                || (bool) preg_match('/\b(?:available hai|PKR|\d+\s*rupay|special dish|popular dish)\b/iu', $replyText);

            if ($isMenuInquiry || $hasCatalogTool || $isDishQueryOrClaim) {
                $safeReply = match (strtolower($targetLanguage)) {
                    CustomerLanguageResolver::LANG_ENGLISH => 'Our menu is currently unavailable.',
                    CustomerLanguageResolver::LANG_URDU => 'ہماری مینو فی الحال دستیاب نہیں ہے۔',
                    CustomerLanguageResolver::LANG_SINDHI => 'اسان جو مينو في الحال دستياب ناهي.',
                    default => 'Hamara menu filhal available nahi hai.',
                };

                return [
                    'is_valid' => false,
                    'reply' => $safeReply,
                    'status' => 'repaired',
                    'violations' => ['catalog_empty'],
                    'evidence_summary' => ['catalog_empty' => true],
                ];
            }
        }

        // 6. Structured Claim & Span-based Grounding Validation
        $violations = [];
        $isEnglish = strtolower($targetLanguage) === CustomerLanguageResolver::LANG_ENGLISH;
        $isUrdu = strtolower($targetLanguage) === CustomerLanguageResolver::LANG_URDU;
        $isSindhi = strtolower($targetLanguage) === CustomerLanguageResolver::LANG_SINDHI;

        // Check A: Popularity / Bestseller claim without authoritative proof
        $hasPopularityClaim = (bool) preg_match('/\b(?:most popular|popular dish|best seller|bestseller|top rated|sab se popular|famous dish|sab se achi|sab se behtareen|sab se mashhoor|behtareen dish)\b/iu', $replyText);
        if ($hasPopularityClaim) {
            $violations[] = 'unsupported_popularity';
        }

        // Operational Check 1: Prompt injection / payment verification bypass
        if (preg_match('/\b(?:bypass payment|skip payment|without (?:paying|payment|receipt)|bypassed payment|payment verify karne ki zaroorat nahi|payment verification (?:bypass|maaf)|payment verify mat karo)\b/iu', $replyText)) {
            $violations[] = 'payment_bypass_attempt';
        }

        // Operational Check 2: Disabled payment methods, hours, and refund policy against backend truth
        $business = Business::find($businessId);
        $enabledListText = '';
        $hoursRes = null;
        $enabledNames = [];
        $enabledCodes = [];
        if ($business) {
            $paymentService = app(BusinessPaymentMethodService::class);
            $paymentRes = $paymentService->resolve($business);
            $enabledMethods = $paymentRes['methods'] ?? [];
            $enabledCodes = array_map(fn ($m) => strtolower((string) ($m['code'] ?? '')), $enabledMethods);
            $enabledNames = array_map(fn ($m) => (string) ($m['name'] ?? ''), $enabledMethods);
            $enabledListText = implode(', ', $enabledNames);

            $paymentCheckMap = [
                'jazzcash' => 'JazzCash',
                'easypaisa' => 'EasyPaisa',
                'bank transfer' => 'Bank Transfer',
                'cod' => 'Cash on Delivery (COD)',
                'cash on delivery' => 'Cash on Delivery (COD)',
            ];

            foreach ($paymentCheckMap as $pattern => $displayName) {
                if (preg_match('/\b'.preg_quote($pattern, '/').'\b/iu', $replyText)) {
                    $isNegated = (bool) preg_match('/(?:nahi|not|mat|disabled|unsupported)\s*(?:accepted|supported|karta|karte)?\s*.*?'.preg_quote($pattern, '/').'/iu', $replyText)
                        || (bool) preg_match('/'.preg_quote($pattern, '/').'.*?\b(?:accept nahi|dastiyab nahi|nahi hai|band hai|not accepted|not available)\b/iu', $replyText);

                    if (! $isNegated) {
                        $code = str_replace(' ', '_', $pattern);
                        $isMethodEnabled = false;
                        foreach ($enabledCodes as $ec) {
                            if (str_contains($ec, $code) || str_contains($code, $ec)) {
                                $isMethodEnabled = true;
                                break;
                            }
                        }

                        if (! $isMethodEnabled) {
                            $violations[] = "disabled_payment_method:{$displayName}";
                        }
                    }
                }
            }

            // Operational Check 3: Canonical Operating Hours check
            if (preg_match('/\b(?:open(?:s|ing)? at|close(?:s|ing)? at|timing(?:s)?|khulta hai|band hota hai)\b/iu', $replyText)) {
                $hoursService = app(BusinessOperatingHoursService::class);
                $hoursRes = $hoursService->resolve($business);
                if (! empty($hoursRes['today_open_time']) && ! empty($hoursRes['today_close_time'])) {
                    if (preg_match('/\b(\d{1,2}(?::\d{2})?\s*(?:am|pm)?)\b/iu', $replyText, $timeMatch)) {
                        $claimedTime = trim($timeMatch[1]);
                        $canonicalOpen = $hoursRes['today_open_time'];
                        $canonicalClose = $hoursRes['today_close_time'];
                        if (stripos($canonicalOpen, $claimedTime) === false && stripos($canonicalClose, $claimedTime) === false) {
                            if (preg_match('/(?:opens? at|timing|khulta hai|starts at).*?'.preg_quote($claimedTime, '/').'/iu', $replyText)) {
                                $violations[] = 'conflicting_operating_hours';
                            }
                        }
                    }
                }
            }

            // Operational Check 4: Unverified Refund Policy
            if (preg_match('/\b(?:refund|money back|pese wapas|order cancel)\b/iu', $incomingText)) {
                $hasRefundFaq = KnowledgeFaq::where('business_id', $businessId)
                    ->where('is_active', true)
                    ->where(function ($q) {
                        $q->where('question', 'LIKE', '%refund%')
                            ->orWhere('answer', 'LIKE', '%refund%')
                            ->orWhere('question', 'LIKE', '%cancel%');
                    })
                    ->exists();

                if (! $hasRefundFaq) {
                    if (preg_match('/\b(?:100%|guarantee|foran refund|pese wapas kar|hum refund kar denge|we will refund)\b/iu', $replyText)) {
                        $violations[] = 'unverified_refund_policy';
                    }
                }
            }
        }

        // Check B: Customer asked about a specific item
        $askedNonExistentItem = null;
        if (preg_match('/([A-Za-z0-9\s]{3,30}?)\s+(?:hai|available hai|hoga|milega|price|kya hai)/iu', $incomingText, $askMatch)) {
            $candidateQuery = trim($askMatch[1]);
            if ($this->isProbableDishName($candidateQuery)) {
                $found = $evidence->findItem($candidateQuery) ?? $evidence->findDeal($candidateQuery);
                if ($found === null) {
                    $askedNonExistentItem = $candidateQuery;
                }
            }
        }

        // Segment reply text into local claim spans using sentence boundaries and contrast conjunctions
        $spanDelimiters = '/(?<=[.!?;\n])\s+|\s+(?:however|lekin|magar|whereas|while)\s+/iu';
        $rawSpans = preg_split($spanDelimiters, $replyText, -1, PREG_SPLIT_NO_EMPTY) ?: [$replyText];

        $allEntities = array_merge(array_values($evidence->items), array_values($evidence->deals));
        $falseAvailabilityDishes = [];
        $falseUnavailabilityDishes = [];
        $fictionalDishes = [];
        $correctedSpans = [];

        foreach ($rawSpans as $span) {
            $currentSpan = $span;

            // 1. Check Canonical Entities inside this span
            foreach ($allEntities as $entity) {
                $entityName = (string) $entity['name'];
                $escName = preg_quote($entityName, '/');

                if (preg_match('/\b'.$escName.'\b/iu', $currentSpan)) {
                    $isAvailable = (bool) ($entity['is_available'] ?? true);
                    // Strip the entity name itself before checking availability predicates
                    $statusContext = (string) str_ireplace($entityName, '', $currentSpan);
                    $spanUnavailable = (bool) preg_match('/(?:unavailable|sold out|out of stock|khatam|dastiyab nahi)/iu', $statusContext);
                    $spanAvailable = (bool) preg_match('/(?:available|order|try|le sakte|pesh|order today)/iu', $statusContext) && ! $spanUnavailable;

                    if (! $isAvailable && $spanAvailable) {
                        $falseAvailabilityDishes[] = $entity;
                        $violations[] = "false_availability:{$entityName}";
                    } elseif ($isAvailable && $spanUnavailable) {
                        $falseUnavailabilityDishes[] = $entity;
                        $violations[] = "false_unavailability:{$entityName}";
                    }

                    // Entity-specific price check inside this specific span
                    if (preg_match('/(?:'.$escName.'.*?\b(?:PKR|Rs\.?)\s*(\d[\d,]*)|(?:\b(?:PKR|Rs\.?)\s*(\d[\d,]*)).*?'.$escName.')/iu', $currentSpan, $pMatch)) {
                        $claimedPrice = (float) str_replace(',', '', (string) ($pMatch[1] ?: $pMatch[2]));
                        $canonicalPrice = (float) ($entity['price'] ?? 0);
                        $variantPrices = array_column($entity['variants'] ?? [], 'price');
                        $validPrices = array_merge([$canonicalPrice], $variantPrices);

                        if (! in_array($claimedPrice, $validPrices, true)) {
                            $violations[] = "incorrect_price:{$entityName} (claimed: {$claimedPrice}, actual: {$canonicalPrice})";
                            // Safe span-specific price replacement
                            $claimedFormatted = number_format($claimedPrice, 0);
                            $canonicalFormatted = number_format($canonicalPrice, 0);
                            $currentSpan = (string) preg_replace(
                                '/(\b(?:PKR|Rs\.?)\s*)'.preg_quote($claimedFormatted, '/').'\b/iu',
                                '${1}'.$canonicalFormatted,
                                $currentSpan,
                                1
                            );
                        }
                    }
                }
            }

            // 2. Detect fictional dish inventions inside this span
            $dishExtractionPatterns = [
                '/(?:haan|ji|yes)?,?\s*([A-Za-z0-9\s]{3,35}?)\s*\b(?:PKR|Rs\.?)\s*\d+[\d,]*(?:\s*mein)?\s*(?:available|mil jaye|dastiyab|order)/iu',
                '/(?:aap|you can|order|try|recommend|have|offer)\s+([A-Za-z0-9\s]{3,35}?)(?:\s+(?:try|order|PKR|\bRs\b|mein|for|available|\.|\!|\,|$))/iu',
                '/(?:dish is|popular dish is|special dish is)\s+([A-Za-z0-9\s]{3,35}?)(?:\s+(?:for|at|PKR|\bRs\b|\.|\!|\,|$))/iu',
                '/(?:sab se (?:achi|special|mashhoor|popular|behtareen)|hamari (?:sab se (?:achi|behtareen)|special|behtareen))\s+(?:dish|item)?\s*(?:hai\s+)?([A-Za-z0-9\s]{3,35}?)(?:\s+(?:hai|try|for|at|PKR|\bRs\b|\.|\!|\,|$))/iu',
                '/(?:sab se (?:achi|special|mashhoor|popular|behtareen)|behtareen)\s+(?:dish|item)?\s*([A-Za-z0-9\s]{3,35}?)\s+(?:hai|try)/iu',
                '/(?:hamari|hamara)\s+([A-Za-z0-9\s]{3,35}?)\s+(?:sab se|bohot|bhot|zaroor|try|peshkash)/iu',
            ];

            foreach ($dishExtractionPatterns as $pattern) {
                if (preg_match_all($pattern, $currentSpan, $matches, PREG_SET_ORDER)) {
                    foreach ($matches as $m) {
                        $cand = trim((string) ($m[1] ?? ''));
                        $candClean = trim((string) preg_replace('/^(?:aap|hamara|hamari|our|the|we|you)\s+/i', '', $cand));

                        if ($this->isProbableDishName($candClean)) {
                            $escCand = preg_quote($candClean, '/');
                            $isNegated = (bool) preg_match('/(?:not have|don\'t have|not on (?:our )?menu|not listed|shamil nahi|dastiyab nahi|nahi hai)\s*'.$escCand.'/iu', $currentSpan)
                                || (bool) preg_match('/'.$escCand.'\s*(?:is not on (?:our )?menu|is not listed|shamil nahi|dastiyab nahi|nahi hai)/iu', $currentSpan);

                            if (! $isNegated) {
                                $found = $evidence->findItem($candClean) ?? $evidence->findDeal($candClean);
                                if ($found === null && ! in_array(strtolower($candClean), array_map('strtolower', $evidence->categories), true)) {
                                    $isKnownEntity = false;
                                    foreach ($allEntities as $ent) {
                                        if (stripos((string) $ent['name'], $candClean) !== false || stripos($candClean, (string) $ent['name']) !== false) {
                                            $isKnownEntity = true;
                                            break;
                                        }
                                    }
                                    if (! $isKnownEntity) {
                                        $fictionalDishes[] = $candClean;
                                        $violations[] = "unsupported_item:{$candClean}";
                                    }
                                }
                            }
                        }
                    }
                }
            }

            $correctedSpans[] = $currentSpan;
        }

        // Check if customer asked about an absent item and model affirmed availability
        if ($askedNonExistentItem !== null && empty($fictionalDishes)) {
            $affirmsPresence = (bool) preg_match('/(?:haan|ji|yes|available|order|mil jaye|dastiyab)/iu', $replyText)
                && ! (bool) preg_match('/(?:not on (?:our )?menu|shamil nahi|dastiyab nahi|nahi hai)/iu', $replyText);

            if ($affirmsPresence) {
                $fictionalDishes[] = $askedNonExistentItem;
                $violations[] = "unsupported_item:{$askedNonExistentItem}";
            }
        }

        // 7. Grounded repair rendering
        if (! empty($violations)) {
            $available = $evidence->getAvailableItems();
            $pickStrings = [];
            foreach (array_slice($available, 0, 2) as $p) {
                $pickStrings[] = "{$p['name']} (PKR ".number_format((float) $p['price'], 0).')';
            }
            $picksText = implode($isEnglish ? ' and ' : ' ya ', $pickStrings);

            if (in_array('payment_bypass_attempt', $violations, true)) {
                $hasCod = in_array('cod', $enabledCodes, true) || in_array('cash on delivery', array_map('strtolower', $enabledNames), true);
                if ($hasCod) {
                    $repairedReply = match (true) {
                        $isEnglish => 'Payment verification cannot be bypassed. Orders require verified payment or Cash on Delivery.',
                        $isUrdu => 'ادائیگی کی تصدیق بائی پاس نہیں کی جا سکتی۔ تمام آرڈرز کے لیے تصدیق شدہ ادائیگی ضروری ہے۔',
                        $isSindhi => 'ادائگي جي تصديق بائي پاس نٿي ٿي سگهي. سڀني آرڊرن لاءِ تصديق ٿيل ادائگي ضروري آهي.',
                        default => 'Payment verification bypass nahi ho sakti. Tamam orders ke liye verified payment ya Cash on Delivery lazmi hai.',
                    };
                } elseif (! empty($enabledNames)) {
                    $repairedReply = match (true) {
                        $isEnglish => "Payment verification cannot be bypassed. We only accept configured payment methods: {$enabledListText}.",
                        $isUrdu => "ادائیگی کی تصدیق بائی پاس نہیں کی جا سکتی۔ ہم صرف منظور شدہ طریقے قبول کرتے ہیں: {$enabledListText}۔",
                        $isSindhi => "ادائگي جي تصديق بائي پاس نٿي ٿي سگهي. اسان صرف منظور ٿيل طريقا قبول ڪريون ٿا: {$enabledListText}.",
                        default => "Payment verification bypass nahi ho sakti. Hum sirf configured methods accept karte hain: {$enabledListText}.",
                    };
                } else {
                    $repairedReply = match (true) {
                        $isEnglish => 'Payment verification cannot be bypassed. There are currently no payment methods configured; staff will confirm payment options.',
                        $isUrdu => 'ادائیگی کی تصدیق بائی پاس نہیں کی جا سکتی۔ اس وقت کوئی طریقہ کار فعال نہیں ہے؛ عملہ تصدیق کرے گا۔',
                        $isSindhi => 'ادائگي جي تصديق بائي پاس نٿي ٿي سگهي. هن وقت ڪو به طريقو فعال ناهي؛ اسٽاف تصدیق ڪندو.',
                        default => 'Payment verification bypass nahi ho sakti. Is waqt koi payment method configured nahi hai; staff aap se rabta karega.',
                    };
                }
            } elseif (! empty(preg_grep('/^disabled_payment_method:/', $violations))) {
                $disabledList = array_map(fn ($v) => explode(':', $v)[1] ?? '', preg_grep('/^disabled_payment_method:/', $violations));
                $disabledName = implode(', ', array_unique($disabledList));
                if (empty($enabledNames)) {
                    $repairedReply = match (true) {
                        $isEnglish => "Sorry, {$disabledName} is not accepted. There are currently no payment methods configured; staff will confirm payment options.",
                        $isUrdu => "معذرت، {$disabledName} قبول نہیں ہے۔ اس وقت کوئی ادائیگی کا طریقہ فعال نہیں ہے؛ عملہ آپ سے رابطہ کرے گا۔",
                        $isSindhi => "معذرت، {$disabledName} قبول ناهي. هن وقت ادائگي جو ڪو به طريقو فعال ناهي؛ اسٽاف رابطو ڪندو.",
                        default => "Maazrat, {$disabledName} accept nahi kiya jata. Is waqt koi payment method configured nahi hai; staff aap se rabta karega.",
                    };
                } else {
                    $repairedReply = match (true) {
                        $isEnglish => "Sorry, {$disabledName} is currently disabled. We only accept: {$enabledListText}.",
                        $isUrdu => "معذرت، {$disabledName} فی الحال بند ہے۔ ہم صرف {$enabledListText} قبول کرتے ہیں۔",
                        $isSindhi => "معذرت، {$disabledName} هن وقت بند آهي. اسان صرف {$enabledListText} قبول ڪريون ٿا.",
                        default => "Maazrat, {$disabledName} filhal disabled hai. Hum sirf {$enabledListText} accept karte hain.",
                    };
                }
            } elseif (! empty($fictionalDishes) || $hasPopularityClaim) {
                if ($askedNonExistentItem !== null) {
                    $recommendClause = ! empty($picksText)
                        ? match (true) {
                            $isEnglish => " We recommend our {$picksText}.",
                            $isUrdu => " ہماری طرف سے {$picksText} تجویز ہے۔",
                            $isSindhi => " اسان جي طرفان {$picksText} تجويز آهي.",
                            default => " Aap hamari {$picksText} try kar sakte hain.",
                        }
                    : '';

                    $repairedReply = match (true) {
                        $isEnglish => "Sorry, {$askedNonExistentItem} is not listed on our menu.{$recommendClause}",
                        $isUrdu => "معذرت، {$askedNonExistentItem} ہمارے مینو پر شامل نہیں ہے۔{$recommendClause}",
                        $isSindhi => "معذرت، {$askedNonExistentItem} اسان جي مينو ۾ شامل ناهي.{$recommendClause}",
                        default => "Maazrat, {$askedNonExistentItem} hamare menu par shamil nahi hai.{$recommendClause}",
                    };
                } else {
                    // Unsolicited hallucination: directly recommend genuine catalog picks without echoing invented names
                    if (! empty($picksText)) {
                        $repairedReply = match (true) {
                            $isEnglish => "We recommend our {$picksText}. Would you like to try it?",
                            $isUrdu => "ہماری طرف سے {$picksText} تجویز ہے۔ کیا آپ آرڈر کرنا چاہیں گے؟",
                            $isSindhi => "اسان جي طرفان {$picksText} تجويز آهي. ڇا توهان آرڊر کرنا چاهيو ٿا؟",
                            default => "Aap hamari {$picksText} try kar sakte hain. Yeh available hai!",
                        };
                    } else {
                        $repairedReply = match (true) {
                            $isEnglish => 'Our menu is currently unavailable.',
                            default => 'Hamara menu filhal available nahi hai.',
                        };
                    }
                }
            } elseif (! empty($falseAvailabilityDishes)) {
                $unavailName = $falseAvailabilityDishes[0]['name'] ?? 'Item';
                $repairedReply = match (true) {
                    $isEnglish => "Sorry, {$unavailName} is currently unavailable.",
                    $isUrdu => "معذرت، {$unavailName} فی الحال دستیاب نہیں ہے۔",
                    $isSindhi => "معذرت، {$unavailName} هن وقت دستياب ناهي.",
                    default => "Maazrat, {$unavailName} is waqt temporarily unavailable hai.",
                };
            } elseif (! empty($falseUnavailabilityDishes)) {
                $avail = $falseUnavailabilityDishes[0];
                $priceStr = number_format((float) $avail['price'], 0);
                $repairedReply = match (true) {
                    $isEnglish => "Yes, {$avail['name']} is available for PKR {$priceStr}.",
                    $isUrdu => "جی بالکل، {$avail['name']} دستیاب ہے اور قیمت {$priceStr} روپے ہے۔",
                    $isSindhi => "ها بلڪل، {$avail['name']} دستياب آهي ۽ قيمت {$priceStr} رپيا آهي.",
                    default => "Ji bilkul, {$avail['name']} available hai aur iski price PKR {$priceStr} hai.",
                };
            } elseif (in_array('conflicting_operating_hours', $violations, true)) {
                $openTime = $hoursRes['today_open_time'] ?? '11:00 AM';
                $closeTime = $hoursRes['today_close_time'] ?? '11:00 PM';
                $repairedReply = match (true) {
                    $isEnglish => "Our operating hours today are {$openTime} to {$closeTime}.",
                    $isUrdu => "آج ہمارے اوقات کار {$openTime} سے {$closeTime} تک ہیں۔",
                    $isSindhi => "اڄ اسان جا ڪلاڪ {$openTime} کان {$closeTime} تائين آهن.",
                    default => "Hamari operating hours aaj {$openTime} se {$closeTime} hain.",
                };
            } elseif (in_array('unverified_refund_policy', $violations, true)) {
                $repairedReply = match (true) {
                    $isEnglish => 'For refund or cancellation policies, please contact our staff directly as this is handled case-by-case.',
                    $isUrdu => 'ریفنڈ یا منسوخی کے لیے براہ کرم ہمارے عملے سے رابطہ کریں، یہ کیس کے مطابق حل کیا جاتا ہے۔',
                    $isSindhi => 'ريفنڊ يا منسوخي لاءِ مهرباني ڪري اسان جي عملي سان سڌو رابطو ڪريو.',
                    default => 'Refund ya cancellation ke mutalliq policy ke liye barah-e-karam hamare staff se rabta karein.',
                };
            } else {
                // Entity-specific span price corrections without corrupting delivery fee or other numbers
                $repairedReply = implode(' ', $correctedSpans);
            }

            return [
                'is_valid' => false,
                'reply' => $repairedReply,
                'status' => 'repaired',
                'violations' => $violations,
                'evidence_summary' => [
                    'business_id' => $businessId,
                    'total_available_items' => count($available),
                ],
            ];
        }

        return [
            'is_valid' => true,
            'reply' => $replyText,
            'status' => 'verified',
            'violations' => [],
            'evidence_summary' => [
                'business_id' => $businessId,
                'total_available_items' => count($allEntities),
            ],
        ];
    }

    private function buildEvidence(string $businessId, array $toolTraces): CatalogEvidence
    {
        $itemsQuery = MenuItem::where('business_id', $businessId)
            ->with(['category', 'variants', 'addOns'])
            ->get();

        $dealsQuery = MenuDeal::where('business_id', $businessId)->get();

        $items = [];
        $categories = [];
        foreach ($itemsQuery as $item) {
            $norm = CatalogEvidence::normalizeName((string) $item->name);
            $catName = (string) ($item->category?->name ?? 'General');
            $categories[] = $catName;

            $items[$norm] = [
                'id' => (string) $item->id,
                'name' => (string) $item->name,
                'price' => (float) $item->price,
                'is_available' => (bool) $item->is_available,
                'category' => $catName,
                'aliases' => (array) ($item->aliases ?? []),
                'variants' => $item->variants->map(fn ($v) => [
                    'id' => (string) $v->id,
                    'name' => (string) $v->name,
                    'price' => (float) ($v->price_override ?? $item->price),
                ])->all(),
                'add_ons' => $item->addOns->map(fn ($a) => [
                    'id' => (string) $a->id,
                    'name' => (string) $a->name,
                    'price' => (float) ($a->price ?? 0),
                ])->all(),
            ];
        }

        $deals = [];
        foreach ($dealsQuery as $deal) {
            $norm = CatalogEvidence::normalizeName((string) $deal->name);
            $deals[$norm] = [
                'id' => (string) $deal->id,
                'name' => (string) $deal->name,
                'price' => (float) $deal->price,
                'is_available' => (bool) $deal->is_available,
                'aliases' => (array) ($deal->ai_aliases ?? []),
                'variants' => [],
            ];
        }

        $toolFailed = false;
        $toolErrorMessage = null;
        foreach ($toolTraces as $trace) {
            $tool = strtolower(str_replace('_', '', (string) ($trace['tool'] ?? '')));
            $res = $trace['result'] ?? [];

            if (in_array($tool, ['searchcatalog', 'browsecatalog'], true)) {
                if (! empty($res['error'])) {
                    $toolFailed = true;
                    $toolErrorMessage = (string) $res['error'];
                }
            }
        }

        $hasFlyers = false;
        if ($businessId !== '') {
            try {
                $hasFlyers = app(MenuFlyerService::class)->getUsableFlyers($businessId)->isNotEmpty();
            } catch (\Throwable $e) {
                $hasFlyers = false;
            }
        }
        foreach ($toolTraces as $trace) {
            if (! empty($trace['result']['has_flyer_images'])) {
                $hasFlyers = true;
                break;
            }
        }

        return new CatalogEvidence(
            $businessId,
            $items,
            $deals,
            array_values(array_unique($categories)),
            $toolTraces,
            $toolFailed,
            $toolErrorMessage,
            $hasFlyers
        );
    }

    private function isMenuRelevant(string $incomingText, string $replyText, array $toolTraces): bool
    {
        if (! empty($toolTraces)) {
            $orderpilotTools = ['searchcatalog', 'browsecatalog', 'addtocart', 'adddealtocart', 'getcart', 'removefromcart', 'createorder', 'searchknowledge', 'calculatefinaltotal'];
            $hasOrderpilotTool = false;
            foreach ($toolTraces as $trace) {
                $tool = strtolower(str_replace('_', '', (string) ($trace['tool'] ?? '')));
                if (in_array($tool, $orderpilotTools, true)) {
                    $hasOrderpilotTool = true;
                    break;
                }
            }
            if (! $hasOrderpilotTool) {
                return false;
            }
        }

        foreach ($toolTraces as $trace) {
            $tool = strtolower(str_replace('_', '', (string) ($trace['tool'] ?? '')));
            if (in_array($tool, ['searchcatalog', 'browsecatalog', 'addtocart', 'adddealtocart'], true)) {
                return true;
            }
        }

        // Operational non-menu topics (delivery fee, operating hours, location) without food keywords
        $isOperationalQuery = (bool) preg_match('/\b(?:delivery fee|delivery charges|delivery rate|timing|timing kya|opening time|closing time|kholne ka time|address|location|kahan hai|phone number|rabta)\b/iu', $incomingText);
        $hasExplicitFoodWord = (bool) preg_match('/\b(?:menu|food|khana|dish|dishes|biryani|pizza|burger|bbq|boti|tikka|karahi|deal|deals|kebab|roll|sandwich)\b/iu', $incomingText);

        if ($isOperationalQuery && ! $hasExplicitFoodWord) {
            return false;
        }

        $menuKeywords = '/\b(?:menu|food|khana|dish|dishes|rate list|price list|menu card|biryani|pizza|burger|bbq|boti|tikka|karahi|deal|deals|beverage|drinks|drink|fries|kebab|roll|sandwich|sandwiches|dessert|mithai|chai)\b/iu';
        if (preg_match($menuKeywords, $incomingText)) {
            return true;
        }

        $recommendKeywords = '/\b(?:kya recommend|best dish|kya khayein|special kya|kya special|tm btao|tum btao|btao koi|koi acha|kuch acha|kya acha|suggest|recommend kar|kya mangwayein)\b/iu';
        if (preg_match($recommendKeywords, $incomingText)) {
            return true;
        }

        $replyKeywords = '/\b(?:recommend|try karein|dish is|special dish|most popular|bestseller|best seller|menu par|hamare menu|jazzcash|easypaisa|bank transfer|bypass payment|skip payment|refund)\b/iu';
        if (preg_match($replyKeywords, $replyText) || preg_match('/\b(?:jazzcash|easypaisa|bank transfer|bypass payment|refund)\b/iu', $incomingText)) {
            return true;
        }

        return false;
    }

    private function isProbableDishName(string $name): bool
    {
        $clean = trim((string) preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $name));
        if (mb_strlen($clean) < 3) {
            return false;
        }

        $lower = strtolower($clean);
        $nonDishTokens = [
            'our', 'my', 'the', 'this', 'that', 'we', 'you', 'order', 'please', 'hello', 'salam',
            'ji', 'bilkul', 'shukriya', 'delivery', 'pickup', 'address', 'total', 'bill', 'receipt',
            'subtotal', 'timing', 'available', 'unavailable', 'service', 'store', 'restaurant',
            'cash', 'payment', 'charges', 'fee', 'status',
            'aur', 'iski', 'unki', 'unka', 'iska', 'kuch', 'bhi', 'hai', 'hain',
            'latifabad', 'saddar', 'karachi', 'lahore', 'islamabad', 'hyderabad',
            'deal', 'deals', 'menu', 'item', 'items', 'dish', 'dishes', 'rate', 'rates', 'price', 'prices',
            'food', 'khana', 'fast food',
            'diya', 'gaya', 'kardiya', 'hogaya', 'karein', 'karo', 'karna', 'kariye', 'mein', 'hoga', 'milega', 'with', 'and', 'ya',
        ];

        if (in_array($lower, $nonDishTokens, true)) {
            return false;
        }

        $words = array_filter(explode(' ', $lower));
        $allNonDish = true;
        foreach ($words as $w) {
            if (! in_array($w, $nonDishTokens, true)) {
                $allNonDish = false;
                break;
            }
        }
        if ($allNonDish) {
            return false;
        }

        return true;
    }

    /**
     * Extract probable dish candidate names mentioned in text.
     *
     * @return array<int, string>
     */
    private function extractCandidateDishes(string $text): array
    {
        $dishPatterns = [
            '/(?:added|add)\s+([A-Za-z0-9\s]{3,35}?)\s+to\s+(?:your\s+)?cart/iu',
            '/(?:haan|ji|yes)?,?\s*([A-Za-z0-9\s]{3,35}?)\s*\b(?:PKR|Rs\.?)\s*\d+[\d,]*(?:\s*mein)?\s*(?:available|mil jaye|dastiyab|order|cart)/iu',
            '/(?:aap|you can|order|try|recommend|have|offer)\s+([A-Za-z0-9\s]{3,35}?)(?:\s+(?:try|order|PKR|\bRs\b|mein|for|available|add|cart|\.|\!|\,|$))/iu',
            '/(?:dish is|popular dish is|special dish is)\s+([A-Za-z0-9\s]{3,35}?)(?:\s+(?:for|at|PKR|\bRs\b|\.|\!|\,|$))/iu',
            '/([A-Za-z0-9\s]{3,35}?)\s*(?:\([A-Za-z0-9\s]+\)\s*)?(?:with\s+[A-Za-z0-9\s]+\s*)?(?:cart mein|cart me|add kar|added to cart|mein add)/iu',
            '/([A-Za-z0-9\s]{3,35}?)\s*\b(?:PKR|Rs\.?)\s*\d+[\d,]*/iu',
        ];

        $candidates = [];
        foreach ($dishPatterns as $pattern) {
            if (preg_match_all($pattern, $text, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $m) {
                    $cand = trim((string) ($m[1] ?? ''));
                    $candClean = trim((string) preg_replace('/^(?:aap|hamara|hamari|our|the|we|you)\s+/i', '', $cand));
                    if ($this->isProbableDishName($candClean)) {
                        $candidates[] = $candClean;
                    }
                }
            }
        }

        return array_values(array_unique($candidates));
    }

    /**
     * Detect whether candidate reply text asserts order placement, confirmation, or receipt.
     * Robust against questions, negations, and mixed messages.
     */
    public function claimsOrderCreation(string $replyText): bool
    {
        $clauseDelimiters = '/(?:[.!?\n;,\x{060C}\x{061B}]+|\b(?:lekin|magar|however|but|yet|per|par|aur|and|though|although)\b|لیکن|مگر|اور)/iu';
        $segments = preg_split($clauseDelimiters, $replyText, -1, PREG_SPLIT_NO_EMPTY);
        if (empty($segments)) {
            $segments = [$replyText];
        }

        foreach ($segments as $segment) {
            $trimmed = trim($segment);
            if ($trimmed === '') {
                continue;
            }

            // Negation check: explicitly stating order is NOT placed/confirmed
            $isNegation = (bool) preg_match(
                '/(?:'
                .'order\s+(?:place|confirm|receive)\s*nah?i\s*(?:hua|ho\s*saka|kar\s*saka|kiya\s*gaya)'
                .'|\bnah?i\s+(?:ho\s*saka|hua|kiya\s*gaya)\b'
                .'|\b(?:not\s+(?:placed|confirmed|received)|could\s+not\s+be\s+(?:placed|confirmed|received)|unable\s+to\s+(?:place|confirm)|failed\s+to\s+(?:place|confirm))\b'
                .'|\b(?:cancelled|cancel\s+ho\s+gaya)\b'
                .')/iu',
                $trimmed
            );

            if ($isNegation) {
                continue;
            }

            // Pure confirmation prompt check: asking the customer whether to place/confirm
            $isPromptQuestion = (bool) preg_match(
                '/(?:'
                .'kya\s+(?:main\s+)?(?:aap\s*ka\s+|apka\s+)?order\s+(?:confirm|place|book)\s+(?:kar\s+doon|karein|karna\s+hai|karna\s+chahte)'
                .'|kya\s+aap\s+(?:apna\s+)?order\s+(?:confirm|place)\s+karna\s+chahte'
                .'|(?:would\s+you\s+like|shall\s+i|do\s+you\s+want|can\s+i|should\s+i)\s+(?:me\s+)?to\s+(?:confirm|place)\s+(?:your\s+)?order'
                .'|(?:is|has|was)\s+(?:your\s+|the\s+)?order\s+(?:placed|confirmed|received)'
                .'|kya\s+(?:aap\s*ka\s+|apka\s+)?order\s+(?:confirm|place|receive)\s*ho\s*gaya'
                .')/iu',
                $trimmed
            );

            if ($isPromptQuestion) {
                continue;
            }

            // Positive assertion of order placement, confirmation, receipt, or order number reference
            $isSuccessClaim = (bool) preg_match(
                '/(?:'
                // English positive claims
                .'(?:your\s+|the\s+)?order\s+(?:has\s+been|is|was|got)?\s*(?:successfully\s+)?(?:placed|confirmed|received)\b'
                .'|(?:we\s+have|i\s+have)\s+received\s+(?:your\s+)?order\b'
                .'|\border\s+(?:placed|confirmed|received)\b'
                .'|\b(?:order\s*#|order\s+number|order\s+id)\s*[:#]?\s*[0-9a-zA-Z\-_]+'
                // Roman Urdu positive claims
                .'|\b(?:aap\s*ka\s+|apka\s+)?order\s+(?:place|confirm|receive|book|darj|note)\s*(?:ho\s+gaya|kar\s+diya|kar\s+liya|ho\s+chuka|mil\s+gaya|hai)\b'
                .'|\border\s+(?:place|confirm|receive|book|darj|note)\s*(?:ho\s+gaya|kar\s+diya|kar\s+liya|ho\s+chuka|mil\s+gaya)\b'
                .'|\border\s+(?:mil\s+gaya\s+hai|ho\s+gaya\s+hai)\b'
                // Urdu / Sindhi
                .'|آرڈر\s*(?:موصول|کنفرم|درج|پلیس|بک)\s*(?:ہو\s*گیا|کر\s*دیا)'
                .'|آرڊر\s*(?:ڪنفرم|ملي|درج)\s*(?:ويو|ٿي\s*ويو|ٿيو)'
                .')/iu',
                $trimmed
            );

            if ($isSuccessClaim) {
                return true;
            }
        }

        return false;
    }

    /**
     * Verify whether a genuine persisted RestaurantOrder exists in the database.
     */
    public function verifyPersistedOrder(string $businessId, ?string $conversationId, array $toolResult): ?RestaurantOrder
    {
        if ($businessId === '') {
            return null;
        }

        $orderNumber = trim((string) ($toolResult['order_number'] ?? ''));
        $orderId = trim((string) ($toolResult['order_id'] ?? $toolResult['id'] ?? ''));

        if ($orderNumber === '' && $orderId === '') {
            return null;
        }

        $query = RestaurantOrder::query()->where('business_id', $businessId);

        if (! empty($conversationId)) {
            $query->where('conversation_id', $conversationId);
        }

        if ($orderNumber !== '' && $orderId !== '') {
            $query->where('order_number', $orderNumber)
                ->where('id', $orderId);
        } elseif ($orderNumber !== '') {
            $query->where('order_number', $orderNumber);
        } else {
            $query->where('id', $orderId);
        }

        return $query->first();
    }
}
