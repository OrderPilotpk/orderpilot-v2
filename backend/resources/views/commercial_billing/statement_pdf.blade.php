<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Weekly Bill - {{ $statement['statement_number'] ?? '' }}</title>
    <style>
        @page {
            margin: 20mm 18mm;
            size: A4 portrait;
        }
        body {
            font-family: Helvetica, Arial, sans-serif;
            font-size: 12px;
            line-height: 1.4;
            color: #1e293b;
            margin: 0;
            padding: 0;
        }
        .header-table {
            width: 100%;
            margin-bottom: 24px;
            border-collapse: collapse;
        }
        .header-brand {
            font-size: 24px;
            font-weight: bold;
            color: #0f172a;
            letter-spacing: -0.5px;
        }
        .header-brand-tagline {
            font-size: 11px;
            color: #64748b;
            margin-top: 2px;
        }
        .header-doc-title {
            text-align: right;
            vertical-align: top;
        }
        .header-doc-badge {
            font-size: 18px;
            font-weight: bold;
            color: #2563eb;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        .header-doc-number {
            font-size: 12px;
            color: #475569;
            margin-top: 4px;
        }
        .divider {
            border-top: 1px solid #e2e8f0;
            margin: 16px 0;
        }
        .info-table {
            width: 100%;
            margin-bottom: 24px;
            border-collapse: collapse;
        }
        .info-col {
            width: 50%;
            vertical-align: top;
        }
        .section-label {
            font-size: 10px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: #64748b;
            margin-bottom: 6px;
        }
        .restaurant-name {
            font-size: 16px;
            font-weight: bold;
            color: #0f172a;
            margin-bottom: 4px;
        }
        .meta-list {
            margin: 0;
            padding: 0;
            list-style: none;
        }
        .meta-list li {
            font-size: 11px;
            color: #334155;
            margin-bottom: 3px;
        }
        .meta-list li strong {
            color: #0f172a;
            display: inline-block;
            min-width: 90px;
        }
        .summary-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 20px;
        }
        .summary-table th {
            background-color: #f8fafc;
            border-top: 1px solid #cbd5e1;
            border-bottom: 1px solid #cbd5e1;
            padding: 8px 12px;
            font-size: 11px;
            font-weight: bold;
            color: #475569;
            text-align: left;
        }
        .summary-table th.amount, .summary-table td.amount {
            text-align: right;
        }
        .summary-table td {
            padding: 9px 12px;
            border-bottom: 1px solid #f1f5f9;
            font-size: 12px;
            color: #334155;
        }
        .summary-table tr.total-row td {
            background-color: #f8fafc;
            border-top: 2px solid #cbd5e1;
            border-bottom: 2px solid #0f172a;
            font-weight: bold;
            font-size: 13px;
            color: #0f172a;
            padding: 12px;
        }
        .pricing-section {
            background-color: #f8fafc;
            border-left: 3px solid #2563eb;
            padding: 8px 12px;
            margin-bottom: 24px;
            font-size: 11px;
            color: #334155;
        }
        .payment-box {
            border: 1px solid #e2e8f0;
            border-radius: 4px;
            padding: 14px 16px;
            margin-bottom: 24px;
        }
        .payment-reference-banner {
            background-color: #eff6ff;
            border: 1px solid #bfdbfe;
            border-radius: 4px;
            padding: 8px 12px;
            margin-bottom: 14px;
            font-size: 11px;
            color: #1e40af;
        }
        .payment-reference-banner strong {
            font-size: 12px;
            color: #1e3a8a;
        }
        .accounts-grid {
            width: 100%;
            border-collapse: collapse;
        }
        .account-card {
            border: 1px solid #f1f5f9;
            background-color: #fafafa;
            padding: 10px 12px;
            margin-bottom: 10px;
            border-radius: 4px;
        }
        .account-card-title {
            font-weight: bold;
            font-size: 12px;
            color: #0f172a;
            margin-bottom: 4px;
        }
        .account-card-detail {
            font-size: 11px;
            color: #475569;
            margin-bottom: 2px;
        }
        .account-card-instructions {
            font-size: 10px;
            color: #64748b;
            margin-top: 4px;
            font-style: italic;
        }
        .footer {
            margin-top: 36px;
            border-top: 1px solid #e2e8f0;
            padding-top: 12px;
            text-align: center;
            font-size: 10px;
            color: #94a3b8;
        }
    </style>
