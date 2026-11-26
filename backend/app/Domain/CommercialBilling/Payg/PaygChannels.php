<?php

namespace App\Domain\CommercialBilling\Payg;

use App\Domain\CommercialBilling\CommercialSourceNormalizer;
use App\Models\RestaurantOrder;

/**
 * The single list of channels PAYG commission can be charged on, and how an order's source maps to one. The SuperAdmin picks
 * which of them are charged (PaygPricingSettingsService, versioned); this class only names them. A new channel is one entry
 * in CHANNELS plus one row in the SuperAdmin screen.
 *
 * Never configurable and never charged: manual / dashboard / POS, admin, test, ambiguous and unsupported sources (the
 * CommercialSourceNormalizer marks them not billable, so they never reach a channel here).
 */
final class PaygChannels
{
    public const WHATSAPP = CommercialSourceNormalizer::WHATSAPP_AI;

    public const WEB = CommercialSourceNormalizer::WEB;

    public const DINE_IN = CommercialSourceNormalizer::TABLE_QR;

    /** What is charged until the SuperAdmin chooses otherwise (the launch behaviour): WhatsApp only. */
    public const DEFAULT_BILLABLE = [self::WHATSAPP];

    /** Commission is calculated after deals and discounts unless the SuperAdmin chooses otherwise. */
    public const DEFAULT_DISCOUNT_BASIS = 'after_discount';

    public const DISCOUNT_BASES = ['after_discount', 'before_discount'];

    private const CHANNELS = [
        self::WHATSAPP => [
            'label' => 'WhatsApp',
            'help' => 'Orders taken by the AI assistant on WhatsApp. The commission is held when the order is accepted and charged when it is completed.',
        ],
        self::WEB => [
            'label' => 'Web menu',
            'help' => 'Orders placed on the restaurant\'s web menu. The commission is held when the order is placed and charged when it is completed.',
        ],
        self::DINE_IN => [
            'label' => 'Dine-in (table QR)',
            'help' => 'Orders placed from a table QR code. The commission is charged when each order is served (completed), not when the table is paid.',
        ],
    ];

    private const BASES = [
        'after_discount' => [
            'label' => 'After deals and discounts (recommended)',
            'sentence' => 'Commission is calculated on the price the customer pays, after deals and discounts.',
        ],
        'before_discount' => [
            'label' => 'Before deals and discounts',
            'sentence' => 'Commission is calculated on the full menu price, before deals and discounts.',
        ],
    ];

    /** @return list<array{key: string, label: string, sentence: string}> */
    public static function discountBases(): array
    {
        $list = [];
        foreach (self::BASES as $key => $meta) {
            $list[] = ['key' => $key, 'label' => $meta['label'], 'sentence' => $meta['sentence']];
        }

        return $list;
    }

    public static function discountBasisSentence(string $basis): string
    {
        return self::BASES[$basis]['sentence'] ?? self::BASES[self::DEFAULT_DISCOUNT_BASIS]['sentence'];
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::CHANNELS);
    }

    public static function isKnown(string $key): bool
    {
        return isset(self::CHANNELS[$key]);
    }

    public static function label(string $key): string
    {
        return self::CHANNELS[$key]['label'] ?? $key;
    }

    /** @return list<array{key: string, label: string, help: string}> */
    public static function available(): array
    {
        $list = [];
        foreach (self::CHANNELS as $key => $meta) {
            $list[] = ['key' => $key, 'label' => $meta['label'], 'help' => $meta['help']];
        }

        return $list;
    }

    /** The keys that are real channels, in registry order, without duplicates. @param  iterable<mixed>|null  $keys @return list<string> */
    public static function normalize(?iterable $keys): array
    {
        $wanted = [];
        foreach ($keys ?? [] as $key) {
            $wanted[(string) $key] = true;
        }

        return array_values(array_filter(self::keys(), fn (string $k) => isset($wanted[$k])));
    }

    /** The channel an order belongs to, or null when it is not a chargeable channel (manual, admin, test, unknown). */
    public static function forOrder(RestaurantOrder $order): ?string
    {
        $source = app(CommercialSourceNormalizer::class)->normalize($order);

        return $source['billable'] && self::isKnown($source['source']) ? $source['source'] : null;
    }

    /** The channel a raw order source string (as stored on the order) belongs to, or null. */
    public static function forSource(string $source): ?string
    {
        $order = new RestaurantOrder;
        $order->setRawAttributes(['source' => $source], true);

        return self::forOrder($order);
    }
}
