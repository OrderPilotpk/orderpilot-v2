<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\SuperAdminTwoFactorService;
use Illuminate\Console\Command;

class ResetSuperAdminTwoFactorCommand extends Command
{
    protected $signature = 'superadmin:reset-2fa {email}';

    protected $description = 'Emergency: remove authenticator 2FA from a superadmin (lost phone and recovery codes). They set it up again at next sign-in.';

    public function handle(SuperAdminTwoFactorService $twoFactor): int
    {
        $user = User::whereRaw('LOWER(email) = ?', [strtolower(trim($this->argument('email')))])->where('is_superadmin', true)->first();
        if (! $user) {
            $this->error('No superadmin with that email.');

            return self::FAILURE;
        }

        $twoFactor->reset($user);
        $this->info("2FA removed for {$user->email}; their sessions are signed out.");

        return self::SUCCESS;
    }
}
