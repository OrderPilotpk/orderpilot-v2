<?php

namespace App\Mail;

use App\Services\AuthService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ResetPasswordMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /** Sent by the queue worker, never inside the web request; three tries, a pause between them, and only after the database commit. */
    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(
        public string $resetCode,
        public string $userName,
        public string $userEmail = ''
    ) {
        $this->afterCommit = true;
    }

    /** Called by the queue when every try failed: the e-mail log keeps a line so SuperAdmin can see it. */
    public function failed(\Throwable $e): void
    {
        \App\Models\EmailLog::recordFailed(static::class, $this->userEmail, $e);
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Reset your OrderPilot password',
            replyTo: [new \Illuminate\Mail\Mailables\Address((string) config('commercial_notifications.support_email'), 'OrderPilot Support')],
        );
    }

    public function content(): Content
    {
        $baseUrl = $this->frontendBase();
        $resetUrl = $this->userEmail !== ''
            ? $baseUrl.'/forgot-password?email='.urlencode($this->userEmail).'&code='.urlencode($this->resetCode)
            : null;
        $minutes = AuthService::PASSWORD_RESET_CODE_MINUTES;
        $paragraph = 'We received a request to reset your OrderPilot password. '.($resetUrl !== null
            ? 'Use the button below, or enter this 6-digit code.'
            : 'Enter this 6-digit code to continue.');
        $note = 'This link and code are valid for '.$minutes.' minutes. If you did not request a password reset, you can ignore this email.';

        return new Content(
            view: 'mail.auth',
            text: 'mail.plain',
            with: [
                'body' => implode("\n\n", array_filter([
                    'Hi '.$this->userName.',',
                    $paragraph,
                    'Code: '.$this->resetCode,
                    $resetUrl !== null ? 'Reset your password: '.$resetUrl : null,
                    $note,
                ])),
                'heading' => 'Reset your password',
                'bold' => array_values(array_filter([(string) $this->userName])),
                'greeting' => 'Hi '.$this->userName.',',
                'paragraphs' => [$paragraph],
                'code' => $this->resetCode,
                'buttonLabel' => 'Reset password',
                'buttonUrl' => $resetUrl,
                'note' => $note,
                'reason' => 'You are receiving this because a password reset was requested for your OrderPilot account.',
                'mascotUrl' => $baseUrl.'/brand/mascot.png',
            ],
        );
    }

    /** The dashboard address the links point to (unchanged logic: staging and production never fall back to localhost). */
    private function frontendBase(): string
    {
        $baseUrl = config('app.frontend_url') ?? env('FRONTEND_URL');
        $appUrl = (string) (config('app.url') ?? env('APP_URL', ''));

        $isStaging = app()->environment('staging')
            || str_contains($appUrl, 'staging')
            || (is_string($baseUrl) && str_contains($baseUrl, 'staging'));

        $isProduction = app()->environment('production')
            || (str_contains($appUrl, 'orderpilot.pk') && ! $isStaging)
            || (is_string($baseUrl) && str_contains($baseUrl, 'orderpilot.pk') && ! $isStaging);

        if ($isStaging && (empty($baseUrl) || str_contains($baseUrl, 'localhost') || str_contains($baseUrl, '127.0.0.1'))) {
            $baseUrl = 'https://staging.orderpilot.pk';
        } elseif ($isProduction && (empty($baseUrl) || str_contains($baseUrl, 'localhost') || str_contains($baseUrl, '127.0.0.1'))) {
            $baseUrl = 'https://app.orderpilot.pk';
        } elseif (empty($baseUrl)) {
            $baseUrl = ! empty($appUrl)
                ? str_replace(['-api.orderpilot.pk', 'api.orderpilot.pk'], ['.orderpilot.pk', 'app.orderpilot.pk'], $appUrl)
                : 'https://app.orderpilot.pk';
        }
        return rtrim($baseUrl, '/');
    }
}
