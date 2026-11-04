<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** A plain-text warning to the platform owner that the bot or WhatsApp needs attention. */
class BotAlertMail extends Mailable
{
    /** @param  array<int, string>  $messages */
    public function __construct(public array $messages, public string $environment) {}

    public function envelope(): Envelope
    {
        $n = count($this->messages);

        return new Envelope(subject: "[OrderPilot {$this->environment}] {$n} problem".($n === 1 ? '' : 's').' need attention');
    }

    public function content(): Content
    {
        $body = "OrderPilot noticed:\n\n".implode("\n\n", array_map(fn ($m) => '- '.$m, $this->messages))
            ."\n\nThe same problem is mailed again after ".\App\Domain\Agent\BotAlertService::COOLDOWN_HOURS." hours if it is still there.\nCheck: SuperAdmin > AI Monitoring, or run: php artisan bot:health";

        return new Content(text: 'mail.plain', with: ['body' => $body]);
    }
}
