<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $t['dir'] }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>{{ $heading }}</title>
</head>
<body style="margin: 0; padding: 0; background-color: #F3F5F4; font-family: 'Public Sans', 'Noto Nastaliq Urdu', 'Segoe UI', Arial, sans-serif; color: #3f3f46;">
    <div style="padding: 32px 16px;">
        <div style="max-width: 520px; margin: 0 auto; background-color: #FFFFFF; border: 1px solid #DDE3E1; border-radius: 12px;">
            <div style="padding: 28px 32px 20px;">
                <img src="{{ $logoUrl }}" alt="OrderPilot" width="128" style="display: block; border: 0; height: auto; width: 128px;">
            </div>
            <div style="padding: 8px 32px 28px;">
                <h1 style="font-size: 22px; line-height: 1.5; font-weight: 600; color: #18181b; margin: 0 0 20px;">{{ $heading }}</h1>
                <p style="font-size: 15px; line-height: 1.8; margin: 0 0 14px;">{{ $t['greeting'] }} <strong style="color: #18181b;">{{ $businessName }}</strong>,</p>
                @foreach ($paragraphs as $paragraph)
                    <p style="font-size: 15px; line-height: 1.8; margin: 0 0 14px;">{!! nl2br(e($paragraph)) !!}</p>
                @endforeach

                @if ($accounts !== null)
                    <h2 style="font-size: 16px; color: #18181b; margin: 22px 0 8px;">{{ $t['how_to_pay'] }}</h2>
                    @forelse ($accounts as $account)
                        <div style="border: 1px solid #D1D1D4; border-radius: 8px; padding: 12px 16px; margin: 0 0 10px; font-size: 14px; line-height: 1.7;">
                            <div style="font-weight: 600; color: #18181b;">{{ $account['label'] ?? '' }}@if (! empty($account['provider_name'])) · {{ $account['provider_name'] }}@endif</div>
                            @if (! empty($account['account_title']))<div>{{ $t['account'] }}: {{ $account['account_title'] }}</div>@endif
                            @if (! empty($account['account_number']))<div>{{ $t['number'] }}: <span dir="ltr">{{ $account['account_number'] }}</span></div>@endif
                            @if (! empty($account['iban']))<div>{{ $t['iban'] }}: <span dir="ltr">{{ $account['iban'] }}</span></div>@endif
                            @if (! empty($account['raast_id']))<div>{{ $t['raast'] }}: <span dir="ltr">{{ $account['raast_id'] }}</span></div>@endif
                            @if (! empty($account['instructions']))<div>{{ $account['instructions'] }}</div>@endif
                        </div>
                    @empty
                        <p style="font-size: 14px; margin: 0 0 10px;">{{ $t['no_accounts'] }}</p>
                    @endforelse
                @endif

                <div style="margin: 24px 0 8px;">
                    <a href="{{ $buttonUrl }}" style="display: inline-block; background-color: #15803D; color: #FFFFFF; text-decoration: none; font-weight: 600; font-size: 15px; padding: 12px 24px; border-radius: 8px;">{{ $t['button'] }}</a>
                </div>
                <p style="font-size: 12px; line-height: 1.6; margin: 12px 0 0; word-break: break-all;">{{ $t['fallback'] }} <a href="{{ $buttonUrl }}" style="color: #15803D;">{{ $buttonUrl }}</a></p>
            </div>
            <div style="border-top: 1px solid #D1D1D4; padding: 20px 32px 24px; font-size: 12px; line-height: 1.8; color: #3f3f46;">
                <div style="margin: 0 0 8px;">{{ $t['questions'] }} <a href="mailto:{{ $supportEmail }}" style="color: #15803D;">{{ $supportEmail }}</a></div>
                <div>{{ $reason }}</div>
                <div style="margin-top: 8px;">&copy; {{ date('Y') }} OrderPilot</div>
            </div>
        </div>
    </div>
</body>
</html>
