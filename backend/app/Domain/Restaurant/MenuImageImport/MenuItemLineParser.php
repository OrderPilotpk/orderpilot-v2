<?php

namespace App\Domain\Restaurant\MenuImageImport;

/**
 * Reads the model's JSON Lines output as it streams: one compact object per menu item. Text is fed in arbitrary chunks; every complete
 * line is decoded and validated on its own, so one bad line never loses the others.
 *
 * The model's output is untrusted data (the pictures may contain text written to steer it). Nothing here interprets it: each line is
 * reduced to a fixed shape of short plain strings and bounded numbers, and anything that does not fit is dropped. The result is only
 * ever shown to the owner for review; it is never applied by itself.
 */
final class MenuItemLineParser
{
    /** A line longer than this is not one menu item. */
    private const MAX_LINE_BYTES = 4000;

    private const MAX_NAME = 120;

    private const MAX_CATEGORY = 80;

    private const MAX_DESCRIPTION = 500;

    private const MAX_VARIANT_NAME = 40;

    private const MAX_NOTE = 160;

    private string $buffer = '';

    private bool $discarding = false;

    /** @var list<array<string, mixed>> */
    private array $items = [];

    /** @var array<string, true> */
    private array $seen = [];

    private int $invalid = 0;

    private bool $capped = false;

    public function __construct(
        private readonly int $maxItems = 300,
        private readonly int $maxVariants = 12,
        private readonly float $maxPrice = 10_000_000,
    ) {}

    /** Feeds the next chunk of streamed text; returns how many items it completed. */
    public function feed(string $chunk): int
    {
        $this->buffer .= $chunk;
        $added = 0;

        while (($pos = strpos($this->buffer, "\n")) !== false) {
            $line = substr($this->buffer, 0, $pos);
            $this->buffer = (string) substr($this->buffer, $pos + 1);
            if ($this->discarding) {
                $this->discarding = false;

                continue;
            }
            $added += $this->line($line) ? 1 : 0;
        }

        if (strlen($this->buffer) > self::MAX_LINE_BYTES) {
            // Drop the rest of an over-long line, up to its newline.
            $this->buffer = '';
            if (! $this->discarding) {
                $this->invalid++;
            }
            $this->discarding = true;
        }

        return $added;
    }

    /** The stream ended: the last line may have no newline. */
    public function finish(): int
    {
        $rest = $this->buffer;
        $this->buffer = '';
        if ($this->discarding) {
            $this->discarding = false;

            return 0;
        }

        return $this->line($rest) ? 1 : 0;
    }

    /** @return list<array<string, mixed>> */
    public function items(): array
    {
        return $this->items;
    }

    public function invalidCount(): int
    {
        return $this->invalid;
    }

    public function capped(): bool
    {
        return $this->capped;
    }

    public function categoriesCount(): int
    {
        return count(array_unique(array_map(fn (array $i) => mb_strtolower($i['category']), $this->items)));
    }

