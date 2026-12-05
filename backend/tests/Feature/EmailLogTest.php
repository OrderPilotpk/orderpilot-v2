<?php

namespace Tests\Feature;

use App\Mail\ResetPasswordMail;
use App\Models\EmailLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** The e-mail log (Phase 2b): every mail that leaves is a line; a failed queued mail is a line; never a body, link or code. */
class EmailLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_mail_that_leaves_is_logged_without_its_code_or_body(): void
    {
        config(['mail.default' => 'array']);

        Mail::to('Owner@Example.com')->sendNow(new ResetPasswordMail('483920', 'Ebad', 'owner@example.com'));

        $row = EmailLog::query()->sole();
        $this->assertSame(['ResetPasswordMail', 'owner@example.com', 'sent'], [$row->mailable, $row->to_email, $row->status]);
        $this->assertSame('Reset your OrderPilot password', $row->subject);
        $this->assertNotNull($row->message_id);
        $this->assertStringNotContainsString('483920', json_encode($row->getAttributes()), 'a reset code is a credential and is never logged');
    }

    public function test_a_queued_mail_that_gave_up_is_logged_as_failed(): void
    {
        (new ResetPasswordMail('483920', 'Ebad', 'owner@example.com'))->failed(new \RuntimeException('Connection refused'));

        $row = EmailLog::query()->sole();
        $this->assertSame(['failed', 'owner@example.com', 'ResetPasswordMail'], [$row->status, $row->to_email, $row->mailable]);
        $this->assertStringContainsString('Connection refused', $row->error);
        $this->assertStringNotContainsString('483920', json_encode($row->getAttributes()));
    }

    public function test_only_a_superadmin_can_read_the_log_and_it_filters_by_status_and_address(): void
    {
        EmailLog::create(['mailable' => 'VerifyEmailMail', 'to_email' => 'a@example.com', 'status' => 'sent', 'created_at' => now()]);
        EmailLog::create(['mailable' => 'VerifyEmailMail', 'to_email' => 'b@example.com', 'status' => 'failed', 'error' => 'x', 'created_at' => now()]);

        $this->actingAs(User::factory()->create(['is_superadmin' => false]))->getJson('/api/v1/superadmin/email-log')->assertForbidden();

        $admin = User::factory()->create(['is_superadmin' => true]);
        $this->actingAs($admin)->getJson('/api/v1/superadmin/email-log')->assertOk()->assertJsonPath('data.total', 2);
        $this->actingAs($admin)->getJson('/api/v1/superadmin/email-log?status=failed')->assertOk()
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.items.0.to_email', 'b@example.com');
        $this->actingAs($admin)->getJson('/api/v1/superadmin/email-log?email=A@exam')->assertOk()
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.items.0.to_email', 'a@example.com');
    }

    public function test_lines_older_than_ninety_days_are_pruned_and_newer_ones_stay(): void
    {
        EmailLog::create(['mailable' => 'old', 'to_email' => 'o@example.com', 'status' => 'sent', 'created_at' => now()->subDays(91)]);
        EmailLog::create(['mailable' => 'new', 'to_email' => 'n@example.com', 'status' => 'sent', 'created_at' => now()->subDays(89)]);

        $this->artisan('model:prune', ['--model' => [EmailLog::class]])->assertSuccessful();

        $this->assertSame(['new'], EmailLog::query()->pluck('mailable')->all());
    }
}