</head>
<body>
    <table class="header-table">
        <tr>
            <td>
                <div class="header-brand">OrderPilot</div>
                <div class="header-brand-tagline">Automated Restaurant Commercial Operations</div>
            </td>
            <td class="header-doc-title">
                <div class="header-doc-badge">Weekly Bill</div>
                <div class="header-doc-number">{{ $statement['statement_number'] ?? '' }}</div>
            </td>
        </tr>
    </table>

    <div class="divider"></div>

    <table class="info-table">
        <tr>
            <td class="info-col">
                <div class="section-label">Billed To</div>
                <div class="restaurant-name">{{ $business['name'] ?? '' }}</div>
            </td>
            <td class="info-col">
                <div class="section-label">Bill Metadata</div>
                <ul class="meta-list">
                    <li><strong>Bill Number:</strong> {{ $statement['statement_number'] ?? '' }}</li>
                    <li><strong>Billing Period:</strong> {{ $period_label }}</li>
                    <li><strong>Issue Date:</strong> {{ $issue_date }}</li>
                    <li><strong>Due Date:</strong> {{ $due_date }}</li>
                </ul>
            </td>
        </tr>
    </table>

    <table class="summary-table">
        <thead>
            <tr>
                <th>Summary Description</th>
                <th class="amount">Amount / Count</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>Billable Orders</td>
                <td class="amount">{{ $formatted['billable_orders'] }}</td>
            </tr>
            <tr>
                <td>Billable Sales</td>
                <td class="amount">{{ $formatted['billable_sales'] }}</td>
            </tr>
            <tr>
                <td>OrderPilot Fee</td>
                <td class="amount">{{ $formatted['gross_fee'] }}</td>
            </tr>
            @if(!empty($statement['adjustments_minor']))
            <tr>
                <td>Adjustments</td>
                <td class="amount">{{ $formatted['adjustments'] }}</td>
            </tr>
            @endif
            <tr class="total-row">
                <td>AMOUNT DUE AT ISSUE</td>
                <td class="amount">{{ $formatted['amount_due'] }}</td>
            </tr>
        </tbody>
    </table>

    @if(!empty($rate_summary))
    <div class="pricing-section">
        <strong>Pricing:</strong> {{ $rate_summary }}
    </div>
    @endif

    <div class="payment-box">
        <div class="section-label">Payment Instructions</div>
        <div class="payment-reference-banner">
            Required Payment Reference: <strong>{{ $statement['statement_number'] ?? '' }}</strong>
        </div>

        @if(!empty($receiving_accounts) && is_array($receiving_accounts))
            @foreach($receiving_accounts as $account)
                <div class="account-card">
                    <div class="account-card-title">{{ $account['label'] ?? $account['title'] ?? 'Receiving Account' }}</div>
                    @if(!empty($account['account_title']))
                        <div class="account-card-detail">Account Title: <strong>{{ $account['account_title'] }}</strong></div>
                    @endif
                    @if(($account['method'] ?? '') === 'bank_transfer' || ($account['method'] ?? '') === 'bank_account')
                        @if(!empty($account['provider_name']) || !empty($account['bank_name']))
                            <div class="account-card-detail">Bank: <strong>{{ $account['provider_name'] ?? $account['bank_name'] }}</strong></div>
                        @endif
                        @if(!empty($account['account_number']))
                            <div class="account-card-detail">Account Number: <strong>{{ $account['account_number'] }}</strong></div>
                        @endif
                        @if(!empty($account['iban']))
                            <div class="account-card-detail">IBAN: <strong>{{ $account['iban'] }}</strong></div>
                        @endif
                    @elseif(($account['method'] ?? '') === 'raast')
                        <div class="account-card-detail">Method: <strong>Raast</strong></div>
                        <div class="account-card-detail">Raast ID: <strong>{{ $account['raast_id'] ?? '' }}</strong></div>
                    @elseif(in_array(($account['method'] ?? ''), ['easypaisa', 'jazzcash', 'wallet'], true))
                        <div class="account-card-detail">Method / Provider: <strong>{{ $account['provider_name'] ?? ucfirst($account['method']) }}</strong></div>
                        @if(!empty($account['account_number']) || !empty($account['wallet_number']))
                            <div class="account-card-detail">Account Number: <strong>{{ $account['account_number'] ?? $account['wallet_number'] }}</strong></div>
                        @endif
                    @endif
                    @if(!empty($account['instructions']))
                        <div class="account-card-instructions">{{ $account['instructions'] }}</div>
                    @endif
                </div>
            @endforeach
        @else
            <div class="account-card-detail" style="color: #64748b; font-style: italic;">
                No receiving accounts configured at issue time. Please contact OrderPilot support.
            </div>
        @endif
    </div>

    <div class="footer">
        Payment submissions are subject to OrderPilot verification.
    </div>
</body>
</html>