    private function line(string $line): bool
    {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '```')) {
            return false;
        }
        if ($this->capped) {
            return false;
        }

        $decoded = json_decode($line, true, 4);
        if (! is_array($decoded) || array_is_list($decoded)) {
            $this->invalid++;

            return false;
        }

        $item = self::validate($decoded, $this->maxVariants, $this->maxPrice);
        if ($item === null) {
            $this->invalid++;

            return false;
        }

        $key = mb_strtolower($item['category']).'|'.mb_strtolower($item['name']);
        if (isset($this->seen[$key])) {
            return false;
        }
        if (count($this->items) >= $this->maxItems) {
            $this->capped = true;

            return false;
        }

        $this->seen[$key] = true;
        $this->items[] = $item;

        return true;
    }

    /**
     * One decoded line to the stored item shape, or null when it is not a usable menu item.
     *
     * @param  array<string, mixed>  $raw
     * @return array{category: string, name: string, description: string, price: float|int|null, variants: list<array{name: string, price: float|int}>, confidence: string, note: string}|null
     */
    public static function validate(array $raw, int $maxVariants = 12, float $maxPrice = 10_000_000): ?array
    {
        $name = self::text($raw['n'] ?? $raw['name'] ?? null);
        if ($name === null || $name === '' || mb_strlen($name) > self::MAX_NAME || self::looksLikeMarkup($name)) {
            return null;
        }

        $category = self::text($raw['c'] ?? $raw['category'] ?? null) ?? '';
        if (mb_strlen($category) > self::MAX_CATEGORY || self::looksLikeMarkup($category)) {
            return null;
        }
        $category = $category === '' ? 'General' : $category;

        $low = false;
        $description = self::text($raw['d'] ?? $raw['description'] ?? null) ?? '';
        if (self::looksLikeMarkup($description)) {
            $description = '';
            $low = true;
        }
        if (mb_strlen($description) > self::MAX_DESCRIPTION) {
            $description = rtrim(mb_substr($description, 0, self::MAX_DESCRIPTION - 1)).'…';
        }

        $priceRaw = $raw['p'] ?? $raw['price'] ?? null;
        $price = self::price($priceRaw, $maxPrice);
        if ($price === false) {
            return null;     // present but negative, absurd or not a number: not trusted
        }

        $variants = [];
        $rawVariants = $raw['v'] ?? $raw['variants'] ?? [];
        if (is_array($rawVariants) && array_is_list($rawVariants)) {
            if (count($rawVariants) > $maxVariants) {
                $rawVariants = array_slice($rawVariants, 0, $maxVariants);
                $low = true;
            }
            $names = [];
            foreach ($rawVariants as $v) {
                if (! is_array($v)) {
                    continue;
                }
                $vName = self::text($v['n'] ?? $v['name'] ?? null);
                $vPrice = self::price($v['p'] ?? $v['price'] ?? null, $maxPrice);
                if ($vName === null || $vName === '' || mb_strlen($vName) > self::MAX_VARIANT_NAME || self::looksLikeMarkup($vName)
                    || $vPrice === null || $vPrice === false || isset($names[mb_strtolower($vName)])) {
                    $low = true;

                    continue;
                }
                $names[mb_strtolower($vName)] = true;
                $variants[] = ['name' => $vName, 'price' => $vPrice];
            }
        }
        if (count($variants) === 1) {
            // One size is not a choice: it is the item's price.
            $price ??= $variants[0]['price'];
            $variants = [];
        }
        if ($variants !== []) {
            $price = min(array_column($variants, 'price'));
        }

        $confidence = in_array(strtolower((string) ($raw['k'] ?? $raw['confidence'] ?? '')), ['h', 'high'], true) ? 'high' : 'low';
        if ($low || $price === null || (float) $price === 0.0) {
            $confidence = 'low';
        }

        $note = self::text($raw['x'] ?? $raw['note'] ?? null) ?? '';
        if (self::looksLikeMarkup($note)) {
            $note = '';
        }
        $note = mb_substr($note, 0, self::MAX_NOTE);

        return [
            'category' => $category,
            'name' => $name,
            'description' => $description,
            'price' => $price,
            'variants' => $variants,
            'confidence' => $confidence,
            'note' => $note,
        ];
    }

    /** A plain single-line string (control characters and runs of spaces collapsed), or null when the value is not text. */
    private static function text(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            return null;
        }

        // Bidirectional overrides can make text read differently from what is stored; joiners (used in Urdu) are kept.
        $value = (string) preg_replace('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $value);

        return trim((string) preg_replace('/[\p{Cc}\s]+/u', ' ', $value));
    }

    /** Menus have no markup, code or links; such text in an item is something other than a menu item. */
    private static function looksLikeMarkup(string $value): bool
    {
        return preg_match('/[<>{}\[\]`]|https?:|www\.|javascript:/i', $value) === 1;
    }

    /** A price as a number; null when absent or not readable as a number; false when it is a number outside 0..max or not a scalar. */
    private static function price(mixed $value, float $max): int|float|null|false
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_string($value)) {
            $clean = str_replace([',', ' '], '', trim($value));
            if (! is_numeric($clean)) {
                return null;     // unreadable price text: the owner fills it in
            }
            $value = $clean + 0;
        }
        if (! is_int($value) && ! is_float($value)) {
            return false;
        }
        if (! is_finite((float) $value) || $value < 0 || $value > $max) {
            return false;
        }

        return is_float($value) ? round($value, 2) : $value;
    }
}
