<?php

namespace App\Services;

use Throwable;

class SensitiveDataRedactor
{
    /**
     * Redact secrets, API keys, tokens, and credentials from a string.
     */
    public static function redact(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }

        $redacted = $text;

        // 1. Redact URL query parameters and signed URL tokens (e.g. ?key=..., &Signature=..., &X-Amz-Signature=...)
        $paramPattern = '/([?&])(key|api_key|apikey|token|access_token|auth|authorization|secret|client_secret|password|Signature|X-Amz-Signature|X-Goog-Signature|sig)=([^&\s"\'\\<>]+)/i';
        $redacted = preg_replace($paramPattern, '$1$2=[REDACTED]', $redacted);

        // 2. Redact Authorization header & Bearer tokens (e.g. Authorization: Bearer abc..., Bearer abc...)
        $redacted = preg_replace('/(\bBearer\s+)[A-Za-z0-9_\-\.\:\=\+\/]+/i', '$1[REDACTED]', $redacted);
        $redacted = preg_replace('/(\b(?:Authorization|x-goog-api-key):\s*(?!Bearer\s+))[A-Za-z0-9_\-\.\:\=\+\/]+/i', '$1[REDACTED]', $redacted);

        // 3. Redact Database connection URLs (e.g. postgres://user:password@host:5432/db, mysql://root:pass@...)
        $dbUrlPattern = '/((?:postgres|postgresql|mysql|sqlite|redis):\/\/)[^\s@:]+(?::[^\s@]*)?@/i';
        $redacted = preg_replace($dbUrlPattern, '$1[REDACTED_CREDS]@', $redacted);

        // 4. Redact JSON / config key/value credentials (e.g. "api_key": "...", "aws_secret_access_key": "...")
        $jsonKeyPattern = '/("?(?:api_key|apikey|access_token|token|secret|client_secret|password|aws_secret_access_key|aws_access_key_id|private_key)"?\s*[:=]\s*["\'])([^"\'\s,;}]+)(["\'])/i';
        $redacted = preg_replace($jsonKeyPattern, '$1[REDACTED]$3', $redacted);

        // 5. Redact Google API key pattern (AIzaSy...)
        $googleKeyPattern = '/\bAIza[0-9A-Za-z-_]{35}\b/';
        $redacted = preg_replace($googleKeyPattern, '[REDACTED]', $redacted);

        // 6. Redact phone numbers (e.g. +923001234567, 03001234567)
        $phonePattern = '/(?:\+92|0092|92|0)?3[0-9]{2}[0-9]{7}/';
        $redacted = preg_replace($phonePattern, '[REDACTED_PHONE]', $redacted);

        return $redacted;
    }

    /**
     * Text that is safe to write to a log: secrets, phone numbers and e-mail addresses are masked. Use it for any message that
     * came from another system or from an exception, because those can repeat what a customer typed.
     */
    public static function forLog(?string $text): string
    {
        $text = self::maskPhonesIn(self::redact($text));

        return preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '[email]', $text) ?? $text;
    }

    /**
     * What to log about a reply from Meta instead of the whole body: the error numbers, the trace id Meta asks for in support
     * cases, a masked error message, and only the NAMES of the other fields (a body can carry phone numbers, tokens and
     * signed download links).
     *
     * @return array<string, mixed>
     */
    public static function metaBody(mixed $body): array
    {
        if (! is_array($body)) {
            return [];
        }
        $error = is_array($body['error'] ?? null) ? $body['error'] : [];

        return array_filter([
            'error_code' => $error['code'] ?? null,
            'error_subcode' => $error['error_subcode'] ?? null,
            'error_type' => $error['type'] ?? null,
            'fbtrace_id' => $error['fbtrace_id'] ?? null,
            'error_message' => isset($error['message']) ? self::forLog((string) $error['message']) : null,
            'fields' => array_keys($body),
        ], fn ($value) => $value !== null);
    }

    /**
     * Keep just enough of a phone number or WhatsApp id to tell conversations apart in a log (first 4 and last
     * 2 digits): 923001234567@s.whatsapp.net -> 9230******67@s.whatsapp.net.
     */
    public static function maskPhone(?string $value): string
    {
        if ($value === null || trim($value) === '') {
            return '';
        }

        if (str_contains($value, '*')) {
            return $value; // already masked
        }

        $suffix = '';
        if (str_contains($value, '@')) {
            [$value, $domain] = explode('@', $value, 2);
            $suffix = '@'.$domain;
        }
        $digits = preg_replace('/\D/', '', $value) ?? '';
        if (strlen($digits) < 7) {
            return '[phone]'.$suffix;
        }

        return substr($digits, 0, 4).str_repeat('*', strlen($digits) - 6).substr($digits, -2).$suffix;
    }

    /**
     * Mask Pakistani-style phone numbers (+923001234567, 923001234567, 03001234567) and ids ending in @domain inside free
     * text. Other long numbers, such as timestamps, are left alone.
     */
    public static function maskPhonesIn(string $text): string
    {
        return preg_replace_callback('/\+\d{10,15}(?!\d)|(?<![\d+])(?:92\d{10}|0\d{10})(?!\d)|(?<!\d)\d{10,15}(?=@)/', fn ($m) => self::maskPhone($m[0]), $text) ?? $text;
    }

    /**
     * Redact message and trace of an exception into a safe string.
     */
    public static function redactException(Throwable $e): string
    {
        return self::redact($e->getMessage());
    }

    /**
     * Recursively redact all strings in an array/map.
     */
    public static function redactArray(array $data): array
    {
        $sanitized = [];
        foreach ($data as $key => $value) {
            if (is_string($value)) {
                $sanitized[$key] = self::redact($value);
            } elseif (is_array($value)) {
                $sanitized[$key] = self::redactArray($value);
            } else {
                $sanitized[$key] = $value;
            }
        }

        return $sanitized;
    }
}
