<?php

namespace App\Domain\AI\Services;

class AiResponseSanitizer
{
    /**
     * Strip internal model reasoning tags (<thinking>, <analysis>, <thought>, <reasoning>, <chain_of_thought>)
     * and their enclosed content from customer-visible text.
     */
    public static function sanitize(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        // 1. Remove closed reasoning tags and their contents (case-insensitive, dotall)
        $patternClosed = '#<(thinking|analysis|thought|reasoning|chain_of_thought)\b[^>]*>.*?</\1>#is';
        $sanitized = preg_replace($patternClosed, '', $text);

        if ($sanitized === null) {
            return null;
        }

        // 2. Remove unclosed trailing reasoning tags if any (e.g. <thinking> reasoning without closing tag)
        $patternUnclosed = '#<(thinking|analysis|thought|reasoning|chain_of_thought)\b[^>]*>.*$#is';
        $sanitized = preg_replace($patternUnclosed, '', $sanitized);

        if ($sanitized === null) {
            return null;
        }

        // 3. Remove stray orphan closing tags or text leading up to a stray closing tag
        $patternStrayLeading = '#^.*?</(thinking|analysis|thought|reasoning|chain_of_thought)>#is';
        $sanitized = preg_replace($patternStrayLeading, '', $sanitized);

        if ($sanitized === null) {
            return null;
        }

        $patternStrayAny = '#</(thinking|analysis|thought|reasoning|chain_of_thought)>#is';
        $sanitized = preg_replace($patternStrayAny, '', $sanitized);

        if ($sanitized === null) {
            return null;
        }

        // 4. Strip image Base64 data URIs, markdown/html embedded base64 images, and raw Base64 blobs
        $sanitized = preg_replace('#!\[.*?\]\(data:image\/[^\)]+\)#i', '', $sanitized);
        $sanitized = preg_replace('#<img[^>]+src=["\']data:image\/[^"\']+["\'][^>]*>#i', '', $sanitized);
        $sanitized = preg_replace('#data:image\/[a-zA-Z0-9.+-]+;base64,[A-Za-z0-9+\/]+={0,2}#i', '', $sanitized);
        $sanitized = preg_replace('#\b[A-Za-z0-9+\/]{60,}={0,2}\b#', '', $sanitized);

        if ($sanitized === null) {
            return null;
        }

        // 5. Clean up excessive blank lines and whitespace around removed blocks
        $sanitized = preg_replace("/\n{3,}/", "\n\n", $sanitized);
        $trimmed = trim($sanitized);

        return $trimmed !== '' ? $trimmed : null;
    }
}
