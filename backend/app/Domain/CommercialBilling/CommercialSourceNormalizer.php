<?php

namespace App\Domain\CommercialBilling;

use App\Models\RestaurantOrder;

final class CommercialSourceNormalizer
{
    public const WHATSAPP_AI = 'whatsapp_ai';

    public const WEB = 'web';

    public const TABLE_QR = 'table_qr';

    public const MANUAL = 'manual';

    public const ADMIN = 'admin';

    public const AMBIGUOUS = 'ambiguous';

    public const UNSUPPORTED = 'unsupported';

    public static function label(string $source): string
    {
        return match ($source) {
            self::WHATSAPP_AI => 'WhatsApp AI',
            self::WEB => 'Web UI',
            self::TABLE_QR => 'Table QR',
            self::MANUAL => 'Manual',
            self::ADMIN => 'Admin',
            self::AMBIGUOUS => 'Ambiguous',
            default => 'Unsupported',
        };
    }

    /** @return array{source: string, billable: bool, reason: ?string, original: ?string} */
    public function normalize(RestaurantOrder $order): array
    {
        $original = strtolower(trim((string) $order->getRawOriginal('source')));

        return match ($original) {
            self::WHATSAPP_AI => ['source' => self::WHATSAPP_AI, 'billable' => true, 'reason' => null, 'original' => $original],
            'qr_menu' => ['source' => self::TABLE_QR, 'billable' => true, 'reason' => null, 'original' => $original],
            self::WEB, 'storefront', 'online' => ['source' => self::WEB, 'billable' => true, 'reason' => null, 'original' => $original],
            'manual', 'dashboard', 'pos' => ['source' => self::MANUAL, 'billable' => false, 'reason' => 'manual_source', 'original' => $original],
            self::ADMIN => ['source' => self::ADMIN, 'billable' => false, 'reason' => 'admin_source', 'original' => $original],
            'whatsapp', 'whatsapp_human' => ['source' => self::AMBIGUOUS, 'billable' => false, 'reason' => 'ambiguous_whatsapp_source', 'original' => $original],
            default => ['source' => self::UNSUPPORTED, 'billable' => false, 'reason' => 'unsupported_source', 'original' => $original ?: null],
        };
    }
}
