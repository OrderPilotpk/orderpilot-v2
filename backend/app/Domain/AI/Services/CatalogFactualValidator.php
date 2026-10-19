<?php

namespace App\Domain\AI\Services;

use App\Domain\AI\DTOs\CatalogEvidence;
use App\Domain\CommercialBilling\CommercialOrderRestrictedException;
use App\Domain\Restaurant\Services\MenuFlyerService;
use App\Models\Business;
use App\Models\Conversation;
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

        // A receipt upload only requests staff verification. Never let the bot
        // turn that tool result into a claim that payment was already verified.
        foreach ($toolTraces as $trace) {
            if (strtolower(str_replace('_', '', (string) ($trace['tool'] ?? ''))) !== 'submitpaymentreceipt') {
                continue;
            }
            $receipt = $trace['result'] ?? [];
            if (empty($receipt['success'])) {
                break;
            }
            $persistedReceipt = RestaurantOrder::query()
                ->where('business_id', $businessId)
                ->where('order_number', (string) ($receipt['order_number'] ?? ''))
                ->where('payment_status', 'verification_pending')
                ->whereNotNull('payment_receipt_path')
                ->exists();
            $claimsVerified = (bool) preg_match('/\b(?:verified|confirmed|paid|settled)\b|\b(?:payment|paisa|paise|adaigi)\b.{0,35}\b(?:ho gayi|ho gaya|mil gayi|receive ho gayi)\b|(?:ادائیگی|رقم).{0,35}(?:تصدیق ہو گئی|موصول ہو گئی)/iu', $replyText);
            if (! $persistedReceipt || $claimsVerified) {
                $safeReply = ! $persistedReceipt
                    ? match (strtolower($targetLanguage)) {
                        CustomerLanguageResolver::LANG_ENGLISH => 'Unable to confirm receipt submission. Please contact the team.',
                        default => 'Receipt submit hone ki tasdeeq nahi ho saki. Barah-e-karam team se rabta karein.',
                    }
                    : match (strtolower($targetLanguage)) {
                        CustomerLanguageResolver::LANG_ENGLISH => 'Receipt received. Our team will verify the payment; it is not verified yet.',
                        CustomerLanguageResolver::LANG_URDU => 'رسید موصول ہو گئی ہے۔ ادائیگی کی تصدیق ابھی ہماری ٹیم کرے گی۔',
                        CustomerLanguageResolver::LANG_SINDHI => 'رسيد ملي وئي آهي۔ ادائيگي جي تصديق اڃا اسان جي ٽيم ڪندي۔',
                        default => 'Receipt mil gayi hai. Payment ki verification abhi team karegi.',
                    };

                return [
                    'is_valid' => false,
                    'reply' => $safeReply,
                    'status' => 'repaired',
                    'violations' => ['receipt_payment_not_verified'],
                    'evidence_summary' => ['payment_status' => 'verification_pending'],
                ];
            }
            break;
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
                    $formattedTotal = number_format($total, 0);

                    // Premature confirmation check: model must NOT claim order is already placed/confirmed
                    $falselyConfirmsOrder = $this->claimsOrderCreation($replyText);

                    if ($falselyConfirmsOrder) {
                        return [
                            'is_valid' => false,
                            'reply' => '',
                            'status' => 'premature_confirmation_rejected',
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
                    if ($formattedTotal !== '0' && preg_match('/\b(?:total(?: bill)?|bill)\s*(?:is|hai|:)?\s*(?:PKR|Rs\.?)\s*(\d[\d,]*)/iu', $repairedPrompt, $mTot)) {
                        $claimedTot = (float) str_replace(',', '', $mTot[1]);
                        if ($claimedTot !== $total && $claimedTot > 0) {
                            $repairedPrompt = (string) preg_replace('/(\b(?:total(?: bill)?|bill)\s*(?:is|hai|:)?\s*(?:PKR|Rs\.?)\s*)[\d,]+/iu', '${1}'.$formattedTotal, $repairedPrompt, 1);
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
                        'FULFILLMENT_SELECTION_REQUIRED' => match (strtolower($targetLanguage)) {
                            CustomerLanguageResolver::LANG_ENGLISH => 'Please specify if you want delivery or pickup, and provide your delivery address.',
                            CustomerLanguageResolver::LANG_URDU => 'براہ کرم بتائیں کہ ڈلیوری کروانی ہے یا پک اپ؟ ڈلیوری کے لیے اپنا ایڈریس بھی فراہم کریں۔',
                            default => 'Delivery karwani hai ya pickup? Delivery ke liye barah-e-karam apna mukammal address faraham karein.',
                        },
                        'DELIVERY_ADDRESS_NOT_GROUNDED', 'DELIVERY_ADDRESS_REQUIRED' => match (strtolower($targetLanguage)) {
                            CustomerLanguageResolver::LANG_ENGLISH => 'Please provide your complete delivery address.',
                            default => 'Barah-e-karam apna mukammal delivery address faraham karein.',
                        },
                        'PAYMENT_SELECTION_REQUIRED', 'PAYMENT_METHOD_REQUIRED' => match (strtolower($targetLanguage)) {
                            CustomerLanguageResolver::LANG_ENGLISH => 'Please select a payment method to proceed.',
                            CustomerLanguageResolver::LANG_URDU => 'براہ کرم ادائیگی کا طریقہ منتخب کریں۔',
                            default => 'Barah-e-karam payment method muntakhib karein (Cash on Delivery ya Online).',
                        },
                        'OUT_OF_DELIVERY_ZONE' => match (strtolower($targetLanguage)) {
                            CustomerLanguageResolver::LANG_ENGLISH => 'Delivery is not available to this address.',
                            CustomerLanguageResolver::LANG_URDU => 'اس پتے پر ڈلیوری دستیاب نہیں ہے۔',
                            default => 'Maaf kijiye ga, is address par delivery dastiyab nahi hai.',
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
                    $requiresReceipt = ! empty($res['requires_receipt']) || $paymentStatus === 'awaiting_receipt';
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
                            $falselyClaimsPaid = (bool) preg_match('/(?:payment (?:is )?(?:receive|received|verified|verify|confirm|confirmed|settled|done|ho gayi|mil gayi|kar di)(?!\s*(?:hone|ke\s*baad|pending))|adaigi (?:ho gayi|wasool)|pese mil gaye)/iu', $repairedTx);
                            $hasReceiptInstruction = (bool) preg_match('/(?:(?:receipt|screenshot|slip|rasid)(?:[\\/\\s]+(?:receipt|screenshot|slip|rasid))*\s*(?:bhejein|bhejen|bhej\s*(?:dein|dain)|share|send|upload|de dein|faraham)|(?:bhejein|bhejen|bhej\s*(?:dein|dain)|share|send|upload|provide)\s*(?:your\s*)?(?:receipt|screenshot|slip|rasid)(?:[\\/\\s]+(?:receipt|screenshot|slip|rasid))*|payment verification (?:ke liye|pending|required|is pending))/iu', $repairedTx);

                            if ($falselyClaimsPaid || ! $hasReceiptInstruction) {
                                $orderViolations[] = 'payment_receipt_verification_required';
                                $repairedTx = match (strtolower($targetLanguage)) {
                                    CustomerLanguageResolver::LANG_ENGLISH => "Order #{$displayOrderNum} received (Total: PKR {$formattedTotal} via {$paymentMethod}). Payment verification is pending — please share your payment receipt/screenshot to confirm your order.",
                                    CustomerLanguageResolver::LANG_URDU => "آرڈر #{$displayOrderNum} موصول ہو گیا (کل رقم {$formattedTotal} روپے بذریعہ {$paymentMethod})۔ ادائیگی کی تصدیق زیر التواء ہے — برائے مہربانی رسید یا اسکرین شاٹ شیئر کریں۔",
                                    CustomerLanguageResolver::LANG_SINDHI => "آرڊر #{$displayOrderNum} ملي ويو (ڪل رقم {$formattedTotal} رپيا {$paymentMethod} ذريعي). ادائيگي جي تصديق پينڊنگ آهي — مهرباني ڪري رسيد يا اسڪرين شاٽ شيئر ڪريو.",
                                    default => "Aap ka order #{$displayOrderNum} receive ho gaya hai (Total: PKR {$formattedTotal} via {$paymentMethod}). Payment verification pending hai — barah-e-karam confirmation ke liye payment receipt/screenshot share karein.",
                                };
                            }

                            // Enforce authoritative business receiving account number (never fabricate!)
                            $bizId = (string) ($context['business_id'] ?? '');
                            if ($bizId !== '' && preg_match('/(?:account\s*(?:number|no\.?)|acc\s*no\.?)\s*[:#]?\s*([0-9a-zA-Z\-_]+)/iu', $repairedTx, $mAcc)) {
                                $claimedAcc = trim($mAcc[1]);
                                $biz = Business::find($bizId);
                                $authAccNumber = '';
                                if ($biz) {
                                    $paymentRes = (new BusinessPaymentMethodService)->resolve($biz);
                                    $canonicalMethod = strtolower((string) ($persistedOrder ? $persistedOrder->payment_method : ($res['payment_method'] ?? '')));
                                    $methodCfg = collect($paymentRes['methods'])->firstWhere('code', $canonicalMethod);
                                    $authAccNumber = trim((string) ($methodCfg['account_number'] ?? ''));
                                }
                                if ($authAccNumber === '' || $claimedAcc !== $authAccNumber) {
                                    $orderViolations[] = 'fabricated_payment_account_number';
                                    if ($authAccNumber !== '') {
                                        $repairedTx = (string) preg_replace('/((?:account\s*(?:number|no\.?)|acc\s*no\.?)\s*[:#]?\s*)[0-9a-zA-Z\-_]+/iu', '${1}'.$authAccNumber, $repairedTx, 1);
                                    } else {
                                        $repairedTx = match (strtolower($targetLanguage)) {
                                            CustomerLanguageResolver::LANG_ENGLISH => "Order #{$displayOrderNum} received (Total: PKR {$formattedTotal} via {$paymentMethod}). Payment verification is pending — please share your payment receipt/screenshot to confirm your order.",
                                            default => "Aap ka order #{$displayOrderNum} receive ho gaya hai (Total: PKR {$formattedTotal} via {$paymentMethod}). Payment verification pending hai — barah-e-karam confirmation ke liye payment receipt/screenshot share karein.",
                                        };
                                    }
                                }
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
        // Strictly applies when the assistant reply asserts cart mutation actions (addition, removal, quantity update)
        $claimsCartMutation = $this->claimsCartAddition($replyText)
            || $this->claimsCartRemoval($replyText)
            || $this->claimsCartQuantityUpdate($replyText);

        if ($claimsCartMutation) {
            foreach ($toolTraces as $trace) {
                $tool = strtolower(str_replace('_', '', (string) ($trace['tool'] ?? '')));
                if (in_array($tool, ['addtocart', 'adddealtocart', 'updatequantity', 'removefromcart', 'resolveitemproposal'], true)) {
                    $res = $trace['result'] ?? [];
                    if ($tool === 'resolveitemproposal' && ($res['decision'] ?? null) !== 'accept') {
                        continue;
                    }
                    if (! empty($res['success'])) {
                        $authAddedItemName = (string) ($res['added_item']['name'] ?? $res['deal_name'] ?? $res['item_name'] ?? $res['updated_item']['name'] ?? $res['removed_item']['name'] ?? '');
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
                        $dishCandidates = $this->extractCandidateDishes($replyText, $evidence);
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
                                    $aoName = is_array($ao) ? (string) ($ao['name'] ?? '') : (string) $ao;
                                    if ($aoName !== '' && (strcasecmp($dishCand, $aoName) === 0 || stripos($aoName, $dishCand) !== false || stripos($dishCand, $aoName) !== false)) {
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

                        // Independent Cart Total Enforcement (handles prefix: "PKR 4,580" and suffix: "4,580 PKR")
                        if ($authTotal !== null) {
                            if (preg_match('/\b(?:total|bill|total\s*bill|cart\s*total|order\s*total|kul\s*bill|کل\s*بل|ڪل\s*بل)\s*(?:is|hai|h[\s:]|[:=]\s*)?(?:PKR|Rs\.?)\s*(\d[\d,]*)/iu', $repairedCartReply, $mTotPre)) {
                                $claimedTot = (float) str_replace(',', '', $mTotPre[1]);
                                if ($claimedTot !== $authTotal && $claimedTot !== $authSubtotal) {
                                    $cartViolations[] = "incorrect_cart_total (claimed: {$claimedTot}, actual: {$authTotal})";
                                    $repairedCartReply = (string) preg_replace('/(\b(?:total|bill|total\s*bill|cart\s*total|order\s*total|kul\s*bill|کل\s*بل|ڪل\s*بل)\s*(?:is|hai|h[\s:]|[:=]\s*)?(?:PKR|Rs\.?)\s*)[\d,]+/iu', '${1}'.number_format($authTotal, 0), $repairedCartReply, 1);
                                }
                            }
                            if (preg_match('/\b(?:total|bill|total\s*bill|cart\s*total|order\s*total|kul\s*bill|کل\s*بل|ڪل\s*بل)\s*(?:is|hai|h[\s:]|[:=]\s*)?(\d[\d,]*)\s*(?:PKR|Rs\.?|rupees?|rupay|rupey|روپے|رپيا)/iu', $repairedCartReply, $mTotSuf)) {
                                $claimedTot = (float) str_replace(',', '', $mTotSuf[1]);
                                if ($claimedTot !== $authTotal && $claimedTot !== $authSubtotal) {
                                    $cartViolations[] = "incorrect_cart_total (claimed: {$claimedTot}, actual: {$authTotal})";
                                    $repairedCartReply = (string) preg_replace('/(\b(?:total|bill|total\s*bill|cart\s*total|order\s*total|kul\s*bill|کل\s*بل|ڪل\s*بل)\s*(?:is|hai|h[\s:]|[:=]\s*)?)[\d,]+(\s*(?:PKR|Rs\.?|rupees?|rupay|rupey|روپے|رپيا))/iu', '${1}'.number_format($authTotal, 0).'${2}', $repairedCartReply, 1);
                                }
                            }
                        }

                        // Independent Unit / Line Price Enforcement for added item
                        if ($authUnitPrice !== null && $authAddedItemName !== '') {
                            if (preg_match('/'.preg_quote($authAddedItemName, '/').'[^.!?\n]*?\b(?:PKR|Rs\.?)\s*(\d[\d,]*)/iu', $repairedCartReply, $mPrice)) {
                                $claimedPrice = (float) str_replace(',', '', $mPrice[1]);

                                // Canonical add-on resolution from database for cart added item
                                $canonicalItem = $evidence->findItem($authAddedItemName);
                                $canonicalAddonCost = 0.0;
                                if ($canonicalItem !== null && ! empty($authAddOns)) {
                                    $cfgAddons = $canonicalItem['add_ons'] ?? [];
                                    foreach ($authAddOns as $aoEntry) {
                                        $aoName = is_array($aoEntry) ? (string) ($aoEntry['name'] ?? '') : (string) $aoEntry;
                                        $aoNameCore = trim((string) preg_replace('/^(?:extra|add-on|addon)\s+/i', '', $aoName));
                                        foreach ($cfgAddons as $cfgAo) {
                                            $cfgName = (string) $cfgAo['name'];
                                            $cfgCore = trim((string) preg_replace('/^(?:extra|add-on|addon)\s+/i', '', $cfgName));
                                            if (strcasecmp($cfgName, $aoName) === 0 || strcasecmp($cfgCore, $aoNameCore) === 0
                                                || stripos($aoName, $cfgCore) !== false || stripos($cfgCore, $aoName) !== false) {
                                                $canonicalAddonCost += (float) ($cfgAo['price'] ?? 0);
                                                break;
                                            }
                                        }
                                    }
                                }

                                $authQty = (int) ($res['added_item']['quantity'] ?? 1);
                                if ($authQty < 1) {
                                    $authQty = 1;
                                }
                                $canonicalUnitWithAddons = $authUnitPrice + $canonicalAddonCost;
                                $canonicalLineTotal = $authQty * $canonicalUnitWithAddons;

                                $priceMatches = ($claimedPrice === $authUnitPrice)
                                    || ($claimedPrice === $canonicalUnitWithAddons)
                                    || ($claimedPrice === $canonicalLineTotal)
                                    || ($authTotal !== null && $claimedPrice === $authTotal)
                                    || ($authSubtotal !== null && $claimedPrice === $authSubtotal);

                                if (! $priceMatches && $claimedPrice > 0) {
                                    $expectedTarget = ($authQty > 1 && $canonicalLineTotal > 0) ? $canonicalLineTotal : $canonicalUnitWithAddons;
                                    $cartViolations[] = "incorrect_price:{$authAddedItemName} (claimed: {$claimedPrice}, actual: {$expectedTarget})";
                                    $repairedCartReply = (string) preg_replace(
                                        '/('.preg_quote($authAddedItemName, '/').'[^.!?\n]*?\b(?:PKR|Rs\.?)\s*)[\d,]+/iu',
                                        '${1}'.number_format($expectedTarget, 0),
                                        $repairedCartReply,
                                        1
                                    );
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
                        $rawClarification = (string) ($res['message'] ?? $res['error'] ?? '');
                        $clarificationMsg = $this->sanitizeCustomerFacingToolMessage($rawClarification, $targetLanguage) ?? match (strtolower($targetLanguage)) {
                            CustomerLanguageResolver::LANG_ENGLISH => 'Unable to update cart at this time. Please specify which item you would like to add.',
                            CustomerLanguageResolver::LANG_URDU => 'اس وقت کارٹ اپ ڈیٹ نہیں ہو سکا۔ برائے مہربانی بتائیں کہ آپ کون سا آئٹم شامل کرنا چاہتے ہیں۔',
                            CustomerLanguageResolver::LANG_SINDHI => 'هن وقت ڪارٽ اپڊيٽ نه ٿي سگهيو. مهرباني ڪري ٻڌايو ته توهان ڪهڙو آئٽم شامل ڪرڻ چاهيو ٿا.',
                            default => 'Is waqt item add nahi ho saka. Barah-e-karam batayein ke aap konsa item add karna chahte hain.',
                        };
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
        }

        // 3.1 Check proposal facts without dictating the bot's wording.
        foreach ($toolTraces as $trace) {
            $tool = strtolower(str_replace('_', '', (string) ($trace['tool'] ?? '')));
            if ($tool === 'proposeitem') {
                $res = $trace['result'] ?? [];
                if (! empty($res['success'])) {
                    $authItemName = (string) ($res['item_name'] ?? '');
                    $authVariantName = (string) ($res['variant_name'] ?? '');
                    $authQty = (int) ($res['quantity'] ?? 1);
                    $mentionedQuantities = [];
                    preg_match_all('/\b\d+\b/u', $replyText, $numberMatches);
                    foreach ($numberMatches[0] ?? [] as $number) {
                        $mentionedQuantities[] = (int) $number;
                    }
                    $wrongQuantity = count(array_diff($mentionedQuantities, [$authQty])) > 0;
                    $wrongVariant = false;
                    if ($authVariantName !== '') {
                        $item = MenuItem::where('business_id', $businessId)
                            ->with('variants')
                            ->find($res['item_id'] ?? null);
                        foreach ($item?->variants ?? [] as $otherVariant) {
                            if ((string) $otherVariant->name !== $authVariantName
                                && mb_stripos($replyText, (string) $otherVariant->name) !== false) {
                                $wrongVariant = true;
                                break;
                            }
                        }
                    }
                    $hasMismatch = $wrongQuantity || $wrongVariant || trim($replyText) === '';

                    return [
                        'is_valid' => ! $hasMismatch,
                        'reply' => $hasMismatch ? '' : $replyText,
                        'status' => $hasMismatch ? 'proposal_facts_mismatch' : 'proposal_facts_verified',
                        'violations' => $hasMismatch ? ['proposal_facts_mismatch'] : [],
                        'evidence_summary' => [
                            'item_id' => $res['item_id'] ?? null,
                            'item_name' => $authItemName,
                            'variant_name' => $authVariantName,
                            'quantity' => $authQty,
                        ],
                    ];
                } elseif (empty($res['success'])) {
                    $falselyProposesOrClaims = (bool) preg_match('/(?:shamil kar doon|add kar doon|note kar liye|cart mein add)/iu', $replyText);
                    if ($falselyProposesOrClaims) {
                        $safeErrMsg = match (strtolower($targetLanguage)) {
                            CustomerLanguageResolver::LANG_ENGLISH => 'Unable to add this item to your order. Please let us know what you would like to order.',
                            CustomerLanguageResolver::LANG_URDU => 'یہ آئٹم آرڈر میں شامل نہیں کیا جا سکتا۔ براہ کرم بتائیں کہ آپ کیا آرڈر کرنا چاہتے ہیں۔',
                            default => 'Is waqt yeh item order mein shamil nahi kiya ja sakta. Barah-e-karam batayein ke aap kya order karna chahte hain.',
                        };

                        return [
                            'is_valid' => false,
                            'reply' => $safeErrMsg,
                            'status' => 'repaired',
                            'violations' => ['unauthorized_proposal_or_mutation_claimed'],
                            'evidence_summary' => [
                                'proposal_error' => $res['error'] ?? 'CUSTOMER_INTENT_UNGROUNDED',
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

        // 2E. Global Cart Mutation Truth Boundary: AI must NEVER claim cart items were added, removed, or quantities updated
        // without a successful committed cart mutation in tool traces.
        $claimsCartMutation = $this->claimsCartAddition($replyText) || $this->claimsCartRemoval($replyText) || $this->claimsCartQuantityUpdate($replyText);

        if ($claimsCartMutation) {
            $hasCommittedCartMutation = false;
            $cartToolFailedMessage = null;
            $clarificationRequired = false;

            foreach ($toolTraces as $trace) {
                $tool = strtolower(str_replace('_', '', (string) ($trace['tool'] ?? '')));
                if (in_array($tool, ['addtocart', 'adddealtocart', 'updatequantity', 'removefromcart', 'resolveitemproposal'], true)) {
                    $res = $trace['result'] ?? [];
                    if ($tool === 'resolveitemproposal' && ($res['decision'] ?? null) !== 'accept') {
                        continue;
                    }
                    if (! empty($res['success'])) {
                        $hasCommittedCartMutation = true;
                        break;
                    } else {
                        $cartToolFailedMessage = (string) ($res['message'] ?? $res['error'] ?? '');
                        if (! empty($res['clarification_required'])) {
                            $clarificationRequired = true;
                        }
                    }
                }
            }

            if (! $hasCommittedCartMutation) {
                $conversationId = (string) ($context['conversation_id'] ?? '');
                $pendingClarificationMsg = null;
                if ($conversationId !== '') {
                    $conv = Conversation::find($conversationId);
                    $pendingClarificationMsg = $conv?->metadata['pending_clarification']['message'] ?? null;
                    if (empty($pendingClarificationMsg) && ! empty($conv?->metadata['pending_clarification']['item_name'])) {
                        $pItemName = $conv->metadata['pending_clarification']['item_name'];
                        $pOpts = collect($conv->metadata['pending_clarification']['options'] ?? [])->pluck('name')->implode(', ');
                        $pendingClarificationMsg = ! empty($pOpts)
                            ? "Barah-e-karam {$pItemName} ka size/variant select karein: {$pOpts}."
                            : "Barah-e-karam {$pItemName} ke liye options select karein.";
                    }
                }

                $sanitizedCartToolFailedMsg = $this->sanitizeCustomerFacingToolMessage($cartToolFailedMessage, $targetLanguage);
                if ($pendingClarificationMsg !== null && $pendingClarificationMsg !== '') {
                    $safeReply = $pendingClarificationMsg;
                } elseif ($sanitizedCartToolFailedMsg !== null && $sanitizedCartToolFailedMsg !== '') {
                    $safeReply = $sanitizedCartToolFailedMsg;
                } else {
                    $safeReply = match (strtolower($targetLanguage)) {
                        CustomerLanguageResolver::LANG_ENGLISH => 'Unable to update cart at this time. Please specify which item you would like to add.',
                        CustomerLanguageResolver::LANG_URDU => 'اس وقت کارٹ اپ ڈیٹ نہیں ہو سکا۔ برائے مہربانی بتائیں کہ آپ کون سا آئٹم شامل کرنا چاہتے ہیں۔',
                        CustomerLanguageResolver::LANG_SINDHI => 'هن وقت ڪارٽ اپڊيٽ نه ٿي سگهيو. مهرباني ڪري ٻڌايو ته توهان ڪهڙو آئٽم شامل ڪرڻ چاهيو ٿا.',
                        default => 'Is waqt item add nahi ho saka. Barah-e-karam batayein ke aap konsa item add karna chahte hain.',
                    };
                }

                return [
                    'is_valid' => false,
                    'reply' => $safeReply,
                    'status' => 'repaired',
                    'violations' => ['uncommitted_cart_mutation_claimed_as_success'],
                    'evidence_summary' => [
                        'cart_mutation_committed' => false,
                        'tool_called' => ! empty($toolTraces),
                        'clarification_required' => $clarificationRequired,
                    ],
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

            $canonicalAliasMap = [
                'jazzcash' => 'jazzcash',
                'easypaisa' => 'easypaisa',
                'bank transfer' => 'bank_transfer',
                'cod' => 'cod',
                'cash on delivery' => 'cod',
            ];

            foreach ($paymentCheckMap as $pattern => $displayName) {
                if (preg_match('/\b'.preg_quote($pattern, '/').'\b/iu', $replyText)) {
                    $canonicalCode = $canonicalAliasMap[$pattern] ?? str_replace(' ', '_', $pattern);
                    $isMethodEnabled = in_array($canonicalCode, $enabledCodes, true)
                        || in_array($pattern, array_map('strtolower', $enabledNames), true);

                    $isNegated = (bool) preg_match('/(?:nahi|not|mat|disabled|unsupported)\s*(?:accepted|supported|karta|karte|available|dastiyab)?\s*.*?'.preg_quote($pattern, '/').'/iu', $replyText)
                        || (bool) preg_match('/'.preg_quote($pattern, '/').'\s+(?:available\s+|dastiyab\s+|accept\s+)?(?:nahi\b|not\b|band\b)/iu', $replyText)
                        || (bool) preg_match('/'.preg_quote($pattern, '/').'.*?\b(?:available nahi|dastiyab nahi|accept nahi|nahi hai|band hai|not accepted|not available)\b/iu', $replyText);

                    if (! $isNegated) {
                        if (! $isMethodEnabled) {
                            $violations[] = "disabled_payment_method:{$displayName}";
                        }
                    } else {
                        if ($isMethodEnabled) {
                            $violations[] = "falsely_claimed_disabled_payment_method:{$displayName}";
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
        $inquiryContext = null;
        if (preg_match('/(?:^|[^\w])([A-Za-z0-9\s]{3,50}?)\s+(?:kitne|kitna|kitni)\s+(?:k[aie]|price|rate|ki\s+hai|ka\s+hai|ke\s+hain)(?:\?|$|\s+)/iu', $incomingText, $askMatch)
            || preg_match('/(?:^|[^\w])([A-Za-z0-9\s]{3,50}?)\s+ki\s+price(?:\s+kya\s+hai)?\b/iu', $incomingText, $askMatch)
            || preg_match('/(?:^|[^\w])(?:price|rate|cost)\s+(?:of|for)?\s+([A-Za-z0-9\s]{3,50}?)(?:\?|$)/iu', $incomingText, $askMatch)
            || preg_match('/(?:^|[^\w])(?:do you have|is there any)\s+([A-Za-z0-9\s]{3,50}?)(?:\?|$)/iu', $incomingText, $askMatch)
            || preg_match('/(?:^|[^\w])(?:kya\s+)?([A-Za-z0-9\s]{3,50}?)\s+(?:available hai|dastiyab hai|mil jaye(?:ga)?|milega|mil sakti hai|mil sakta hai|hai(?:\?|$|\s+)|hoga(?:\?|$|\s+))/iu', $incomingText, $askMatch)
        ) {
            $candidateRaw = trim($askMatch[1]);
            $inquiryContext = $this->normalizeDishQuery($candidateRaw, $evidence);
            $candidateQuery = $inquiryContext['base_name'];
            if ($this->isProbableDishName($candidateQuery, $evidence)) {
                $found = $evidence->findItem($candidateQuery) ?? $evidence->findDeal($candidateQuery);
                if ($found === null) {
                    $isAddOn = false;
                    foreach ($evidence->items as $item) {
                        foreach ($item['add_ons'] ?? [] as $ao) {
                            $aoName = (string) $ao['name'];
                            $coreAo = trim((string) preg_replace('/^(?:extra|add-on|addon)\s+/i', '', $aoName));
                            if (strcasecmp($aoName, $candidateQuery) === 0
                                || strcasecmp($coreAo, $candidateQuery) === 0
                                || strcasecmp('extra '.$coreAo, $candidateQuery) === 0
                            ) {
                                $isAddOn = true;
                                break 2;
                            }
                        }
                    }

                    if (! $isAddOn) {
                        $askedNonExistentItem = $candidateQuery;
                    }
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
            $matchedEntityInSpan = false;

            // 1. Check Canonical Entities inside this span
            foreach ($allEntities as $entity) {
                $entityName = (string) $entity['name'];
                $escName = preg_quote($entityName, '/');

                // Determine if this entity is mentioned in this span or corresponds to inquiry context
                $entityMentionRegex = $escName;
                $isEntityInquiry = false;
                if ($inquiryContext !== null && mb_strlen($inquiryContext['base_name']) >= 3) {
                    $inquiryItem = $evidence->findItem($inquiryContext['base_name']) ?? $evidence->findDeal($inquiryContext['base_name']);
                    if ($inquiryItem !== null && ($inquiryItem['id'] ?? '') === ($entity['id'] ?? '')) {
                        $isEntityInquiry = true;
                        $entityMentionRegex .= '|'.preg_quote($inquiryContext['base_name'], '/');
                    }
                }
                foreach ($entity['aliases'] ?? [] as $alias) {
                    if (mb_strlen((string) $alias) >= 3) {
                        $entityMentionRegex .= '|'.preg_quote((string) $alias, '/');
                    }
                }

                $mentionsThisEntity = (bool) preg_match('/(?:^|[^\w])(?:'.$entityMentionRegex.')(?:$|[^\w])/iu', $currentSpan);

                // Check if current span explicitly mentions ANY OTHER catalog entity
                $mentionsOtherEntityInSpan = false;
                foreach ($allEntities as $otherEnt) {
                    if (($otherEnt['id'] ?? '') === ($entity['id'] ?? '')) {
                        continue;
                    }
                    $otherEsc = preg_quote((string) $otherEnt['name'], '/');
                    $otherMention = $otherEsc;
                    foreach ($otherEnt['aliases'] ?? [] as $alias) {
                        if (mb_strlen((string) $alias) >= 3) {
                            $otherMention .= '|'.preg_quote((string) $alias, '/');
                        }
                    }
                    if (preg_match('/(?:^|[^\w])(?:'.$otherMention.')(?:$|[^\w])/iu', $currentSpan)) {
                        $mentionsOtherEntityInSpan = true;
                        break;
                    }
                }

                $matchesEntityInSpan = $mentionsThisEntity;
                if (! $matchesEntityInSpan && $isEntityInquiry && ! $mentionsOtherEntityInSpan) {
                    foreach ($entity['add_ons'] ?? [] as $ao) {
                        $coreAo = trim((string) preg_replace('/^(?:extra|add-on|addon)\s+/i', '', (string) $ao['name']));
                        $aoPat = mb_strlen($coreAo) >= 3 ? '(?:extra\s+)?'.preg_quote($coreAo, '/') : preg_quote((string) $ao['name'], '/');
                        if (preg_match('/\b'.$aoPat.'\b/iu', $currentSpan)) {
                            $matchesEntityInSpan = true;
                            break;
                        }
                    }
                }

                if ($matchesEntityInSpan) {
                    $matchedEntityInSpan = true;

                    // Build claim context specifically scoped to this entity:
                    // Include spans that mention this entity or spans that mention NO catalog entity at all (unattached general/negation statements).
                    // Strictly exclude spans that explicitly mention a different catalog entity.
                    $entitySpanContext = '';
                    foreach ($rawSpans as $rSpan) {
                        $mentionsOther = false;
                        foreach ($allEntities as $otherEnt) {
                            if (($otherEnt['id'] ?? '') === ($entity['id'] ?? '')) {
                                continue;
                            }
                            $otherEsc = preg_quote((string) $otherEnt['name'], '/');
                            $otherMention = $otherEsc;
                            foreach ($otherEnt['aliases'] ?? [] as $alias) {
                                if (mb_strlen((string) $alias) >= 3) {
                                    $otherMention .= '|'.preg_quote((string) $alias, '/');
                                }
                            }
                            if (preg_match('/(?:^|[^\w])(?:'.$otherMention.')(?:$|[^\w])/iu', $rSpan)) {
                                $mentionsOther = true;
                                break;
                            }
                        }
                        if (! $mentionsOther) {
                            $entitySpanContext .= ' '.$rSpan;
                        }
                    }
                    $entitySpanContext = trim($entitySpanContext);
                    if ($entitySpanContext === '') {
                        $entitySpanContext = $currentSpan;
                    }

                    // Extract clause specifically scoped to this entity if span mentions multiple entities
                    $entityClause = $currentSpan;
                    if ($mentionsOtherEntityInSpan) {
                        $otherEntityPositions = [];
                        foreach ($allEntities as $otherEnt) {
                            if (($otherEnt['id'] ?? '') === ($entity['id'] ?? '')) {
                                continue;
                            }
                            $otherEsc = preg_quote((string) $otherEnt['name'], '/');
                            $otherMention = $otherEsc;
                            foreach ($otherEnt['aliases'] ?? [] as $alias) {
                                if (mb_strlen((string) $alias) >= 3) {
                                    $otherMention .= '|'.preg_quote((string) $alias, '/');
                                }
                            }
                            if (preg_match_all('/(?:^|[^\w])('.$otherMention.')(?:$|[^\w])/iu', $currentSpan, $matches, PREG_OFFSET_CAPTURE)) {
                                foreach ($matches[1] as $m) {
                                    $otherEntityPositions[] = [
                                        'start' => $m[1],
                                        'end' => $m[1] + strlen($m[0]),
                                    ];
                                }
                            }
                        }

                        if (! empty($otherEntityPositions)) {
                            if (preg_match('/(?:^|[^\w])('.$entityMentionRegex.')(?:$|[^\w])/iu', $currentSpan, $entMatch, PREG_OFFSET_CAPTURE)) {
                                $thisStart = $entMatch[1][1];
                                $thisEnd = $thisStart + strlen($entMatch[1][0]);

                                usort($otherEntityPositions, fn ($a, $b) => $a['start'] <=> $b['start']);

                                $nextOther = null;
                                foreach ($otherEntityPositions as $o) {
                                    if ($o['start'] > $thisStart) {
                                        $nextOther = $o;
                                        break;
                                    }
                                }

                                $prevOther = null;
                                for ($i = count($otherEntityPositions) - 1; $i >= 0; $i--) {
                                    if ($otherEntityPositions[$i]['start'] < $thisStart) {
                                        $prevOther = $otherEntityPositions[$i];
                                        break;
                                    }
                                }

                                $clauseStart = 0;
                                $clauseEnd = strlen($currentSpan);

                                if ($nextOther !== null) {
                                    $interimText = substr($currentSpan, $thisEnd, $nextOther['start'] - $thisEnd);
                                    $hasClausePredicate = (bool) preg_match('/(?:available|dastiyab|khatam|sold out|unavailable|nahi|nah?i|price|rate|cost|PKR|Rs\.?|\bwith\b|ke sath|par|pe|is|are|hai|hain|tha|the)\b/iu', $interimText);
                                    if ($hasClausePredicate) {
                                        $clauseEnd = $nextOther['start'];
                                    }
                                }

                                if ($prevOther !== null) {
                                    $priorInterim = substr($currentSpan, $prevOther['end'], $thisStart - $prevOther['end']);
                                    $priorHasPredicate = (bool) preg_match('/(?:available|dastiyab|khatam|sold out|unavailable|nahi|nah?i|price|rate|cost|PKR|Rs\.?|\bwith\b|ke sath|par|pe|is|are|hai|hain|tha|the)\b/iu', $priorInterim);
                                    if ($priorHasPredicate) {
                                        $clauseStart = $thisStart;
                                    }
                                }

                                $extractedClause = trim(substr($currentSpan, $clauseStart, $clauseEnd - $clauseStart));
                                if ($extractedClause !== '') {
                                    $entityClause = $extractedClause;
                                }
                            }
                        }
                    }

                    $isAvailable = (bool) ($entity['is_available'] ?? true);
                    // Strip the entity name itself before checking availability predicates
                    $statusContext = (string) preg_replace('/(?:'.$entityMentionRegex.')/iu', '', $entityClause);
                    $spanUnavailable = (bool) preg_match('/(?:unavailable|sold out|out of stock|khatam|dastiyab nahi)/iu', $statusContext);
                    $spanAvailable = (bool) preg_match('/(?:available|order|try|le sakte|pesh|order today)/iu', $statusContext) && ! $spanUnavailable;

                    if (! $isAvailable && $spanAvailable) {
                        $falseAvailabilityDishes[] = $entity;
                        $violations[] = "false_availability:{$entityName}";
                    } elseif ($isAvailable && $spanUnavailable) {
                        $falseUnavailabilityDishes[] = $entity;
                        $violations[] = "false_unavailability:{$entityName}";
                    }

                    // Check availability of any add-ons defined for this entity
                    foreach ($entity['add_ons'] ?? [] as $ao) {
                        $aoName = (string) $ao['name'];
                        $aoAvailable = (bool) ($ao['is_available'] ?? true);
                        $coreAo = trim((string) preg_replace('/^(?:extra|add-on|addon)\s+/i', '', $aoName));
                        $aoPattern = mb_strlen($coreAo) >= 3 ? '(?:extra\s+)?'.preg_quote($coreAo, '/') : preg_quote($aoName, '/');
                        $aoRegex = '/\b'.$aoPattern.'\b/iu';

                        if (preg_match($aoRegex, $entityClause)) {
                            $isAoNegated = (bool) preg_match('/(?:unavailable|sold out|out of stock|khatam|dastiyab nahi|available nahi|nah?i\s+hai|without|ke baghair|k baghair)\s*.*?\b'.$aoPattern.'\b/iu', $entityClause)
                                || (bool) preg_match('/\b'.$aoPattern.'\b\s*.*?(?:unavailable|sold out|out of stock|khatam|dastiyab nahi|available nahi|nah?i\s+hai|nahi mil|nahi milega)/iu', $entityClause);

                            if (! $aoAvailable && ! $isAoNegated) {
                                if (! in_array("false_availability:{$aoName}", $violations, true)) {
                                    $falseAvailabilityDishes[] = ['name' => $aoName];
                                    $violations[] = "false_availability:{$aoName}";
                                }
                            } elseif ($aoAvailable && $isAoNegated) {
                                if (! in_array("false_unavailability:{$aoName}", $violations, true)) {
                                    $falseUnavailabilityDishes[] = ['name' => $aoName, 'price' => $ao['price']];
                                    $violations[] = "false_unavailability:{$aoName}";
                                }
                            }
                        }
                    }

                    // Entity-specific price check inside this specific span
                    // Mask operational amounts (e.g. delivery fee PKR 150) so they aren't parsed as entity prices
                    $spanForDishPricing = (string) preg_replace('/\b(?:delivery|service|charges|fee|charges are|fee is|minimum order|delivery charges|delivery fee)\s*(?:is|hai|:)?\s*(?:PKR|Rs\.?)\s*\d+[\d,]*/iu', '[OPERATIONAL_FEE]', $entityClause);
                    if (preg_match('/(?:(?:'.$entityMentionRegex.').*?\b(?:PKR|Rs\.?)\s*(\d[\d,]*)|(?:\b(?:PKR|Rs\.?)\s*(\d[\d,]*)).*?(?:'.$entityMentionRegex.'))/iu', $spanForDishPricing, $pMatch)) {
                        $rawClaimedString = trim((string) ($pMatch[1] ?: $pMatch[2]));
                        $claimedPrice = (float) str_replace(',', '', $rawClaimedString);
                        $canonicalBasePrice = (float) ($entity['price'] ?? 0);
                        $variants = $entity['variants'] ?? [];

                        // 1. Resolve variant if specified in inquiry or reply
                        $matchedVariant = null;
                        if (! empty($variants)) {
                            // Check inquiry context size
                            if ($isEntityInquiry && ! empty($inquiryContext['size'])) {
                                foreach ($variants as $v) {
                                    if (strcasecmp((string) $v['name'], (string) $inquiryContext['size']) === 0) {
                                        $matchedVariant = $v;
                                        break;
                                    }
                                }
                            }
                            // Check span for variant name
                            if ($matchedVariant === null) {
                                foreach ($variants as $v) {
                                    $vEsc = preg_quote((string) $v['name'], '/');
                                    if (preg_match('/\b'.$vEsc.'\b/iu', $entityClause)) {
                                        $matchedVariant = $v;
                                        break;
                                    }
                                }
                            }
                            // Check incoming query for variant name
                            if ($matchedVariant === null && $isEntityInquiry) {
                                foreach ($variants as $v) {
                                    $vEsc = preg_quote((string) $v['name'], '/');
                                    if (preg_match('/\b'.$vEsc.'\b/iu', $incomingText)) {
                                        $matchedVariant = $v;
                                        break;
                                    }
                                }
                            }
                        }

                        // Authoritative unit price determination
                        $expectedUnitPrice = $matchedVariant !== null
                            ? (float) ($matchedVariant['price'] ?? $canonicalBasePrice)
                            : $canonicalBasePrice;

                        // 2. Resolve quantity
                        $quantity = 1;
                        if ($isEntityInquiry && ! empty($inquiryContext['quantity'])) {
                            $quantity = (int) $inquiryContext['quantity'];
                        } elseif (preg_match('/(?:^|[^\w])(\d+)\s*(?:x\s*)?(?:'.($matchedVariant ? preg_quote((string) $matchedVariant['name'], '/').'\s*' : '').')?(?:'.$entityMentionRegex.')/iu', $entityClause, $qMatch)) {
                            $quantity = (int) $qMatch[1];
                        }

                        // 2.5 Resolve add-ons (if explicitly requested or present in tool/cart evidence)
                        $entityAddOns = $entity['add_ons'] ?? [];
                        $selectedAddOns = []; // Keyed by canonical add-on ID or normalized name to guarantee deduplication
                        $hasUnresolvedAddon = false;

                        // A. Check tool trace evidence (e.g. Add_To_Cart, Update_Cart_Addons)
                        // Must strictly scope to the current menu item to avoid cross-item contamination.
                        // Must resolve string names from tool traces against canonical database records (never trust unverified trace prices).
                        foreach ($toolTraces as $trace) {
                            $res = $trace['result'] ?? [];
                            $traceItem = $res['added_item'] ?? $res['updated_item'] ?? [];
                            if (empty($traceItem)) {
                                continue;
                            }
                            $traceItemId = (string) ($traceItem['menu_item_id'] ?? $traceItem['item_id'] ?? '');
                            $traceItemName = (string) ($traceItem['name'] ?? '');
                            $entityId = (string) ($entity['id'] ?? '');
                            $entityName = (string) ($entity['name'] ?? '');

                            $matchesEntity = false;
                            if ($traceItemId !== '' && $entityId !== '' && $traceItemId === $entityId) {
                                $matchesEntity = true;
                            } elseif ($traceItemName !== '' && (strcasecmp($traceItemName, $entityName) === 0 || CatalogEvidence::normalizeName($traceItemName) === CatalogEvidence::normalizeName($entityName))) {
                                $matchesEntity = true;
                            }

                            if (! $matchesEntity) {
                                continue;
                            }

                            if (! empty($traceItem['add_ons']) && is_array($traceItem['add_ons'])) {
                                foreach ($traceItem['add_ons'] as $traceAddOn) {
                                    $traceAoName = is_array($traceAddOn) ? (string) ($traceAddOn['name'] ?? '') : (string) $traceAddOn;
                                    $traceAoNameTrim = trim($traceAoName);
                                    if ($traceAoNameTrim === '') {
                                        continue;
                                    }
                                    $traceAoCore = trim((string) preg_replace('/^(?:extra|add-on|addon)\s+/i', '', $traceAoNameTrim));

                                    // Resolve against canonical database add-ons for this item
                                    $resolvedAo = null;
                                    foreach ($entityAddOns as $cfgAo) {
                                        $cfgAoName = (string) $cfgAo['name'];
                                        $cfgAoCore = trim((string) preg_replace('/^(?:extra|add-on|addon)\s+/i', '', $cfgAoName));
                                        if (strcasecmp($cfgAoName, $traceAoNameTrim) === 0 || strcasecmp($cfgAoCore, $traceAoCore) === 0
                                            || stripos($traceAoNameTrim, $cfgAoCore) !== false || stripos($cfgAoCore, $traceAoNameTrim) !== false) {
                                            $resolvedAo = $cfgAo;
                                            break;
                                        }
                                    }

                                    if ($resolvedAo !== null) {
                                        if (empty($resolvedAo['is_available'])) {
                                            if (! in_array("false_availability:{$resolvedAo['name']}", $violations, true)) {
                                                $violations[] = "false_availability:{$resolvedAo['name']}";
                                                $falseAvailabilityDishes[] = ['name' => $resolvedAo['name']];
                                            }
                                            $hasUnresolvedAddon = true;
                                        } else {
                                            $aoKey = (string) ($resolvedAo['id'] ?? CatalogEvidence::normalizeName($resolvedAo['name']));
                                            $selectedAddOns[$aoKey] = $resolvedAo;
                                        }
                                    }
                                }
                            }
                        }

                        // B. Check inquiry context add-on (supports multiple add-ons separated by 'aur', 'and', '+', '&', ',')
                        if ($isEntityInquiry && ! empty($inquiryContext['addon'])) {
                            $reqAddonStr = (string) $inquiryContext['addon'];
                            $addonTokens = preg_split('/\s*(?:aur|and|\+|&|,|\x{060C})\s+/iu', $reqAddonStr, -1, PREG_SPLIT_NO_EMPTY);
                            foreach ($addonTokens as $token) {
                                $tokenTrim = trim((string) $token);
                                if ($tokenTrim === '') {
                                    continue;
                                }
                                $tokenCore = trim((string) preg_replace('/^(?:extra|add-on|addon)\s+/i', '', $tokenTrim));
                                $foundAddOn = null;
                                foreach ($entityAddOns as $ao) {
                                    $aoName = (string) $ao['name'];
                                    $coreAo = trim((string) preg_replace('/^(?:extra|add-on|addon)\s+/i', '', $aoName));
                                    if (strcasecmp($aoName, $tokenTrim) === 0 || strcasecmp($coreAo, $tokenTrim) === 0
                                        || strcasecmp($coreAo, $tokenCore) === 0) {
                                        $foundAddOn = $ao;
                                        break;
                                    }
                                    if (stripos($tokenTrim, $coreAo) !== false || stripos($coreAo, $tokenTrim) !== false) {
                                        $foundAddOn = $ao;
                                        break;
                                    }
                                }

                                // Check if this requested add-on was truthfully negated/declined in the AI reply
                                $checkAoName = $foundAddOn !== null ? (string) $foundAddOn['name'] : $tokenTrim;
                                $coreCheckAo = trim((string) preg_replace('/^(?:extra|add-on|addon)\s+/i', '', $checkAoName));
                                $checkAoPattern = mb_strlen($coreCheckAo) >= 3 ? '(?:extra\s+)?'.preg_quote($coreCheckAo, '/') : preg_quote($checkAoName, '/');
                                $isReplyAoNegated = (bool) preg_match('/(?:unavailable|sold out|out of stock|khatam|dastiyab nahi|available nahi|nah?i\s+hai|without|ke baghair|k baghair)\s*.*?\b'.$checkAoPattern.'\b/iu', $entitySpanContext)
                                    || (bool) preg_match('/\b'.$checkAoPattern.'\b\s*.*?(?:unavailable|sold out|out of stock|khatam|dastiyab nahi|available nahi|nah?i\s+hai|nahi mil|nahi milega)/iu', $entitySpanContext);

                                if ($isReplyAoNegated) {
                                    continue;
                                }

                                if ($foundAddOn !== null) {
                                    if (empty($foundAddOn['is_available'])) {
                                        if (! in_array("false_availability:{$foundAddOn['name']}", $violations, true)) {
                                            $violations[] = "false_availability:{$foundAddOn['name']}";
                                            $falseAvailabilityDishes[] = ['name' => $foundAddOn['name']];
                                        }
                                        $hasUnresolvedAddon = true;
                                    } else {
                                        $aoKey = (string) ($foundAddOn['id'] ?? CatalogEvidence::normalizeName($foundAddOn['name']));
                                        $selectedAddOns[$aoKey] = $foundAddOn;
                                    }
                                } else {
                                    $hasUnresolvedAddon = true;
                                }
                            }
                        }

                        // C. Check current span or incoming text for explicit add-on mentions
                        if (! $hasUnresolvedAddon && ! empty($entityAddOns)) {
                            $textForAddons = (string) preg_replace('/(?:'.$entityMentionRegex.')/iu', '', $entityClause.' '.$incomingText);
                            foreach ($entityAddOns as $ao) {
                                $aoKey = (string) ($ao['id'] ?? CatalogEvidence::normalizeName($ao['name']));
                                if (isset($selectedAddOns[$aoKey])) {
                                    continue;
                                }
                                $aoName = (string) $ao['name'];
                                $coreAo = trim((string) preg_replace('/^(?:extra|add-on|addon)\s+/i', '', $aoName));
                                $aoPattern = mb_strlen($coreAo) >= 3 ? '(?:extra\s+)?'.preg_quote($coreAo, '/') : preg_quote($aoName, '/');
                                $aoRegex = '/\b'.$aoPattern.'\b/iu';

                                if (preg_match($aoRegex, $textForAddons)) {
                                    $isAoNegated = (bool) preg_match('/(?:unavailable|sold out|out of stock|khatam|dastiyab nahi|available nahi|nah?i\s+hai|without|ke baghair|k baghair)\s*.*?\b'.$aoPattern.'\b/iu', $entitySpanContext)
                                        || (bool) preg_match('/\b'.$aoPattern.'\b\s*.*?(?:unavailable|sold out|out of stock|khatam|dastiyab nahi|available nahi|nah?i\s+hai|nahi mil|nahi milega)/iu', $entitySpanContext);

                                    if (! $isAoNegated) {
                                        if (empty($ao['is_available'])) {
                                            if (! in_array("false_availability:{$ao['name']}", $violations, true)) {
                                                $violations[] = "false_availability:{$ao['name']}";
                                                $falseAvailabilityDishes[] = ['name' => $ao['name']];
                                            }
                                            $hasUnresolvedAddon = true;
                                        } else {
                                            $selectedAddOns[$aoKey] = $ao;
                                        }
                                    }
                                }
                            }

                            // If text contains an explicit companion phrase ("with X" / "X ke sath") but no configured add-on matched
                            if (empty($selectedAddOns)) {
                                if (preg_match('/\b(?:with|\+)\s+([A-Za-z]{3,20})\b/iu', $textForAddons, $unresMatch)
                                    || preg_match('/\b([A-Za-z]{3,20})\s+(?:ke\s+sath|k\s+sath|ke\s+saath)\b/iu', $textForAddons, $unresMatch)
                                ) {
                                    $candToken = strtolower($unresMatch[1]);
                                    $ignoreTokens = ['small', 'medium', 'large', 'regular', 'fries', 'drink', 'cold', 'coke', 'pepsi', 'sprite', 'water', 'delivery', 'address', 'table'];
                                    $isCandNegated = (bool) preg_match('/(?:unavailable|sold out|out of stock|khatam|dastiyab nahi|available nahi|nah?i\s+hai|without|ke baghair|k baghair)\s*.*?\b'.preg_quote($candToken, '/').'\b/iu', $entitySpanContext)
                                        || (bool) preg_match('/\b'.preg_quote($candToken, '/').'\b\s*.*?(?:unavailable|sold out|out of stock|khatam|dastiyab nahi|available nahi|nah?i\s+hai|nahi mil|nahi milega)/iu', $entitySpanContext);

                                    $isConfiguredAo = false;
                                    foreach ($entityAddOns as $cfgAo) {
                                        $cfgCore = strtolower(trim((string) preg_replace('/^(?:extra|add-on|addon)\s+/i', '', $cfgAo['name'])));
                                        if ($candToken === $cfgCore || $candToken === strtolower($cfgAo['name'])) {
                                            $isConfiguredAo = true;
                                            break;
                                        }
                                    }

                                    if (! in_array($candToken, $ignoreTokens, true) && ! $isCandNegated && ! $isConfiguredAo) {
                                        $hasUnresolvedAddon = true;
                                    }
                                }
                            }
                        }

                        $unitAddonCost = 0.0;
                        foreach ($selectedAddOns as $ao) {
                            $unitAddonCost += (float) ($ao['price'] ?? 0);
                        }

                        // 3. Evaluate claimed price against expected price
                        $isPerItemRate = (bool) preg_match('/\b(?:each|per\s+(?:item|piece|burger|pizza)|ek\s+(?:ka|ki|ke|rate))\b/iu', $currentSpan);

                        if ($expectedUnitPrice <= 0 || ($hasUnresolvedAddon && empty($falseAvailabilityDishes))) {
                            $priceValid = false;
                            $expectedPrice = 0;
                            $violations[] = "pricing_clarification_required:{$entityName}";
                        } elseif ($hasUnresolvedAddon) {
                            $priceValid = false;
                            $expectedPrice = 0;
                        } else {
                            $unitPriceWithAddons = $expectedUnitPrice + $unitAddonCost;
                            if ($quantity > 1) {
                                $expectedTotal = $quantity * $unitPriceWithAddons;
                                if ($isPerItemRate && $claimedPrice === $unitPriceWithAddons) {
                                    $priceValid = true;
                                    $expectedPrice = $unitPriceWithAddons;
                                } elseif ($claimedPrice === $expectedTotal) {
                                    $priceValid = true;
                                    $expectedPrice = $expectedTotal;
                                } else {
                                    $priceValid = false;
                                    $expectedPrice = $expectedTotal;
                                }
                            } else {
                                $priceValid = ($claimedPrice === $unitPriceWithAddons);
                                $expectedPrice = $unitPriceWithAddons;
                            }
                        }

                        if (! $priceValid && $expectedPrice > 0) {
                            $violations[] = "incorrect_price:{$entityName} (claimed: {$claimedPrice}, actual: {$expectedPrice})";
                            // Safe span-specific price replacement with canonical expected price
                            $claimedFormatted = number_format($claimedPrice, 0);
                            $expectedFormatted = number_format($expectedPrice, 0);
                            $currentSpan = (string) preg_replace(
                                '/(\b(?:PKR|Rs\.?)\s*)(?:'.preg_quote($rawClaimedString, '/').'|'.preg_quote($claimedFormatted, '/').')\b/iu',
                                '${1}'.$expectedFormatted,
                                $currentSpan,
                                1
                            );
                        }
                    }
                }
            }

            // Check standalone add-on availability claims across catalog ONLY when span does not belong to any parent entity
            if (! $matchedEntityInSpan && ($inquiryContext === null || empty($inquiryContext['base_name']) || ($evidence->findItem($inquiryContext['base_name']) === null && $evidence->findDeal($inquiryContext['base_name']) === null))) {
                $catalogAddonsByName = [];
                foreach ($evidence->items as $catItem) {
                    foreach ($catItem['add_ons'] ?? [] as $ao) {
                        $aoName = (string) $ao['name'];
                        $coreAo = trim((string) preg_replace('/^(?:extra|add-on|addon)\s+/i', '', $aoName));
                        $key = strtolower($coreAo);
                        $catalogAddonsByName[$key][] = [
                            'item' => $catItem,
                            'addon' => $ao,
                            'is_available' => (bool) ($ao['is_available'] ?? true),
                        ];
                    }
                }

                foreach ($catalogAddonsByName as $coreKey => $aoMatches) {
                    $firstAoName = (string) $aoMatches[0]['addon']['name'];
                    $coreAo = trim((string) preg_replace('/^(?:extra|add-on|addon)\s+/i', '', $firstAoName));
                    $aoPattern = mb_strlen($coreAo) >= 3 ? '(?:extra\s+)?'.preg_quote($coreAo, '/') : preg_quote($firstAoName, '/');
                    $aoRegex = '/\b'.$aoPattern.'\b/iu';

                    if (preg_match($aoRegex, $currentSpan)) {
                        $isAoNegated = (bool) preg_match('/(?:unavailable|sold out|out of stock|khatam|dastiyab nahi|available nahi|nah?i\s+hai|without|ke baghair|k baghair)\s*.*?\b'.$aoPattern.'\b/iu', $currentSpan)
                            || (bool) preg_match('/\b'.$aoPattern.'\b\s*.*?(?:unavailable|sold out|out of stock|khatam|dastiyab nahi|available nahi|nah?i\s+hai|nahi mil|nahi milega)/iu', $currentSpan);

                        $availCount = 0;
                        $unavailCount = 0;
                        foreach ($aoMatches as $m) {
                            if ($m['is_available']) {
                                $availCount++;
                            } else {
                                $unavailCount++;
                            }
                        }

                        if ($availCount > 0 && $unavailCount > 0) {
                            // Disagreement across catalog items: do not infer universal availability status
                            if (! in_array("addon_clarification_required:{$firstAoName}", $violations, true)) {
                                $violations[] = "addon_clarification_required:{$firstAoName}";
                            }
                        } elseif ($availCount === 0 && $unavailCount > 0) {
                            // Universally unavailable
                            if (! $isAoNegated) {
                                if (! in_array("false_availability:{$firstAoName}", $violations, true)) {
                                    $falseAvailabilityDishes[] = ['name' => $firstAoName];
                                    $violations[] = "false_availability:{$firstAoName}";
                                }
                            }
                        } elseif ($availCount > 0 && $unavailCount === 0) {
                            // Universally available
                            if ($isAoNegated) {
                                if (! in_array("false_unavailability:{$firstAoName}", $violations, true)) {
                                    $falseUnavailabilityDishes[] = ['name' => $firstAoName, 'price' => $aoMatches[0]['addon']['price']];
                                    $violations[] = "false_unavailability:{$firstAoName}";
                                }
                            }
                        }
                    }
                }
            }

            // 2. Detect fictional dish inventions inside this span
            $dishExtractionPatterns = [
                '/\*\*([A-Za-z0-9\s]{3,50}?)\*\*/u',
                '/(?:haan|ji|yes)?,?\s*([A-Za-z0-9\s]{3,50}?)\s*\b(?:PKR|Rs\.?)\s*\d+[\d,]*(?:\s*mein)?\s*(?:available|mil jaye|dastiyab|order)/iu',
                '/([A-Za-z0-9\s]{3,50}?)\s*(?:is|hai|ki|ka|ke)?\s*\b(?:PKR|Rs\.?)\s*\d+[\d,]*(?:\s*(?:ki|ka|ke|mein|hai|hain|available|mil))?/iu',
                '/(?:aap|you can|order|try|recommend|have|offer)\s+([A-Za-z0-9\s]{3,50}?)(?:\s+(?:try|order|PKR|\bRs\b|mein|for|available|\.|\!|\,|$))/iu',
                '/(?:dish is|popular dish is|special dish is)\s+([A-Za-z0-9\s]{3,50}?)(?:\s+(?:for|at|PKR|\bRs\b|\.|\!|\,|$))/iu',
                '/(?:sab se (?:achi|special|mashhoor|popular|behtareen)|hamari (?:sab se (?:achi|behtareen)|special|behtareen))\s+(?:dish|item)?\s*(?:hai\s+)?([A-Za-z0-9\s]{3,50}?)(?:\s+(?:hai|try|for|at|PKR|\bRs\b|\.|\!|\,|$))/iu',
                '/(?:sab se (?:achi|special|mashhoor|popular|behtareen)|behtareen)\s+(?:dish|item)?\s*([A-Za-z0-9\s]{3,50}?)\s+(?:hai|try)/iu',
                '/(?:hamari|hamara)\s+([A-Za-z0-9\s]{3,50}?)\s+(?:sab se|bohot|bhot|zaroor|try|peshkash)/iu',
            ];

            $spanForFictionalExtraction = (string) preg_replace('/\b(?:delivery|service|charges|fee|charges are|fee is|minimum order|delivery charges|delivery fee)\s*(?:is|hai|:)?\s*(?:PKR|Rs\.?)\s*\d+[\d,]*/iu', '[OPERATIONAL_FEE]', $currentSpan);

            foreach ($dishExtractionPatterns as $pattern) {
                if (preg_match_all($pattern, $spanForFictionalExtraction, $matches, PREG_SET_ORDER)) {
                    foreach ($matches as $m) {
                        $cand = trim((string) ($m[1] ?? ''));
                        $candClean = trim((string) preg_replace('/^(?:aap|hamara|hamari|our|the|we|you)\s+/i', '', $cand));

                        if ($this->isProbableDishName($candClean, $evidence)) {
                            $escCand = preg_quote($candClean, '/');
                            $isNegated = (bool) preg_match('/(?:not have|don\'t have|not on (?:our )?menu|not listed|shamil nahi|dastiyab nahi|nahi hai)\s*'.$escCand.'/iu', $currentSpan)
                                || (bool) preg_match('/'.$escCand.'\s*(?:is not on (?:our )?menu|is not listed|shamil nahi|dastiyab nahi|nahi hai)/iu', $currentSpan);

                            if (! $isNegated) {
                                $normalizedCand = $this->normalizeDishQuery($candClean, $evidence);
                                $found = $evidence->findItem($candClean) ?? $evidence->findDeal($candClean)
                                    ?? $evidence->findItem($normalizedCand['base_name']) ?? $evidence->findDeal($normalizedCand['base_name']);
                                $candCleanNorm = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', strtolower($candClean))));
                                $isKnownCategory = in_array(strtolower($candClean), array_map('strtolower', $evidence->categories), true);
                                if (! $isKnownCategory && $candCleanNorm !== '') {
                                    foreach ($evidence->categories as $cat) {
                                        $catNorm = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', strtolower($cat))));
                                        if ($catNorm !== '' && (
                                            str_contains($candCleanNorm, $catNorm)
                                            || str_contains($catNorm, $candCleanNorm)
                                            || rtrim($candCleanNorm, 's') === rtrim($catNorm, 's')
                                        )) {
                                            $isKnownCategory = true;
                                            break;
                                        }
                                    }
                                }
                                if ($found === null && ! $isKnownCategory) {
                                    $isKnownEntity = false;
                                    foreach ($allEntities as $ent) {
                                        if (stripos((string) $ent['name'], $candClean) !== false
                                            || stripos($candClean, (string) $ent['name']) !== false
                                            || stripos((string) $ent['name'], $normalizedCand['base_name']) !== false
                                            || stripos($normalizedCand['base_name'], (string) $ent['name']) !== false
                                        ) {
                                            $isKnownEntity = true;
                                            break;
                                        }
                                        foreach ($ent['add_ons'] ?? [] as $ao) {
                                            $coreAo = trim((string) preg_replace('/^(?:extra|add-on|addon)\s+/i', '', (string) $ao['name']));
                                            if (stripos((string) $ao['name'], $candClean) !== false
                                                || stripos($candClean, (string) $ao['name']) !== false
                                                || stripos($candClean, $coreAo) !== false
                                            ) {
                                                $isKnownEntity = true;
                                                break 2;
                                            }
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
            } elseif (! empty(preg_grep('/^falsely_claimed_disabled_payment_method:/', $violations))) {
                $claimedDisabledList = array_map(fn ($v) => explode(':', $v)[1] ?? '', preg_grep('/^falsely_claimed_disabled_payment_method:/', $violations));
                $enabledName = implode(', ', array_unique($claimedDisabledList));
                $repairedReply = match (true) {
                    $isEnglish => "Yes, we accept {$enabledName}. We also accept: {$enabledListText}.",
                    $isUrdu => "جی ہاں، {$enabledName} دستیاب ہے۔ ہم {$enabledListText} بھی قبول کرتے ہیں۔",
                    default => "Ji haan, {$enabledName} available hai. Hum {$enabledListText} accept karte hain.",
                };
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
            } elseif (! empty(preg_grep('/^addon_clarification_required:/', $violations))) {
                $clarifyList = array_map(fn ($v) => explode(':', $v)[1] ?? '', preg_grep('/^addon_clarification_required:/', $violations));
                $clarifyName = implode(', ', array_unique($clarifyList));
                $repairedReply = match (true) {
                    $isEnglish => "Please specify which item you would like {$clarifyName} for, as availability depends on the item.",
                    $isUrdu => "براہ کرم بتائیں کہ آپ کس آئٹم کے ساتھ {$clarifyName} چاہتے ہیں، کیونکہ دستیابی آئٹم پر منحصر ہے۔",
                    $isSindhi => "مهرباني ڪري ٻڌايو ته توهان ڪهڙي آئٽم لاءِ {$clarifyName} چاهيو ٿا.",
                    default => "Barah-e-karam batayein ke aap kis item ke sath {$clarifyName} chahte hain.",
                };
            } elseif (! empty(preg_grep('/^pricing_clarification_required:/', $violations))) {
                $clarifyList = array_map(fn ($v) => explode(':', $v)[1] ?? '', preg_grep('/^pricing_clarification_required:/', $violations));
                $clarifyName = implode(', ', array_unique($clarifyList));
                $hasVariants = false;
                $knownPrice = 0.0;
                foreach ($available as $dish) {
                    if (strcasecmp((string) ($dish['name'] ?? ''), $clarifyName) === 0 || CatalogEvidence::normalizeName((string) ($dish['name'] ?? '')) === CatalogEvidence::normalizeName($clarifyName)) {
                        $hasVariants = ! empty($dish['variants']) && count($dish['variants']) > 0;
                        $knownPrice = (float) ($dish['price'] ?? 0);
                        break;
                    }
                }

                if (! $hasVariants && $knownPrice > 0) {
                    $repairedReply = match (true) {
                        $isEnglish => "{$clarifyName} is available for Rs " . number_format($knownPrice, 0) . ".",
                        $isUrdu => "{$clarifyName} کی قیمت " . number_format($knownPrice, 0) . " روپے ہے۔",
                        $isSindhi => "{$clarifyName} جي قيمت " . number_format($knownPrice, 0) . " رپيا آهي.",
                        default => "{$clarifyName} ki price Rs " . number_format($knownPrice, 0) . " hai.",
                    };
                } else {
                    $repairedReply = match (true) {
                        $isEnglish => "Please specify which size or variant you would like for {$clarifyName} so we can provide the exact price.",
                        $isUrdu => "براہ کرم {$clarifyName} کا سائز بتائیں تاکہ ہم درست قیمت بتا سکیں۔",
                        $isSindhi => "مهرباني ڪري {$clarifyName} جي سائيز ٻڌايو ته جيئن اسان صحيح قيمت ٻڌائي سگهون.",
                        default => "Barah-e-karam {$clarifyName} ka size/variant batayein taake hum mukammal price bata sakein.",
                    };
                }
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
                    'is_available' => (bool) $a->is_available,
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

    private function normalizeDishQuery(string $raw, ?CatalogEvidence $evidence = null): array
    {
        $clean = trim((string) preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $raw));
        $qty = null;
        $size = null;
        $addon = null;

        if (preg_match('/^\s*(\d+)\s*x?\s+/i', $clean, $mQty)) {
            $qty = (int) $mQty[1];
            $clean = trim(substr($clean, strlen($mQty[0])));
        }

        if (preg_match('/^(?:small|medium|large|xl|regular|half|full)\b\s*/i', $clean, $mSize)) {
            $size = trim($mSize[0]);
            $clean = trim(substr($clean, strlen($mSize[0])));
        } elseif (preg_match('/\b(small|medium|large|xl|regular|half|full)\b\s*$/i', $clean, $mSizeEnd)) {
            $size = trim($mSizeEnd[1]);
            $clean = trim(substr($clean, 0, -strlen($mSizeEnd[0])));
        }

        // Check for companion/add-on clauses if not directly a catalog item
        $isExactCatalogItem = false;
        if ($evidence !== null && ($evidence->findItem($clean) !== null || $evidence->findDeal($clean) !== null)) {
            $isExactCatalogItem = true;
        }

        if (! $isExactCatalogItem) {
            // Urdu/Roman Urdu: "<dish> <addon> ke sath" or "<dish> ke sath <addon>"
            if (preg_match('/^(.*?)\s+(?:ke\s+sath|k\s+sath|ke\s+saath|daal\s+ke|laga\s+ke)\s*$/iu', $clean, $mUrdu)) {
                $phraseBefore = trim($mUrdu[1]);
                if ($evidence !== null) {
                    $words = explode(' ', $phraseBefore);
                    $matchedDish = null;
                    $matchedAddon = null;
                    for ($i = count($words) - 1; $i >= 1; $i--) {
                        $candidateDish = implode(' ', array_slice($words, 0, $i));
                        $candidateAddon = implode(' ', array_slice($words, $i));
                        $itemFound = $evidence->findItem($candidateDish) ?? $evidence->findDeal($candidateDish);
                        if ($itemFound !== null) {
                            $matchedDish = $candidateDish;
                            $matchedAddon = $candidateAddon;
                            break;
                        }
                    }
                    if ($matchedDish !== null) {
                        $clean = $matchedDish;
                        $addon = $matchedAddon;
                    } else {
                        // Preceding word as addon candidate, earlier as dish
                        if (preg_match('/^(.*?)\s+([A-Za-z0-9]+)$/u', $phraseBefore, $mSplit)) {
                            $clean = trim($mSplit[1]);
                            $addon = trim($mSplit[2]);
                        } else {
                            $clean = $phraseBefore;
                        }
                    }
                } else {
                    if (preg_match('/^(.*?)\s+([A-Za-z0-9]+)$/u', $phraseBefore, $mSplit)) {
                        $clean = trim($mSplit[1]);
                        $addon = trim($mSplit[2]);
                    } else {
                        $clean = $phraseBefore;
                    }
                }
            } elseif (preg_match('/^(.*?)\s+(?:with|plus|\+)\s+(.+)$/iu', $clean, $mEng)) {
                $candidateDish = trim($mEng[1]);
                $candidateAddon = trim($mEng[2]);
                if ($evidence !== null) {
                    $itemFound = $evidence->findItem($candidateDish) ?? $evidence->findDeal($candidateDish);
                    if ($itemFound !== null) {
                        $clean = $candidateDish;
                        $addon = $candidateAddon;
                    }
                } else {
                    $clean = $candidateDish;
                    $addon = $candidateAddon;
                }
            }
        }

        return [
            'base_name' => $clean,
            'quantity' => $qty,
            'size' => $size,
            'addon' => $addon,
        ];
    }

    private function isMenuRelevant(string $incomingText, string $replyText, array $toolTraces): bool
    {
        foreach ($toolTraces as $trace) {
            $tool = strtolower(str_replace('_', '', (string) ($trace['tool'] ?? '')));
            if (in_array($tool, ['searchcatalog', 'browsecatalog', 'addtocart', 'adddealtocart', 'getcart', 'updatequantity', 'removefromcart', 'createorder'], true)) {
                return true;
            }
        }

        // Operational non-menu topics and amenity inquiries
        $amenityPattern = '/\b(?:wifi|wi-fi|internet|parking|car parking|valet|washroom|restroom|bathroom|toilet|ac|air condition|reservation|table booking|seating|family hall)\b/iu';
        $isAmenityQuery = (bool) preg_match($amenityPattern, $incomingText);

        $operationalPattern = '/\b(?:delivery fee|delivery charges|delivery rate|timing|timing kya|opening time|closing time|kholne ka time|address|location|kahan hai|phone number|rabta)\b/iu';
        $isOperationalQuery = (bool) preg_match($operationalPattern, $incomingText);

        $menuKeywords = '/\b(?:menu|food|khana|dish|dishes|rate list|price list|menu card|biryani|pizza|burger|zinger|bbq|boti|tikka|karahi|deal|deals|beverage|drinks|drink|fries|kebab|roll|sandwich|sandwiches|dessert|mithai|chai)\b/iu';
        $hasMenuKeyword = (bool) preg_match($menuKeywords, $incomingText);

        $priceInquiry = (bool) preg_match('/\b(?:kitne|kitna|kitni|price|rate|cost)\s+(?:k[aie]|hai|of|for)?\b/iu', $incomingText);

        $dishInquiry = false;
        if (preg_match('/(?:^|[^\w])(?:kya\s+)?([A-Za-z0-9\s]{3,50}?)\s+(?:available hai|dastiyab hai|mil jaye(?:ga)?|milega|mil sakti hai|mil sakta hai|hai(?:\?|$|\s+)|hoga(?:\?|$|\s+))/iu', $incomingText, $dMatch)) {
            $cand = $this->normalizeDishQuery($dMatch[1])['base_name'];
            if ($this->isProbableDishName($cand)) {
                $dishInquiry = true;
            }
        }

        $replyClaimsCart = $this->claimsCartAddition($replyText)
            || $this->claimsCartRemoval($replyText)
            || $this->claimsCartQuantityUpdate($replyText)
            || (bool) preg_match('/\b(?:cart|total\s*bill|cart\s*total|order\s*summary)\b/iu', $replyText);

        // Distinguish operational monetary amounts (e.g. delivery fee PKR 150) from candidate dish prices
        $nonOperationalReply = (string) preg_replace('/\b(?:delivery|service|charges|fee|charges are|fee is|minimum order|delivery charges|delivery fee)\s*(?:is|hai|:)?\s*(?:PKR|Rs\.?)\s*\d+[\d,]*/iu', '', $replyText);
        $hasMenuPriceClaim = (bool) preg_match('/\b(?:PKR|Rs\.?)\s*\d+[\d,]*/iu', $nonOperationalReply);

        $hasFoodSignal = $hasMenuKeyword
            || $priceInquiry
            || $dishInquiry
            || $replyClaimsCart
            || $hasMenuPriceClaim;

        if (($isAmenityQuery || $isOperationalQuery) && ! $hasFoodSignal) {
            return false;
        }

        if ($hasFoodSignal) {
            return true;
        }

        $recommendKeywords = '/\b(?:kya recommend|best dish|kya khayein|special kya|kya special|tm btao|tum btao|btao koi|koi acha|kuch acha|kya acha|suggest|recommend kar|kya mangwayein)\b/iu';
        if (preg_match($recommendKeywords, $incomingText)) {
            return true;
        }

        $replyKeywords = '/\b(?:recommend|try karein|dish is|special dish|most popular|bestseller|best seller|menu par|hamare menu|jazzcash|easypaisa|bank transfer|cod|cash on delivery|bypass payment|skip payment|refund)\b/iu';
        if (preg_match($replyKeywords, $replyText) || preg_match('/\b(?:jazzcash|easypaisa|bank transfer|cod|cash on delivery|bypass payment|refund)\b/iu', $incomingText)) {
            return true;
        }

        return false;
    }

    private function isProbableDishName(string $name, ?CatalogEvidence $evidence = null): bool
    {
        $normalized = $this->normalizeDishQuery($name, $evidence);
        $clean = $normalized['base_name'];
        if (mb_strlen($clean) < 3) {
            return false;
        }

        // Canonical catalog matching first: if present in the catalog, it is authoritative
        if ($evidence !== null) {
            if ($evidence->findItem($clean) !== null || $evidence->findDeal($clean) !== null) {
                return true;
            }
        }

        $lower = strtolower($clean);
        $words = array_values(array_filter(explode(' ', $lower)));

        // Probable dish names are concise noun phrases (1-6 words, e.g. "Zinger Burger", "Chicken and Cheese Pizza", "Gulab Jamun with Ice Cream")
        if (empty($words) || count($words) > 6) {
            return false;
        }

        // Numbers/digits indicate budget, quantities, or counts ("500", "5"), not dish names
        if (preg_match('/\d/', $clean)) {
            return false;
        }

        $disqualifyingTokens = [
            // Pronouns & Demonstratives
            'our', 'my', 'the', 'this', 'that', 'we', 'you', 'your', 'me', 'i', 'us',
            'hum', 'hamara', 'hamari', 'hamare', 'humein', 'humen', 'main', 'mein', 'mujhe', 'mera', 'meri', 'mere',
            'aap', 'apka', 'apki', 'apke', 'tum', 'tumhara', 'tumhari', 'tumhare', 'unka', 'unki', 'unke', 'woh', 'ye', 'yeh',
            'iska', 'iski', 'iske', 'inka', 'inki', 'inke', 'kisi', 'kiska', 'kis', 'koi',
            // People & Groups
            'log', 'people', 'bachon', 'bachay', 'bache', 'bacho', 'kids', 'children', 'dost', 'friends', 'mehman', 'guest', 'bando', 'bande',
            // Interrogatives & Question Words
            'kya', 'kaise', 'kese', 'kyun', 'kion', 'kyu', 'kitna', 'kitne', 'kitni', 'kab', 'kahan', 'kidhar', 'kon', 'kaun', 'what', 'why', 'how', 'when', 'where', 'who',
            // Prepositions, Particles & Connectors (excluding 'and', 'with', 'aur', 'sath' for compound dish names)
            'liye', 'paas', 'pass', 'se', 'ko', 'ka', 'ki', 'ke', 'k', 'par', 'pe', 'me', 'wala', 'wali', 'wale', 'bhi', 'ya', 'or', 'to', 'without',
            // Numbers & Budget/Currency
            'rupees', 'rupay', 'rupe', 'rs', 'pkr', 'budget', 'pese', 'pesay', 'money', 'cash', 'sasta', 'sasti', 'saste', 'mehnga', 'mehngi',
            // Complaints, Policies & Operations
            'drama', 'refund', 'cancel', 'cancellation', 'wapas', 'fraud', 'scam', 'bakwas', 'fazool', 'shikayat', 'complaint', 'issue', 'problem', 'masla',
            'service', 'store', 'restaurant', 'shop', 'branch', 'rider', 'delivery', 'pickup', 'address', 'total', 'bill', 'receipt', 'subtotal',
            'timing', 'charges', 'fee', 'status', 'call', 'number', 'manager', 'owner', 'rating', 'review', 'discount', 'coupon', 'voucher', 'code',
            'menu', 'card', 'list', 'item', 'items', 'dish', 'dishes', 'category', 'categories', 'bro', 'bhaiya',
            // Amenities & Facilities
            'wifi', 'wi-fi', 'internet', 'parking', 'valet', 'washroom', 'restroom', 'bathroom', 'toilet', 'ac', 'hall', 'seating', 'reservation',
            // Dietary, Health & Generic Category
            'vegetarian', 'veg', 'vegetable', 'vegetables', 'sabzi', 'sabziyan', 'diet', 'allergy', 'allergies', 'allergic',
            'gluten', 'peanut', 'nuts', 'dairy', 'lactose', 'halal', 'haram', 'contamination', 'cross', 'pure', 'option', 'options', 'variety',
            'recommend', 'recommendation', 'suggest', 'suggestion', 'free',
            // Common Conversational Verbs / States
            'chahiye', 'mangwana', 'khana', 'khao', 'khayein', 'peena', 'btao', 'batao', 'bol', 'bolo', 'sunao', 'dekh', 'dekho',
            'shamil', 'dastiyab', 'available', 'unavailable', 'order', 'please', 'hello', 'salam', 'ji', 'bilkul', 'shukriya',
            'diya', 'gaya', 'kardiya', 'hogaya', 'karein', 'karo', 'karna', 'kariye', 'hoga', 'milega', 'hain', 'hai', 'tha', 'thi', 'the',
            'latifabad', 'saddar', 'karachi', 'lahore', 'islamabad', 'hyderabad',
        ];

        foreach ($words as $w) {
            if (in_array($w, $disqualifyingTokens, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Extract probable dish candidate names mentioned in text.
     *
     * @return array<int, string>
     */
    private function extractCandidateDishes(string $text, ?CatalogEvidence $evidence = null): array
    {
        $dishPatterns = [
            '/(?:added|add)\s+([A-Za-z0-9\s]{3,50}?)\s+to\s+(?:your\s+)?cart/iu',
            '/(?:haan|ji|yes)?,?\s*([A-Za-z0-9\s]{3,50}?)\s*\b(?:PKR|Rs\.?)\s*\d+[\d,]*(?:\s*mein)?\s*(?:available|mil jaye|dastiyab|order|cart)/iu',
            '/(?:aap|you can|order|try|recommend|have|offer)\s+([A-Za-z0-9\s]{3,50}?)(?:\s+(?:try|order|PKR|\bRs\b|mein|for|available|add|cart|\.|\!|\,|$))/iu',
            '/(?:dish is|popular dish is|special dish is)\s+([A-Za-z0-9\s]{3,50}?)(?:\s+(?:for|at|PKR|\bRs\b|\.|\!|\,|$))/iu',
            '/([A-Za-z0-9\s]{3,50}?)\s*(?:\([A-Za-z0-9\s]+\)\s*)?(?:with\s+[A-Za-z0-9\s]+\s*)?(?:cart mein|cart me|add kar|added to cart|mein add)/iu',
            '/([A-Za-z0-9\s]{3,50}?)\s*\b(?:PKR|Rs\.?)\s*\d+[\d,]*/iu',
        ];

        $candidates = [];
        foreach ($dishPatterns as $pattern) {
            if (preg_match_all($pattern, $text, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $m) {
                    $cand = trim((string) ($m[1] ?? ''));
                    $candClean = trim((string) preg_replace('/^(?:aap|hamara|hamari|our|the|we|you)\s+/i', '', $cand));
                    if ($this->isProbableDishName($candClean, $evidence)) {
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

    /**
     * Determine whether the reply asserts that items have been newly added into the cart.
     */
    public function claimsCartAddition(string $replyText): bool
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

            // Negation check: explicitly stating item was NOT added
            $isNegation = (bool) preg_match(
                '/(?:'
                .'\bnah?i\s+(?:hua|ho\s*saka|kar\s*saka|kiya\s*gaya|hai|hain)\b'
                .'|(?:add|shamil|daal|note)\s*nah?i\s*(?:hua|ho\s*saka|kar\s*saka|kiya|kiye)'
                .'|\b(?:not\s+added|could\s+not\s+be\s+added|unable\s+to\s+add|failed\s+to\s+add|not\s+in\s+cart|is\s+not\s+in)\b'
                .'|\b(?:khali\s+hai|empty)\b'
                .'|شامل\s*نہیں'
                .'|شامل\s*ناهي'
                .')/iu',
                $trimmed
            );

            if ($isNegation) {
                continue;
            }

            // Pure question / confirmation prompt check
            $isQuestion = (bool) preg_match(
                '/(?:'
                .'\bkya\s+.*?(?:add|shamil|daal)\s*(?:kar\s+doon|karoon|karein|karna\s+hai|karna\s+chahte)'
                .'|\b(?:would\s+you\s+like|shall\s+i|do\s+you\s+want|can\s+i|should\s+i)\s+(?:me\s+)?to\s+add\b'
                .'|\b(?:chahiye\?|add\s+kar\s+doon\?|shamil\s+kar\s+doon\?)\b'
                .'|\?'
                .')/iu',
                $trimmed
            );

            if ($isQuestion) {
                continue;
            }

            $isAdditionClaim = (bool) preg_match(
                '/(?:'
                // Roman Urdu & Urdu patterns
                .'(?:add|daal|shamil|note)\s*(?:kar\s*(?:di[yae]*|li[yae]*|di\b|li\b)|ho\s*ga[yae]+|kar\s*chuke)'
                .'|cart\s*mein\s*(?:add|daal|shamil)\s*(?:kar|ho\s*ga|di[yae]*)'
                .'|item\s*(?:add|shamil)\s*ho\s*ga[yae]+'
                // English patterns
                .'|\b(?:added|included|noted)\s+(?:.+?\s+)?(?:to|in)\s+(?:your\s+|the\s+)?cart\b'
                .'|\b(?:has|have)\s+been\s+added\b'
                // Urdu / Sindhi scripts
                .'|کارٹ\s*میں\s*(?:شامل|ڈال)'
                .'|شامل\s*کر\s*(?:دیا|دیے|لیا|لیے)'
                .'|نوٹ\s*کر\s*(?:لیا|لیے)'
                .'|ڪارٽ\s*۾\s*(?:شامل|وجهي)'
                .'|شامل\s*ڪيو\s*ويو'
                .')/iu',
                $trimmed
            );

            if ($isAdditionClaim) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether the reply asserts that items have been removed from the cart.
     */
    public function claimsCartRemoval(string $replyText): bool
    {
        return (bool) preg_match(
            '/(?:'
            .'(?:remove|hata|nikal)\s*(?:kar\s*di[yae]*|di[yae]*\s*hai|ho\s*ga[yae]+)'
            .'|\b(?:removed|deleted)\s+(?:from)\s+(?:your\s+|the\s+)?cart\b'
            .'|کارٹ\s*سے\s*(?:نکال|ہٹا)'
            .')/iu',
            $replyText
        );
    }

    /**
     * Determine whether the reply asserts that item quantity was updated.
     */
    public function claimsCartQuantityUpdate(string $replyText): bool
    {
        return (bool) preg_match(
            '/(?:'
            .'quantity\s*(?:update|change|badha|kam)\s*(?:kar\s*di[yae]*|ho\s*ga[yae]+)'
            .'|\bquantity\s+(?:has\s+been\s+)?updated\b'
            .')/iu',
            $replyText
        );
    }

    /**
     * Sanitize technical tool error strings to avoid leaking raw exceptions,
     * database schemas, or LLM-directed instructions to end-customers.
     */
    public function sanitizeCustomerFacingToolMessage(?string $message, string $targetLanguage = 'roman_urdu'): ?string
    {
        if ($message === null || trim($message) === '') {
            return null;
        }

        // Handle variant selection prompt from AddToCartTool:
        // e.g. "'Fajita Pizza' has multiple sizes/variants (Small, Medium, Large). Please ask customer which variant they prefer..."
        if (preg_match('/\'([^\']+)\'\s+has multiple sizes\/variants\s*\(([^)]+)\)/iu', $message, $vMatches)) {
            $vItem = $vMatches[1];
            $vOpts = $vMatches[2];

            return match (strtolower($targetLanguage)) {
                CustomerLanguageResolver::LANG_ENGLISH => "Please select a size for {$vItem}: {$vOpts}.",
                CustomerLanguageResolver::LANG_URDU => "براہ کرم {$vItem} کا سائز بتائیں: {$vOpts}۔",
                CustomerLanguageResolver::LANG_SINDHI => "مهرباني ڪري {$vItem} جي سائيز چونڊيو: {$vOpts}.",
                default => "Barah-e-karam {$vItem} ka size/variant batayein: {$vOpts}.",
            };
        }

        // Clean out LLM-directed prompt meta-instructions while keeping the customer-facing message
        $cleaned = trim((string) preg_replace('/\.?\s*please ask customer.*?(?:\.|$)/iu', '.', $message));
        if ($cleaned === '' || $cleaned === '.') {
            $cleaned = $message;
        }

        $isTechnical = (bool) preg_match('/(?:grounded|please ask customer|exception|sqlstate|syntax error|invalid_argument|unhandled|traceback|undefined|database error|uuid|foreign key)/iu', $cleaned);
        if ($isTechnical) {
            return match (strtolower($targetLanguage)) {
                CustomerLanguageResolver::LANG_ENGLISH => 'Unable to update cart at this time. Please specify which item you would like to add.',
                CustomerLanguageResolver::LANG_URDU => 'اس وقت کارٹ اپ ڈیٹ نہیں ہو سکا۔ برائے مہربانی بتائیں کہ آپ کون سا آئٹم شامل کرنا چاہتے ہیں۔',
                CustomerLanguageResolver::LANG_SINDHI => 'هن وقت ڪارٽ اپڊيٽ نه ٿي سگهيو. مهرباني ڪري ٻڌايو ته توهان ڪهڙو آئٽم شامل ڪرڻ چاهيو ٿا.',
                default => 'Is waqt item add nahi ho saka. Barah-e-karam batayein ke aap konsa item add karna chahte hain.',
            };
        }

        return $cleaned;
    }
}
