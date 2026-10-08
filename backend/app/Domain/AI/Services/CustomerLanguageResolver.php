<?php

namespace App\Domain\AI\Services;

class CustomerLanguageResolver
{
    public const LANG_ENGLISH = 'english';
    public const LANG_ROMAN_URDU = 'roman_urdu';
    public const LANG_URDU = 'urdu';
    public const LANG_SINDHI = 'sindhi';

    /**
     * Resolve the target response language strictly from the current incoming customer message,
     * filtered through business-allowed language configurations if provided.
     */
    public function resolve(string $incomingText, ?array $allowedLanguages = null): string
    {
        $text = trim($incomingText);
        $detected = self::LANG_ENGLISH;

        // An explicit request controls output language, not the language of the request itself.
        // Respect the business allowlist: a disabled language is never silently enabled.
        $requested = $this->requestedResponseLanguage($text);
        $normalizedAllowed = self::normalizeConfig($allowedLanguages);
        if ($requested !== null && ! empty($normalizedAllowed[$requested])) {
            return $requested;
        }

        if ($text !== '') {
            if (preg_match('/[\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{08A0}-\x{08FF}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}]/u', $text)) {
                $detected = $this->resolveArabicScriptLanguage($text);
            } else {
                $detected = $this->resolveLatinScriptLanguage($text);
            }
        }

        if (! empty($normalizedAllowed[$detected])) {
            return $detected;
        }

        // Fallback to the first enabled language according to canonical policy
        foreach ([self::LANG_ENGLISH, self::LANG_ROMAN_URDU, self::LANG_URDU, self::LANG_SINDHI] as $fallback) {
            if (! empty($normalizedAllowed[$fallback])) {
                return $fallback;
            }
        }

        return $detected;
    }

    /**
     * Canonical single-source language configuration normalization policy.
     */
    public static function normalizeConfig(?array $allowed): array
    {
        if (empty($allowed)) {
            return [
                self::LANG_ENGLISH => true,
                self::LANG_URDU => false,
                self::LANG_ROMAN_URDU => true,
                self::LANG_SINDHI => true,
            ];
        }

        $map = [];
        $hasExplicitSindhi = false;

        foreach ($allowed as $key => $val) {
            if (is_string($key)) {
                $lowerKey = strtolower($key);
                $normKey = match ($lowerKey) {
                    'romanurdu', 'roman_urdu' => self::LANG_ROMAN_URDU,
                    'english' => self::LANG_ENGLISH,
                    'urdu' => self::LANG_URDU,
                    'sindhi' => self::LANG_SINDHI,
                    default => $lowerKey,
                };
                if ($lowerKey === 'sindhi') {
                    $hasExplicitSindhi = true;
                }
                $map[$normKey] = filter_var($val, FILTER_VALIDATE_BOOLEAN);
            } elseif (is_string($val)) {
                $lowerVal = strtolower($val);
                $normKey = match ($lowerVal) {
                    'romanurdu', 'roman_urdu' => self::LANG_ROMAN_URDU,
                    'english' => self::LANG_ENGLISH,
                    'urdu' => self::LANG_URDU,
                    'sindhi' => self::LANG_SINDHI,
                    default => $lowerVal,
                };
                if ($lowerVal === 'sindhi') {
                    $hasExplicitSindhi = true;
                }
                $map[$normKey] = true;
            }
        }

        if (! array_key_exists(self::LANG_ENGLISH, $map)) {
            $map[self::LANG_ENGLISH] = true;
        }
        if (! array_key_exists(self::LANG_URDU, $map)) {
            $map[self::LANG_URDU] = false;
        }
        if (! array_key_exists(self::LANG_ROMAN_URDU, $map)) {
            $map[self::LANG_ROMAN_URDU] = true;
        }
        if (! $hasExplicitSindhi && ! array_key_exists(self::LANG_SINDHI, $map)) {
            $map[self::LANG_SINDHI] = true;
        }

        // Defensive recovery: If all supported languages evaluate to false, recover to platform default
        $hasOneEnabled = false;
        foreach ([self::LANG_ENGLISH, self::LANG_ROMAN_URDU, self::LANG_URDU, self::LANG_SINDHI] as $langKey) {
            if (! empty($map[$langKey])) {
                $hasOneEnabled = true;
                break;
            }
        }

        if (! $hasOneEnabled) {
            $map[self::LANG_ENGLISH] = true;
            $map[self::LANG_URDU] = false;
            $map[self::LANG_ROMAN_URDU] = true;
            $map[self::LANG_SINDHI] = true;
        }

        return $map;
    }

    /**
     * Detect deliberate customer requests to switch the response language.
     * A request in English (e.g. "reply me in Urdu") is not an English preference.
     */
    public function requestedResponseLanguage(string $text): ?string
    {
        $clean = mb_strtolower(trim($text), 'UTF-8');
        if (! preg_match('/\\b(?:reply|respond|answer|speak|talk|write|message|bolo|batao|jawab|baat)\\b.{0,45}\\b(?:in|mein|me|main|mai)\\s+(roman[ _-]?urdu|urdu|sindhi|english)\\b/iu', $clean, $matches)) {
            return null;
        }

        return match (preg_replace('/[ _-]/', '', $matches[1])) {
            'romanurdu' => self::LANG_ROMAN_URDU,
            'urdu' => self::LANG_URDU,
            'sindhi' => self::LANG_SINDHI,
            'english' => self::LANG_ENGLISH,
            default => null,
        };
    }

