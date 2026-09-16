<?php

namespace App\Domain\Restaurant\Services;

class PaymentMethodResolver
{
    /**
     * Canonical supported payment methods.
     */
    public const SUPPORTED_METHODS = [
        'cod',
        'jazzcash',
        'easypaisa',
        'bank_transfer',
    ];

    /**
     * Resolve incoming text/alias to canonical payment method, or null if no clear match.
     */
    public static function resolve(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        $trimmed = strtolower(trim($text));
        if ($trimmed === '') {
            return null;
        }

        // Exact match against canonical constants
        if (in_array($trimmed, self::SUPPORTED_METHODS, true)) {
            return $trimmed;
        }

        // Clean punctuation
        $normalized = preg_replace('/[^\p{L}\p{N}\s_]/u', ' ', $trimmed);
        $normalized = trim(preg_replace('/\s+/', ' ', $normalized));

        if (empty($normalized)) {
            return null;
        }

        // EasyPaisa aliases: easypaisa, easy paisa, easypesa, easy pesa, easypaysa, easy paysa
        if (preg_match('/\b(easy\s*p(ai|ay|e|ey|ee)?sa|easyp(ai|ay|e|ey|ee)?sa)\b/i', $normalized)) {
            return 'easypaisa';
        }

        // JazzCash aliases: jazzcash, jazz cash, jazcash, jaz cash
        if (preg_match('/\b(jazz\s*cash|jaz\s*cash|jazzcash)\b/i', $normalized)) {
            return 'jazzcash';
        }

        // Bank Transfer aliases: bank transfer, online transfer, bank account, bank
        if (preg_match('/\b(bank\s*transfer|bank\s*account|online\s*transfer|bank)\b/i', $normalized)) {
            return 'bank_transfer';
        }

        // Cash on Delivery aliases: cash on delivery, cash on delevery, cod, cash
        if (preg_match('/\b(cash\s*on\s*delivery|cash\s*on\s*delevery|cod|cash)\b/i', $normalized)) {
            return 'cod';
        }

        return null;
    }

    /**
     * Check if a string is a valid canonical payment method.
     */
    public static function isValid(string $method): bool
    {
        return in_array(strtolower($method), self::SUPPORTED_METHODS, true);
    }
}
