<?php

namespace App\Mail;

use App\Services\AuthService;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The daily summary for the platform owner: what happened in the last 24 hours and what still needs attention. */
class PlatformDigestMail extends Mailable
{
    /**
     * @param  array<string, string|int>  $figures  label => value, in display order
     * @param  array<int, string>  $problems  open problems right now (empty when all is well)
     */
    public function __construct(public array $figures, public array $problems, public string $environment, public string $dateText) {}

    public function envelope(): Envelope
    {
        $n = count($this->problems);

        return new Envelope(subject: "[OrderPilot {$this->environment}] Daily summary, {$this->dateText}".($n > 0 ? ": {$n} open problem".($n === 1 ? '' : 's') : ': all quiet'));
    }

    public function content(): Content
    {
        $frontend = rtrim(app(AuthService::class)->resolveFrontendUrl(), '/');
        $url = $frontend.'/admin';
        $lines = array_map(fn ($m) => '- '.$m, $this->problems);
        $paragraphs = $this->problems === []
            ? ['Nothing needs attention right now.']
            : ['Still open right now:', ...$lines];
        $plain = implode("\n\n", $paragraphs);
        foreach ($this->figures as $label => $value) {
            $plain .= "\n".$label.': '.$value;
        }

        return new Content(
            view: 'mail.message',
            text: 'mail.plain',
            with: [
                'body' => $plain."\n\nOpen the admin dashboard: ".$url,
                'heading' => 'Daily summary',
                'greeting' => '',
                'paragraphs' => $paragraphs,
                'details' => $this->figures,
                'buttonLabel' => 'Open admin dashboard',
                'buttonUrl' => $url,
                'reason' => 'You are receiving this once a day because you look after OrderPilot ('.$this->environment.'). Platform messages cannot be switched off.',
                'logoUrl' => $frontend.'/brand/logo.png',
                'supportEmail' => (string) config('commercial_notifications.support_email'),
            ],
        );
    }
}
