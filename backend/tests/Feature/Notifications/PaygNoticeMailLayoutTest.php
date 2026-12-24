<?php

namespace Tests\Feature\Notifications;

use App\Domain\CommercialBilling\Notifications\MetaAllowanceNoticeDetector;
use App\Domain\CommercialBilling\Notifications\TrialNoticeDetector;
use App\Domain\CommercialBilling\Notifications\WalletNoticeDetector;
use App\Mail\PaygNoticeMail;
use Tests\TestCase;

/** The billing notice is a proper HTML email: restaurant name in the subject, a button to Wallet & Billing, a plain-text part, safe text. */
class PaygNoticeMailLayoutTest extends TestCase
{
    private function mail(string $business = 'Turkish Hub'): PaygNoticeMail
    {
        return new PaygNoticeMail(
            TrialNoticeDetector::D2,
            ['trial_ends_at' => '2026-12-09T09:00:00+00:00', 'timezone' => 'Asia/Karachi', 'needs_top_up' => true],
            $business,
            'delivery-1',
        );
    }

    public function test_the_subject_starts_with_the_restaurant_name(): void
    {
        $mail = $this->mail();

        $mail->assertHasSubject('Turkish Hub: Your OrderPilot free trial ends on 9 Dec 2026, 2:00 pm PKT');
    }

    public function test_the_html_part_has_the_heading_the_wording_and_a_button_to_wallet_and_billing(): void
    {
        $html = $this->mail()->render();

        $this->assertStringContainsString('<!DOCTYPE html>', $html);
        $this->assertStringContainsString('Your OrderPilot free trial ends on 9 Dec 2026, 2:00 pm PKT', $html);
        $this->assertStringContainsString('The free trial of <strong style="color: #18181b;">Turkish Hub</strong> ends on 9 Dec 2026, 2:00 pm PKT.', $html);
        $this->assertMatchesRegularExpression('#<a href="https?://[^"]+/billing"[^>]*>Open Wallet &amp; Billing</a>#', $html);
        $this->assertStringContainsString('cannot be switched off', $html);
    }

    public function test_it_has_the_logo_a_small_facts_table_and_the_support_address(): void
    {
        $html = $this->mail()->render();

        $this->assertMatchesRegularExpression('#<img src="https?://[^"]+/brand/logo\.png" alt="OrderPilot"#', $html);
        $this->assertStringContainsString('Hi <strong style="color: #18181b;">Turkish Hub</strong>,', $html);
        $this->assertMatchesRegularExpression('#Restaurant</td>\s*<td[^>]*>Turkish Hub</td>#', $html);
        $this->assertMatchesRegularExpression('#Trial ends</td>\s*<td[^>]*>9 Dec 2026, 2:00 pm PKT</td>#', $html);
        $this->assertStringContainsString('mailto:contact@orderpilot.pk', $html);
        $withoutDate = new PaygNoticeMail(WalletNoticeDetector::INSUFFICIENT, ['timezone' => 'Asia/Karachi'], 'Turkish Hub', 'delivery-2');
        $this->assertStringNotContainsString('<table', $withoutDate->render(), 'a notice with no exact date has no facts table');
    }

    public function test_the_meta_free_message_notice_sends_the_owner_to_the_meta_payment_page(): void
    {
        $mail = new PaygNoticeMail(MetaAllowanceNoticeDetector::A80, ['observed_service_messages' => 800, 'allowance' => 1000, 'timezone' => 'Asia/Karachi'], 'Turkish Hub', 'delivery-meta');
        $html = $mail->render();

        $this->assertStringContainsString('Add payment method', $html);
        $this->assertStringContainsString('https://business.facebook.com/latest/billing_hub/payment_methods/', $html);
        $this->assertStringContainsString('payment method', $mail->envelope()->subject);
    }

    public function test_there_is_a_plain_text_part_with_the_link_written_out(): void
    {
        $mail = $this->mail();

        $mail->assertSeeInText('The free trial of Turkish Hub ends on');
        $mail->assertSeeInText('/billing');
    }

    public function test_a_restaurant_name_with_markup_is_shown_as_text_never_as_html(): void
    {
        $html = $this->mail('<script>alert(1)</script> Cafe')->render();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; Cafe', $html);
    }
}
