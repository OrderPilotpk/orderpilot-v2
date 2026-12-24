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
    <div style="padding: 40px 16px;">
        <div style="max-width: 520px; margin: 0 auto; background-color: #FFFFFF; border-radius: 20px; padding: 40px 40px 32px; text-align: center;">
            <img src="{{ $mascotUrl }}" alt="OrderPilot" width="120" style="display: block; border: 0; height: auto; width: 120px; margin: 0 auto 24px;">

            <h1 style="font-size: 24px; line-height: 1.3; font-weight: 600; color: #18181b; margin: 0 0 16px;">{{ $heading }}</h1>

            @if (! empty($greeting))
                <p style="font-size: 15px; line-height: 1.6; color: #3f3f46; margin: 0 0 12px;">{!! $bolden($greeting) !!}</p>
            @endif

            @foreach ($paragraphs as $paragraph)
                <p style="font-size: 15px; line-height: 1.6; color: #3f3f46; margin: 0 0 16px;">{!! $bolden($paragraph) !!}</p>
            @endforeach

            @if (! empty($code))
                <div style="margin: 24px 0; padding: 18px 16px; background-color: #E6F4EA; border: 1px solid #BFE0C9; border-radius: 12px; font-size: 30px; line-height: 1.2; font-weight: 700; letter-spacing: 8px; color: #15803D;">{{ $code }}</div>
            @endif

            @if (! empty($buttonUrl))
                <div style="margin: 24px 0 8px;">
                    <a href="{{ $buttonUrl }}" style="display: inline-block; background-color: #15803D; color: #FFFFFF; text-decoration: none; font-weight: 600; font-size: 15px; padding: 12px 28px; border-radius: 8px;">{{ $buttonLabel }}</a>
                </div>
                <p style="font-size: 12px; line-height: 1.5; color: #3f3f46; margin: 14px 0 0; word-break: break-all;">If the button does not work, copy this link into your browser:<br><a href="{{ $buttonUrl }}" style="color: #15803D;">{{ $buttonUrl }}</a></p>
            @endif

            @if (! empty($note))
                <p style="font-size: 14px; line-height: 1.6; color: #3f3f46; margin: 20px 0 0;">{{ $note }}</p>
            @endif

            <div style="height: 0; line-height: 0; font-size: 0; margin: 28px 0 20px; border-top: 1px solid #D1D1D4; border-top: 1px solid rgba(24, 24, 27, 0.2);"></div>

            <p style="font-size: 12px; line-height: 1.6; color: #3f3f46; margin: 0 0 6px;">{{ $reason }}</p>
            <p style="font-size: 12px; line-height: 1.6; color: #3f3f46; margin: 0;">&copy; {{ date('Y') }} OrderPilot. All rights reserved.</p>
        </div>
    </div>
</body>
</html>
