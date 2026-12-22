<?php

namespace App\Domain\Restaurant\MenuImageImport;

/**
 * Reads the enrichment answer as it streams: JSON Lines, one object per item of the batch, naming the item by its number ("i").
 *
 * The answer is untrusted data (item names come from a photo that may carry text written to steer the model). Every field is checked on
 * its own against fixed values, lengths and counts; a bad field is dropped and the rest of the line kept; a line without a known item
 * number is dropped whole. The result is only a suggestion the owner reviews and edits before anything is saved.
 */
final class MenuItemDetailsParser
{
    /** The values the menu item form offers ("Details for the assistant"). */
    public const SPICE_LEVELS = ['none', 'mild', 'medium', 'hot'];

    /** The form also offers "halal" and "other": the AI may never claim halal, and "other" says nothing. */
    public const DIETARY_TYPES = ['vegetarian', 'non_vegetarian', 'vegan'];

    public const MAX_DESCRIPTION = 220;

    public const MAX_ALIASES = 6;

    public const MAX_INGREDIENTS = 8;

    private const MAX_LINE_BYTES = 3000;

    private const MAX_TERM = 40;

    private const MAX_SERVING = 40;

    private string $buffer = '';

    private bool $discarding = false;

    /** @var array<int, array<string, mixed>> details by the item's number in the batch */
    private array $details = [];

    private int $invalid = 0;

    /** @var array<string, int> why lines were dropped (counts only, for the log) */
    private array $reasons = [];

    /**
     * @param  array<int, array{name: string, description?: string}>  $batch  the batch's items by their number (1..n)
     * @param  list<string>  $otherNames  every item name of the import (lower-case), which no alias may take
     */
    public function __construct(private readonly array $batch, private readonly array $otherNames = []) {}

    /** Feeds the next chunk; returns the numbers of the items whose details it completed. @return list<int> */
    public function feed(string $chunk): array
    {
        $this->buffer .= $chunk;
        $done = [];
        while (($pos = strpos($this->buffer, "\n")) !== false) {
            $line = substr($this->buffer, 0, $pos);
            $this->buffer = (string) substr($this->buffer, $pos + 1);
            if ($this->discarding) {
                $this->discarding = false;

                continue;
            }
            if (($n = $this->line($line)) !== null) {
                $done[] = $n;
            }
        }
        if (strlen($this->buffer) > self::MAX_LINE_BYTES) {
            $this->buffer = '';
            if (! $this->discarding) {
                $this->drop('too_long');
            }
            $this->discarding = true;
        }

        return $done;
    }

    /** @return list<int> */
    public function finish(): array
    {
        $rest = $this->buffer;
        $this->buffer = '';
        if ($this->discarding) {
            $this->discarding = false;

            return [];
        }
        $n = $this->line($rest);

        return $n === null ? [] : [$n];
    }

    /** @return array<int, array<string, mixed>> */
    public function details(): array
    {
        return $this->details;
    }

    public function invalidCount(): int
    {
        return $this->invalid;
    }

    /** @return array<string, int> */
    public function dropReasons(): array
    {
        return $this->reasons;
    }

    private function drop(string $reason): void
    {
        $this->invalid++;
        $this->reasons[$reason] = ($this->reasons[$reason] ?? 0) + 1;
    }

