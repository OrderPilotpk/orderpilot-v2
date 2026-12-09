<?php

namespace App\Domain\Agent\Restaurant;

use App\Domain\CommercialBilling\Entitlements\EnforcementGate;
use App\Domain\Restaurant\Services\CatalogSearchService;
use App\Domain\Restaurant\Services\MenuFlyerService;
use App\Models\Business;
use App\Models\MenuFlyer;

/**
 * The one decision for a complete-menu request: the restaurant's verified menu
 * flyer when one is usable, otherwise a text menu built from the canonical
 * catalog. Never both.
 */
class MenuDeliveryService
{
    /** WhatsApp text messages are limited to 4,096 characters. */
    public const MAX_TEXT_CHARS = 4000;

    /** A menu needing more messages than this is shown as a category summary instead of a flood of messages. */
    public const MAX_MENU_MESSAGES = 8;

    public function __construct(
        private readonly MenuFlyerService $flyers,
        private readonly CatalogSearchService $catalog,
    ) {}

    /** @return array{format: 'flyer', flyer_id: string}|array{format: 'text'}|null Null when there is no menu to send */
    public function decide(Business $business): ?array
    {
        if ($flyer = $this->usableFlyer($business)) {
            return ['format' => 'flyer', 'flyer_id' => (string) $flyer->id];
        }

        return $this->textMenu($business) !== null ? ['format' => 'text'] : null;
    }

    /** The newest usable flyer of this business (ties broken by id), re-verified in storage. */
    public function usableFlyer(Business $business, ?string $flyerId = null): ?MenuFlyer
    {
        // Flyer sending is a plan feature (menu_flyer_processing): without it the customer gets the text menu. Files are kept.
        if (! app(EnforcementGate::class)->allows($business, 'menu_flyer_processing')) {
            return null;
        }

        $usable = $this->flyers->getUsableFlyers((string) $business->id)
            ->sortBy([['created_at', 'desc'], ['id', 'desc']])
            ->values();

        return $flyerId === null ? $usable->first() : $usable->firstWhere('id', $flyerId);
    }

    /**
     * The whole menu as WhatsApp text, in as many messages as it needs (each within WhatsApp's limit), split
     * between categories. Null when nothing is available. A menu so large that it would need more than
     * MAX_MENU_MESSAGES messages is answered with a truthful category summary instead.
     *
     * @return array<int, string>|null
     */
    public function textMenuMessages(Business $business, string $language = 'english'): ?array
    {
        $menu = $this->catalog->browse((string) $business->id);
        if (($menu['catalog_status'] ?? null) === 'empty') {
            return null;
        }

        $currency = ($business->currency ?: 'PKR') === 'PKR' ? 'Rs' : (string) $business->currency;
        $money = fn ($amount) => $currency.' '.number_format((float) $amount, (float) $amount == floor((float) $amount) ? 0 : 2);
        $categories = (array) ($menu['categories'] ?? []);
        $deals = [];
        foreach ((array) ($menu['deal_groups'] ?? []) as $group) {
            foreach ((array) ($group['deals'] ?? []) as $deal) {
                $deals[] = $deal;
            }
        }
        $title = '*'.trim((string) $business->name).' — Menu*';
        $words = $this->summaryWords($language);

        // Blocks of lines that are never split apart unless one block alone is too long.
        $blocks = [];
        foreach ($categories as $category) {
            $blocks[] = ['heading' => '*'.$category['name'].'*', 'lines' => $this->categoryLines((array) ($category['items'] ?? []), $money, $words)];
        }
        if ($deals !== []) {
            $blocks[] = ['heading' => '*'.$words['deals'].'*', 'lines' => array_map(function (array $deal) use ($money) {
                $includes = trim((string) ($deal['items_included'] ?? $deal['description'] ?? ''));

                return '• '.$deal['name'].' — '.$money($deal['price']).($includes !== '' ? " ({$includes})" : '');
            }, $deals)];
        }

        $messages = $this->pack($title, $blocks);
        if (count($messages) <= self::MAX_MENU_MESSAGES) {
            // The closing line rides on the last message when it fits, otherwise it is one more message.
            if (count($messages) > 1) {
                $last = $messages[count($messages) - 1];
                if (mb_strlen($last."\n\n".$words['order']) <= self::MAX_TEXT_CHARS) {
                    $messages[count($messages) - 1] = $last."\n\n".$words['order'];
                } elseif (count($messages) < self::MAX_MENU_MESSAGES) {
                    $messages[] = $words['order'];
                } else {
                    return [$this->categorySummary($title, $categories, $deals, $words)];
                }
            }

            return $messages;
        }

        return [$this->categorySummary($title, $categories, $deals, $words)];
    }

