<!DOCTYPE html>
<html lang="bg">
<head>
    <meta charset="utf-8">
    <title>{{ $report->title }}</title>
    <style>
        @page { margin: 28px 32px; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 10px; color: #111; }
        h1 { font-size: 17px; margin: 0 0 2px; }
        h2 { font-size: 12px; margin: 18px 0 4px; }
        .muted { color: #555; }
        table { width: 100%; border-collapse: collapse; }
        th { text-align: left; background: #eee; font-weight: bold; }
        th, td { padding: 3px 4px; border-bottom: 1px solid #ccc; vertical-align: top; }
        .r { text-align: right; white-space: nowrap; }
        tr.total td { font-weight: bold; border-top: 1px solid #333; border-bottom: 2px solid #333; }
        .footer { margin-top: 18px; font-size: 8px; color: #777; }
    </style>
</head>
<body>
    <h1>{{ $report->title }}</h1>
    <div class="muted">{{ $tenant->legal_name ?: $tenant->name }}@if($tenant->eik) · ЕИК {{ $tenant->eik }}@endif @if($line = \App\Domain\Compliance\ManagerRegistration::line($tenant))<br>{{ $line }}@endif</div>
    @foreach($report->subtitle as $line)<div class="muted">{{ $line }}</div>@endforeach
    <div class="muted">{{ __('reports.currency') }}: {{ $report->currency }}</div>

    @foreach($sections as $section)
        <h2>{{ $section['title'] }}</h2>
        <table>
            <thead><tr>@foreach($section['columns'] as $c)<th class="{{ $c['align'] === 'right' ? 'r' : '' }}">{{ $c['label'] }}</th>@endforeach</tr></thead>
            <tbody>
                @foreach($section['rows'] as $row)
                    <tr>@foreach($section['columns'] as $c)<td class="{{ $c['align'] === 'right' ? 'r' : '' }}">{{ $row[$c['key']] }}</td>@endforeach</tr>
                @endforeach
                @if($section['totals'])
                    <tr class="total">@foreach($section['columns'] as $c)<td class="{{ $c['align'] === 'right' ? 'r' : '' }}">{{ $section['totals'][$c['key']] }}</td>@endforeach</tr>
                @endif
            </tbody>
        </table>
    @endforeach

    @foreach($report->signatures as $signature)
        <table style="margin-top: 36px; width: 60%;"><tr><td style="border: 0; padding-top: 22px; border-top: 1px solid #333;">{{ $signature }}</td><td style="border: 0; width: 40%;">{{ __('reports.monthly.date') }}: ..........</td></tr></table>
    @endforeach

    <div class="footer">{{ __('reports.generated', ['at' => $generatedAt->format('d.m.Y H:i')]) }}</div>
</body>
</html>
