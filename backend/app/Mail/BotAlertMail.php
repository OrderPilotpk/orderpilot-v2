<?php

namespace App\Mail;

use App\Services\AuthService;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** A warning to the platform owner that the bot or WhatsApp needs attention: the shared minimal layout plus a plain-text part. */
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
        $n = count($this->messages);
        $repeat = 'The same problem is mailed again after '.\App\Domain\Agent\BotAlertService::COOLDOWN_HOURS.' hours if it is still there.';
        $url = rtrim(app(AuthService::class)->resolveFrontendUrl(), '/').'/admin/ai-monitoring';
        $lines = array_map(fn ($m) => '- '.$m, $this->messages);

        return new Content(
            view: 'mail.message',
            text: 'mail.plain',
            with: [
                'body' => "OrderPilot noticed:

".implode("

", $lines)."

".$repeat."
Check: ".$url.' or run: php artisan bot:health',
                'heading' => $n.' problem'.($n === 1 ? '' : 's').' need'.($n === 1 ? 's' : '').' attention',
                'greeting' => '',
                'paragraphs' => [...$lines, $repeat],
                'details' => ['Environment' => $this->environment],
                'buttonLabel' => 'Open AI Monitoring',
                'buttonUrl' => $url,
                'reason' => 'You are receiving this because you look after OrderPilot ('.$this->environment.'). Platform alerts cannot be switched off.',
                'logoUrl' => rtrim(app(AuthService::class)->resolveFrontendUrl(), '/').'/brand/logo.png',
                'supportEmail' => (string) config('commercial_notifications.support_email'),
            ],
        );
    }
}
