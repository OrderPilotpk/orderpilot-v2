<?php

namespace App\Mail;

use App\Domain\CommercialBilling\Notifications\ConnectionNoticeDetector;
use App\Domain\CommercialBilling\Notifications\MetaAllowanceNoticeDetector;
use App\Domain\CommercialBilling\Notifications\NoticeCopy;
use App\Domain\CommercialBilling\Notifications\OnboardingNoticeDetector;
use App\Models\EmailPreference;
use App\Services\AuthService;
use Illuminate\Support\Facades\URL;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Symfony\Component\Mime\Email;

/**
 * A PAYG billing notice: an HTML email (the same look as the verification email) with a plain-text part and a button to Wallet & Billing.
 * The wording comes from NoticeCopy (trial wording approved as D2; wallet, access and Meta wording provisional). Sending is still gated by
 * the notification mode and the email switch, so building this class changes nothing until an owner turns those on.
 */
class PaygNoticeMail extends Mailable
{
    /** @param  array<string, mixed>  $facts */
    public function __construct(public string $kind, public array $facts, public string $businessName, public string $deliveryId, public ?string $recipientUserId = null) {}

    private function optional(): bool
    {
        return in_array($this->kind, OnboardingNoticeDetector::KINDS, true) && $this->recipientUserId !== null;
    }

    /** A signed link that needs no login and never expires; it opens a page with a confirm button, so a mail scanner cannot unsubscribe anyone. */
    public function unsubscribeUrl(): ?string
    {
        return $this->optional() ? URL::signedRoute('email.unsubscribe', ['user' => $this->recipientUserId, 'category' => EmailPreference::ONBOARDING]) : null;
    }

    /** @return array{0: string, 1: string} the button label and where it goes, for an onboarding mail */
    private function onboardingButton(string $frontend): array
    {
        $step = $this->kind === OnboardingNoticeDetector::NEXT_STEP ? ($this->facts['step'] ?? 'menu')
            : (! ($this->facts['menu_done'] ?? false) ? 'menu' : (! ($this->facts['whatsapp_done'] ?? false) ? 'whatsapp' : null));
        if (in_array($this->kind, [OnboardingNoticeDetector::WELCOME, OnboardingNoticeDetector::NEXT_STEP], true) && $step !== null) {
            return $step === 'whatsapp' ? ['Connect WhatsApp', $frontend.'/settings'] : ['Add your menu', $frontend.'/menu'];
        }

        return [$this->kind === OnboardingNoticeDetector::CHECKIN ? 'Open OrderPilot' : 'Get my store link', $frontend.'/'];
    }

    public function envelope(): Envelope
    {
        // The restaurant name first, so an owner with several restaurants knows at once which one this is about.
        return new Envelope(subject: $this->businessName.': '.NoticeCopy::subject($this->kind, $this->facts), replyTo: [new \Illuminate\Mail\Mailables\Address((string) config('commercial_notifications.support_email'), 'OrderPilot Support')]);
    }

    public function content(): Content
    {
        $body = NoticeCopy::body($this->kind, $this->facts, $this->businessName);
        // A connection notice sends the owner to Settings (where WhatsApp is connected); every other notice goes to Wallet & Billing.
        $connection = in_array($this->kind, ConnectionNoticeDetector::KINDS, true);
        $metaPayment = in_array($this->kind, MetaAllowanceNoticeDetector::KINDS, true);
        $label = $metaPayment ? 'Add payment method' : ($connection ? 'Open Settings' : 'Open Wallet & Billing');
        $frontend = rtrim(app(AuthService::class)->resolveFrontendUrl(), '/');
        [$onboardingLabel, $onboardingUrl] = $this->onboardingButton($frontend);
        $optional = in_array($this->kind, OnboardingNoticeDetector::KINDS, true);
        $label = $optional ? $onboardingLabel : $label;
        $billingUrl = $optional ? $onboardingUrl : ($metaPayment ? (string) config('commercial_notifications.meta.billing_hub_url') : $frontend.($connection ? '/settings' : '/billing'));

        return new Content(
            view: 'mail.message',
            text: 'mail.plain',
            with: [
                // The plain-text part: the same words, and the link written out.
                'body' => $body."\n\n".$label.': '.$billingUrl.($this->unsubscribeUrl() !== null ? "\n\n".NoticeCopy::onboardingNote().' '.$this->unsubscribeUrl() : ''),
                'unsubscribeUrl' => $this->unsubscribeUrl(),
                'unsubscribeNote' => $optional ? NoticeCopy::onboardingNote() : null,
                'heading' => NoticeCopy::subject($this->kind, $this->facts),
                'paragraphs' => array_values(array_filter(array_map('trim', explode("\n\n", $body)), fn (string $p) => $p !== '')),
                'bold' => array_values(array_filter([(string) $this->businessName])),
                'greeting' => 'Hi '.$this->businessName.',',
                'businessName' => $this->businessName,
                'buttonLabel' => $label,
                // The logo is a file the dashboard already serves (an e-mail cannot load it from anywhere else), and a few facts as a small table.
                'logoUrl' => $frontend.'/brand/logo.png',
                'details' => NoticeCopy::detailRows($this->kind, $this->facts, $this->businessName),
                'supportEmail' => (string) config('commercial_notifications.support_email'),
                'reason' => 'You are receiving this because you are an owner of '.$this->businessName.' on OrderPilot. '.($optional ? 'This is an optional email.' : ($connection
                    ? 'Connection notices are part of your account, so they cannot be switched off.'
                    : 'Billing notices are part of your account, so they cannot be switched off.')),
                'buttonUrl' => $billingUrl,
            ],
        );
    }

    /** A stable Message-ID derived from the delivery lets mail systems collapse a rare re-send of the same delivery (plan 3.8.4). */
    public function build(): static
    {
        return $this->withSymfonyMessage(function (Email $message): void {
            $message->getHeaders()->remove('Message-ID');
            $message->getHeaders()->addIdHeader('Message-ID', $this->deliveryId.'@notices.orderpilot');
            if (($url = $this->unsubscribeUrl()) !== null) {
                $message->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$url.'>');
                $message->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            }
        });
    }
}
