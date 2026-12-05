<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>{{ $heading }}</title>
</head>
@php
    $boldTerms = array_values(array_filter((array) ($bold ?? []), fn ($t) => is_string($t) && $t !== ''));
    // Escape first, then wrap the chosen words in <strong>: the text can never inject markup.
    $bolden = function (string $text) use ($boldTerms): string {
        $out = e($text);
        foreach ($boldTerms as $term) {
            $out = str_replace(e($term), '<strong style="color: #18181b;">'.e($term).'</strong>', $out);
        }

        return $out;
    };
@endphp
<body style="margin: 0; padding: 0; background-color: #F3F5F4; font-family: 'Public Sans', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #3f3f46;">
    <div style="padding: 32px 16px;">
        <div style="max-width: 520px; margin: 0 auto; background-color: #FFFFFF; border: 1px solid #DDE3E1; border-radius: 12px;">
            <div style="padding: 28px 32px 20px;">
                <img src="{{ $logoUrl }}" alt="OrderPilot" width="128" style="display: block; border: 0; height: auto; width: 128px;">
            </div>
            <div style="margin: 0 32px; height: 0; line-height: 0; font-size: 0; border-top: 1px solid #D1D1D4; border-top: 1px solid rgba(24, 24, 27, 0.2);"></div>

            <div style="padding: 28px 32px;">
                <h1 style="font-size: 22px; line-height: 1.3; font-weight: 600; color: #18181b; margin: 0 0 20px;">{{ $heading }}</h1>

                @if (! empty($greeting))
                    <p style="font-size: 15px; line-height: 1.6; color: #3f3f46; margin: 0 0 14px;">{!! $bolden($greeting) !!}</p>
                @endif
                @foreach ($paragraphs as $paragraph)
                    <p style="font-size: 15px; line-height: 1.6; color: #3f3f46; margin: 0 0 14px;">{!! nl2br($bolden($paragraph)) !!}</p>
                @endforeach

                @if (! empty($code))
                    <div style="margin: 20px 0 4px; text-align: center;">
                        <div style="display: inline-block; font-size: 26px; font-weight: 600; letter-spacing: 6px; color: #18181b; padding: 10px 22px; border: 1px solid #D1D1D4; border: 1px solid rgba(24, 24, 27, 0.2); border-radius: 8px;">{{ $code }}</div>
                    </div>
                @endif

                @if (! empty($details))
                    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border: 1px solid #D1D1D4; border: 1px solid rgba(24, 24, 27, 0.2); border-radius: 8px; border-collapse: separate; margin: 20px 0 4px;">
                        @foreach ($details as $label => $value)
                            <tr>
                                <td style="padding: 12px 16px; font-size: 14px; color: #3f3f46; width: 38%; vertical-align: top;{{ $loop->first ? '' : ' border-top: 1px solid #D1D1D4; border-top: 1px solid rgba(24, 24, 27, 0.2);' }}">{{ $label }}</td>
                                <td style="padding: 12px 16px; font-size: 14px; font-weight: 600; color: #18181b; vertical-align: top;{{ $loop->first ? '' : ' border-top: 1px solid #D1D1D4; border-top: 1px solid rgba(24, 24, 27, 0.2);' }}">{{ $value }}</td>
                            </tr>
                        @endforeach
                    </table>
                @endif

                @if (! empty($buttonUrl))
                    <div style="margin: 24px 0 8px;">
                        <a href="{{ $buttonUrl }}" style="display: inline-block; background-color: #15803D; color: #FFFFFF; text-decoration: none; font-weight: 600; font-size: 15px; padding: 12px 24px; border-radius: 8px;">{{ $buttonLabel }}</a>
                    </div>
                    <p style="font-size: 12px; line-height: 1.5; color: #3f3f46; margin: 12px 0 0; word-break: break-all;">If the button does not work, copy this link into your browser: <a href="{{ $buttonUrl }}" style="color: #15803D;">{{ $buttonUrl }}</a></p>
                @endif
                @if (! empty($note))
                    <p style="font-size: 13px; line-height: 1.5; color: #3f3f46; margin: 16px 0 0;">{{ $note }}</p>
                @endif
            </div>

            <div style="margin: 0 32px; height: 0; line-height: 0; font-size: 0; border-top: 1px solid #D1D1D4; border-top: 1px solid rgba(24, 24, 27, 0.2);"></div>
            <div style="padding: 20px 32px 24px; font-size: 12px; line-height: 1.6; color: #3f3f46;">
                <div style="margin: 0 0 8px;">Questions? Write to <a href="mailto:{{ $supportEmail }}" style="color: #15803D;">{{ $supportEmail }}</a> and our team will help.</div>
                <div>{{ $reason }}</div>
                @if (! empty($unsubscribeUrl))
                    <div style="margin-top: 6px;">{{ $unsubscribeNote }} <a href="{{ $unsubscribeUrl }}" style="color: #15803D;">Unsubscribe</a></div>
                @endif
                <div style="margin-top: 8px;">&copy; {{ date('Y') }} OrderPilot</div>
            </div>
        </div>
    </div>
</body>
</html>
