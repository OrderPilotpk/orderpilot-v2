<?php

namespace App\Enums;

enum BusinessMemberRole: string
{
    case OWNER = 'owner';
    case MANAGER = 'manager';
    case OPERATOR = 'operator';
    case PLATFORM_ADMIN = 'platform_admin';
    case PLATFORM_SUPER_ADMIN = 'platform_super_admin';
}
