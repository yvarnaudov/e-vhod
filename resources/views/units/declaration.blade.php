<!DOCTYPE html>
<html lang="bg"><head><meta charset="utf-8"><title>{{ __('units.declaration.title') }}</title>@include('assemblies.pdf._style')</head>
<body>
    <h1>{{ mb_strtoupper(__('units.declaration.title')) }}</h1>
    <p class="center muted">{{ __('units.declaration.law') }}</p>
    <p class="center">{{ $unit->building->name }}@if($unit->building->address) · {{ $unit->building->address }}@endif<br><b>{{ $unit->label() }}</b>@if($unit->area) · {{ __('units.declaration.area', ['area' => number_format((float) $unit->area, 2, ',', ' ')]) }}@endif · {{ __('units.declaration.ideal_parts', ['parts' => number_format((float) $unit->ideal_parts, 4, ',', ' ')]) }}</p>

    <h2>{{ __('units.declaration.declarant') }}</h2>
    <table>
        <tr><th style="width:30%">{{ __('units.declaration.names') }}</th><td>{{ $unit->ownerships->filter->isActive()->map(fn ($o) => $o->person->name)->implode(', ') }}</td></tr>
        <tr><th>{{ __('units.declaration.email') }}</th><td>{{ $unit->ownerships->filter->isActive()->map(fn ($o) => $o->person->email)->filter()->implode(', ') }}</td></tr>
        <tr><th>{{ __('units.declaration.phone') }}</th><td>{{ $unit->ownerships->filter->isActive()->map(fn ($o) => $o->person->phone)->filter()->implode(', ') }}</td></tr>
        <tr><th>{{ __('units.declaration.address') }}</th><td>{{ $unit->ownerships->filter->isActive()->map(fn ($o) => $o->person->address)->filter()->implode('; ') }}</td></tr>
    </table>

    <h2>{{ __('units.declaration.household') }}</h2>
    <table>
        <thead><tr><th>{{ __('units.declaration.names') }}</th><th style="width:22%">{{ __('units.declaration.relation') }}</th><th style="width:15%">{{ __('units.declaration.from') }}</th><th style="width:15%">{{ __('units.declaration.to') }}</th></tr></thead>
        <tbody>
            @foreach($unit->occupancies->filter(fn ($o) => $o->valid_to === null || $o->valid_to->isFuture()) as $o)
                <tr><td>{{ $o->person->name }}</td><td>{{ $o->kind->label() }}</td><td>{{ $o->valid_from?->format('d.m.Y') }}</td><td>{{ $o->valid_to?->format('d.m.Y') }}</td></tr>
            @endforeach
            @for($i = 0; $i < 3; $i++)<tr><td style="height:20px"></td><td></td><td></td><td></td></tr>@endfor
        </tbody>
    </table>
    <p class="small">{{ __('units.declaration.temporary_hint') }}</p>

    <h2>{{ __('units.declaration.absences') }}</h2>
    <table>
        <thead><tr><th style="width:18%">{{ __('units.declaration.from') }}</th><th style="width:18%">{{ __('units.declaration.to') }}</th><th>{{ __('units.declaration.note') }}</th></tr></thead>
        <tbody>
            @foreach($unit->absences as $a)<tr><td>{{ $a->from_on->format('d.m.Y') }}</td><td>{{ $a->to_on?->format('d.m.Y') }}</td><td>{{ $a->note }}</td></tr>@endforeach
            <tr><td style="height:20px"></td><td></td><td></td></tr>
        </tbody>
    </table>

    <h2>{{ __('units.declaration.animals') }}</h2>
    <table>
        <thead><tr><th style="width:18%">{{ __('units.declaration.species') }}</th><th>{{ __('units.declaration.animal_name') }}</th><th style="width:30%">{{ __('units.declaration.passport') }}</th></tr></thead>
        <tbody>
            @foreach($unit->animals->filter->isActive() as $a)<tr><td>{{ $a->species->label() }}</td><td>{{ $a->name }}</td><td>{{ $a->vet_passport_number }}</td></tr>@endforeach
            <tr><td style="height:20px"></td><td></td><td></td></tr>
        </tbody>
    </table>

    <table class="sign"><tr><td>{{ __('units.declaration.date') }}</td><td class="gap"></td><td>{{ __('units.declaration.signature') }}</td><td class="gap"></td><td>{{ __('units.declaration.received') }}</td></tr></table>

    <p class="small">{{ $tenant->legal_name ?: $tenant->name }}@if($line = \App\Domain\Compliance\ManagerRegistration::line($tenant)) · {{ $line }}@endif<br>{{ __('units.declaration.not_official') }}</p>
</body></html>
