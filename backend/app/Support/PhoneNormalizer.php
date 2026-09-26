<?php

namespace App\Support;

class PhoneNormalizer
{
    /**
     * Normalize a Pakistani phone number to canonical E.164 format (+923XXXXXXXXX).
     * Returns null if the phone number is invalid or cannot be normalized.
     */
    public static function normalize(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }

        $trimmed = trim($phone);
        if ($trimmed === '') {
            return null;
        }

        // Allow test numbers starting with TEST-
        if (str_starts_with($trimmed, 'TEST-') || str_starts_with($trimmed, 'table-')) {
            return $trimmed;
        }

        // Remove all non-digits except a leading plus
        $hasLeadingPlus = str_starts_with($trimmed, '+');
        $digits = preg_replace('/\D/', '', $trimmed);

        if ($digits === '' || strlen($digits) < 9) {
            return null;
        }

        // Case 1: Starts with 9203 (e.g. +92 0300... or 920300...)
        if (str_starts_with($digits, '9203') && strlen($digits) === 13) {
            $digits = '92' . substr($digits, 3);
        }

        // Case 2: Starts with 923 (e.g. 923001234567 or +923001234567) -> length 12
        if (str_starts_with($digits, '923') && strlen($digits) === 12) {
            return '+' . $digits;
        }

        // Case 3: Starts with 03 (e.g. 03001234567) -> length 11
        if (str_starts_with($digits, '03') && strlen($digits) === 11) {
            return '+92' . substr($digits, 1);
        }

        // Case 4: Starts with 3 (e.g. 3001234567) -> length 10
        if (str_starts_with($digits, '3') && strlen($digits) === 10) {
            return '+92' . $digits;
        }

        // Fallback for already valid 12-digit 92... without 3 (e.g. landline or other PK code)
        if (str_starts_with($digits, '92') && strlen($digits) >= 11 && strlen($digits) <= 12) {
            return '+' . $digits;
        }

        return null;
    }

    /**
     * Normalize to plain digits only (for WhatsApp JID target: 923XXXXXXXXX).
     */
    public static function toDigits(?string $phone): ?string
    {
        $normalized = self::normalize($phone);
        if (!$normalized) {
            return null;
        }

        if (str_starts_with($normalized, 'TEST-') || str_starts_with($normalized, 'table-')) {
            return $normalized;
        }

        return ltrim($normalized, '+');
    }
}
