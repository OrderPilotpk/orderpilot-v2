<?php

namespace App\Mail;

use App\Models\User;
use App\Services\AuthService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** The sign-up verification e-mail, in the centered auth layout (mail.auth, with the mascot) plus a plain-text part. */
class VerifyEmailMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /** Sent by the queue worker, never inside the web request; three tries, a pause between them, and only after the database commit. */
    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(
        public User $user,
        public string $verificationUrl,
        public ?string $businessName = null
    ) {
        $this->afterCommit = true;
    }

    /** Called by the queue when every try failed: the e-mail log keeps a line so SuperAdmin can see it. */
    public function failed(\Throwable $e): void
    {
        \App\Models\EmailLog::recordFailed(static::class, (string) $this->user->email, $e);
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->businessName !== null && $this->businessName !== ''
                ? 'Finish setting up '.$this->businessName.' on OrderPilot'
                : 'Confirm your email to finish setting up OrderPilot',
            replyTo: [new \Illuminate\Mail\Mailables\Address((string) config('commercial_notifications.support_email'), 'OrderPilot Support')],
        );
    }

    public function content(): Content
    {
        $hasName = $this->businessName !== null && $this->businessName !== '';
        $paragraph = $hasName
            ? 'Thanks for signing up '.$this->businessName.' on OrderPilot. Confirm that this email address is yours and your account is ready to be reviewed.'
            : 'Thanks for signing up for OrderPilot. Confirm that this email address is yours and your account is ready to be reviewed.';
        $note = 'This link will expire in 60 minutes.';

        return new Content(
            view: 'mail.auth',
            text: 'mail.plain',
            with: [
                'body' => 'Hi '.$this->user->name.",\n\n".$paragraph."\n\nConfirm your email address: ".$this->verificationUrl."\n\n".$note,
                'heading' => 'Welcome to OrderPilot',
                'greeting' => 'Hi '.$this->user->name.',',
                'paragraphs' => [$paragraph],
                'buttonLabel' => 'Confirm email address',
                'buttonUrl' => $this->verificationUrl,
                'note' => $note,
                'reason' => 'You are receiving this because someone signed up for OrderPilot with this email address. If it was not you, you can ignore this email.',
                'mascotUrl' => rtrim(app(AuthService::class)->resolveFrontendUrl(), '/').'/brand/mascot.png',
            ],
        );
    }
}
