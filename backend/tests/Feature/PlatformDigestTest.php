<?php

namespace Tests\Feature;

use App\Mail\PlatformDigestMail;
use App\Models\Business;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** The platform owner gets one summary a day: the last 24 hours and what is still open. Off unless switched on. */
class PlatformDigestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Mail::fake();
        config(['alerts.emails' => 'owner@example.com', 'alerts.digest_enabled' => true]);
    }

    public function test_it_is_off_by_default_switch(): void
    {
        config(['alerts.digest_enabled' => false]);

        $this->artisan('platform:digest')->expectsOutput('The daily summary is switched off (ALERTS_DIGEST_ENABLED).')->assertSuccessful();

        Mail::assertNothingSent();
    }

    public function test_a_quiet_day_still_sends_a_short_all_quiet_summary(): void
    {
        $this->artisan('platform:digest')->assertSuccessful();

        Mail::assertSent(PlatformDigestMail::class, function (PlatformDigestMail $mail) {
            $html = $mail->render();
            $this->assertTrue($mail->hasTo('owner@example.com'));
            $this->assertStringContainsString('all quiet', $mail->envelope()->subject);
            $this->assertStringContainsString('Nothing needs attention right now.', $html);
            $this->assertStringContainsString('Waiting for approval', $html);

            return true;
        });
    }

    public function test_it_counts_new_and_waiting_restaurants(): void
    {
        Business::create(['name' => 'New Cafe', 'slug' => 'new-cafe', 'type' => 'restaurant', 'phone' => '+923001234567', 'is_active' => true, 'approval_status' => 'pending']);

        $this->artisan('platform:digest')->assertSuccessful();

        Mail::assertSent(PlatformDigestMail::class, fn (PlatformDigestMail $m) => $m->figures['New restaurants (24 h)'] === 1 && $m->figures['Waiting for approval'] === 1);
    }

    public function test_dry_run_sends_nothing_even_when_off(): void
    {
        config(['alerts.digest_enabled' => false]);

        $this->artisan('platform:digest', ['--dry-run' => true])->expectsOutputToContain('No open problems.')->assertSuccessful();

        Mail::assertNothingSent();
    }
}
