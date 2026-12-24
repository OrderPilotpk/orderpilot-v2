<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * LOCAL ONLY. Creates (or resets) one SuperAdmin on a disposable development database so the Plan Builder can be driven end to end
 * against the real backend. It refuses to run unless APP_ENV is exactly `local` or `testing`, and always refuses `production`/`staging`.
 * It never touches any other user. Two-factor sign-in is bypassed only through SUPERADMIN_2FA_REQUIRED=false in the local .env.
 */
class DevSeedSuperAdminCommand extends Command
{
    protected $signature = 'dev:seed-superadmin {--email=e2e-superadmin@example.test} {--password=}';

    protected $description = 'LOCAL ONLY: create a disposable SuperAdmin for browser end-to-end runs (refused outside APP_ENV=local|testing)';

    public function handle(): int
    {
        $env = (string) config('app.env');
        if (! in_array($env, ['local', 'testing'], true)) {
            $this->error("Refused: APP_ENV is '{$env}'. This command only runs against a local or testing environment.");

            return self::FAILURE;
        }

        $email = strtolower(trim((string) $this->option('email')));
        $password = (string) ($this->option('password') ?: 'E2e-local-'.bin2hex(random_bytes(6)));

        $user = User::query()->where('email', $email)->first() ?? new User();
        $user->forceFill([
            'name' => 'Local E2E SuperAdmin',
            'email' => $email,
            'password' => $password,   // hashed by the model cast
            'is_superadmin' => true,
            'email_verified_at' => now(),
        ])->save();

        $this->info("SuperAdmin ready: {$email}");
        $this->line("Password: {$password}");

        return self::SUCCESS;
    }
}
