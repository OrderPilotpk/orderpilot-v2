<?php

/**
 * E2E stand-in for clicking the verification link in the (array-mailer) email: marks one synthetic address verified in the
 * DISPOSABLE database only. Usage: php tests/E2E/verify-email.php <email>
 */

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (app()->environment() !== 'pgsql.testing' || ! str_ends_with((string) ($argv[1] ?? ''), '@e2e.test')) {
    fwrite(STDERR, "Refusing: only @e2e.test addresses in the disposable environment.\n");
    exit(2);
}
$user = User::where('email', $argv[1])->firstOrFail();
$user->forceFill(['email_verified_at' => now()])->save();
echo "verified {$user->email}\n";
