<?php

namespace App\Mail;

use App\Services\AuthService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * The result of a wallet top-up, sent to the restaurant owners once SuperAdmin has decided it: received (credited to the wallet) or
 * not accepted (with the reason SuperAdmin wrote). Same minimal layout as the other notices. It states only the facts of the top-up;
 * the balance is never put in an e-mail.
 */
class TopUpDecisionMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    /** @param  'verified'|'rejected'  $decision */
    public function __construct(
        public string $decision,
        public string $businessName,
        public string $amountText,
        public string $reference,
        public ?string $reason = null,
        public string $toEmail = '',
    ) {
        $this->afterCommit = true;
    }

    public function failed(Throwable $e): void
    {
        \App\Models\EmailLog::recordFailed(static::class, $this->toEmail, $e);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->businessName.': '.($this->decision === 'verified'
            ? 'Your wallet top-up of '.$this->amountText.' was received'
            : 'Your wallet top-up of '.$this->amountText.' was not accepted'),
            replyTo: [new \Illuminate\Mail\Mailables\Address((string) config('commercial_notifications.support_email'), 'OrderPilot Support')]);
    }

    public function content(): Content
    {
        $frontend = rtrim(app(AuthService::class)->resolveFrontendUrl(), '/');
        $url = $frontend.'/billing';
        $received = $this->decision === 'verified';
        $paragraphs = $received
            ? ['We confirmed your payment of '.$this->amountText.' and added it to the wallet of '.$this->businessName.'. You can see it in Wallet & Billing.']
            : [
                'We could not accept your wallet top-up of '.$this->amountText.' for '.$this->businessName.'. Nothing was added to your wallet.',
                'Reason: '.($this->reason !== null && trim($this->reason) !== '' ? trim($this->reason) : 'not given'),
                'You can send the top-up again from Wallet & Billing with the correct payment proof and reference.',
            ];
        $label = $received ? 'Open Wallet & Billing' : 'Try the top-up again';

        return new Content(
            view: 'mail.message',
            text: 'mail.plain',
            with: [
                'body' => implode("\n\n", $paragraphs)."\n\n".$label.': '.$url,
                'heading' => $received ? 'Your top-up was received' : 'Your top-up was not accepted',
                'bold' => array_values(array_filter([(string) $this->businessName, (string) $this->amountText])),
                'greeting' => 'Hi '.$this->businessName.',',
                'businessName' => $this->businessName,
                'paragraphs' => $paragraphs,
                'details' => ['Restaurant' => $this->businessName, 'Amount' => $this->amountText, 'Payment reference' => $this->reference],
                'buttonLabel' => $label,
                'buttonUrl' => $url,
                'reason' => 'You are receiving this because you are an owner of '.$this->businessName.' on OrderPilot. Wallet messages are part of your account, so they cannot be switched off.',
                'logoUrl' => $frontend.'/brand/logo.png',
                'supportEmail' => (string) config('commercial_notifications.support_email'),
            ],
        );
    }
}
