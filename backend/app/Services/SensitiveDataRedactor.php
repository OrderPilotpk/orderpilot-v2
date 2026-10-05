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
