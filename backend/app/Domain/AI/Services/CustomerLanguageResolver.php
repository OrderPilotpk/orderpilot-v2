<?php

namespace App\Domain\AI\Services;

class CustomerLanguageResolver
{
    public const LANG_ENGLISH = 'english';
    public const LANG_ROMAN_URDU = 'roman_urdu';
    public const LANG_URDU = 'urdu';
    public const LANG_SINDHI = 'sindhi';

    /**
     * Resolve the target response language strictly from the current incoming customer message.
     */
    public function resolve(string $incomingText, ?array $allowedLanguages = null): string
    {
        $text = trim($incomingText);
        if ($text === '') {
            return self::LANG_ENGLISH;
        }

        // 1. Script-based detection for Arabic/Perso-Arabic script (Urdu vs Sindhi)
        if (preg_match('/[\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{08A0}-\x{08FF}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}]/u', $text)) {
            return $this->resolveArabicScriptLanguage($text);
        }

        // 2. Latin script detection (English vs Roman Urdu)
        return $this->resolveLatinScriptLanguage($text);
    }

    private function resolveArabicScriptLanguage(string $text): string
    {
        $sindhiScore = 0;
        $urduScore = 0;

        // Distinct Sindhi character codes & unique letter forms
        // ڪ (U+06AA), ڇ (U+0686), ڙ (U+0695), ڳ (U+06AF), ڄ (U+067F), ڻ (U+06BA), ٺ (U+067B), ڌ (U+0685), ھ (U+06BE)
        if (preg_match('/[\x{06AA}\x{0686}\x{0695}\x{06AF}\x{067F}\x{067B}\x{0685}\x{06BE}]/u', $text)) {
            $sindhiScore += 4;
        }

        // Distinct Sindhi vocabulary tokens
        $sindhiTokens = [
            'آهيو', 'ڪندا', 'توهان', 'توهانجي', 'ڇا', 'جي', 'کي', 'آهي', 'ٿو', 'ٿا', '۾', 'ڪري', 'هئن', 'ڊليوري', 'چارجز', 'ڪيترا', 'اسان'
        ];

        foreach ($sindhiTokens as $token) {
            if (mb_strpos($text, $token) !== false) {
                $sindhiScore += 3;
            }
        }

        // Distinct Urdu character codes & unique letter forms
        // ے (U+06D2), ں (U+06BA), ٹ (U+0679), ڈ (U+0686), ڑ (U+0691)
        if (preg_match('/[\x{06D2}\x{0679}\x{0691}]/u', $text)) {
            $urduScore += 3;
        }

        // Distinct Urdu vocabulary tokens
        $urduTokens = [
            'کرتے', 'کرتا', 'کرتی', 'ہیں', 'ہے', 'کا', 'کی', 'کے', 'کو', 'میں', 'سے', 'پر', 'کیا', 'تھا', 'تھے', 'گی', 'گا', 'گے', 'ہم', 'آپ', 'ہمیں', 'نہیں', 'ڈیلیوری'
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
        $clean = mb_strtolower($text, 'UTF-8');

        // English phrases (high confidence)
        $englishPhrases = [
            'do you', 'deliver to', 'delivery fee', 'what is', 'how much', 'can i', 'where are',
            'what time', 'is there', 'are you', 'thank you', 'good morning', 'good evening',
            'according to', 'your restaurant', 'which items', 'tell me', 'how to', 'place an order',
            'my order', 'is available', 'do u'
        ];

        // Roman Urdu phrases (high confidence)
        $romanUrduPhrases = [
            'kya aap', 'kya ap', 'delivery karte', 'delivery karti', 'delivery karta', 'kitni hai',
            'kitna hai', 'pay kar', 'pay kr', 'kab band', 'kab khula', 'batao', 'bataen', 'batain',
            'kaise ho', 'kaisa hai', 'miley ga', 'milega', 'milay ga', 'kya u', 'ap log', 'aap log',
            'menu dikhao', 'menu dikhayein', 'menu dikhain', 'menu bhejo', 'menu bhejain', 'menu dikha',
            'share krdo', 'share kardo', 'send krdo', 'send kardo', 'bhej do', 'bhej dio'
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

        // Distinct English lexical words
        $englishWords = [
            'what', 'where', 'when', 'which', 'how', 'who', 'why', 'deliver', 'delivery', 'fee',
            'time', 'open', 'close', 'menu', 'price', 'item', 'items', 'order', 'cash', 'card',
            'payment', 'accept', 'accepted', 'available', 'discount', 'restaurant', 'information',
            'address', 'location', 'phone', 'contact', 'thanks', 'please', 'hello', 'hi', 'yes', 'cancel'
        ];

        // Distinct Roman Urdu lexical words
        $romanUrduWords = [
            'kya', 'aap', 'ap', 'hum', 'ham', 'hmaray', 'mein', 'mai', 'main', 'sy', 'se',
            'per', 'par', 'bhi', 'bhe', 'ho', 'hai', 'hain', 'hen', 'nhi', 'nahi', 'nahin',
            'kar', 'kr', 'karo', 'karna', 'karten', 'karte', 'karti', 'karta', 'sakta', 'sakte',
            'sakti', 'hian', 'kitni', 'kitna', 'kitne', 'kab', 'kaha', 'kahan', 'kaun', 'konsi',
            'konsa', 'wala', 'wali', 'wale', 'batao', 'bataen', 'batain', 'de', 'do', 'dena',
            'chahiye', 'chahye', 'ji', 'haa', 'haan', 'dikhao', 'dikhayein', 'dikhain', 'dikhado',
            'bhejo', 'bhejain', 'bhejdo', 'bhejen', 'dikha', 'krdo', 'kardo', 'bhej'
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

        if ($romanUrduScore > $englishScore) {
            return self::LANG_ROMAN_URDU;
        }

        if ($englishScore > $romanUrduScore) {
            return self::LANG_ENGLISH;
        }

        // Ambiguous fallback: if any Roman Urdu words exist and no English phrases, treat as Roman Urdu
        if ($romanUrduScore > 0) {
            return self::LANG_ROMAN_URDU;
        }

        return self::LANG_ENGLISH;
    }
}
