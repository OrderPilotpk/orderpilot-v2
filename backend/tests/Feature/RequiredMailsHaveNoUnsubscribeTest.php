<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\Notifications\OnboardingNoticeDetector;
use App\Mail\PaygNoticeMail;
use App\Mail\ResetPasswordMail;
use App\Mail\SecurityNoticeMail;
use App\Mail\TopUpDecisionMail;
use App\Mail\VerifyEmailMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Required mails (verification, password, top-up result, billing) never carry a List-Unsubscribe header from OrderPilot; only the optional onboarding mails do. */
class RequiredMailsHaveNoUnsubscribeTest extends TestCase
{
    use RefreshDatabase;

    private function headersOf(object $mailable): \Symfony\Component\Mime\Header\Headers
    {
        config(['mail.default' => 'array']);
        Mail::purge();
        Mail::to('owner@example.com')->send($mailable);

        return Mail::mailer()->getSymfonyTransport()->messages()->last()->getOriginalMessage()->getHeaders();
    }

    public function test_required_mails_have_no_list_unsubscribe_header(): void
    {
        $user = User::factory()->create(['name' => 'Sam', 'email' => 'owner@example.com']);
        $mails = [
            new VerifyEmailMail($user, 'https://app.example.com/verify', 'Burger Hub'),
            new ResetPasswordMail('123456', 'Sam', 'owner@example.com'),
            new SecurityNoticeMail(SecurityNoticeMail::PASSWORD_CHANGED, 'owner@example.com', 'Sam', '6 Dec 2026, 3:00 pm PKT'),
            new SecurityNoticeMail(SecurityNoticeMail::WHATSAPP_DISCONNECTED, 'owner@example.com', 'Sam', '6 Dec 2026, 3:00 pm PKT', 'Burger Hub', 'Ali'),
            new TopUpDecisionMail('verified', 'Burger Hub', 'PKR 1,500', 'REF-1', null, 'owner@example.com'),
            new PaygNoticeMail('payg_trial_d4', ['trial_ends_at' => '2026-12-25T09:00:00+00:00', 'timezone' => 'Asia/Karachi'], 'Burger Hub', 'delivery-1', (string) $user->id),
        ];

        foreach ($mails as $mail) {
            $headers = $this->headersOf($mail);
            $this->assertFalse($headers->has('List-Unsubscribe'), get_class($mail).' must not carry List-Unsubscribe');
            $this->assertFalse($headers->has('List-Unsubscribe-Post'), get_class($mail).' must not carry List-Unsubscribe-Post');
        }
    }

    public function test_an_onboarding_mail_does_carry_it(): void
    {
        $mail = new PaygNoticeMail(OnboardingNoticeDetector::SHARE_LINK, ['timezone' => 'Asia/Karachi'], 'Burger Hub', 'delivery-2', 'user-1');

        $headers = $this->headersOf($mail);

        $this->assertTrue($headers->has('List-Unsubscribe'));
        $this->assertSame('List-Unsubscribe=One-Click', $headers->get('List-Unsubscribe-Post')->getBodyAsString());
    }
}
