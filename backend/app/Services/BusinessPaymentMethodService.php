<?php

namespace App\Services;

use App\Domain\Restaurant\Services\PaymentMethodResolver;
use App\Domain\Restaurant\Services\RestaurantOrderStateMachine;
use App\Models\Business;
use App\Models\RestaurantOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class BusinessPaymentMethodService
{
    /** Manual digital payments: a receipt is always needed before staff can verify them. */
    public const RECEIPT_METHODS = ['jazzcash', 'easypaisa', 'bank_transfer'];

    /**
     * Digital codes stored on older orders (as verifyPayment() and the order state machine
     * recognise them). They classify existing orders only; new orders accept canonical codes.
     */
    public const HISTORICAL_RECEIPT_METHODS = ['online', 'bank', 'manual_online'];

    /** Cash codes, current and historical. Anything else is never assumed to be cash. */
    public const CASH_METHODS = ['cod', 'cash'];

    // Where an order's receipt stands right now (the method rule says whether one is ever needed).
    public const RECEIPT_NOT_APPLICABLE = 'not_applicable';

    public const RECEIPT_REQUIRED = 'required';

    public const RECEIPT_RESUBMIT = 'resubmit';

    public const RECEIPT_SUBMITTED = 'submitted';

    public const RECEIPT_VERIFIED = 'verified';

    public const RECEIPT_ORDER_CLOSED = 'order_closed';

    public const RECEIPT_UNRESOLVED = 'unresolved';

    /**
     * The one payment-receipt rule for every channel, from the payment method only.
     * No business setting or client input can change it (the old payment_settings.receipt_required is ignored).
     */
    public static function requiresReceipt(?string $code): bool
    {
        $code = strtolower(trim((string) $code));

        return in_array($code, self::RECEIPT_METHODS, true) || in_array($code, self::HISTORICAL_RECEIPT_METHODS, true);
    }

    /** Every stored method code that takes a receipt, for queries over existing orders. */
    public static function receiptMethods(): array
    {
        return [...self::RECEIPT_METHODS, ...self::HISTORICAL_RECEIPT_METHODS];
    }

    /** Limits an order query to receipt methods, matching stored codes as requiresReceipt() does (any case, outer spaces). */
    public static function whereReceiptMethod(Builder $query): Builder
    {
        return $query->whereIn(DB::raw('LOWER(TRIM(payment_method))'), self::receiptMethods());
    }

    public static function isCash(?string $code): bool
    {
        return in_array(strtolower(trim((string) $code)), self::CASH_METHODS, true);
    }

    /**
     * Whether a receipt is outstanding for this order, from its actual payment and lifecycle state.
     * Only RECEIPT_REQUIRED and RECEIPT_RESUBMIT ask the customer for evidence.
     */
    public static function receiptState(RestaurantOrder $order): string
    {
        if (! self::requiresReceipt($order->payment_method)) {
            return self::RECEIPT_NOT_APPLICABLE;
        }

        return match (true) {
            $order->payment_status === 'paid' => self::RECEIPT_VERIFIED,
            ! RestaurantOrderStateMachine::isActive((string) $order->status) => self::RECEIPT_ORDER_CLOSED,
            $order->payment_status === 'verification_pending' => self::RECEIPT_SUBMITTED,
            $order->payment_status === 'awaiting_receipt' => self::RECEIPT_REQUIRED,
            // Placed before receipts were mandatory. Even with a file already on it, only verification_pending
            // can be verified, so the customer (re)sends the receipt through intake, which moves it there.
            $order->payment_status === 'pending' => self::RECEIPT_REQUIRED,
            $order->payment_status === 'rejected' => self::RECEIPT_RESUBMIT,
            default => self::RECEIPT_UNRESOLVED,
        };
    }

    public static function receiptOutstanding(string $state): bool
    {
        return in_array($state, [self::RECEIPT_REQUIRED, self::RECEIPT_RESUBMIT], true);
    }

    /** Whether the business is a restaurant that offers home delivery (on unless the owner switched it off). */
    public static function supportsDelivery(Business $business): bool
    {
        // Home delivery is a restaurant thing: a salon, clinic or shop is not given cash on delivery by this rule.
        $type = $business->type instanceof \BackedEnum ? $business->type->value : (string) $business->type;
        if ($type !== 'restaurant') {
            return false;
        }

        $metadata = $business->metadata ?? [];

        return array_key_exists('delivery_enabled', $metadata) ? (bool) $metadata['delivery_enabled'] : true;
    }

    /**
     * Cash on delivery is always available while the restaurant offers home delivery, whatever the stored switch says:
     * a delivery customer must always have a way to pay.
     */
    public static function codIsOn(Business $business): bool
    {
        $paymentSettings = ($business->metadata ?? [])['payment_settings'] ?? null;

        return (is_array($paymentSettings) && ! empty($paymentSettings['cod_enabled'])) || self::supportsDelivery($business);
    }

    /**
     * The owner's switch for taking digital payments (JazzCash, EasyPaisa, bank transfer) on the web storefront.
     * Absent means on: whatever the owner enabled shows on the web. It never affects WhatsApp or the bot.
     */
    public static function webOnlinePaymentsEnabled(Business $business): bool
    {
        $paymentSettings = ($business->metadata ?? [])['payment_settings'] ?? null;
        if (! is_array($paymentSettings) || ! array_key_exists('web_online_payments_enabled', $paymentSettings)) {
            return true;
        }

        return filter_var($paymentSettings['web_online_payments_enabled'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
    }

    /**
     * The payment methods the web storefront may offer: everything resolve() returns while the owner's web switch is on,
     * only cash on delivery (still under the codIsOn rule) while it is off. Instructions are kept only when a receipt
     * method is actually offered. WhatsApp and the bot keep using resolve() unchanged.
     */
    public function resolveForWeb(Business $business): array
    {
        $resolved = $this->resolve($business);
        if (! self::webOnlinePaymentsEnabled($business)) {
            $resolved['methods'] = array_values(array_filter($resolved['methods'], fn (array $m) => empty($m['requires_receipt'])));
            $resolved['status'] = empty($resolved['methods']) ? 'not_configured' : 'configured';
            if ($resolved['default_payment_method'] !== null && ! in_array($resolved['default_payment_method'], array_column($resolved['methods'], 'code'), true)) {
                $resolved['default_payment_method'] = null;
            }
        }
        if (! collect($resolved['methods'])->contains(fn (array $m) => ! empty($m['requires_receipt']))) {
            $resolved['instructions'] = null;
        }

        return $resolved;
    }

    /**
     * What a customer needs to pay one receipt-method order, or null when nothing is owed any more
     * (cash, already verified, order closed) or the method is no longer offered by the restaurant.
     */
    public function paymentInstructionsForOrder(RestaurantOrder $order): ?array
    {
        if (! self::requiresReceipt($order->payment_method)
            || ! in_array($order->payment_status, ['awaiting_receipt', 'verification_pending', 'rejected', 'pending'], true)
            || ! RestaurantOrderStateMachine::isActive((string) $order->status)) {
            return null;
        }
        $business = $order->business;
        if ($business === null) {
            return null;
        }
        $method = collect($this->getEnabledMethods($business))->firstWhere('code', strtolower(trim((string) $order->payment_method)));
        if ($method === null) {
            return null;
        }

        $result = [
            'methodName' => $method['name'],
            'accountTitle' => $method['account_title'] ?? null,
            'accountNumber' => $method['account_number'] ?? null,
        ];
        if (! empty($method['bank_name'])) {
            $result['bankName'] = $method['bank_name'];
        }
        if (! empty($method['iban'])) {
            $result['iban'] = $method['iban'];
        }
        $instructions = trim((string) ((($business->metadata ?? [])['payment_settings'] ?? [])['instructions'] ?? ''));
        if ($instructions !== '') {
            $result['instructions'] = $instructions;
        }

        return $result;
    }

    /**
     * Resolve all enabled payment methods and instructions for a business.
     */
    public function resolve(Business $business): array
    {
        $metadata = $business->metadata ?? [];
        $paymentSettings = $metadata['payment_settings'] ?? null;
        $methods = $this->getEnabledMethods($business);
        $instructions = is_array($paymentSettings) ? ($paymentSettings['instructions'] ?? null) : null;
        $configuredDefault = is_array($paymentSettings) ? ($paymentSettings['default_payment_method'] ?? null) : null;

        // Ensure default method is actually among enabled methods
        $defaultMethod = null;
        if ($configuredDefault) {
            foreach ($methods as $m) {
                if ($m['code'] === $configuredDefault) {
                    $defaultMethod = $configuredDefault;
                    break;
                }
            }
        }

        return [
            'status' => empty($methods) ? 'not_configured' : 'configured',
            'methods' => $methods,
            'default_payment_method' => $defaultMethod,
            'instructions' => $instructions,
        ];
    }

    /**
     * Get all enabled and validly configured payment methods for a business.
     * Guaranteed NEVER to fabricate COD when payment_settings is absent or unconfigured.
     */
    public function getEnabledMethods(Business $business): array
    {
        $metadata = $business->metadata ?? [];
        $paymentSettings = $metadata['payment_settings'] ?? null;
        $enabled = [];

        if (self::codIsOn($business)) {
            $enabled[] = [
                'code' => 'cod',
                'name' => 'Cash on Delivery (COD)',
                'details' => 'Pay cash upon delivery.',
                'requires_receipt' => self::requiresReceipt('cod'),
            ];
        }

        if (is_array($paymentSettings)) {
            if (!empty($paymentSettings['jazzcash']['enabled'])) {
                $title = trim((string) ($paymentSettings['jazzcash']['account_title'] ?? ''));
                $number = trim((string) ($paymentSettings['jazzcash']['account_number'] ?? ''));
                if (!empty($title) || !empty($number)) {
                    $detailsParts = [];
                    if (!empty($title)) {
                        $detailsParts[] = "Account Title: {$title}";
                    }
                    if (!empty($number)) {
                        $detailsParts[] = "Account Number: {$number}";
                    }
                    $enabled[] = [
                        'code' => 'jazzcash',
                        'name' => 'JazzCash',
                        'details' => implode(', ', $detailsParts),
                        'account_title' => $title ?: null,
                        'account_number' => $number ?: null,
                        'requires_receipt' => self::requiresReceipt('jazzcash'),
                    ];
                }
            }

            if (!empty($paymentSettings['easypaisa']['enabled'])) {
                $title = trim((string) ($paymentSettings['easypaisa']['account_title'] ?? ''));
                $number = trim((string) ($paymentSettings['easypaisa']['account_number'] ?? ''));
                if (!empty($title) || !empty($number)) {
                    $detailsParts = [];
                    if (!empty($title)) {
                        $detailsParts[] = "Account Title: {$title}";
                    }
                    if (!empty($number)) {
                        $detailsParts[] = "Account Number: {$number}";
                    }
                    $enabled[] = [
                        'code' => 'easypaisa',
                        'name' => 'EasyPaisa',
                        'details' => implode(', ', $detailsParts),
                        'account_title' => $title ?: null,
                        'account_number' => $number ?: null,
                        'requires_receipt' => self::requiresReceipt('easypaisa'),
                    ];
                }
            }

            if (!empty($paymentSettings['bank_transfer']['enabled'])) {
                $bank = trim((string) ($paymentSettings['bank_transfer']['bank_name'] ?? ''));
                $title = trim((string) ($paymentSettings['bank_transfer']['account_title'] ?? ''));
                $number = trim((string) ($paymentSettings['bank_transfer']['account_number'] ?? ''));
                $iban = trim((string) ($paymentSettings['bank_transfer']['iban'] ?? ''));
                if (!empty($bank) && (!empty($number) || !empty($iban))) {
                    $detailsParts = [];
                    if (!empty($bank)) {
                        $detailsParts[] = "Bank: {$bank}";
                    }
                    if (!empty($title)) {
                        $detailsParts[] = "Account Title: {$title}";
                    }
                    if (!empty($number)) {
                        $detailsParts[] = "Account Number: {$number}";
                    }
                    if (!empty($iban)) {
                        $detailsParts[] = "IBAN: {$iban}";
                    }
                    $enabled[] = [
                        'code' => 'bank_transfer',
                        'name' => 'Bank Transfer',
                        'details' => implode(', ', $detailsParts),
                        'bank_name' => $bank,
                        'account_title' => $title ?: null,
                        'account_number' => $number ?: null,
                        'iban' => $iban ?: null,
                        'requires_receipt' => self::requiresReceipt('bank_transfer'),
                    ];
                }
            }
        }

        return $enabled;
    }

    /**
     * Validate and resolve payment method for an order.
     * Throws InvalidArgumentException with standard error codes if invalid, disabled, or unconfigured.
     */
    public function validateForOrder(Business $business, ?string $rawMethod): array
    {
        $enabledMethods = $this->getEnabledMethods($business);

        if (empty($enabledMethods)) {
            throw new InvalidArgumentException("NO_PAYMENT_METHODS_CONFIGURED: This business has no payment methods configured.");
        }

        // If no method supplied, attempt to resolve explicitly configured default payment method
        if ($rawMethod === null || trim($rawMethod) === '') {
            $metadata = $business->metadata ?? [];
            $settings = $metadata['payment_settings'] ?? [];
            $defaultCode = $settings['default_payment_method'] ?? null;

            if ($defaultCode) {
                foreach ($enabledMethods as $m) {
                    if ($m['code'] === $defaultCode) {
                        return [
                            'method' => $defaultCode,
                            'details' => $m,
                            'requires_receipt' => self::requiresReceipt($defaultCode),
                        ];
                    }
                }
            }

            throw new InvalidArgumentException("PAYMENT_METHOD_REQUIRED: No payment method was specified and no default payment method is configured.");
        }

        $resolvedCode = PaymentMethodResolver::resolve($rawMethod);
        if (!$resolvedCode) {
            throw new InvalidArgumentException("INVALID_PAYMENT_METHOD: The requested payment method '{$rawMethod}' is not recognized.");
        }

        $matched = null;
        foreach ($enabledMethods as $m) {
            if ($m['code'] === $resolvedCode) {
                $matched = $m;
                break;
            }
        }

        if (!$matched) {
            $metadata = $business->metadata ?? [];
            $settings = $metadata['payment_settings'] ?? [];
            if ($resolvedCode !== 'cod' && empty($settings[$resolvedCode]['enabled'])) {
                throw new InvalidArgumentException("PAYMENT_METHOD_DISABLED: Payment method '{$resolvedCode}' is currently disabled for this business.");
            }

            if ($resolvedCode === 'cod' && empty($settings['cod_enabled'])) {
                throw new InvalidArgumentException("PAYMENT_METHOD_DISABLED: Cash on Delivery (COD) is disabled for this business.");
            }

            throw new InvalidArgumentException("PAYMENT_CONFIGURATION_INCOMPLETE: Payment method '{$resolvedCode}' has incomplete account details.");
        }

        return [
            'method' => $resolvedCode,
            'details' => $matched,
            'requires_receipt' => self::requiresReceipt($resolvedCode),
        ];
    }
}