    /**
     * The lines of one category. Dishes sold in sizes ("Ranch Pizza - Medium 10 inch", "Ranch Pizza - Large 12 inch",
     * or one item with size options) are shown once with their sizes; when three or more dishes have exactly the
     * same sizes and prices, those sizes are written once above the list of dishes instead of once per dish.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, string>
     */
    private function categoryLines(array $items, callable $money, array $words): array
    {
        // A price that was never set is not quoted as "Rs 0".
        $money = fn ($amount) => (float) $amount > 0 ? $money($amount) : $words['price_on_request'];

        // Dishes in order of first appearance: name => ['ladder' => [[size, price], ...]] or a single price.
        $dishes = [];
        foreach ($items as $item) {
            $name = trim((string) ($item['name'] ?? ''));
            $variants = (array) ($item['variants'] ?? []);
            if ($variants !== []) {
                $dishes[$name] = ['sizes' => array_map(fn ($v) => [(string) $v['name'], $v['price']], $variants), 'whole' => $name];

                continue;
            }
            $split = strrpos($name, ' - ');
            $base = $split === false ? '' : trim(substr($name, 0, $split));
            $size = $split === false ? '' : trim(substr($name, $split + 3));
            if ($base === '' || $size === '') {
                $dishes[$name] = ['price' => $item['price'], 'whole' => $name];

                continue;
            }
            $dishes[$base]['sizes'][] = [$size, $item['price']];
            $dishes[$base]['whole'] ??= $name;
            $dishes[$base]['count'] = ($dishes[$base]['count'] ?? 0) + 1;
        }

        // A "dish" with a single "- size" item is just that item, written as it is.
        foreach ($dishes as $base => $dish) {
            if (isset($dish['sizes']) && ($dish['count'] ?? 0) === 1) {
                $dishes[$base] = ['price' => $dish['sizes'][0][1], 'whole' => $dish['whole']];
            }
        }

        // Smallest price first, so dishes with the same sizes compare equal whatever order they were entered in.
        foreach ($dishes as $base => $dish) {
            if (isset($dish['sizes'])) {
                usort($dish['sizes'], fn ($a, $b) => [(float) $a[1] > 0 ? 0 : 1, (float) $a[1]] <=> [(float) $b[1] > 0 ? 0 : 1, (float) $b[1]]);
                $dishes[$base] = $dish;
            }
        }

        $ladder = fn (array $sizes) => implode(' · ', array_map(fn ($z) => $z[0].' '.$money($z[1]), $sizes));
        $sharedBy = [];
        foreach ($dishes as $base => $dish) {
            if (isset($dish['sizes'])) {
                $sharedBy[$ladder($dish['sizes'])][] = $base;
            }
        }

        $lines = [];
        $written = [];
        foreach ($dishes as $base => $dish) {
            if (! isset($dish['sizes'])) {
                $lines[] = '• '.$dish['whole'].' — '.$money($dish['price']);

                continue;
            }
            $key = $ladder($dish['sizes']);
            if (count($sharedBy[$key]) < 3) {
                $lines[] = '• '.$base.' — '.$key;

                continue;
            }
            if (isset($written[$key])) {
                continue;
            }
            $written[$key] = true;
            $lines[] = '_'.$words['sizes_for_all'].':_ '.$key;
            foreach ($sharedBy[$key] as $name) {
                $lines[] = '• '.$name;
            }
        }

        return $lines;
    }

    /** The whole text menu as one text (the messages joined); for callers that need a single string. */
    public function textMenu(Business $business, string $language = 'english'): ?string
    {
        $messages = $this->textMenuMessages($business, $language);

        return $messages === null ? null : implode("\n\n", $messages);
    }

