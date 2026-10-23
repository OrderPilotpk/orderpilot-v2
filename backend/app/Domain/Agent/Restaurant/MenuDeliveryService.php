<?php

namespace App\Domain\Agent\Restaurant;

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
        $usable = $this->flyers->getUsableFlyers((string) $business->id)
            ->sortBy([['created_at', 'desc'], ['id', 'desc']])
            ->values();

        return $flyerId === null ? $usable->first() : $usable->firstWhere('id', $flyerId);
    }

    /** A WhatsApp-readable menu from the catalog, or null when nothing is available. */
    public function textMenu(Business $business): ?string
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

        $dealLines = array_map(function (array $deal) use ($money) {
            $includes = trim((string) ($deal['items_included'] ?? $deal['description'] ?? ''));

            return '• '.$deal['name'].' — '.$money($deal['price']).($includes !== '' ? " ({$includes})" : '');
        }, $deals);

        $sections = [];
        foreach ($categories as $category) {
            $lines = ['*'.$category['name'].'*'];
            foreach ((array) ($category['items'] ?? []) as $item) {
                $variants = (array) ($item['variants'] ?? []);
                $lines[] = '• '.$item['name'].' — '.($variants === []
                    ? $money($item['price'])
                    : implode(' · ', array_map(fn ($v) => $v['name'].' '.$money($v['price']), $variants)));
            }
            $sections[] = implode("\n", $lines);
        }
        if ($dealLines !== []) {
            $sections[] = "*Deals*\n".implode("\n", $dealLines);
        }

        $full = $title."\n\n".implode("\n\n", $sections);
        if (mb_strlen($full) <= self::MAX_TEXT_CHARS) {
            return $full;
        }

        // Too long for one WhatsApp message: every category with its true size, never a partial price list.
        $summary = [$title, '', 'Our menu has '.count($categories).' categories:'];
        foreach ($categories as $category) {
            $summary[] = '• '.$category['name'].' ('.count((array) ($category['items'] ?? [])).' items)';
        }
        if ($deals !== []) {
            $summary[] = '• Deals ('.count($deals).')';
        }
        $summary[] = '';
        $summary[] = 'Tell us which category you would like to see, and we will share its items and prices.';
        $text = implode("\n", $summary);

        return mb_strlen($text) <= self::MAX_TEXT_CHARS
            ? $text
            : $title."\n\nOur menu has ".count($categories).' categories. Tell us which category you would like to see, and we will share its items and prices.';
    }
}
