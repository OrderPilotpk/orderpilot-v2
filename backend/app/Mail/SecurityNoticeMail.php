<?php

namespace App\Mail;

use App\Services\AuthService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * A security notice: something on the account changed and the owner should be able to react if it was not them. Required mail (no
 * unsubscribe, no List-Unsubscribe header). It states only what happened and when, never a password, code or link that signs anyone in.
 * Two kinds today: `password_changed` (to that person) and `whatsapp_disconnected` (a person disconnected WhatsApp from the dashboard).
 */
class SecurityNoticeMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public const PASSWORD_CHANGED = 'password_changed';

    public const WHATSAPP_DISCONNECTED = 'whatsapp_disconnected';

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    /** @param  string  $actorName  who did it (the person's name), $businessName only for the WhatsApp kind */
    public function __construct(
        public string $kind,
        public string $toEmail,
        public string $personName,
        public string $whenText,
        public ?string $businessName = null,
        public ?string $actorName = null,
    ) {
        $this->afterCommit = true;
    }

    public function failed(Throwable $e): void
    {
        \App\Models\EmailLog::recordFailed(static::class, $this->toEmail, $e);
    }

    public function envelope(): Envelope
    {
        $subject = $this->kind === self::PASSWORD_CHANGED
            ? 'Your OrderPilot password was changed'
            : ($this->businessName ?? 'Your restaurant').': WhatsApp was disconnected';

        return new Envelope(subject: $subject, replyTo: [new Address((string) config('commercial_notifications.support_email'), 'OrderPilot Support')]);
    }

    public function content(): Content
    {
        $frontend = rtrim(app(AuthService::class)->resolveFrontendUrl(), '/');
        $support = (string) config('commercial_notifications.support_email');
        if ($this->kind === self::PASSWORD_CHANGED) {
            $heading = 'Your password was changed';
            $paragraphs = [
                'The password of your OrderPilot account was changed on '.$this->whenText.'.',
                'If this was you, you do not need to do anything. If it was not you, reset your password now and write to '.$support.'.',
            ];
            $label = 'Reset my password';
            $url = $frontend.'/forgot-password';
            $reason = 'You are receiving this because the password of your OrderPilot account changed. Security messages are part of your account, so they cannot be switched off.';
            $bold = [$this->personName];
        } else {
            $who = $this->actorName !== null && $this->actorName !== '' ? $this->actorName : 'A team member';
            $heading = 'WhatsApp was disconnected';
            $paragraphs = [
                $who.' disconnected the WhatsApp number of '.$this->businessName.' from OrderPilot on '.$this->whenText.'.',
                'Customers cannot reach you or the assistant on WhatsApp, and WhatsApp orders stop, until the number is connected again. If this was not planned, connect it again in Settings and check who has access to the account.',
            ];
            $label = 'Open Settings';
            $url = $frontend.'/settings';
            $reason = 'You are receiving this because you are an owner of '.$this->businessName.' on OrderPilot. Security messages are part of your account, so they cannot be switched off.';
            $bold = array_values(array_filter([(string) $this->businessName, (string) $this->actorName]));
        }

        return new Content(
            view: 'mail.message',
            text: 'mail.plain',
            with: [
                'body' => implode("\n\n", $paragraphs)."\n\n".$label.': '.$url,
                'heading' => $heading,
                'greeting' => 'Hi '.$this->personName.',',
                'bold' => array_values(array_filter(array_merge([$this->personName], $bold))),
                'paragraphs' => $paragraphs,
                'details' => [],
                'buttonLabel' => $label,
                'buttonUrl' => $url,
                'reason' => $reason,
                'logoUrl' => $frontend.'/brand/logo.png',
                'supportEmail' => $support,
            ],
        );
    }
}
