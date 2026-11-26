<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A phone number a person can type: digits, an optional leading +, and spaces, dashes or brackets between them.
 * It must hold 7 to 20 digits and no letters. This is intentionally wider than PhoneNormalizer (which only knows
 * Pakistani mobile numbers) because a business may list a landline or a foreign number.
 */
class PhoneNumberLike implements ValidationRule
{
    public const MIN_DIGITS = 7;

    public const MAX_DIGITS = 20;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }
        $text = is_string($value) ? trim($value) : '';
        $digits = preg_replace('/\D/', '', $text) ?? '';
        $shapeOk = preg_match('/^\+?[0-9 ()\-]+$/', $text) === 1;

        if (! $shapeOk || strlen($digits) < self::MIN_DIGITS || strlen($digits) > self::MAX_DIGITS) {
            $fail('Enter a valid phone number, for example +92 300 1234567. Use digits only (spaces, dashes and brackets are fine).');
        }
    }
}
