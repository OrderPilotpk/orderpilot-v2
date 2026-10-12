<?php

namespace App\Domain\AI\Services;

class AiResponseQualityGuard
{
    private readonly CustomerLanguageResolver $languageResolver;

    public function __construct(?CustomerLanguageResolver $languageResolver = null)
    {
        $this->languageResolver = $languageResolver ?? new CustomerLanguageResolver();
    }

    /**
     * Remove deterministic leading repetition of the customer's incoming message.
     *
     * @return array{clean_text: string, echo_removed: bool, is_empty: bool}
     */
    public function removeQuestionEcho(string $response, string $incomingMessage): array
    {
        $trimRes = trim($response);
        $trimQuery = trim($incomingMessage);

        if ($trimRes === '' || $trimQuery === '') {
            return [
                'clean_text' => $trimRes,
                'echo_removed' => false,
                'is_empty' => $trimRes === '',
            ];
        }

        // Normalize query: remove surrounding quotes and trailing punctuation
        $cleanQuery = $this->normalizeForComparison($trimQuery);
        if ($cleanQuery === '') {
            return [
                'clean_text' => $trimRes,
                'echo_removed' => false,
                'is_empty' => false,
            ];
        }

        // 1. Exact leading full-match check
        $normRes = $this->normalizeForComparison($trimRes);
        if ($normRes === $cleanQuery) {
            return [
                'clean_text' => '',
                'echo_removed' => true,
                'is_empty' => true,
            ];
        }

        // 2. Prefix echo check: candidate starts with full query
        // Only strip prefix echo for queries with at least 2 words and >= 8 chars to avoid false stripping on single-word greetings ("Hello", "Hi", "Menu")
        $wordCount = count(preg_split('/\s+/u', $trimQuery, -1, PREG_SPLIT_NO_EMPTY));
        $rawQueryLen = mb_strlen($trimQuery, 'UTF-8');

        if ($wordCount >= 2 && $rawQueryLen >= 8) {
            $responsePrefix = mb_substr($trimRes, 0, $rawQueryLen + 15, 'UTF-8');
            $normPrefix = $this->normalizeForComparison($responsePrefix);

            if (str_starts_with($normPrefix, $cleanQuery)) {
                // Find boundary after the echoed question in the original response
                // Strip leading characters up to matching prefix length
                $remaining = mb_substr($trimRes, $rawQueryLen, null, 'UTF-8');

                // Strip leading quotes, punctuation, newlines, dashes, colons
                $cleaned = preg_replace('/^[\s"\'“”«»?!\.۔؟:\-]+/u', '', $remaining);
                $cleaned = trim((string) $cleaned);

                if ($cleaned !== '') {
                    return [
                        'clean_text' => $cleaned,
                        'echo_removed' => true,
                        'is_empty' => false,
                    ];
                }

                return [
                    'clean_text' => '',
                    'echo_removed' => true,
                    'is_empty' => true,
                ];
            }
        }

        return [
            'clean_text' => $trimRes,
            'echo_removed' => false,
            'is_empty' => false,
        ];
    }

    /**
     * Validate whether text reasonably matches target language expectations.
     */
    public function validateLanguage(string $text, string $targetLanguage): bool
    {
        $clean = trim($text);
        if ($clean === '') {
            return false;
        }

        $target = strtolower($targetLanguage);

        if ($target === CustomerLanguageResolver::LANG_ENGLISH) {
            // Must not contain strong Roman Urdu markers (using regex word boundaries to avoid false substring matches like Shanghai)
            $romanUrduPatterns = [
                '/\bji bilkul\b/ui',
                '/\bkarte hain\b/ui',
                '/\bkarti hain\b/ui',
                '/\bkarta hoon\b/ui',
                '/\bkarten hain\b/ui',
                '/\bkya aap\b/ui',
                '/\bkya ap\b/ui',
                '/\baapko\b/ui',
                '/\bapko\b/ui',
                '/\bshukriya\b/ui',
                '/\bmeherbani\b/ui',
                '/\bkar liya\b/ui',
                '/\bnote kar\b/ui',
                '/\bkar di\b/ui',
                '/\bkar diya\b/ui',
                '/\bhata diya\b/ui',
                '/\bho gaya\b/ui',
                '/\bhai\b/ui',
                '/\bhain\b/ui',
            ];

            foreach ($romanUrduPatterns as $pattern) {
                if (preg_match($pattern, $clean)) {
                    return false;
                }
            }

            // Must use Latin script and not Arabic script
            $hasLatin = (bool) preg_match('/[a-zA-Z]/u', $clean);
            $hasArabic = (bool) preg_match('/[\x{0600}-\x{06FF}]/u', $clean);

            return $hasLatin && ! $hasArabic;
        }

        if ($target === CustomerLanguageResolver::LANG_ROMAN_URDU) {
            $hasLatin = (bool) preg_match('/[a-zA-Z]/u', $clean);
            $hasArabic = (bool) preg_match('/[\x{0600}-\x{06FF}]/u', $clean);

            if (! $hasLatin || $hasArabic) {
                return false;
            }

            // Check if candidate is pure English sentence without any Roman Urdu markers
            $words = preg_split('/\s+/u', mb_strtolower($clean, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY);
            if (count($words) >= 4) {
                $pureEnglishPhrases = [
                    'please visit', 'our office', 'your appointment', 'has been scheduled',
                    'thank you for contacting', 'our team', 'scheduled for', 'business hours',
                    'open from', 'every day', 'booking is confirmed', 'complete menu list',
                    'available today for order', 'here is our', 'with this request'
                ];
                $lowerClean = mb_strtolower($clean, 'UTF-8');
                foreach ($pureEnglishPhrases as $p) {
                    if (str_contains($lowerClean, $p)) {
                        return false;
                    }
                }
            }

            return true;
        }

        if ($target === CustomerLanguageResolver::LANG_URDU || $target === CustomerLanguageResolver::LANG_SINDHI) {
            $hasArabic = (bool) preg_match('/[\x{0600}-\x{06FF}]/u', $clean);

            return $hasArabic;
        }

        return true;
    }

    private function normalizeForComparison(string $text): string
    {
        $lower = mb_strtolower($text, 'UTF-8');
        // Remove quotes, trailing punctuation, and whitespace
        $clean = preg_replace('/[\s"\'“”«»?!\.۔؟:\-]+/u', '', $lower);

        return (string) $clean;
    }
}
