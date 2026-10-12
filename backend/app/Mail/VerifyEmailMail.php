<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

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
            subject: 'OrderPilot - Verify Your Email Address',
        );
    }

    public function content(): Content
    {
        return new Content(
            htmlString: $this->buildHtmlContent(),
        );
    }

    private function buildHtmlContent(): string
    {
        $escapedName = htmlspecialchars($this->user->name);
        $escapedUrl = htmlspecialchars($this->verificationUrl);
        $year = date('Y');

        return <<<HTML
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset="utf-8">
            <title>Verify Your Email Address</title>
        </head>
        <body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; background-color: #f8fafc; margin: 0; padding: 24px; color: #1e293b;">
            <div style="max-width: 520px; margin: 0 auto; background: #ffffff; border-radius: 16px; border: 1px solid #e2e8f0; overflow: hidden; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05);">
                <div style="background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%); padding: 32px 24px; text-align: center;">
                    <h1 style="color: #ffffff; margin: 0; font-size: 22px; font-weight: 800; letter-spacing: -0.5px;">OrderPilot</h1>
                    <p style="color: #94a3b8; margin: 6px 0 0; font-size: 13px;">Restaurant Automation &amp; Ordering Platform</p>
                </div>
                <div style="padding: 32px 28px;">
                    <h2 style="font-size: 18px; font-weight: 700; color: #0f172a; margin-top: 0; margin-bottom: 12px;">Verify your email address</h2>
                    <p style="font-size: 14px; line-height: 1.6; color: #475569; margin: 0 0 20px;">
                        Hello <strong>{$escapedName}</strong>,<br><br>
                        Thank you for registering with OrderPilot. Please verify your email address to confirm your account ownership.
                    </p>
                    <div style="margin: 28px 0; text-align: center;">
                        <a href="{$escapedUrl}" target="_blank" style="background-color: #16a34a; color: #ffffff; text-decoration: none; padding: 14px 32px; font-weight: 700; font-size: 15px; border-radius: 10px; display: inline-block; box-shadow: 0 2px 4px rgba(0,0,0,0.1);">
                            Verify Email Address
                        </a>
                    </div>
                    <p style="font-size: 12px; line-height: 1.5; color: #64748b; margin: 20px 0 0; text-align: center;">
                        This verification link will expire in 60 minutes.
                    </p>
                    <div style="margin-top: 24px; padding-top: 20px; border-top: 1px solid #f1f5f9; font-size: 11px; color: #94a3b8; line-height: 1.5;">
                        <p style="margin: 0 0 8px;">If you're having trouble clicking the button, copy and paste the following link into your browser:</p>
                        <p style="margin: 0; word-break: break-all; color: #0284c7;">{$escapedUrl}</p>
                    </div>
                </div>
                <div style="background-color: #f8fafc; padding: 16px 24px; text-align: center; border-top: 1px solid #e2e8f0; font-size: 12px; color: #94a3b8;">
                    &copy; {$year} OrderPilot. All rights reserved.
                </div>
            </div>
        </body>
        </html>
HTML;
    }
}
