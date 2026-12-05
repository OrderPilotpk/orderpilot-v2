<?php

namespace App\Mail;

use App\Models\User;
use App\Services\AuthService;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** The sign-up verification e-mail, in the centered auth layout (mail.auth, with the mascot) plus a plain-text part. */
class VerifyEmailMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $user,
        public string $verificationUrl
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Verify your OrderPilot email address',
        );
    }

    public function content(): Content
    {
        $paragraph = 'Thanks for signing up for OrderPilot. Please verify your email address to confirm that it is yours.';
        $note = 'This verification link will expire in 60 minutes.';

        return new Content(
            view: 'mail.auth',
            text: 'mail.plain',
            with: [
                'body' => 'Hi '.$this->user->name.",\n\n".$paragraph."\n\nVerify your email address: ".$this->verificationUrl."\n\n".$note,
                'heading' => 'Verify your email address',
                'greeting' => 'Hi '.$this->user->name.',',
                'paragraphs' => [$paragraph],
                'buttonLabel' => 'Verify email address',
                'buttonUrl' => $this->verificationUrl,
                'note' => $note,
                'reason' => 'You are receiving this because someone signed up for OrderPilot with this email address. If it was not you, you can ignore this email.',
                'mascotUrl' => rtrim(app(AuthService::class)->resolveFrontendUrl(), '/').'/brand/mascot.png',
            ],
        );
    }
}