    /**
     * Packs blocks into messages within the limit, in order. A category that does not fit in the rest of a message
     * starts the next one; a category longer than a whole message is continued with "(contd.)".
     *
     * @param  array<int, array{heading: string, lines: array<int, string>}>  $blocks
     * @return array<int, string>
     */
    private function pack(string $title, array $blocks): array
    {
        $limit = self::MAX_TEXT_CHARS;
        $messages = [];
        $current = $title;

        $flush = function () use (&$messages, &$current) {
            if (trim($current) !== '') {
                $messages[] = $current;
            }
            $current = '';
        };
        $append = function (string $text) use (&$current, $limit, $flush) {
            if ($current !== '' && mb_strlen($current."\n\n".$text) > $limit) {
                $flush();
            }
            $current = $current === '' ? $text : $current."\n\n".$text;
        };

        foreach ($blocks as $block) {
            $whole = implode("\n", [$block['heading'], ...$block['lines']]);
            if (mb_strlen($whole) <= $limit) {
                $append($whole);

                continue;
            }

            // Longer than a message by itself: continue it across messages, line by line.
            $flush();
            $part = $block['heading'];
            foreach ($block['lines'] as $line) {
                if (mb_strlen($part."\n".$line) > $limit) {
                    $messages[] = $part;
                    $part = $block['heading'].' (contd.)';
                }
                $part .= "\n".$line;
            }
            $current = $part;
        }
        $flush();

        return $messages;
    }

    private function categorySummary(string $title, array $categories, array $deals, array $words): string
    {
        $summary = [$title, '', sprintf($words['intro'], count($categories))];
        foreach ($categories as $category) {
            $summary[] = '• '.$category['name'].' ('.count((array) ($category['items'] ?? [])).' '.$words['items'].')';
        }
        if ($deals !== []) {
            $summary[] = '• '.$words['deals'].' ('.count($deals).')';
        }
        $summary[] = '';
        $summary[] = $words['ask'];
        $text = implode("\n", $summary);

        return mb_strlen($text) <= self::MAX_TEXT_CHARS
            ? $text
            : $title."\n\n".sprintf($words['intro_short'], count($categories)).' '.$words['ask'];
    }

    /** The few fixed words of the category summary, in the customer's language (English, Roman Urdu or Urdu). */
    private function summaryWords(string $language): array
    {
        return match ($language) {
            'roman_urdu' => [
                'intro' => 'Hamare menu mein %d categories hain:',
                'intro_short' => 'Hamare menu mein %d categories hain.',
                'items' => 'items',
                'deals' => 'Deals',
                'ask' => 'Bata dein aap kaun si category dekhna chahte hain, hum us ke items aur prices bhej denge.',
                'order' => 'Order ke liye item ka naam aur size bata dein.',
                'sizes_for_all' => 'Neeche har item ke sizes aur prices',
                'price_on_request' => 'price puchh lein',
            ],
            'urdu', 'sindhi' => [
                'intro' => 'ہمارے مینو میں %d کیٹیگریز ہیں:',
                'intro_short' => 'ہمارے مینو میں %d کیٹیگریز ہیں۔',
                'items' => 'آئٹمز',
                'deals' => 'ڈیلز',
                'ask' => 'بتا دیں آپ کون سی کیٹیگری دیکھنا چاہتے ہیں، ہم اس کے آئٹمز اور قیمتیں بھیج دیں گے۔',
                'order' => 'آرڈر کے لیے آئٹم کا نام اور سائز بتا دیں۔',
                'sizes_for_all' => 'نیچے ہر آئٹم کے سائز اور قیمتیں',
                'price_on_request' => 'قیمت پوچھ لیں',
            ],
            default => [
                'intro' => 'Our menu has %d categories:',
                'intro_short' => 'Our menu has %d categories.',
                'items' => 'items',
                'deals' => 'Deals',
                'ask' => 'Tell us which category you would like to see, and we will share its items and prices.',
                'order' => 'To order, tell us the item name and size.',
                'sizes_for_all' => 'Sizes and prices for every item below',
                'price_on_request' => 'price on request',
            ],
        };
    }
}
