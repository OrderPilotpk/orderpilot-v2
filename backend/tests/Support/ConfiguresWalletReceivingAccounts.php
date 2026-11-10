<?php

namespace Tests\Support;

use App\Models\CommercialReceivingAccount;

/** Sets up the SuperAdmin receiving accounts a restaurant needs before it can top up its wallet by a given method. */
trait ConfiguresWalletReceivingAccounts
{
    /** @param array<int, string> $methods */
    protected function configureWalletReceivingAccounts(array $methods = ['bank_transfer', 'jazzcash', 'easypaisa']): void
    {
        foreach ($methods as $method) {
            CommercialReceivingAccount::query()->create(match ($method) {
                'bank_transfer' => ['method' => $method, 'label' => 'OrderPilot bank', 'provider_name' => 'Test Bank', 'account_title' => 'OrderPilot Pvt Ltd', 'iban' => 'PK00TEST0000000000000001'],
                'raast' => ['method' => $method, 'label' => 'OrderPilot Raast', 'account_title' => 'OrderPilot Pvt Ltd', 'raast_id' => '03001234567'],
                default => ['method' => $method, 'label' => 'OrderPilot '.$method, 'account_title' => 'OrderPilot Pvt Ltd', 'account_number' => '03001234567'],
            } + ['is_active' => true, 'display_order' => 0]);
        }
    }
}
