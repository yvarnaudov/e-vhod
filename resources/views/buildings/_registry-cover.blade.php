@php
    $city = $building->city ?: '………………';
    $address = trim($building->address.($building->city ? ', '.$building->city : ''));
    $signer = $registration['board'][0] ?? null;
    $email = $building->board_email ?: '………………';
@endphp
<p style="text-align:right">{{ __('assemblies.docs.date') }}: ____________</p>
<p style="margin-top:28px"><b>{{ __('buildings.package.to', ['city' => $city]) }}</b></p>
<h1 style="margin-top:28px;font-size:17px">{{ mb_strtoupper(__('buildings.package.title')) }}</h1>
<p class="center"><b>{{ __('buildings.package.subject', ['address' => $address]) }}</b></p>

<p style="margin-top:22px">{{ __('buildings.package.greeting') }}</p>
<p style="text-align:justify">
    @if($assembly)
        {{ __('buildings.package.body', ['address' => $address, 'date' => $assembly->scheduled_at->format('d.m.Y').' г.', 'email' => $email]) }}
    @else
        {{ __('buildings.package.body_no_assembly', ['address' => $address, 'email' => $email]) }}
    @endif
</p>

<p style="margin-top:22px"><b>{{ __('buildings.package.attachments') }}</b></p>
<ol>
    <li>{{ __('buildings.package.attachment_sheet') }}</li>
    <li>{{ $assembly ? __('buildings.package.attachment_protocol') : __('buildings.package.attachment_protocol_missing') }}</li>
    <li>{{ __('buildings.package.attachment_more') }}</li>
</ol>

<p style="margin-top:30px">{{ __('buildings.package.regards') }}</p>
<p>
    @if($building->professional_manager)
        <b>{{ $tenant->legal_name ?: $tenant->name }}</b>@if($tenant->eik), ЕИК/БУЛСТАТ {{ $tenant->eik }}@endif<br>{{ __('buildings.package.signer_manager') }}
    @elseif($signer)
        <b>{{ $signer->person->name }}</b><br>{{ $signer->position->label() }}@if($signer->person->phone), {{ $signer->person->phone }}@endif
    @else
        {{ __('buildings.package.signer_blank') }}
    @endif
</p>
<table class="sign"><tr><td>{{ __('assemblies.docs.signature') }}</td><td class="gap"></td><td></td><td class="gap"></td><td></td></tr></table>
<p class="small">{{ __('buildings.registry.not_official') }}</p>
