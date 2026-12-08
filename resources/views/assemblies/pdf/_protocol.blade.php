    <h1>{{ mb_strtoupper(__('assemblies.protocol.title')) }}</h1>
    <p class="center">{{ __('assemblies.protocol.subtitle', ['type' => mb_strtolower($assembly->type->label())]) }}<br>{{ $assembly->building->name }}, {{ $assembly->building->address }}</p>
    <p class="center muted">{{ $tenant->legal_name ?: $tenant->name }}@if($tenant->eik) · ЕИК {{ $tenant->eik }}@endif @if($line = \App\Domain\Compliance\ManagerRegistration::line($tenant))<br>{{ $line }}@endif</p>

    <p>{{ __('assemblies.protocol.held', ['date' => $assembly->scheduled_at->format('d.m.Y'), 'time' => $assembly->scheduled_at->format('H:i'), 'place' => $assembly->location]) }}
        @if($assembly->calledBy){{ __('assemblies.protocol.called_by', ['name' => $assembly->calledBy->name]) }}@endif
        @if($assembly->isRepeat()){{ __('assemblies.protocol.repeat') }}@endif</p>

    <h2>{{ __('assemblies.protocol.attendance') }}</h2>
    <p>{{ __('assemblies.protocol.attendance_text', [
        'units' => $attendance->count(), 'all' => $units->count(),
        'parts' => number_format($quorum->presentMicro / 1_000_000, 4, ',', ' '), 'total' => number_format((float) $totalParts, 2, ',', ' '),
        'pct' => number_format($quorum->percent(), 2, ',', ''),
    ]) }}</p>
    <p>
        @if($assembly->quorum_required_bp === 0)
            {{ __('assemblies.protocol.quorum_not_required') }}
        @elseif($assembly->quorum_reached)
            <span class="adopted">{{ __('assemblies.protocol.quorum_reached', ['required' => number_format($assembly->quorum_required_bp / 100, 0)]) }}</span>
        @else
            <span class="rejected">{{ __('assemblies.protocol.quorum_missing', ['required' => number_format($assembly->quorum_required_bp / 100, 0)]) }}</span>
        @endif
    </p>
    @if($assembly->dominant_owner_person_id && $assembly->dominantOwner)
        <p class="muted">{{ __('assemblies.protocol.dominant_owner', ['name' => $assembly->dominantOwner->name, 'pct' => number_format((float) $assembly->dominant_owner_pct, 2, ',', ''), 'quorum' => number_format($assembly->quorum_required_bp / 100, 0)]) }}</p>
    @endif
    @php($proxies = $attendance->filter(fn ($a) => $a->proxy_name))
    @if($proxies->isNotEmpty())
        <p><b>{{ __('assemblies.protocol.proxies') }}:</b></p>
        <ul>
            @foreach($proxies as $a)
                <li>{{ $units->firstWhere('id', $a->unit_id)?->label() }} — {{ $a->proxy_name }}
                    ({{ collect([$a->proxy_kind?->label(), $a->proxy_form?->label(), $a->proxy_certification?->label(), $a->proxy_document])->filter()->implode('; ') }})</li>
            @endforeach
        </ul>
        @if($proxies->contains(fn ($a) => $a->proxy_form !== \App\Enums\ProxyForm::Oral))
            <p class="small">{{ __('assemblies.protocol.proxies_attached', ['count' => $proxies->filter(fn ($a) => $a->proxy_form !== \App\Enums\ProxyForm::Oral)->count()]) }}</p>
        @endif
    @endif

    @php($online = $attendance->filter(fn ($a) => $a->isOnline()))
    @if($online->isNotEmpty())
        {{-- чл. 16, ал. 1: the participation of the online participants is recorded, and the identity the conference had to guarantee --}}
        <h2>{{ __('assemblies.protocol.online_title') }}</h2>
        <p>{{ __('assemblies.protocol.online_text') }}@if($assembly->hasVideo()) {{ __('assemblies.protocol.online_text_url', ['url' => $assembly->meeting_url]) }}@endif</p>
        <table style="font-size:9px">
            <thead><tr><th>{{ __('assemblies.protocol.online_unit') }}</th><th>{{ __('assemblies.protocol.online_who') }}</th><th>{{ __('assemblies.protocol.online_joined') }}</th><th>{{ __('assemblies.protocol.online_identity') }}</th></tr></thead>
            <tbody>
                @foreach($online as $a)
                    <tr>
                        <td>{{ $units->firstWhere('id', $a->unit_id)?->label() }}</td>
                        <td>{{ $a->proxy_name ?: ($a->attendee?->name ?? '') }}</td>
                        <td>{{ $a->arrived_at?->format('H:i') }}</td>
                        <td>@if($a->identity_verified_at){{ __('assemblies.protocol.identity_yes', ['name' => $a->verifier?->name ?? '—', 'at' => $a->identity_verified_at->format('d.m.Y H:i')]) }}@if($a->identity_note); {{ $a->identity_note }}@endif @else<span class="rejected">{{ __('assemblies.protocol.identity_no') }}</span>@endif</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <p class="small">{{ __('assemblies.protocol.online_statements') }}<br>________________________________________________________________________________</p>
    @endif

    @if($assembly->non_attendance_voting)
        {{-- чл. 17а, ал. 3: the decision to vote without attending is written in the protocol, and чл. 16, ал. 5: so is the list of the declarations --}}
        <h2>{{ __('assemblies.protocol.remote_title') }}</h2>
        <p>{{ __('assemblies.protocol.remote_decided', ['until' => $assembly->non_attendance_ends_on->format('d.m.Y')]) }}</p>
        <table style="font-size:9px">
            <thead><tr><th>{{ __('assemblies.docs.unit') }}</th><th>{{ __('assemblies.protocol.remote_signer') }}</th><th>{{ __('assemblies.protocol.remote_form') }}</th><th>{{ __('assemblies.protocol.remote_doc') }}</th><th>{{ __('assemblies.protocol.remote_received') }}</th></tr></thead>
            <tbody>
                @forelse($assembly->declarations()->with('unit.type:id,name', 'unit.entrance:id,name')->get() as $d)
                    <tr><td>{{ $d->unit->label() }}</td><td>{{ $d->signer_name }}</td><td>{{ $d->form->label() }}</td><td>{{ $d->document_ref }}</td><td>{{ $d->received_on->format('d.m.Y') }}</td></tr>
                @empty
                    <tr><td colspan="5" class="muted">{{ __('assemblies.protocol.remote_none') }}</td></tr>
                @endforelse
            </tbody>
        </table>
        <p class="small">{{ __('assemblies.protocol.remote_attached') }}</p>
    @endif

    <h2>{{ __('assemblies.protocol.agenda') }}</h2>
    @foreach($assembly->items as $item)
        <div class="item">
            <b>{{ $item->position }}. {{ $item->title }}</b>
            @if($item->description)<div class="muted">{{ $item->description }}</div>@endif
            @if($item->proposal_text)<div><i>{{ __('assemblies.protocol.proposal') }}:</i> {{ $item->proposal_text }}</div>@endif
            @if($item->decision_type->isVoted())
                <div class="muted">{{ __('assemblies.protocol.rule') }}: {{ $item->decision_type->label() }}</div>
                @if($item->result !== 'no_decision' || $assembly->quorum_reached)
                    <div>{{ __('assemblies.protocol.votes', [
                        'for' => number_format((float) $item->for_pct, 2, ',', ''), 'against' => number_format((float) $item->against_pct, 2, ',', ''), 'abstain' => number_format((float) $item->abstain_pct, 2, ',', ''),
                        'base' => match ($item->decision_type) {
                            \App\Enums\DecisionType::MajorityOfPresent => __('assemblies.protocol.base_present'),
                            \App\Enums\DecisionType::RemovalFromBuilding => __('assemblies.protocol.base_without', ['name' => $item->affectedPerson?->name]),
                            default => __('assemblies.protocol.base_all'),
                        },
                    ]) }}</div>
                @endif
            @endif
            @if($item->decision_type->isVoted())
                <div class="{{ $item->result }}">{{ __('assemblies.protocol.decision') }}: {{ mb_strtoupper(__('enums.agenda_result.'.($item->result ?? 'no_decision'))) }}</div>
            @else
                <div class="muted">{{ __('enums.agenda_result.informational') }}</div>
            @endif
        </div>
    @endforeach

    {{-- Who voted how (ЗУЕС чл. 16, ал. 5): one line per present unit, one column per voted point, and a place for the signature. --}}
    @php($voted = $assembly->items->filter(fn ($i) => $i->decision_type->isVoted())->values())
    @php($declared = $assembly->declarations()->get()->keyBy('unit_id'))
    @if($attendance->isNotEmpty() || $declared->isNotEmpty())
        <h2>{{ __('assemblies.protocol.named_votes') }}</h2>
        <table style="font-size:9px">
            <thead><tr>
                <th>{{ __('assemblies.docs.unit') }}</th><th>{{ __('assemblies.docs.owners') }}</th><th class="r">{{ __('assemblies.docs.ideal_parts') }}</th><th>{{ __('assemblies.protocol.how') }}</th>
                @foreach($voted as $item)<th class="center">{{ __('assemblies.protocol.point', ['n' => $item->position]) }}</th>@endforeach
                <th style="width:16%">{{ __('assemblies.docs.signature') }}</th>
            </tr></thead>
            <tbody>
                @foreach($units->filter(fn ($u) => $attendance->has($u->id) || $declared->has($u->id)) as $unit)
                    @php($a = $attendance[$unit->id] ?? null)
                    @if($a === null)
                        @php($d = $declared[$unit->id])
                        <tr>
                            <td>{{ $unit->label() }}</td>
                            <td>{{ $unit->ownerships->map(fn ($o) => $o->person->name)->implode(', ') }}<br><span class="muted">{{ __('assemblies.protocol.by_declaration', ['name' => $d->signer_name]) }}</span></td>
                            <td class="r">{{ number_format((float) $unit->ideal_parts, 4, ',', ' ') }}</td>
                            <td>{{ __('assemblies.protocol.via.declaration') }}</td>
                            @foreach($voted as $item)
                                @php($v = $votes->get($item->id)?->firstWhere('unit_id', $unit->id))
                                <td class="center">{{ $v ? __('assemblies.protocol.choice.'.$v->choice->value) : '–' }}</td>
                            @endforeach
                            <td class="muted">{{ $d->document_ref }}</td>
                        </tr>
                        @continue
                    @endif
                    <tr>
                        <td>{{ $unit->label() }}@if($unit->isCoOwned())*@endif</td>
                        <td>{{ $unit->ownerships->map(fn ($o) => $o->person->name)->implode(', ') }}@if($a->proxy_name)<br><span class="muted">{{ __('assemblies.protocol.by_proxy', ['name' => $a->proxy_name]) }}</span>@endif</td>
                        <td class="r">{{ number_format((float) $a->ideal_parts_snapshot, 4, ',', ' ') }}</td>
                        <td>{{ $a->proxy_name ? __('assemblies.protocol.proxy') : __('assemblies.protocol.via.'.$a->recorded_via) }}</td>
                        @foreach($voted as $item)
                            @php($v = $votes->get($item->id)?->firstWhere('unit_id', $unit->id))
                            <td class="center">{{ $v ? __('assemblies.protocol.choice.'.$v->choice->value) : '–' }}</td>
                        @endforeach
                        <td style="height:20px">@if($a->recorded_via === 'online')<span class="muted">{{ __('assemblies.protocol.online_signature') }}</span>@endif</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <p class="small">{{ __('assemblies.protocol.legend') }}</p>
        @if($units->contains(fn ($u) => ($attendance->has($u->id) || $declared->has($u->id)) && $u->isCoOwned()))
            <p class="small">* {{ __('assemblies.protocol.co_owned') }}</p>
        @endif
    @endif

    <table class="sign"><tr>
        <td>{{ __('assemblies.protocol.chair') }}</td><td class="gap"></td><td>{{ __('assemblies.protocol.secretary') }}</td><td class="gap"></td><td>{{ __('assemblies.protocol.counters') }}</td>
    </tr></table>
    @if($copy ?? false)
        <table class="sign"><tr><td>{{ __('assemblies.protocol.true_copy') }}</td><td class="gap"></td><td>{{ __('assemblies.protocol.copy_signed_by') }}</td><td class="gap"></td><td></td></tr></table>
    @endif
    <div class="small">{{ __('assemblies.protocol.footer', ['at' => $assembly->closed_at?->format('d.m.Y H:i')]) }}</div>
