<?php

namespace App\Services;

use App\Domain\Restaurant\Services\PaymentMethodResolver;
use App\Models\Business;
use InvalidArgumentException;

class BusinessPaymentMethodService
{
    /** Manual digital payments: a receipt is always needed before staff can verify them. */
    public const RECEIPT_METHODS = ['jazzcash', 'easypaisa', 'bank_transfer'];

    /**
     * The one payment-receipt rule for every channel, from the canonical method code only.
     * No business setting or client input can change it (the old payment_settings.receipt_required is ignored).
     */
    public static function requiresReceipt(?string $code): bool
    {
        return in_array($code, self::RECEIPT_METHODS, true);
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

        if (is_array($paymentSettings)) {
            if (!empty($paymentSettings['cod_enabled'])) {
                $enabled[] = [
                    'code' => 'cod',
                    'name' => 'Cash on Delivery (COD)',
                    'details' => 'Pay cash upon delivery.',
                    'requires_receipt' => self::requiresReceipt('cod'),
                ];
            }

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

