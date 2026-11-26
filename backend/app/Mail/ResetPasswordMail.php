<?php

namespace App\Mail;

use App\Services\AuthService;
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
        public string $userName,
        public string $userEmail = ''
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'OrderPilot - Reset Your Password',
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
        $validMinutes = AuthService::PASSWORD_RESET_CODE_MINUTES;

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
        $baseUrl = rtrim($baseUrl, '/');
        $resetUrl = "{$baseUrl}/forgot-password?email=".urlencode($this->userEmail).'&code='.urlencode($this->resetCode);

        $buttonHtml = '';
        if (! empty($this->userEmail)) {
            $buttonHtml = <<<HTML
            <div style="margin: 24px 0; text-align: center;">
                <a href="{$resetUrl}" target="_blank" style="background-color: #0284c7; color: #ffffff; text-decoration: none; padding: 14px 32px; font-weight: 700; font-size: 15px; border-radius: 10px; display: inline-block; box-shadow: 0 2px 4px rgba(0,0,0,0.1);">
                    Reset Password
                </a>
            </div>
HTML;
        }

        return <<<HTML
        <div style="font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; max-width: 500px; margin: 0 auto; padding: 24px; border: 1px solid #e2e8f0; border-radius: 16px; background-color: #ffffff;">
            <div style="text-align: center; margin-bottom: 24px;">
                <h2 style="color: #0f172a; margin: 0; font-size: 24px; font-weight: 800; tracking-tight: -0.02em;">OrderPilot</h2>
                <p style="color: #64748b; font-size: 13px; margin-top: 4px;">Smart Orders. Simplified.</p>
            </div>
            <div style="padding: 24px; background-color: #f8fafc; border-radius: 12px; border: 1px solid #f1f5f9; text-align: center;">
                <h3 style="color: #0f172a; margin-top: 0; font-size: 18px; font-weight: 700;">Password Reset Request</h3>
                <p style="color: #334155; font-size: 14px; margin-bottom: 12px;">Hello {$escapedName},</p>
                <p style="color: #475569; font-size: 14px; margin-bottom: 16px;">We received a request to reset your OrderPilot password. Click the button below to reset your password:</p>
                
                {$buttonHtml}
                
                <p style="color: #64748b; font-size: 12px; margin-top: 20px; margin-bottom: 8px;">Or use the 6-digit verification code below:</p>
                <div style="font-size: 28px; font-weight: 800; letter-spacing: 6px; color: #0284c7; background: #ffffff; padding: 10px 24px; border: 2px dashed #38bdf8; border-radius: 10px; display: inline-block; margin: 4px 0 16px 0;">
                    {$escapedCode}
                </div>
                
                <p style="color: #64748b; font-size: 12px; margin: 0;">This link and code are valid for <strong>{$validMinutes} minutes</strong>. If you did not request a password reset, please ignore this email.</p>
            </div>
            <p style="color: #94a3b8; font-size: 11px; text-align: center; margin-top: 24px;">
                &copy; {$year} OrderPilot. All rights reserved.
            </p>
        </div>
HTML;
    }
}