    /**
     * Identify high-confidence natural menu requests even with informal spelling.
     */
    public function isHighConfidenceMenuRequest(string $incomingText): bool
    {
        $clean = mb_strtolower(trim($incomingText), 'UTF-8');
        if ($clean === '') {
            return false;
        }

        $patterns = [
            '/\b(?:apna\s+)?menu\s*(?:dedo|dedou|da|bhejo|dikhao|dikhayein|dikhain|share\s*karo|share\s*krdo|chahiye|chahye|de\s*do|bhej\s*do|dikha\s*do|bhejen)?\b/ui',
            '/\b(?:bhejo|dikhao|share\s*karo|chahiye)\s+menu\b/ui',
            '/\b(?:where\s+is\s+the\s+menu|show\s+me\s+your\s+menu|show\s+menu|send\s+menu|share\s+menu|get\s+menu|view\s+menu|what\s+is\s+on\s+the\s+menu)\b/ui',
            '/\b(?:مینو|مينو)\b/u',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $clean)) {
                return true;
            }
        }

        return false;
    }

    public function normalizeAllowedLanguages(array $allowed): array
    {
        return self::normalizeConfig($allowed);
    }

    public function getLatinScores(string $text): array
    {
        $clean = mb_strtolower(trim($text), 'UTF-8');

        // Domain-neutral English phrases (high confidence across restaurant, salon, clinic, agency, ecommerce)
        $englishPhrases = [
            'do you', 'deliver to', 'delivery fee', 'what is', 'how much', 'can i', 'where are',
            'what time', 'is there', 'are you', 'thank you', 'good morning', 'good evening',
            'according to', 'your restaurant', 'which items', 'tell me', 'how to', 'place an order',
            'my order', 'is available', 'do u', 'book an appointment', 'can i book', 'what services',
            'can i speak', 'are you open', 'schedule a', 'is this service', 'how much is',
            'appointment tomorrow', 'consultation', 'open today', 'our office', 'your appointment',
            'has been', 'scheduled', 'contacting our', 'business hours', 'open from', 'can help',
            'help you', 'booking is', 'is confirmed', 'confirmed for', 'for tomorrow', 'every day',
            'our team', 'this request', 'with this'
        ];

        // Domain-neutral Roman Urdu phrases (high confidence)
        $romanUrduPhrases = [
            'kya aap', 'kya ap', 'delivery karte', 'delivery karti', 'delivery karta', 'kitni hai',
            'kitna hai', 'pay kar', 'pay kr', 'kab band', 'kab khula', 'batao', 'btao', 'bataen', 'batain',
            'kaise ho', 'kaisa hai', 'miley ga', 'milega', 'milay ga', 'kya u', 'ap log', 'aap log',
            'menu dedo', 'menu de do', 'menu da', 'apna menu', 'menu dedou', 'menu dikhao', 'menu dikhayein', 'menu dikhain', 'menu bhejo', 'menu bhejain', 'menu dikha',
            'menu share', 'menu chahiye', 'menu chahye', 'menu bhejdo', 'menu dikhado',
            'share krdo', 'share kardo', 'send krdo', 'send kardo', 'bhej do', 'bhej dio',
            'appointment mil', 'services dete', 'baat ho', 'open hain', 'schedule ho', 'mil sakti hai',
            'kya kal', 'aap kon', 'kisi se', 'aaj aap', 'rabta kar', 'fees kitni', 'aa sakte', 'madad kar'
        ];

        $englishScore = 0;
        $romanUrduScore = 0;

        foreach ($englishPhrases as $phrase) {
            if (str_contains($clean, $phrase)) {
                $englishScore += 4;
            }
        }

        foreach ($romanUrduPhrases as $phrase) {
            if (str_contains($clean, $phrase)) {
                $romanUrduScore += 4;
            }
        }

        // Domain-neutral English lexical and grammatical words
        $englishWords = [
            'what', 'where', 'when', 'which', 'how', 'who', 'why', 'deliver', 'delivery', 'fee',
            'time', 'open', 'close', 'menu', 'price', 'item', 'items', 'order', 'cash', 'card',
            'payment', 'accept', 'accepted', 'available', 'discount', 'restaurant', 'information',
            'address', 'location', 'phone', 'contact', 'thanks', 'please', 'hello', 'hi', 'yes', 'cancel',
            'appointment', 'book', 'booking', 'service', 'services', 'consultation', 'schedule', 'doctor',
            'clinic', 'salon', 'agency', 'treatment', 'pricing', 'speak', 'manager', 'opening', 'closing',
            'office', 'morning', 'visit', 'scheduled', 'contacting', 'team', 'would', 'could', 'should',
            'our', 'we', 'us', 'you', 'your', 'they', 'them', 'their', 'this', 'that', 'am', 'is', 'are',
            'was', 'were', 'be', 'been', 'being', 'have', 'has', 'had', 'do', 'does', 'did', 'can',
            'from', 'to', 'for', 'with', 'every', 'day', 'daily', 'business', 'hours', 'help', 'request',
            'confirmed', 'confirm', 'today', 'tomorrow', 'welcome'
        ];

        // Domain-neutral Roman Urdu lexical words (grammatical/context markers strictly separated from loanwords)
        $romanUrduWords = [
            'kya', 'kia', 'bhai', 'hwa', 'hua', 'huwa', 'dedo', 'dedou', 'da', 'btao', 'mera', 'meri', 'mujhe', 'mjy', 'tum', 'tm', 'theek', 'acha', 'aap', 'ap', 'hum', 'ham', 'hmaray', 'mein', 'mai', 'main', 'sy', 'se',
            'per', 'par', 'bhi', 'bhe', 'ho', 'hai', 'hain', 'hen', 'nhi', 'nahi', 'nahin',
            'kar', 'kr', 'karo', 'karna', 'karten', 'karte', 'karti', 'karta', 'sakta', 'sakte',
            'sakti', 'hian', 'kitni', 'kitna', 'kitne', 'kab', 'kaha', 'kahan', 'kaun', 'konsi',
            'konsa', 'wala', 'wali', 'wale', 'batao', 'bataen', 'batain', 'de', 'do', 'dena',
            'chahiye', 'chahye', 'ji', 'haa', 'haan', 'dikhao', 'dikhayein', 'dikhain', 'dikhado',
            'bhejo', 'bhejain', 'bhejdo', 'bhejen', 'dikha', 'krdo', 'kardo', 'bhej',
            'daktar', 'ilaj', 'rabta', 'baat', 'waqt', 'khula', 'band', 'baje', 'shaam', 'subah', 'madad'
        ];

        $words = preg_split('/[\s,?.!\-]+/u', $clean);
        foreach ($words as $w) {
            if (empty($w)) {
                continue;
            }
            if (in_array($w, $englishWords, true)) {
                $englishScore += 1;
            }
            if (in_array($w, $romanUrduWords, true)) {
                $romanUrduScore += 1;
            }
        }

        return [
            'english' => $englishScore,
            'roman_urdu' => $romanUrduScore,
        ];
    }

    private function resolveArabicScriptLanguage(string $text): string
    {
        $sindhiScore = 0;
        $urduScore = 0;

        // Distinct Sindhi character codes & unique letter forms (excluding shared Urdu letters like چ, گ, ھ)
        if (preg_match('/[\x{06AA}\x{067F}\x{067B}\x{067C}\x{067D}\x{067A}\x{0683}\x{0684}\x{0687}\x{068D}\x{068F}\x{0690}\x{0699}\x{06A6}\x{06B1}\x{06B3}\x{06BB}]/u', $text)) {
            $sindhiScore += 4;
        }

        // Domain-neutral Sindhi vocabulary & service tokens
        $sindhiTokens = [
            'آهيو', 'ڪندا', 'توهان', 'توهانجي', 'ڇا', 'جي', 'کي', 'آهي', 'ٿو', 'ٿا', '۾', 'ڪري', 'هئن',
            'اسان', 'اپائنٽمينٽ', 'سروسز', 'رابطو', 'موجود', 'ٽائيم', 'ٽائيمنگ', 'مستقبل', 'ڊليوري'
        ];

        foreach ($sindhiTokens as $token) {
            if (mb_strpos($text, $token) !== false) {
                $sindhiScore += 3;
            }
        }

        // Distinct Urdu character codes & unique letter forms
        if (preg_match('/[\x{06D2}\x{0679}\x{0691}]/u', $text)) {
            $urduScore += 3;
        }

        // Domain-neutral Urdu vocabulary & service tokens
        $urduTokens = [
            'کرتے', 'کرتا', 'کرتی', 'ہیں', 'ہے', 'کا', 'کی', 'کے', 'کو', 'میں', 'سے', 'پر', 'کیا',
            'تھا', 'تھے', 'گی', 'گا', 'گے', 'ہم', 'آپ', 'ہمیں', 'نہیں', 'اپائنٹمنٹ', 'سروسز', 'فراہم', 'معلومات'
        ];

        foreach ($urduTokens as $token) {
            if (mb_strpos($text, $token) !== false) {
                $urduScore += 2;
            }
        }

        if ($sindhiScore > $urduScore) {
            return self::LANG_SINDHI;
        }

        return self::LANG_URDU;
    }

    private function resolveLatinScriptLanguage(string $text): string
    {
        $scores = $this->getLatinScores($text);
        $englishScore = $scores['english'];
        $romanUrduScore = $scores['roman_urdu'];

        if ($romanUrduScore > $englishScore) {
            return self::LANG_ROMAN_URDU;
        }

        if ($englishScore > $romanUrduScore) {
            return self::LANG_ENGLISH;
        }

        if ($romanUrduScore > 0) {
            return self::LANG_ROMAN_URDU;
        }

        return self::LANG_ENGLISH;
    }
}
