<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Payment receipt {{ $receipt['invoice_number'] }}</title>
    @include('subscription_billing._pdf_styles')
</head>
<body>
    <table class="head">
        <tr>
            <td><div class="brand">OrderPilot</div><div class="muted">Monthly subscription</div></td>
            <td class="right"><div class="doc-title">Payment receipt</div><div class="muted">For invoice {{ $receipt['invoice_number'] }}</div></td>
        </tr>
    </table>

    <div class="banner paid">Payment received and verified</div>

    <table class="two">
        <tr>
            <td>
                <div class="label">Received from</div>
                <div class="strong">{{ $business['name'] }}</div>
                @if (!empty($business['phone']))<div>{{ $business['phone'] }}</div>@endif
            </td>
            <td>
                <div class="label">Payment</div>
                <div><span class="k">Invoice no.</span> {{ $receipt['invoice_number'] }}</div>
                <div><span class="k">Method</span> {{ $receipt['method'] }}</div>
                <div><span class="k">Reference</span> {{ $receipt['reference'] }}</div>
                <div><span class="k">Verified</span> {{ $receipt['verified_on'] }}</div>
            </td>
        </tr>
    </table>

    <table class="lines">
        <thead><tr><th>Description</th><th class="right">Amount</th></tr></thead>
        <tbody>
        <tr>
            <td>
                <div class="strong">{{ $plan['name'] }} (version {{ $plan['version'] }})</div>
                <div class="muted">Service period activated: {{ $receipt['period_from'] }} to {{ $receipt['period_to'] }}</div>
            </td>
            <td class="right">{{ $receipt['amount'] }}</td>
        </tr>
        <tr class="total"><td>Amount received</td><td class="right">{{ $receipt['amount'] }}</td></tr>
        </tbody>
    </table>

    <div class="foot">Amounts are in Pakistani rupees (PKR). This receipt confirms the payment above and the service period it activated.</div>
</body>
</html>
