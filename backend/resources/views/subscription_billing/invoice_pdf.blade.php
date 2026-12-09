<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Invoice {{ $invoice['number'] }}</title>
    @include('subscription_billing._pdf_styles')
</head>
<body>
    <table class="head">
        <tr>
            <td><div class="brand">OrderPilot</div><div class="muted">Monthly subscription</div></td>
            <td class="right"><div class="doc-title">Invoice</div><div class="muted">{{ $invoice['number'] }}</div></td>
        </tr>
    </table>

    @if ($invoice['status'] === 'void')
        <div class="banner void">This invoice is void. Do not pay it.</div>
    @elseif ($invoice['status'] === 'paid')
        <div class="banner paid">Paid</div>
    @endif

    <table class="two">
        <tr>
            <td>
                <div class="label">Billed to</div>
                <div class="strong">{{ $business['name'] }}</div>
                @if (!empty($business['phone']))<div>{{ $business['phone'] }}</div>@endif
            </td>
            <td>
                <div class="label">Details</div>
                <div><span class="k">Invoice no.</span> {{ $invoice['number'] }}</div>
                <div><span class="k">Issued</span> {{ $invoice['issued_on'] }}</div>
                <div><span class="k">Due</span> {{ $invoice['due_on'] }}</div>
                <div><span class="k">Status</span> {{ $invoice['status_label'] }}</div>
            </td>
        </tr>
    </table>

    <table class="lines">
        <thead><tr><th>Description</th><th class="right">Amount</th></tr></thead>
        <tbody>
        <tr>
            <td>
                <div class="strong">{{ $plan['name'] }} (version {{ $plan['version'] }}), one month</div>
                <div class="muted">{{ $invoice['kind_label'] }}. Service period starts on {{ $invoice['service_starts_on'] }}, or when your payment is verified if that is later.</div>
            </td>
            <td class="right">{{ $invoice['amount'] }}</td>
        </tr>
        <tr class="total"><td>{{ $invoice['status'] === 'open' ? 'Total due' : ($invoice['status'] === 'paid' ? 'Total paid' : 'Total (void)') }}</td><td class="right">{{ $invoice['amount'] }}</td></tr>
        </tbody>
    </table>

    @if ($invoice['terms_changed'] && $invoice['status'] === 'open')
        <div class="note"><strong>Your plan terms have changed.</strong> This invoice is for the plan version and price shown above, which differ from your previous month. Review them before you pay.</div>
    @endif

    <div class="label">What is included</div>
    @if (count($plan['features']))
        <div class="small">Features: {{ implode(', ', $plan['features']) }}</div>
    @endif
    @if (count($plan['limits']))
        <div class="small">Limits: {{ implode('; ', $plan['limits']) }}</div>
    @endif

    @if ($invoice['status'] === 'open')
    <div class="label spaced">How to pay</div>
    @if (count($accounts))
        <div class="small">Send the exact amount to one of these accounts, then submit your payment reference in OrderPilot, quoting invoice {{ $invoice['number'] }}.</div>
        @foreach ($accounts as $account)
            <div class="account">
                <div class="strong">{{ $account['label'] ?? ($account['method'] ?? '') }}@if (!empty($account['provider_name']) && ($account['provider_name'] !== ($account['label'] ?? ''))) ({{ $account['provider_name'] }})@endif</div>
                @if (!empty($account['account_title']))<div>Account title: {{ $account['account_title'] }}</div>@endif
                @if (!empty($account['account_number']))<div>Account number: {{ $account['account_number'] }}</div>@endif
                @if (!empty($account['iban']))<div>IBAN: {{ $account['iban'] }}</div>@endif
                @if (!empty($account['raast_id']))<div>Raast ID: {{ $account['raast_id'] }}</div>@endif
                @if (!empty($account['instructions']))<div class="muted">{{ $account['instructions'] }}</div>@endif
            </div>
        @endforeach
    @else
        <div class="small">Payment details are shown in OrderPilot under Billing.</div>
    @endif
    @endif

    <div class="foot">Amounts are in Pakistani rupees (PKR).@if ($invoice['status'] === 'open') Your subscription period is activated once the payment has been verified.@elseif ($invoice['status'] === 'void') This invoice was cancelled and is not payable.@endif</div>
</body>
</html>
