<?php

namespace Tests\Feature;

use App\Mail\ResetPasswordMail;
use App\Mail\VerifyEmailMail;
use App\Models\User;
use App\Services\AuthService;
use Tests\TestCase;

/** Sign-up verification and password reset use the shared minimal layout: logo, one button, plain-text part, escaped text. */
class AuthMailLayoutTest extends TestCase
{
    public function test_the_verification_mail_has_the_new_subject_logo_button_and_a_text_part(): void
    {
        $user = new User(['name' => 'Ebad Khan', 'email' => 'ebad@example.com']);
        $mail = new VerifyEmailMail($user, 'https://app.example.com/verify-email?id=1&signature=abc');

        $mail->assertHasSubject('Verify your email to finish setting up OrderPilot');
        $html = $mail->render();
        $this->assertMatchesRegularExpression('#<img src="https?://[^"]+/brand/mascot\.png" alt="OrderPilot"#', $html);
        $this->assertStringNotContainsString('/brand/logo.png', $html, 'the auth mails carry the mascot, not the wide logo');
        $this->assertMatchesRegularExpression('#<a href="https://app\.example\.com/verify-email\?id=1&amp;signature=abc"[^>]*>Verify email address</a>#', $html);
        $this->assertStringContainsString('expire in 60 minutes', $html);
        $this->assertStringContainsString('someone signed up for OrderPilot with this email address', $html);
        $this->assertStringNotContainsString('linear-gradient', $html, 'the old dark header is gone');
        $mail->assertSeeInText('Hi Ebad Khan,');
        $mail->assertSeeInText('Verify email address: https://app.example.com/verify-email?id=1&signature=abc');
    }

    public function test_the_verification_mail_names_the_restaurant_in_the_text_not_the_subject(): void
    {
        $user = new User(['name' => 'Ebad Khan', 'email' => 'ebad@example.com']);
        $mail = new VerifyEmailMail($user, 'https://app.example.com/verify-email?id=1', 'Burger Hub');

        $mail->assertHasSubject('Verify your email to finish setting up OrderPilot');
        $mail->assertSeeInText('Thanks for signing up Burger Hub on OrderPilot');
        $html = $mail->render();
        $this->assertStringContainsString('<strong style="color: #18181b;">Burger Hub</strong>', $html);
        $this->assertStringContainsString('<strong style="color: #18181b;">Ebad Khan</strong>', $html);
    }

    public function test_a_restaurant_name_with_markup_is_escaped_not_rendered(): void
    {
        $mail = new VerifyEmailMail(new User(['name' => 'A', 'email' => 'a@example.com']), 'https://app.example.com/v', '<script>x</script>');

        $html = $mail->render();
        $this->assertStringNotContainsString('<script>x</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $html);
    }

    public function test_the_reset_mail_has_the_code_the_button_and_the_validity(): void
    {
        $mail = new ResetPasswordMail('123456', 'Sam', 'sam@example.com');

        $mail->assertHasSubject('Reset your OrderPilot password');
        $html = $mail->render();
        $this->assertStringContainsString('123456', $html);
        $this->assertMatchesRegularExpression('#<a href="[^"]+/forgot-password\?email=sam%40example\.com&amp;code=123456"[^>]*>Reset password</a>#', $html);
        $this->assertStringContainsString('valid for '.AuthService::PASSWORD_RESET_CODE_MINUTES.' minutes', $html);
        $this->assertStringNotContainsString('60 minutes', $html);
        $mail->assertSeeInText('Code: 123456');
    }

    public function test_the_reset_mail_shows_the_person_name_in_bold(): void
    {
        $html = (new ResetPasswordMail('123456', 'Sam', 'sam@example.com'))->render();

        $this->assertStringContainsString('<strong style="color: #18181b;">Sam</strong>', $html);
    }

    public function test_a_reset_mail_without_an_address_has_no_button_but_still_the_code(): void
    {
        $html = (new ResetPasswordMail('654321', 'Sam'))->render();

        $this->assertStringContainsString('654321', $html);
        $this->assertStringNotContainsString('>Reset password</a>', $html);
    }

    public function test_the_platform_alert_mail_uses_the_notice_layout_and_keeps_its_subject(): void
    {
        $mail = new \App\Mail\BotAlertMail(['WhatsApp token refused for Turkish Hub.', 'AI cost spike.'], 'production');

        $mail->assertHasSubject('[OrderPilot production] 2 problems need attention');
        $html = $mail->render();
        $this->assertStringContainsString('2 problems need attention', $html);
        $this->assertStringContainsString('- WhatsApp token refused for Turkish Hub.', $html);
        $this->assertMatchesRegularExpression('#<a href="https?://[^"]+/admin/ai-monitoring"[^>]*>Open AI Monitoring</a>#', $html);
        $this->assertStringNotContainsString('Hi ,', $html);
        $mail->assertSeeInText('bot:health');
    }
}
