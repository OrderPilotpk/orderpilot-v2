<?php

namespace App\Enums;

enum BusinessType: string
{
    case RESTAURANT = 'restaurant';
    case SALON = 'salon';
    case ECOMMERCE = 'ecommerce';
    case CLINIC = 'clinic';
    case AGENCY = 'agency';
    case OTHER = 'other';

    /**
     * Get default capabilities for this vertical.
     */
    public function capabilities(): array
    {
        return match ($this) {
            self::RESTAURANT => [
                'orders',
                'menu',
                'customers',
                'inbox',
                'broadcast',
                'knowledge',
                'analytics',
            ],
            self::SALON => [
                'bookings',
                'services',
                'customers',
                'inbox',
                'broadcast',
                'knowledge',
                'analytics',
            ],
            self::ECOMMERCE => [
                'orders',
                'products',
                'customers',
                'inbox',
                'broadcast',
                'knowledge',
                'analytics',
            ],
            self::CLINIC => [
                'appointments',
                'services',
                'customers',
                'inbox',
                'broadcast',
                'knowledge',
                'analytics',
            ],
            self::AGENCY => [
                'inquiries',
                'services',
                'customers',
                'inbox',
                'broadcast',
                'knowledge',
                'analytics',
            ],
            self::OTHER => [
                'inquiries',
                'services',
                'customers',
                'inbox',
                'broadcast',
                'knowledge',
                'analytics',
            ],
        };
    }
}