    private function line(string $line): ?int
    {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '```')) {
            return null;
        }
        $raw = json_decode($line, true, 4);
        $n = is_array($raw) && ! array_is_list($raw) ? ($raw['i'] ?? null) : null;
        if (is_string($n) && ctype_digit($n)) {
            $n = (int) $n;
        }
        if (! is_array($raw)) {
            $this->drop('not_json');

            return null;
        }
        if (! is_int($n) || ! isset($this->batch[$n])) {
            $this->drop('unknown_item');

            return null;
        }
        if (isset($this->details[$n])) {
            $this->drop('repeated_item');

            return null;
        }
        $details = self::validate($raw, $this->batch[$n], $this->otherNames);
        if ($details === null) {
            $this->drop('no_usable_field');

            return null;
        }
        $this->details[$n] = $details;

        return $n;
    }

    /**
     * One decoded line to the stored details, or null when no field survives.
     *
     * @param  array<string, mixed>  $raw
     * @param  array{name: string, description?: string}  $item
     * @param  list<string>  $otherNames
     * @return array{description: string, aliases: list<string>, ingredients: list<string>, spice_level: ?string, dietary_type: ?string, serving_size: ?string, prep_time_minutes: ?int, add_ons: list<string>}|null
     */
    public static function validate(array $raw, array $item, array $otherNames = []): ?array
    {
        $self = mb_strtolower(trim($item['name']));

        // A description only when the menu had none, and only a plain one.
        $description = '';
        if (trim((string) ($item['description'] ?? '')) === '') {
            $d = self::text($raw['d'] ?? null) ?? '';
            // Too long is shortened at a sentence or word end, never dropped: a dropped description left the assistant with nothing to say.
            $d = self::shorten($d, self::MAX_DESCRIPTION);
            if ($d !== '' && ! self::looksLikeMarkup($d) && ! self::makesClaims($d)) {
                $description = $d;
            }
        }

        $others = array_flip(array_filter($otherNames, fn (string $name) => $name !== $self));
        $aliases = self::terms($raw['a'] ?? null, self::MAX_ALIASES, self::MAX_TERM,
            fn (string $lower) => $lower !== $self && ! isset($others[$lower]));
        $ingredients = self::terms($raw['g'] ?? null, self::MAX_INGREDIENTS, self::MAX_TERM, fn () => true);
        // No add-on suggestions: the AI named sides (naan, raita) the menu does not have. Add-ons are linked by the owner.
        $addOns = [];

        $spice = is_string($raw['s'] ?? null) && in_array(strtolower(trim($raw['s'])), self::SPICE_LEVELS, true) ? strtolower(trim($raw['s'])) : null;
        $diet = is_string($raw['t'] ?? null) ? str_replace(['-', ' '], '_', strtolower(trim($raw['t']))) : null;
        $diet = in_array($diet, self::DIETARY_TYPES, true) ? $diet : null;

        $serving = self::serving($raw['v'] ?? null);

        $minutes = $raw['m'] ?? null;
        if (is_float($minutes) && floor($minutes) === $minutes) {
            $minutes = (int) $minutes;
        }
        $minutes = is_int($minutes) && $minutes >= 5 && $minutes <= 90 ? $minutes : null;

        if ($description === '' && $aliases === [] && $ingredients === [] && $addOns === [] && $spice === null && $diet === null && $serving === null && $minutes === null) {
            return null;
        }

        return [
            'description' => $description,
            'aliases' => $aliases,
            'ingredients' => $ingredients,
            'spice_level' => $spice,
            'dietary_type' => $diet,
            'serving_size' => $serving,
            'prep_time_minutes' => $minutes,
            'add_ons' => $addOns,
        ];
    }

    /**
     * A list of short plain strings, unique (case-insensitive), at most $max of them; anything else in the list is skipped.
     *
     * @param  callable(string): bool  $allowed  given the lower-case term
     * @return list<string>
     */
    private static function terms(mixed $value, int $max, int $maxLength, callable $allowed): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return [];
        }
        $out = [];
        $seen = [];
        foreach ($value as $term) {
            $term = self::text($term);
            if ($term === null || mb_strlen($term) < 2 || mb_strlen($term) > $maxLength || self::looksLikeMarkup($term) || str_contains($term, ',')) {
                continue;
            }
            $lower = mb_strtolower($term);
            if (isset($seen[$lower]) || ! $allowed($lower)) {
                continue;
            }
            $seen[$lower] = true;
            $out[] = $term;
            if (count($out) === $max) {
                break;
            }
        }

        return $out;
    }

    /** Cuts a text to $max characters at the last sentence end, else the last word end. */
    private static function shorten(string $text, int $max): string
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max);
        $sentence = (int) mb_strrpos($cut, '.');
        if ($sentence >= 40) {
            return rtrim(mb_substr($cut, 0, $sentence + 1));
        }
        $space = (int) mb_strrpos($cut, ' ');

        return rtrim(mb_substr($cut, 0, $space > 0 ? $space : $max - 1), " ,;:-").'.';
    }

    /**
     * How many people it serves, as "1 person", "2-3 people" (at most 20). Everyday wordings are accepted: "Serves 2", "2 to 3 persons",
     * "for 4", a plain number, a hyphen or en dash. Anything that is not about people (a size, "1 slice") is dropped.
     */
    private static function serving(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) (int) $value;
        }
        $value = self::text($value);
        if ($value === null || mb_strlen($value) > self::MAX_SERVING) {
            return null;
        }
        if (preg_match('/^(?:serves|serving|for|good for)?\s*(\d{1,2})(?:\s*(?:-|–|—|to)\s*(\d{1,2}))?\s*(?:person|persons|people|pax|ppl)?\.?$/iu', $value, $m) !== 1) {
            return null;
        }
        $from = (int) $m[1];
        $to = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : null;
        if ($from < 1 || $from > 20 || ($to !== null && ($to <= $from || $to > 20))) {
            return null;
        }

        return $to === null ? $from.' '.($from === 1 ? 'person' : 'people') : $from.'-'.$to.' people';
    }

    /** Prices, praise and health or halal claims have no place in a suggested description. */
    private static function makesClaims(string $value): bool
    {
        return preg_match('/(?:rs\.?|pkr|rupees?|₨|\$|€|£)\s*\d|\d\s*(?:rs\b|pkr|rupees?|\/-)|\b(?:best|award|famous|finest|ultimate|legendary|no\.?\s*1|number one|healthy|health|nutritious|low[- ]fat|low[- ]calorie|sugar[- ]free|gluten[- ]free|organic|keto|halal|haram|guaranteed)\b|حلال/iu', $value) === 1;
    }

    private static function text(mixed $value): ?string
    {
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            return null;
        }
        $value = (string) preg_replace('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $value);

        return trim((string) preg_replace('/[\p{Cc}\s]+/u', ' ', $value));
    }

    private static function looksLikeMarkup(string $value): bool
    {
        return preg_match('/[<>{}\[\]`]|https?:|www\.|javascript:/i', $value) === 1;
    }
}
