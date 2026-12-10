<?php

namespace App\Mail;

use App\Services\AuthService;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Symfony\Component\Mime\Email;

/**
 * A monthly subscription notice (English or Urdu). Subject and body come from the approved copy (SubscriptionNoticeDeliveryGate); this
 * class only lays them out: sender from `commercial_billing.notices`, a button to the subscription page, and, for an invoice notice, the
 * payment instructions the invoice carried when it was issued (the SuperAdmin-configured receiving accounts). Right-to-left for Urdu.
 */
class SubscriptionNoticeMail extends Mailable
{
    private const STRINGS = [
        'en' => ['greeting' => 'Hi', 'button' => 'Open subscription', 'how_to_pay' => 'How to pay', 'questions' => 'Questions? Write to', 'reason' => 'You are receiving this because you manage :business on OrderPilot. Subscription notices are part of your account, so they cannot be switched off.', 'fallback' => 'If the button does not work, copy this link into your browser:', 'account' => 'Account', 'number' => 'Account number', 'iban' => 'IBAN', 'raast' => 'Raast ID', 'no_accounts' => 'Open the subscription page to see the payment details.', 'dir' => 'ltr'],
        'ur' => ['greeting' => 'السلام علیکم', 'button' => 'سبسکرپشن کھولیں', 'how_to_pay' => 'ادائیگی کا طریقہ', 'questions' => 'سوالات؟ ہمیں لکھیں:', 'reason' => 'آپ کو یہ پیغام اس لیے مل رہا ہے کہ آپ OrderPilot پر :business کا انتظام کرتے ہیں۔ سبسکرپشن نوٹس آپ کے اکاؤنٹ کا حصہ ہیں، اس لیے انہیں بند نہیں کیا جا سکتا۔', 'fallback' => 'اگر بٹن کام نہ کرے تو یہ لنک اپنے براؤزر میں کاپی کریں:', 'account' => 'اکاؤنٹ', 'number' => 'اکاؤنٹ نمبر', 'iban' => 'IBAN', 'raast' => 'راست آئی ڈی', 'no_accounts' => 'ادائیگی کی تفصیل دیکھنے کے لیے سبسکرپشن صفحہ کھولیں۔', 'dir' => 'rtl'],
    ];

    /**
     * @param  array{subject: string, body: string, locale: string}  $prepared
     * @param  list<array<string, mixed>>|null  $accounts  receiving accounts to print (invoice notices only), null for every other notice
     */
    public function __construct(public array $prepared, public string $businessName, public string $deliveryId, public ?array $accounts = null) {}

    private function strings(): array
    {
        return self::STRINGS[$this->prepared['locale']] ?? self::STRINGS['en'];
    }

    public function envelope(): Envelope
    {
        $from = (string) (config('commercial_billing.notices.from_address') ?: config('mail.from.address'));
        $replyTo = (string) (config('commercial_billing.notices.reply_to') ?: config('commercial_notifications.support_email'));

        return new Envelope(
            from: $from !== '' ? new Address($from, (string) config('commercial_billing.notices.from_name')) : null,
            replyTo: $replyTo !== '' ? [new Address($replyTo, 'OrderPilot Support')] : [],
            subject: $this->prepared['subject'],
        );
    }

    public function content(): Content
    {
        $t = $this->strings();
        $frontend = rtrim(app(AuthService::class)->resolveFrontendUrl(), '/');
        $url = $frontend.'/billing';
        $paragraphs = array_values(array_filter(array_map('trim', explode("\n\n", $this->prepared['body'])), fn (string $p) => $p !== ''));

        $plain = $t['greeting'].' '.$this->businessName."\n\n".implode("\n\n", $paragraphs);
        if ($this->accounts !== null) {
            $plain .= "\n\n".$t['how_to_pay'].":\n".($this->accounts === [] ? $t['no_accounts'] : implode("\n", array_map(fn (array $a) => '- '.implode(' | ', array_filter([$a['label'] ?? null, $a['provider_name'] ?? null, $a['account_title'] ?? null, $a['account_number'] ?? null, $a['iban'] ?? null, $a['raast_id'] ?? null])), $this->accounts)));
        }
        $plain .= "\n\n".$t['button'].': '.$url;

        return new Content(
            view: 'mail.subscription-notice',
            text: 'mail.plain',
            with: [
                'heading' => $this->prepared['subject'], 'paragraphs' => $paragraphs, 'businessName' => $this->businessName, 't' => $t,
                'locale' => $this->prepared['locale'], 'accounts' => $this->accounts, 'buttonUrl' => $url, 'logoUrl' => $frontend.'/brand/logo.png',
                'supportEmail' => (string) config('commercial_notifications.support_email'), 'reason' => str_replace(':business', $this->businessName, $t['reason']),
                'body' => $plain,
            ],
        );
    }

    /** A stable Message-ID derived from the delivery lets mail systems collapse a rare re-send of the same delivery. */
    public function build(): static
    {
        return $this->withSymfonyMessage(function (Email $message): void {
            $message->getHeaders()->remove('Message-ID');
            $message->getHeaders()->addIdHeader('Message-ID', $this->deliveryId.'@subscription-notices.orderpilot');
        });
    }
}
