<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ResetPasswordMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $resetCode,
        public string $userName
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'OrderPilot - Your Password Reset Code',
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
        $escapedCode = htmlspecialchars($this->resetCode);
        $escapedName = htmlspecialchars($this->userName);
        $year = date('Y');

        return <<<HTML
        <div style="font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; max-width: 500px; margin: 0 auto; padding: 24px; border: 1px solid #e2e8f0; border-radius: 16px; background-color: #ffffff;">
            <div style="text-align: center; margin-bottom: 24px;">
                <h2 style="color: #0f172a; margin: 0; font-size: 24px; font-weight: 800; tracking-tight: -0.02em;">OrderPilot</h2>
                <p style="color: #64748b; font-size: 13px; margin-top: 4px;">Smart Orders. Simplified.</p>
            </div>
            <div style="padding: 24px; background-color: #f8fafc; border-radius: 12px; border: 1px solid #f1f5f9; text-align: center;">
                <h3 style="color: #0f172a; margin-top: 0; font-size: 18px; font-weight: 700;">Password Reset Code</h3>
                <p style="color: #334155; font-size: 14px; margin-bottom: 12px;">Hello {$escapedName},</p>
                <p style="color: #475569; font-size: 14px; margin-bottom: 20px;">Use the 6-digit verification code below to reset your OrderPilot account password:</p>
                <div style="font-size: 32px; font-weight: 800; letter-spacing: 8px; color: #0284c7; background: #ffffff; padding: 14px 28px; border: 2px dashed #38bdf8; border-radius: 12px; display: inline-block; margin: 8px 0 20px 0;">
                    {$escapedCode}
                </div>
                <p style="color: #64748b; font-size: 12px; margin: 0;">This code is valid for <strong>60 minutes</strong>. If you did not request a password reset, please ignore this email.</p>
            </div>
            <p style="color: #94a3b8; font-size: 11px; text-align: center; margin-top: 24px;">
                &copy; {$year} OrderPilot. All rights reserved.
            </p>
        </div>
HTML;
    }
}
