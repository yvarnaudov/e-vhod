<!DOCTYPE html>
<html lang="bg"><head><meta charset="utf-8"><title>{{ __('debts.application.title') }}</title>@include('assemblies.pdf._style')</head>
@php($money = fn (int $minor) => number_format($minor / 100, 2, ',', ' ').' '.$tenant->currency)
<body>
    <p class="small" style="color:#a11"><b>{{ __('debts.application.draft') }}</b></p>
    <p style="text-align:right">{{ __('debts.application.to') }}<br><b>{{ __('debts.application.court') }}</b></p>

    <h1 style="font-size:16px">{{ mb_strtoupper(__('debts.application.title')) }}</h1>
    <p class="center muted">{{ __('debts.application.law') }}</p>

    <h2>{{ __('debts.application.applicant') }}</h2>
    <p>{{ __('debts.application.applicant_text', ['building' => $unit->building->name, 'address' => $unit->building->address]) }}
        @if($signer){{ __('debts.application.represented', ['name' => $signer->person->name, 'position' => mb_strtolower($signer->position->label())]) }}@else{{ __('debts.application.represented_blank') }}@endif
        @if($tenant->legal_name) <br>{{ $tenant->legal_name }}@if($tenant->eik), ЕИК {{ $tenant->eik }}@endif @endif</p>

    <h2>{{ __('debts.application.debtor') }}</h2>
    @foreach($owners as $o)
        <p>{{ $o->name }}, {{ __('debts.application.address') }}: {{ $o->address ?: '________________________________' }} — {{ __('debts.application.owner_of', ['unit' => $unit->label()]) }}</p>
    @endforeach
    @if($owners->isEmpty())<p>________________________________</p>@endif

    <h2>{{ __('debts.application.claim') }}</h2>
    <p>{{ __('debts.application.claim_text', ['amount' => $money($total)]) }}</p>
    <table>
        <thead><tr><th>{{ __('debts.statement.period') }}</th><th>{{ __('debts.statement.description') }}</th><th>{{ __('debts.statement.due') }}</th><th class="r">{{ __('debts.statement.left') }}</th></tr></thead>
        <tbody>
            @foreach($charges as $c)
                <tr><td>{{ \App\Support\Period::label($c->period) }}</td><td>{{ $c->description }}</td><td>{{ $c->due_date->format('d.m.Y') }}</td><td class="r">{{ number_format($c->outstandingMinor() / 100, 2, ',', ' ') }}</td></tr>
            @endforeach
        </tbody>
        <tfoot><tr><td colspan="3"><b>{{ __('debts.statement.total') }}</b></td><td class="r"><b>{{ number_format($total / 100, 2, ',', ' ') }}</b></td></tr></tfoot>
    </table>

    <h2>{{ __('debts.application.basis') }}</h2>
    <p>{{ __('debts.application.basis_text') }}</p>
    @forelse($decisions as $d)<p>— {{ $d }}</p>@empty<p>________________________________</p>@endforelse
    @if($withoutDecision > 0)<p class="small" style="color:#a11">{{ __('debts.application.no_decision', ['count' => $withoutDecision]) }}</p>@endif

    <h2>{{ __('debts.application.extra') }}</h2>
    <p>{{ __('debts.application.extra_text') }}</p>

    <h2>{{ __('debts.application.attachments') }}</h2>
    <ol>
        <li>{{ __('debts.application.att_decision') }}</li>
        <li>{{ __('debts.application.att_notice') }}</li>
        <li>{{ __('debts.application.att_statement') }}</li>
        <li>{{ __('debts.application.att_fee') }}</li>
    </ol>

    <table class="sign"><tr><td>{{ __('debts.application.date') }}</td><td class="gap"></td><td>{{ $signer?->person->name ?? '' }}<br>{{ $signer?->position->label() ?? __('debts.application.signer') }}</td><td class="gap"></td><td></td></tr></table>
    <p class="small">{{ __('debts.application.disclaimer') }}</p>
</body></html>
