<?php

namespace Tests\Feature;

use App\Models\EmailLog;
use App\Models\EmailSuppression;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Phase 2c: Brevo tells us what happened to a mail; bad addresses stop receiving notices. */
class BrevoWebhookTest extends TestCase
{
    use RefreshDatabase;

    private function hook(array $body, array $headers = ['X-Webhook-Secret' => 'brevo-secret'])
    {
        $this->flushHeaders();

        return $this->withHeaders($headers)->postJson('/api/v1/webhooks/brevo', $body);
    }

    public function test_the_route_does_not_exist_until_a_secret_is_configured(): void
    {
        config(['services.brevo.webhook_secret' => '']);
        $this->hook(['event' => 'hard_bounce', 'email' => 'a@example.com'])->assertNotFound();
    }

    public function test_a_wrong_or_missing_secret_is_refused_and_a_bearer_secret_is_accepted(): void
    {
        config(['services.brevo.webhook_secret' => 'brevo-secret']);
        $body = ['event' => 'hard_bounce', 'email' => 'a@example.com', 'reason' => 'mailbox does not exist'];

        $this->hook($body, ['X-Webhook-Secret' => 'wrong'])->assertUnauthorized();
        $this->hook($body, [])->assertUnauthorized();
        $this->assertSame(0, EmailLog::count());

        $this->hook($body, ['Authorization' => 'Bearer brevo-secret'])->assertOk()->assertJsonPath('handled', 1);
    }

    public function test_a_hard_bounce_is_logged_and_the_address_is_suppressed_but_a_soft_bounce_only_logged(): void
    {
        config(['services.brevo.webhook_secret' => 'brevo-secret']);

        $this->hook(['event' => 'hard_bounce', 'email' => 'Gone@Example.com', 'message-id' => '<m1@relay>', 'subject' => 'Verify', 'reason' => 'mailbox does not exist'])->assertOk();
        $this->hook(['event' => 'soft_bounce', 'email' => 'full@example.com', 'reason' => 'mailbox full'])->assertOk();
        $this->hook(['event' => 'delivered', 'email' => 'ok@example.com'])->assertOk()->assertJsonPath('handled', 0);

        $this->assertTrue(EmailSuppression::blocks('gone@example.com'));
        $this->assertFalse(EmailSuppression::blocks('full@example.com'));
        $this->assertSame(['hard_bounce', 'soft_bounce'], EmailLog::query()->orderBy('status')->pluck('status')->all());
        $this->assertSame('mailbox does not exist', EmailLog::query()->where('status', 'hard_bounce')->value('error'));
    }

    public function test_an_unsubscribe_spam_and_blocked_event_each_suppress_and_a_batch_is_handled(): void
    {
        config(['services.brevo.webhook_secret' => 'brevo-secret']);

        $this->hook([
            ['event' => 'unsubscribed', 'email' => 'u@example.com'],
            ['event' => 'spam', 'email' => 's@example.com'],
            ['event' => 'blocked', 'email' => 'b@example.com'],
            ['event' => 'invalid_email', 'email' => 'i@example.com'],
        ])->assertOk()->assertJsonPath('handled', 4);

        foreach (['u', 's', 'b', 'i'] as $p) {
            $this->assertTrue(EmailSuppression::blocks($p.'@example.com'), $p);
        }
        EmailSuppression::remember('u@example.com', 'spam', 'again');
        $this->assertSame(1, EmailSuppression::query()->where('email', 'u@example.com')->count(), 'one row per address');
    }

    public function test_the_log_screen_filter_shows_these_as_problems(): void
    {
        config(['services.brevo.webhook_secret' => 'brevo-secret']);
        $this->hook(['event' => 'blocked', 'email' => 'b@example.com'])->assertOk();
        EmailLog::create(['mailable' => 'X', 'to_email' => 'ok@example.com', 'status' => 'sent', 'created_at' => now()]);

        $admin = User::factory()->create(['is_superadmin' => true]);
        $this->actingAs($admin)->getJson('/api/v1/superadmin/email-log?status=problem')->assertOk()
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.items.0.status', 'blocked');
    }
}
