<?php

namespace App\Enums;

enum Capability: string
{
    case ORDERS = 'orders';
    case BOOKINGS = 'bookings';
    case APPOINTMENTS = 'appointments';
    case INQUIRIES = 'inquiries';
    case MENU = 'menu';
    case PRODUCTS = 'products';
    case SERVICES = 'services';
    case CUSTOMERS = 'customers';
    case INBOX = 'inbox';
    case BROADCAST = 'broadcast';
    case KNOWLEDGE = 'knowledge';
    case ANALYTICS = 'analytics';
}
