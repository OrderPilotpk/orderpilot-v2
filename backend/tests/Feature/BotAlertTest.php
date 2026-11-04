<?php

namespace Tests\Feature;

use App\Domain\Agent\BotAlertService;
use App\Domain\AI\Evaluation\FixtureRegistry;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The platform owner is emailed when WhatsApp or the bot breaks, once per problem per cooldown. */
class BotAlertTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['alerts.enabled' => true, 'alerts.emails' => 'owner@example.com']);
        $fixture = app(FixtureRegistry::class)->make('restaurant_default')->build();
        $this->business = $fixture->business;
        $this->conversation = $fixture->conversation;
    }

    private function failedSends(int $n, int $minutesAgo = 5): void
    {
        for ($i = 0; $i < $n; $i++) {
            Message::create([
                'business_id' => $this->business->id, 'conversation_id' => $this->conversation->id, 'client_message_id' => (string) Str::uuid(),
                'direction' => 'outbound', 'sender_type' => 'ai', 'content' => 'x', 'status' => 'failed', 'created_at' => now()->subMinutes($minutesAgo),
            ]);
        }
    }

    public function test_a_healthy_system_sends_nothing(): void
    {
        Mail::fake();

        $this->artisan('bot:alert')->expectsOutput('No new problems.')->assertSuccessful();

        Mail::assertNothingSent();
    }

    public function test_a_refused_whatsapp_token_is_mailed_with_the_business_name(): void
    {
        WhatsAppConnection::withoutGlobalScopes()->create([
            'business_id' => $this->business->id, 'status' => 'connected', 'transport' => 'meta_cloud',
            'last_error' => 'META_TOKEN_INVALID: Error validating access token',
        ]);

        $problems = app(BotAlertService::class)->problems();

        $this->assertArrayHasKey('whatsapp_token_invalid', $problems);
        $this->assertStringContainsString($this->business->name, $problems['whatsapp_token_invalid']);
    }

    public function test_a_few_failed_sends_are_ignored_but_many_are_a_problem(): void
    {
        $this->failedSends(2);
        $this->assertArrayNotHasKey('messages_failing', app(BotAlertService::class)->problems());

        $this->failedSends(1);
        $this->assertArrayHasKey('messages_failing', app(BotAlertService::class)->problems());
    }

    public function test_old_failures_do_not_count(): void
    {
        $this->failedSends(5, 120);

        $this->assertArrayNotHasKey('messages_failing', app(BotAlertService::class)->problems());
    }

    public function test_a_problem_is_mailed_once_per_cooldown(): void
    {
        Mail::fake();
        $this->failedSends(4);

        $first = app(BotAlertService::class)->notify();
        $second = app(BotAlertService::class)->notify();

        $this->assertSame(['messages_failing'], $first);
        $this->assertSame([], $second);
        Mail::assertSentCount(1);
    }

    public function test_the_mail_goes_to_the_configured_address_and_names_the_environment(): void
    {
        Mail::fake();
        $this->failedSends(4);

        app(BotAlertService::class)->notify();

        Mail::assertSent(\App\Mail\BotAlertMail::class, function ($mail) {
            return $mail->hasTo('owner@example.com') && str_contains($mail->envelope()->subject, '[OrderPilot testing]') && count($mail->messages) === 1;
        });
    }

    public function test_without_configured_emails_every_superadmin_is_told(): void
    {
        config(['alerts.emails' => '']);
        User::create(['name' => 'Root', 'email' => 'root@example.com', 'password' => 'x', 'is_superadmin' => true]);

        $this->assertSame(['root@example.com'], app(BotAlertService::class)->recipients());
    }

    public function test_alerts_off_sends_nothing_and_dry_run_only_prints(): void
    {
        Mail::fake();
        config(['alerts.enabled' => false]);
        $this->failedSends(4);

        $this->artisan('bot:alert')->expectsOutput('Alerts are switched off (ALERTS_ENABLED).')->assertSuccessful();
        $this->artisan('bot:alert', ['--dry-run' => true])->assertSuccessful();

        Mail::assertNothingSent();
    }

    public function test_a_failing_mail_does_not_swallow_the_cooldown(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));
        $this->failedSends(4);

        app(BotAlertService::class)->notify();

        $this->assertFalse(Cache::has('bot_alert:messages_failing'), 'Tried again on the next run.');
    }
}
