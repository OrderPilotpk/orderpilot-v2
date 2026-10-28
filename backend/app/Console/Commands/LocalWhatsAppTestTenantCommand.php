<?php

namespace App\Console\Commands;

use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Models\Business;
use App\Models\BusinessHour;
use App\Models\WhatsAppConnection;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Local development only. Creates (or reuses) one synthetic restaurant in the isolated local
 * SQLite database and links it to a Meta Cloud development number, so real WhatsApp messages
 * can reach the Agent Kernel on this machine. The access token is read from the
 * LOCAL_META_ACCESS_TOKEN environment variable, never from an argument, so it stays out of
 * shell history and logs.
 */
class LocalWhatsAppTestTenantCommand extends Command
{
    private const SLUG = 'local-dev-karachi-grill';

    protected $signature = 'local:whatsapp-test-tenant
        {--phone-number-id= : Meta phone_number_id of the development number}
        {--waba-id= : WhatsApp Business Account ID that owns it}
        {--hours= : Set operating hours for every day: open or closed}';

    protected $description = 'Local only: create the synthetic test restaurant and link a Meta Cloud development number';

    public function handle(): int
    {
        if ($refusal = $this->refusal()) {
            $this->error($refusal);

            return self::FAILURE;
        }

        $hours = $this->option('hours');
        if ($hours !== null && ! in_array($hours, ['open', 'closed'], true)) {
            $this->error('--hours must be "open" or "closed".');

            return self::FAILURE;
        }

        $business = Business::where('slug', self::SLUG)->first();
        if ($business === null) {
            $business = app(FixtureRegistry::class)->make('restaurant_default')->build()->business;
            $business->forceFill(['slug' => self::SLUG])->save();
            $this->info('Created the synthetic restaurant.');
        }
        $business->setFeatureOverride('meta_cloud_api', true, 'local development');
        $business->save();

        if ($hours !== null) {
            BusinessHour::where('business_id', $business->id)->update(['is_closed' => $hours === 'closed']);
            $this->info("Operating hours: {$hours} every day.");
        }

        $this->linkConnection($business);
        $this->report($business);

        return self::SUCCESS;
    }

    /** Why this must not run here, or null when it is safe. */
    private function refusal(): ?string
    {
        if (! app()->environment('local')) {
            return 'Refusing to run: APP_ENV must be "local".';
        }
        $connection = DB::connection();
        $path = str_replace('\\', '/', (string) $connection->getDatabaseName());
        if ($connection->getDriverName() !== 'sqlite' || ! str_contains($path, 'local-dev')) {
            return 'Refusing to run: use an isolated SQLite file whose path contains "local-dev" (see docs/local-dev-whatsapp-sonnet.md).';
        }

        return null;
    }

    private function linkConnection(Business $business): void
    {
        $phoneNumberId = (string) $this->option('phone-number-id');
        $wabaId = (string) $this->option('waba-id');
        $connection = WhatsAppConnection::where('business_id', $business->id)->where('transport', 'meta_cloud')->first();

        if ($phoneNumberId === '' && $connection === null) {
            $this->warn('No Meta number linked yet. Re-run with --phone-number-id and --waba-id.');

            return;
        }

        $attributes = array_filter([
            'meta_phone_number_id' => $phoneNumberId ?: null,
            'meta_waba_id' => $wabaId ?: null,
            'meta_access_token' => ($token = (string) env('LOCAL_META_ACCESS_TOKEN', '')) !== '' ? $token : null,
        ], fn ($v) => $v !== null);

        $connection ??= new WhatsAppConnection(['business_id' => $business->id, 'session_id' => (string) $business->id, 'transport' => 'meta_cloud']);
        $connection->fill($attributes + ['status' => 'connected', 'connected_at' => now()])->save();
        $this->info('Linked the Meta Cloud development number to the test restaurant.');
    }

    private function report(Business $business): void
    {
        $connection = WhatsAppConnection::where('business_id', $business->id)->where('transport', 'meta_cloud')->first();
        $token = (string) ($connection?->meta_access_token ?? '');
        $this->newLine();
        $this->line('Test restaurant id (AGENT_PILOT_BUSINESS_ID): '.$business->id);
        $this->line('Meta number linked: '.($connection?->meta_phone_number_id ? 'yes' : 'NO'));
        $this->line('Access token stored: '.($token !== '' && ! str_starts_with($token, 'meta_access_token_') ? 'yes' : 'NO (set LOCAL_META_ACCESS_TOKEN and re-run)'));
        $this->line('Pilot business matches: '.((string) config('agent.pilot.business_id') === (string) $business->id ? 'yes' : 'NO (set AGENT_PILOT_BUSINESS_ID in .env)'));
        $this->line('Pilot numbers configured: '.count((array) config('agent.pilot.numbers')));
    }
}
