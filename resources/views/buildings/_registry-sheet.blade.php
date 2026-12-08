    <h1 style="font-size:16px">{{ mb_strtoupper(__('buildings.registry.title')) }}</h1>
    <p class="center muted">{{ __('buildings.registry.law') }}</p>

    <table>
        <tr><th style="width:34%">{{ __('buildings.registry.building') }}</th><td>{{ $building->name }}</td></tr>
        <tr><th>{{ __('buildings.registry.address') }}</th><td>{{ trim($building->address.($building->city ? ', '.$building->city : '').($building->postal_code ? ' '.$building->postal_code : '')) }}</td></tr>
        <tr><th>{{ __('buildings.registry.cadastre') }}</th><td>{{ $building->cadastre_id }}</td></tr>
        @if($building->bulstat)<tr><th>{{ __('buildings.registry.bulstat') }}</th><td>{{ $building->bulstat }}</td></tr>@endif
        <tr><th>{{ __('buildings.registry.code') }}</th><td>{{ $building->registry_code }}</td></tr>
        <tr><th>{{ __('buildings.registry.units') }}</th><td>{{ $registration['units'] }}</td></tr>
        <tr><th>{{ __('buildings.registry.repair_fund') }}</th><td>{{ $registration['repair_fund_minor'] > 0 ? $repairFund.' '.$tenant->currency.' ('.__('buildings.registry.repair_fund_note').')' : __('buildings.registry.none') }}</td></tr>
        <tr><th>{{ __('buildings.registry.board_email') }}</th><td>{{ $building->board_email }}</td></tr>
    </table>

    <h2>{{ __('buildings.registry.board') }}</h2>
    @if($building->professional_manager)
        <p>{{ __('buildings.registry.professional') }}: <b>{{ $tenant->legal_name ?: $tenant->name }}</b>@if($tenant->eik), ЕИК/БУЛСТАТ {{ $tenant->eik }}@endif @if($tenant->manager_register_number) — {{ __('buildings.registry.professional_register', ['number' => $tenant->manager_register_number]) }}@endif</p>
    @endif
    @foreach([['board', $registration['board']], ['controller', $registration['controllers']], ['cashier', $registration['cashiers']]] as [$key, $people])
        @if($key !== 'board')<h2>{{ __('buildings.registry.'.$key) }}</h2>@endif
        @if($key !== 'board' || ! $building->professional_manager)
            <table>
                <thead><tr><th>{{ __('buildings.registry.name') }}</th><th style="width:22%">{{ __('buildings.registry.position') }}</th><th style="width:18%">{{ __('buildings.registry.phone') }}</th><th style="width:26%">{{ __('buildings.registry.email') }}</th></tr></thead>
                <tbody>
                    @forelse($people as $o)
                        <tr><td>{{ $o->person->name }}</td><td>{{ $o->position->label() }}</td><td>{{ $o->person->phone }}</td><td>{{ $o->person->email }}</td></tr>
                    @empty
                        <tr><td colspan="4" class="muted">{{ __('buildings.registry.none') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        @endif
    @endforeach

    <p style="margin-top:14px">{{ __('buildings.registry.attachments') }}</p>
    <table class="sign"><tr><td>{{ __('assemblies.docs.date') }}</td><td class="gap"></td><td>{{ __('assemblies.docs.signature') }}</td><td class="gap"></td><td></td></tr></table>
    <p class="small">{{ $tenant->legal_name ?: $tenant->name }}<br>{{ __('buildings.registry.not_official') }}</p>
