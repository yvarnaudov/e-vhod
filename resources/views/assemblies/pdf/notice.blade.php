<!DOCTYPE html>
<html lang="bg"><head><meta charset="utf-8"><title>{{ __('assemblies.notice.title') }}</title>@include('assemblies.pdf._style')</head>
<body>
    <h1>{{ mb_strtoupper(__('assemblies.notice.title')) }}</h1>
    <p class="center muted">{{ __('assemblies.notice.law') }}</p>
    <p class="center">{{ $assembly->building->name }}, {{ $assembly->building->address }}<br>{{ $tenant->legal_name ?: $tenant->name }}@if($line = \App\Domain\Compliance\ManagerRegistration::line($tenant))<br>{{ $line }}@endif</p>

    <p>{{ __('assemblies.notice.text', ['date' => $assembly->scheduled_at->format('d.m.Y'), 'type' => mb_strtolower($assembly->type->label())]) }}</p>
    <p>{{ __('assemblies.notice.copies') }}</p>
    <p>{{ __('assemblies.notice.contest') }}</p>
    <p>{{ __('assemblies.notice.execution') }}</p>
    <p>{{ __('assemblies.notice.court') }}</p>

    <table class="sign"><tr><td>{{ __('assemblies.protocol.chair_board') }}</td><td class="gap"></td><td></td><td class="gap"></td><td></td></tr></table>

    <div style="page-break-before: always"></div>
    <h1>{{ mb_strtoupper(__('assemblies.notice.record_title')) }}</h1>
    <p class="center muted">{{ __('assemblies.notice.record_law') }}</p>
    <table>
        <tr><th style="width:30%">{{ __('assemblies.notice.record_date') }}</th><td>{{ $assembly->protocol_notice_posted_at?->format('d.m.Y') }}</td></tr>
        <tr><th>{{ __('assemblies.notice.record_time') }}</th><td>{{ $assembly->protocol_notice_posted_at?->format('H:i') }}</td></tr>
        <tr><th>{{ __('assemblies.notice.record_place') }}</th><td>{{ $assembly->protocol_notice_place }}</td></tr>
        <tr><th>{{ __('assemblies.notice.record_witness') }}</th><td>{{ $assembly->protocol_notice_witness }}</td></tr>
    </table>
    <p>{{ __('assemblies.notice.record_text') }}</p>
    <table class="sign"><tr><td>{{ __('assemblies.protocol.chair_board') }}</td><td class="gap"></td><td>{{ __('assemblies.notice.witness_sign') }}</td><td class="gap"></td><td></td></tr></table>
</body></html>
