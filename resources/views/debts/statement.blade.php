<!DOCTYPE html>
<html lang="bg"><head><meta charset="utf-8"><title>{{ __('debts.statement.title') }}</title>@include('assemblies.pdf._style')</head>
@php($money = fn (int $minor) => number_format($minor / 100, 2, ',', ' ').' '.$tenant->currency)
<body>
    <h1 style="font-size:16px">{{ mb_strtoupper(__('debts.statement.title')) }}</h1>
    <p class="center muted">{{ __('debts.statement.law') }}</p>
    <p class="center"><b>№ {{ $statement->number }}</b> / {{ $statement->issued_on->format('d.m.Y') }}<br>{{ $tenant->legal_name ?: $tenant->name }}@if($tenant->eik) · ЕИК {{ $tenant->eik }}@endif @if($line = \App\Domain\Compliance\ManagerRegistration::line($tenant))<br>{{ $line }}@endif</p>

    <table>
        <tr><th style="width:30%">{{ __('debts.statement.property') }}</th><td>{{ $statement->unit->building->name }}, {{ $statement->unit->building->address }}</td></tr>
        <tr><th>{{ __('debts.statement.unit') }}</th><td>{{ $statement->unit->label() }}</td></tr>
        <tr><th>{{ __('debts.statement.owners') }}</th><td>{{ $statement->unit->ownerships->filter->isActive()->map(fn ($o) => $o->person->name)->unique()->implode(', ') }}</td></tr>
        @if($statement->requested_by)<tr><th>{{ __('debts.statement.requested_by') }}</th><td>{{ $statement->requested_by }}</td></tr>@endif
    </table>

    <p style="margin-top:14px; font-size:13px"><b>
        @if($statement->has_debts)
            {{ __('debts.statement.has_debts', ['date' => $statement->issued_on->format('d.m.Y'), 'amount' => $money($statement->outstanding_minor)]) }}
            @if($statement->overdue_minor > 0) {{ __('debts.statement.of_which_overdue', ['amount' => $money($statement->overdue_minor)]) }}@endif
        @else
            {{ __('debts.statement.no_debts', ['date' => $statement->issued_on->format('d.m.Y')]) }}
        @endif
    </b></p>

    @if($statement->lines)
        <table>
            <thead><tr><th>{{ __('debts.statement.period') }}</th><th>{{ __('debts.statement.description') }}</th><th>{{ __('debts.statement.due') }}</th><th class="r">{{ __('debts.statement.amount') }}</th><th class="r">{{ __('debts.statement.paid') }}</th><th class="r">{{ __('debts.statement.left') }}</th></tr></thead>
            <tbody>
                @foreach($statement->lines as $l)
                    <tr><td>{{ \App\Support\Period::label($l['period']) }}</td><td>{{ $l['description'] }}@if($l['overdue']) <span class="muted">({{ __('debts.statement.overdue') }})</span>@endif</td><td>{{ \Carbon\Carbon::parse($l['due_date'])->format('d.m.Y') }}</td>
                        <td class="r">{{ number_format($l['amount_minor'] / 100, 2, ',', ' ') }}</td><td class="r">{{ number_format($l['paid_minor'] / 100, 2, ',', ' ') }}</td><td class="r">{{ number_format($l['outstanding_minor'] / 100, 2, ',', ' ') }}</td></tr>
                @endforeach
            </tbody>
            <tfoot><tr><td colspan="5"><b>{{ __('debts.statement.total') }}</b></td><td class="r"><b>{{ number_format($statement->outstanding_minor / 100, 2, ',', ' ') }}</b></td></tr></tfoot>
        </table>
    @endif
    @if($statement->credit_minor > 0)<p class="small">{{ __('debts.statement.credit', ['amount' => $money($statement->credit_minor)]) }}</p>@endif

    <table class="sign"><tr><td>{{ $signer?->person->name ?? '' }}<br>{{ $signer?->position->label() ?? __('debts.statement.signer') }}</td><td class="gap"></td><td>{{ __('debts.statement.stamp') }}</td><td class="gap"></td><td></td></tr></table>
    <p class="small">{{ __('debts.statement.basis') }}<br>{{ __('debts.statement.not_official') }}</p>
</body></html>
