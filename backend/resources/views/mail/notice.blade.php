<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $heading }}</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; background-color: #f8fafc; margin: 0; padding: 24px; color: #1e293b;">
    <div style="max-width: 520px; margin: 0 auto; background: #ffffff; border-radius: 16px; border: 1px solid #e2e8f0; overflow: hidden;">
        <div style="background: #0f172a; padding: 24px 28px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                <tr>
                    <td style="color: #ffffff; font-size: 20px; font-weight: 800; letter-spacing: -0.3px;">OrderPilot</td>
                    <td align="right" style="color: #94a3b8; font-size: 13px;">{{ $businessName }}<br>Billing</td>
                </tr>
            </table>
        </div>
        <div style="padding: 28px;">
            <h1 style="font-size: 18px; font-weight: 700; color: #0f172a; margin: 0 0 16px;">{{ $heading }}</h1>
            @foreach ($paragraphs as $paragraph)
                <p style="font-size: 14px; line-height: 1.6; color: #475569; margin: 0 0 14px;">{!! nl2br(e($paragraph)) !!}</p>
            @endforeach
            @if ($buttonUrl)
                <div style="margin: 24px 0 8px; text-align: center;">
                    <a href="{{ $buttonUrl }}" style="display: inline-block; background: #16a34a; color: #ffffff; text-decoration: none; font-weight: 700; font-size: 14px; padding: 12px 28px; border-radius: 10px;">{{ $buttonLabel }}</a>
                </div>
                <p style="font-size: 12px; line-height: 1.5; color: #94a3b8; margin: 14px 0 0; text-align: center; word-break: break-all;">If the button does not work, copy this link into your browser:<br><a href="{{ $buttonUrl }}" style="color: #2563eb;">{{ $buttonUrl }}</a></p>
            @endif
        </div>
        <div style="background: #f1f5f9; padding: 16px 28px; font-size: 12px; line-height: 1.5; color: #64748b;">
            You are receiving this because you are an owner of {{ $businessName }} on OrderPilot. Billing notices are part of your account, so they cannot be switched off.
        </div>
    </div>
</body>
</html>
