<!DOCTYPE html>
<html lang="bg"><head><meta charset="utf-8"><title>{{ __('assemblies.invitation.title') }}</title>@include('assemblies.pdf._style')</head>
<body>
    <h1>{{ mb_strtoupper(__('assemblies.invitation.title')) }}</h1>
    <p class="center muted">{{ $tenant->legal_name ?: $tenant->name }}@if($line = \App\Domain\Compliance\ManagerRegistration::line($tenant))<br>{{ $line }}@endif</p>

    <p>{{ __('assemblies.invitation.intro', ['type' => mb_strtolower($assembly->type->label()), 'building' => $assembly->building->name, 'address' => trim($assembly->building->address.($assembly->building->city ? ', '.$assembly->building->city : ''))]) }}</p>

    <table>
        <tr><th style="width:25%">{{ __('assemblies.docs.date') }}</th><td>{{ $assembly->scheduled_at->format('d.m.Y') }}</td></tr>
        <tr><th>{{ __('assemblies.docs.time') }}</th><td>{{ $assembly->scheduled_at->format('H:i') }}</td></tr>
        <tr><th>{{ __('assemblies.docs.place') }}</th><td>{{ $assembly->location }}</td></tr>
        @if($assembly->building->board_email)<tr><th>{{ __('assemblies.docs.board_email') }}</th><td>{{ $assembly->building->board_email }}</td></tr>@endif
    </table>

    @if($assembly->hasVideo())
        {{-- чл. 16, ал. 1: a mixed meeting, in the room and by a video conference that identifies the participants --}}
        <h2>{{ __('assemblies.invitation.video_title') }}</h2>
        <p>{{ __('assemblies.invitation.video_text', ['url' => $assembly->meeting_url]) }}@if($assembly->meeting_note) {{ __('assemblies.invitation.video_note', ['note' => $assembly->meeting_note]) }}@endif</p>
    @endif

    <h2>{{ __('assemblies.docs.agenda') }}</h2>
    @foreach($assembly->items as $item)
        <p><b>{{ $item->position }}. {{ $item->title }}</b>@if($item->description)<br><span class="muted">{{ $item->description }}</span>@endif</p>
    @endforeach
    @if($assembly->agenda_notes)<p>{{ $assembly->agenda_notes }}</p>@endif

    @php($remote = $assembly->items->where('non_attendance', true))
    @if($remote->isNotEmpty())
        {{-- чл. 13, ал. 7 and чл. 17а: the draft decisions for a voting without attending, and the term for it --}}
        <h2>{{ __('assemblies.invitation.remote_title') }}</h2>
        <p>{{ __('assemblies.invitation.remote_text', ['until' => $assembly->nonAttendanceWindowEnds()->format('d.m.Y'), 'email' => $assembly->building->board_email ?: '________________']) }}</p>
        @foreach($remote as $item)
            <p><b>{{ $item->position }}. {{ $item->title }}</b><br>{{ $item->proposal_text }}</p>
        @endforeach
    @endif

    <p>{{ __('assemblies.invitation.quorum_notice', ['delay' => $rules->repeatDelayMinutes, 'repeat' => rtrim(rtrim(number_format($rules->repeatQuorumBp / 100, 2, ',', ''), '0'), ',')]) }}</p>
    <p>{{ __('assemblies.invitation.posted', ['date' => $assembly->invitation_posted_at?->format('d.m.Y') ?? '____.____.______', 'time' => $assembly->invitation_posted_at?->format('H:i') ?? '____']) }}</p>
    @if($assembly->urgent_reason)<p><b>{{ __('assemblies.invitation.urgent', ['reason' => $assembly->urgent_reason]) }}</b></p>@endif

    <table class="sign"><tr><td>{{ $assembly->calledBy?->name ?? __('assemblies.docs.called_by') }}<br>{{ __('assemblies.docs.called_by') }}</td><td class="gap"></td><td></td></tr></table>

    {{-- The record of the posting that the law asks for (чл. 13, ал. 1): date, hour and place, signed by those who convene. --}}
    <div style="page-break-before: always"></div>
    <h1>{{ mb_strtoupper(__('assemblies.invitation.record_title')) }}</h1>
    <p class="center muted">{{ __('assemblies.invitation.record_law') }}</p>
    <table>
        <tr><th style="width:30%">{{ __('assemblies.notice.record_date') }}</th><td>{{ $assembly->invitation_posted_at?->format('d.m.Y') }}</td></tr>
        <tr><th>{{ __('assemblies.notice.record_time') }}</th><td>{{ $assembly->invitation_posted_at?->format('H:i') }}</td></tr>
        <tr><th>{{ __('assemblies.invitation.record_place') }}</th><td>{{ __('assemblies.invitation.record_place_value') }}, {{ $assembly->building->name }}</td></tr>
        @if($assembly->urgent_reason)<tr><th>{{ __('assemblies.invitation.urgent', ['reason' => '']) }}</th><td>{{ $assembly->urgent_reason }}</td></tr>@endif
    </table>
    <p>{{ __('assemblies.invitation.record_text') }}</p>
    <table class="sign"><tr><td>{{ $assembly->calledBy?->name ?? __('assemblies.docs.called_by') }}</td><td class="gap"></td><td>{{ __('assemblies.docs.signature') }}</td><td class="gap"></td><td></td></tr></table>
</body></html>
