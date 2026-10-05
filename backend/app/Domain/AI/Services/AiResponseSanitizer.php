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

        // 4. Clean up excessive blank lines and whitespace around removed blocks
        $sanitized = preg_replace("/\n{3,}/", "\n\n", $sanitized);
        $trimmed = trim($sanitized);

        return $trimmed !== '' ? $trimmed : null;
    }
}
