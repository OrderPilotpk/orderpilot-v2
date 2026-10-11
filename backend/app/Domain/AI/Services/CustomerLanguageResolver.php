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
    public function resolve(string $incomingText, ?array $allowedLanguages = null, ?string $contextLanguage = null): string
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
                $detected = $this->resolveLatinScriptLanguage($text, $contextLanguage);
            }
        } elseif (! empty($contextLanguage) && ! empty($normalizedAllowed[$contextLanguage])) {
            return $contextLanguage;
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

    public function normalizeAllowedLanguages(array $allowed): array
    {
        return self::normalizeConfig($allowed);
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
            'اسان', 'اپائنٽمينٽ', 'سروسز', 'رابطو', 'موجود', 'ٽائيم', 'ٽائيمنگ', 'مستقبل', 'ڊليوري',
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
            'تھا', 'تھے', 'گی', 'گا', 'گے', 'ہم', 'آپ', 'ہمیں', 'نہیں', 'اپائنٹمنٹ', 'سروسز', 'فراہم', 'معلومات',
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

    private function resolveLatinScriptLanguage(string $text, ?string $contextLanguage = null): string
    {
        $clean = mb_strtolower(trim($text), 'UTF-8');
        $words = preg_split('/[\s,?.!\-]+/u', $clean, -1, PREG_SPLIT_NO_EMPTY);

        if (empty($words)) {
            return (! empty($contextLanguage) && in_array($contextLanguage, [self::LANG_ENGLISH, self::LANG_ROMAN_URDU], true))
                ? $contextLanguage
                : self::LANG_ENGLISH;
        }

        // Structural grammatical markers for Roman Urdu vs English
        $romanUrduMarkers = [
            'kya', 'kia', 'aap', 'ap', 'hum', 'ham', 'mein', 'main', 'mai', 'sy', 'se',
            'per', 'par', 'bhi', 'bhe', 'ho', 'hai', 'hain', 'hen', 'nhi', 'nahi', 'nahin',
            'kar', 'kr', 'karo', 'karna', 'karte', 'karti', 'karta', 'sakta', 'sakte',
            'sakti', 'kitni', 'kitna', 'kitne', 'kab', 'kaha', 'kahan', 'kaun', 'konsi',
            'konsa', 'wala', 'wali', 'wale', 'batao', 'bataen', 'batain', 'de', 'do', 'da',
            'chahiye', 'chahye', 'ji', 'jee', 'ha', 'haa', 'han', 'hnn', 'dikhao', 'dikhayein', 'dikhain', 'bhejo', 'bhejain',
            'dedo', 'dedou', 'bhejdo', 'dikhado', 'krdo', 'kardo', 'shukriya', 'madad',
            'bhai', 'yaar', 'boss', 'sir', 'sahab', 'sahib', 'janab', 'achi', 'achhi',
            'behtareen', 'mashhoor', 'boti', 'karahi', 'biryani', 'qeema', 'khana', 'peena',
            'roti', 'naan', 'raita', 'salan', 'peshkash',
        ];

        $englishMarkers = [
            'what', 'where', 'when', 'which', 'how', 'who', 'why', 'is', 'are', 'am', 'was',
            'were', 'the', 'this', 'that', 'these', 'those', 'do', 'does', 'did', 'have',
            'has', 'had', 'can', 'could', 'would', 'should', 'please', 'thank', 'thanks',
            'your', 'our', 'they', 'them', 'their', 'from', 'with', 'about', 'you', 'we', 'us',
        ];

        $ruCount = 0;
        $engCount = 0;

        foreach ($words as $w) {
            if (in_array($w, $romanUrduMarkers, true)) {
                $ruCount++;
            }
            if (in_array($w, $englishMarkers, true)) {
                $engCount++;
            }
        }

        if ($ruCount > $engCount) {
            return self::LANG_ROMAN_URDU;
        }

        if ($engCount > $ruCount) {
            return self::LANG_ENGLISH;
        }

        if ($ruCount > 0) {
            return self::LANG_ROMAN_URDU;
        }

        // Neutral / short text without explicit language markers: preserve context language if available
        if (! empty($contextLanguage) && in_array($contextLanguage, [self::LANG_ROMAN_URDU, self::LANG_ENGLISH], true)) {
            return $contextLanguage;
        }

        return self::LANG_ENGLISH;
    }
}
