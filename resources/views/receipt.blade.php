<!DOCTYPE html>
<html lang="bg">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('payments.receipt.title') }} {{ $payment->receipt_number }}</title>
    <style>
        body { font-family: "DejaVu Sans", Arial, sans-serif; color: #111; margin: 0; padding: 24px; }
        .sheet { max-width: 720px; margin: 0 auto; border: 1px solid #999; padding: 32px; position: relative; }
        h1 { font-size: 22px; margin: 0 0 4px; }
        .muted { color: #555; font-size: 12px; }
        table { width: 100%; border-collapse: collapse; margin-top: 16px; }
        td, th { padding: 6px 4px; text-align: left; border-bottom: 1px solid #ddd; font-size: 14px; }
        th { width: 34%; color: #444; font-weight: normal; }
        .amount { font-size: 22px; font-weight: bold; }
        .sign { margin-top: 48px; display: flex; justify-content: space-between; font-size: 13px; }
        .sign div { width: 45%; border-top: 1px solid #333; padding-top: 4px; }
        .void { position: absolute; top: 40%; left: 15%; font-size: 64px; color: rgba(200, 0, 0, .35); transform: rotate(-15deg); border: 6px solid rgba(200, 0, 0, .35); padding: 0 16px; }
        .actions { text-align: center; margin-bottom: 16px; }
        @media print { .actions { display: none; } .sheet { border: none; } }
    </style>
</head>
<body>
<div class="actions"><button onclick="window.print()">{{ __('payments.receipt.print') }}</button></div>
<div class="sheet">
    @if($payment->isVoid())<div class="void">{{ __('payments.receipt.voided') }}</div>@endif
    <h1>{{ __('payments.receipt.title') }} № {{ $payment->receipt_number }}</h1>
    <div class="muted">{{ $tenant->legal_name ?: $tenant->name }}@if($tenant->eik) · ЕИК {{ $tenant->eik }}@endif @if($line = \App\Domain\Compliance\ManagerRegistration::line($tenant))<br>{{ $line }}@endif<br>{{ __('payments.receipt.internal') }}</div>

    <table>
        <tr><th>{{ __('payments.receipt.date') }}</th><td>{{ $payment->received_on->format('d.m.Y') }}</td></tr>
        <tr><th>{{ __('payments.receipt.received_from') }}</th><td>{{ $payment->payer?->name ?? '—' }}</td></tr>
        <tr><th>{{ __('payments.receipt.for_unit') }}</th><td>{{ $payment->building->name }} · {{ $payment->unit->label() }}</td></tr>
        <tr><th>{{ __('payments.receipt.amount') }}</th><td class="amount">{{ number_format($payment->amount_minor / 100, 2, ',', ' ') }} {{ $payment->currency }}</td></tr>
        <tr><th>{{ __('payments.receipt.method') }}</th><td>{{ $payment->method->label() }}</td></tr>
        @if($payment->reference)<tr><th>{{ __('payments.receipt.reference') }}</th><td>{{ $payment->reference }}</td></tr>@endif
        <tr>
            <th>{{ __('payments.receipt.covers') }}</th>
            <td>
                @foreach($payment->allocations as $a)
                    {{ $a->charge->description }} — {{ number_format($a->amount_minor / 100, 2, ',', ' ') }}<br>
                @endforeach
                @if($payment->unallocated_minor > 0)
                    {{ __('payments.receipt.advance') }} — {{ number_format($payment->unallocated_minor / 100, 2, ',', ' ') }}
                @endif
            </td>
        </tr>
    </table>

    <div class="sign">
        <div>{{ __('payments.receipt.received_by') }}: {{ $payment->recorder?->name }}<br><span class="muted">{{ __('payments.receipt.signature') }}</span></div>
        <div>{{ __('payments.receipt.received_from') }}<br><span class="muted">{{ __('payments.receipt.signature') }}</span></div>
    </div>
</div>
</body>
</html>
