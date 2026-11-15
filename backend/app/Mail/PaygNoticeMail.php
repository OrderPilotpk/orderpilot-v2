<?php

namespace App\Mail;

use App\Domain\CommercialBilling\Notifications\NoticeCopy;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Symfony\Component\Mime\Email;

/** A plain-text PAYG billing notice. The wording is a PLACEHOLDER (see NoticeCopy): it is not approved for sending (D2). */
class PaygNoticeMail extends Mailable
{
    /** @param  array<string, mixed>  $facts */
    public function __construct(public string $kind, public array $facts, public string $businessName, public string $deliveryId) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: NoticeCopy::subject($this->kind, $this->facts));
    }

    public function content(): Content
    {
        return new Content(text: 'mail.plain', with: ['body' => NoticeCopy::body($this->kind, $this->facts, $this->businessName)]);
    }

    /** A stable Message-ID derived from the delivery lets mail systems collapse a rare re-send of the same delivery (plan 3.8.4). */
    public function build(): static
    {
        return $this->withSymfonyMessage(function (Email $message): void {
            $message->getHeaders()->remove('Message-ID');
            $message->getHeaders()->addIdHeader('Message-ID', $this->deliveryId.'@notices.orderpilot');
        });
    }
}
