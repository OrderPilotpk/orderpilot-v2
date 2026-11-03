<?php

namespace App\Domain\Agent;

use App\Domain\AI\Services\CustomerLanguageResolver;
use App\Models\Conversation;
use App\Models\Message;

/**
 * The language the assistant replies in, decided once per customer message and used
 * both in the model's instructions and in every reply the system writes itself.
 *
 * Detection is the canonical CustomerLanguageResolver. On top of it the conversation
 * keeps its language: an explicit request ("reply in English") or Urdu script switches
 * at once, a message clearly written in another language (a few words or more)
 * switches, and short or neutral messages ("ok", "2", "JazzCash", a receipt image)
 * keep the language already in use. The result is always one of the business's
 * enabled languages.
 *
 * When the very first messages say nothing about the language ("salam", "hi", an address and a dish
 * name) the language is a PROVISIONAL guess (Roman Urdu for a Pakistani restaurant, if enabled). The first
 * message that does carry evidence replaces a provisional language at once, even when it is short
 * ("show menu" gets English straight away), so a wrong first guess costs one reply, not three words of waiting.
 */
class ConversationLanguage
{
    public const METADATA_KEY = 'agent_reply_language';

    private const MIN_WORDS_TO_SWITCH = 3;

    private const DESCRIPTIONS = [
        CustomerLanguageResolver::LANG_ENGLISH => 'English',
        CustomerLanguageResolver::LANG_ROMAN_URDU => 'Roman Urdu (Urdu written in English letters, the way customers type it on WhatsApp; not English and not Urdu script)',
        CustomerLanguageResolver::LANG_URDU => 'Urdu, in Urdu script',
        CustomerLanguageResolver::LANG_SINDHI => 'Sindhi',
    ];

    private const LABELS = [
        CustomerLanguageResolver::LANG_ENGLISH => 'English',
        CustomerLanguageResolver::LANG_ROMAN_URDU => 'Roman Urdu',
        CustomerLanguageResolver::LANG_URDU => 'Urdu',
        CustomerLanguageResolver::LANG_SINDHI => 'Sindhi',
    ];

    public function __construct(private readonly CustomerLanguageResolver $resolver) {}

    /** Decides (once per inbound message) and records the reply language for this turn. */
    public function forTurn(Conversation $conversation, Message $inbound): string
    {
        $stored = ($conversation->metadata ?? [])[self::METADATA_KEY] ?? null;
        if (is_array($stored) && ($stored['message_id'] ?? null) === (string) $inbound->id && is_string($stored['language'] ?? null)) {
            return $stored['language'];
        }

        $allowed = $conversation->business?->metadata['ai_languages'] ?? null;
        $previous = is_array($stored) && is_string($stored['language'] ?? null) ? $stored['language'] : null;
        $wasProvisional = is_array($stored) && ! empty($stored['provisional']);
        $text = $this->textOf($inbound);
        $language = $this->decide($text, $allowed, $previous, $wasProvisional);
        // Still a guess while nothing said which language the customer uses.
        $provisional = ($previous === null || $wasProvisional) && ! $this->resolver->hasLanguageEvidence($text);

        $conversation->forceFill(['metadata' => array_merge($conversation->metadata ?? [], [
            self::METADATA_KEY => ['language' => $language, 'message_id' => (string) $inbound->id, 'provisional' => $provisional],
        ])])->save();

        return $language;
    }

    public function decide(string $text, ?array $allowed, ?string $previous, bool $previousWasProvisional = false): string
    {
        $enabled = CustomerLanguageResolver::normalizeConfig($allowed);
        $previous = $previous !== null && ! empty($enabled[$previous]) ? $previous : null;
        $text = trim($text);

        if ($text === '') {
            return $previous ?? $this->resolver->resolve('', $allowed);
        }

        $requested = $this->resolver->requestedResponseLanguage($text);
        if ($requested !== null && ! empty($enabled[$requested])) {
            return $requested;
        }

        $detected = $this->resolver->resolve($text, $allowed, $previous);
        if ($previous === null || $detected === $previous) {
            return $detected;
        }

        // The earlier language was only a guess: the first real evidence replaces it, however short.
        if ($previousWasProvisional && $this->resolver->hasLanguageEvidence($text)) {
            return $detected;
        }

        $isArabicScript = preg_match('/\p{Arabic}/u', $text) === 1;
        $words = count(preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: []);

        return $isArabicScript || $words >= self::MIN_WORDS_TO_SWITCH ? $detected : $previous;
    }

    /** The reply language recorded for this conversation by the last turn, or null before the first turn. */
    public static function storedFor(Conversation $conversation): ?string
    {
        $stored = ($conversation->metadata ?? [])[self::METADATA_KEY] ?? null;
        $language = is_array($stored) ? ($stored['language'] ?? null) : $stored;

        return is_string($language) && $language !== '' ? $language : null;
    }

    public static function describe(string $language): string
    {
        return self::DESCRIPTIONS[$language] ?? 'English';
    }

    /** @return array<int, string> Display names of the business's enabled languages. */
    public static function enabledLabels(?array $allowed): array
    {
        $enabled = CustomerLanguageResolver::normalizeConfig($allowed);

        return array_values(array_filter(self::LABELS, fn ($label, $key) => ! empty($enabled[$key]), ARRAY_FILTER_USE_BOTH));
    }

    /** Placeholders for voice notes and media carry no language; only typed text does. */
    private function textOf(Message $inbound): string
    {
        return in_array(strtolower((string) $inbound->message_type), ['text', ''], true) ? (string) $inbound->content : '';
    }
}
