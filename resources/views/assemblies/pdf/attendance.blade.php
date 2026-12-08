<!DOCTYPE html>
<html lang="bg"><head><meta charset="utf-8"><title>{{ __('assemblies.attendance.title') }}</title>@include('assemblies.pdf._style')</head>
<body>
    <h1>{{ mb_strtoupper(__('assemblies.attendance.title')) }}</h1>
    <p class="center">{{ $assembly->building->name }} · {{ $assembly->scheduled_at->format('d.m.Y H:i') }} · {{ $assembly->location }}</p>

    <table>
        <thead><tr>
            <th style="width:4%">№</th><th style="width:14%">{{ __('assemblies.docs.unit') }}</th><th>{{ __('assemblies.docs.owners') }}</th>
            <th class="r" style="width:9%">{{ __('assemblies.docs.ideal_parts') }}</th><th style="width:7%">{{ __('assemblies.docs.present') }}</th>
            <th style="width:20%">{{ __('assemblies.docs.proxy') }}</th><th style="width:18%">{{ __('assemblies.docs.signature') }}</th>
        </tr></thead>
        <tbody>
            @foreach($units as $i => $unit)
                @php($a = $attendance[$unit->id] ?? null)
                <tr>
                    <td>{{ $i + 1 }}</td>
                    <td>{{ $unit->label() }}</td>
                    <td>{{ $unit->ownerships->map(fn ($o) => $o->person->name)->implode(', ') }}</td>
                    <td class="r">{{ number_format((float) ($a?->ideal_parts_snapshot ?? $unit->ideal_parts), 4, ',', ' ') }}</td>
                    <td class="center">{{ $a ? '✓' : '' }}</td>
                    <td>{{ $a?->proxy_name }}@if($a?->proxy_document)<br><span class="muted">{{ $a->proxy_document }}</span>@endif</td>
                    <td style="height:22px">@if($a?->isOnline())<span class="muted">{{ __('assemblies.protocol.online_signature') }}</span>@endif</td>
                </tr>
            @endforeach
        </tbody>
        @if($attendance->isNotEmpty())
            <tfoot><tr>
                <td colspan="3"><b>{{ __('assemblies.docs.present_total', ['units' => $attendance->count(), 'all' => $units->count()]) }}</b></td>
                <td class="r"><b>{{ number_format($quorum->presentMicro / 1_000_000, 4, ',', ' ') }}</b></td>
                <td colspan="3"><b>{{ number_format($quorum->percent(), 2, ',', '') }}% {{ __('assemblies.docs.of_total', ['total' => number_format((float) $totalParts, 2, ',', ' ')]) }}</b></td>
            </tr></tfoot>
        @endif
    </table>
    @if($assembly->hasVideo() || $attendance->contains(fn ($a) => $a->isOnline()))
        <p class="small">{{ __('assemblies.attendance.online_note') }}</p>
    @endif
</body></html>
