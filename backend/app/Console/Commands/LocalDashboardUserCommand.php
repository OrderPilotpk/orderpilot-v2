<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Local development only. Creates (or resets) an owner login for the synthetic test restaurant so the
 * dashboard can be opened in a browser against the isolated local SQLite database.
 */
class LocalDashboardUserCommand extends Command
{
    protected $signature = 'local:dashboard-user {--email=owner@local-dev.test : Login e-mail}';

    protected $description = 'Local only: create an owner login for the synthetic test restaurant and print a one-time password';

    public function handle(): int
    {
        if (! app()->environment('local')) {
            $this->error('Refusing to run: APP_ENV must be "local".');

            return self::FAILURE;
        }
        $connection = DB::connection();
        $path = str_replace('\\', '/', (string) $connection->getDatabaseName());
        if ($connection->getDriverName() !== 'sqlite' || ! str_contains($path, 'local-dev')) {
            $this->error('Refusing to run: use an isolated SQLite file whose path contains "local-dev".');

            return self::FAILURE;
        }

        $business = Business::where('slug', 'local-dev-karachi-grill')->first();
        if (! $business) {
            $this->error('The test restaurant does not exist yet. Run: php artisan local:whatsapp-test-tenant');

            return self::FAILURE;
        }

        $email = strtolower(trim((string) $this->option('email')));
        $password = Str::random(16);
        $user = User::firstOrNew(['email' => $email]);
        $user->forceFill([
            'name' => $user->name ?: 'Local Owner',
            'password' => Hash::make($password),
            'email_verified_at' => now(),
            'email_verification_required' => false,
        ])->save();

        BusinessMember::updateOrCreate(
            ['business_id' => $business->id, 'user_id' => $user->id],
            ['role' => 'owner']
        );

        $this->info('Dashboard login ready for the test restaurant.');
        $this->line("E-mail:    {$email}");
        $this->line("Password:  {$password}   (shown once; run this command again to set a new one)");

        return self::SUCCESS;
    }
}
