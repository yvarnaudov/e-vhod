<?php

namespace App\Domain\Assemblies;

use App\Domain\Fees\Decimals;
use App\Enums\AssemblyStatus;
use App\Enums\AssemblyTemplate;
use App\Enums\DecisionType;
use App\Enums\MembershipStatus;
use App\Enums\ProxyKind;
use App\Enums\VoteChoice;
use App\Models\AbsenteeDeclaration;
use App\Models\AgendaItem;
use App\Models\Assembly;
use App\Models\Building;
use App\Models\Person;
use App\Models\TenantMembership;
use App\Models\Unit;
use App\Models\User;
use App\Models\Vote;
use App\Notifications\AssemblyInvitationNotification;
use App\Notifications\AssemblyStartedNotification;
use App\Notifications\NotificationPreferences;
use App\Support\SafeMail;
use App\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AssemblyService
{
    public function __construct(private QuorumCalculator $quorum, private VotingTally $tally, private CurrentTenant $current) {}

    public function rules(): AssemblyRules
    {
        return AssemblyRules::for($this->current->get());
    }

    // ---- preparation --------------------------------------------------------------------------------------------

    /**
     * What the printed documents of an assembly (invitation, attendance list, protocol) are made from. The protocol is also a page of the package
     * for the municipality, so the data is made in one place.
     *
     * @return array<string, mixed>
     */
    public function documentData(Assembly $assembly, bool $copy = false): array
    {
        $assembly->load(['building', 'calledBy:id,name', 'dominantOwner:id,name', 'items.affectedPerson:id,name']);

        return [
            'assembly' => $assembly, 'tenant' => $this->current->get(), 'quorum' => $this->quorum($assembly), 'rules' => $this->rules(),
            'attendance' => $assembly->attendances()->with('attendee:id,name', 'verifier:id,name')->get()->keyBy('unit_id'),
            'units' => Unit::where('building_id', $assembly->building_id)->with(['type:id,name', 'entrance:id,name', 'ownerships.person:id,name'])
                ->orderBy('entrance_id')->orderByRaw('CAST(number AS UNSIGNED)')->orderBy('number')->get(),
            'votes' => Vote::whereIn('agenda_item_id', $assembly->items->pluck('id'))->get()->groupBy('agenda_item_id'),
            'totalParts' => $assembly->totalIdealParts(),
            'copy' => $copy, // a copy certified «Вярно с оригинала» (чл. 16, ал. 7)
        ];
    }

    /** @param array<string, mixed> $data building_id, type, scheduled_at, location, called_by_person_id?, agenda_notes? */
    public function create(array $data, ?User $by): Assembly
    {
        $rules = $this->rules();
        $template = filled($data['template'] ?? null) ? AssemblyTemplate::from($data['template']) : null;
        $data['template'] = $template?->value;

        $assembly = Assembly::create($data + [
            'status' => AssemblyStatus::Draft,
            'quorum_required_bp' => $rules->quorumBp,
            'quorum_base_bp' => $rules->quorumBp,
            'majority_bp' => $rules->majorityBp,
            'notice_days' => $rules->noticeDays,
            'created_by' => $by?->getKey(),
        ]);

        $this->applyDominantOwner($assembly);

        if ($template !== null) {
            $this->syncAgenda($assembly, AssemblyTemplates::agenda($template, $assembly->building()->firstOrFail()));
        }

        return $assembly;
    }

    /**
     * When one person owns more than 51 % of the идеални части, the quorum is 75 % (ЗУЕС чл. 15, ал. 4); when not (any more), the ordinary one.
     * Looked at again when the invitation is posted and when the meeting starts, since ownership changes. The sessions held after a missing
     * quorum (ал. 2 and 3) keep their own thresholds: whether ал. 4 reaches them is for a lawyer.
     */
    public function applyDominantOwner(Assembly $assembly): void
    {
        if ($assembly->isRepeat() || ! in_array($assembly->status, [AssemblyStatus::Draft, AssemblyStatus::Invited], true)) {
            return;
        }

        $base = $assembly->quorum_base_bp ?? $assembly->quorum_required_bp;
        $dominant = DominantOwner::in($assembly->building()->firstOrFail());

        $assembly->update([
            'quorum_base_bp' => $base,
            'quorum_required_bp' => $dominant ? max($base, $this->rules()->dominantQuorumBp) : $base,
            'dominant_owner_person_id' => $dominant['person']->id ?? null,
            'dominant_owner_pct' => $dominant['pct'] ?? null,
        ]);
    }

    /**
     * Replace the agenda by diffing: existing items keep their ids (and any links), missing ones are removed.
     *
     * @param  list<array{id?: ?string, title: string, description?: ?string, decision_type: string, proposal_text?: ?string, related_fee_schedule_id?: ?string, affected_person_id?: ?string, also_by_objects?: bool, non_attendance?: bool}>  $items
     */
    public function syncAgenda(Assembly $assembly, array $items): void
    {
        $this->assertEditable($assembly);

        foreach (array_values($items) as $i => $row) {
            $type = DecisionType::from($row['decision_type']);

            if ($type->isAboutAPerson() && blank($row['affected_person_id'] ?? null)) {
                throw ValidationException::withMessages(["items.$i.affected_person_id" => __('assemblies.errors.affected_person')]);
            }

            if (! empty($row['non_attendance'])) {
                if (! $type->allowsNonAttendance()) {
                    throw ValidationException::withMessages(["items.$i.non_attendance" => __('assemblies.errors.non_attendance_type')]);
                }
                if (blank($row['proposal_text'] ?? null)) { // the invitation carries the draft decision (чл. 13, ал. 7)
                    throw ValidationException::withMessages(["items.$i.proposal_text" => __('assemblies.errors.non_attendance_proposal')]);
                }
            }
        }

        DB::transaction(function () use ($assembly, $items) {
            $existing = $assembly->items()->get()->keyBy('id');
            $keep = [];

            foreach (array_values($items) as $i => $row) {
                $attributes = [
                    'position' => $i + 1, 'title' => $row['title'], 'description' => $row['description'] ?? null,
                    'decision_type' => $row['decision_type'], 'proposal_text' => $row['proposal_text'] ?? null,
                    'related_fee_schedule_id' => $row['related_fee_schedule_id'] ?? null,
                    'affected_person_id' => DecisionType::from($row['decision_type'])->isAboutAPerson() ? ($row['affected_person_id'] ?? null) : null,
                    'non_attendance' => (bool) ($row['non_attendance'] ?? false) && DecisionType::from($row['decision_type'])->allowsNonAttendance(),
                    'also_by_objects' => (bool) ($row['also_by_objects'] ?? false) && DecisionType::from($row['decision_type'])->isVoted(),
                ];

                if (! empty($row['id']) && $existing->has($row['id'])) {
                    $existing[$row['id']]->update($attributes);
                    $keep[] = $row['id'];
                } else {
                    $keep[] = $assembly->items()->create($attributes)->id;
                }
            }

            $assembly->items()->whereNotIn('id', $keep)->delete();
        });
    }

    /**
     * Mark the invitation as posted at that date AND hour (draft → invited). ЗУЕС чл. 13: it is posted at least 7 days before the meeting
     * and the meeting is not on an official holiday or a rest day declared by the Council of Ministers — both only «в неотложни случаи»
     * otherwise, which needs a written reason and still at least 24 hours between the posting and the meeting. `$enforce = false` is for
     * history that is loaded (demo data), not for people.
     */
    public function invite(Assembly $assembly, CarbonImmutable $postedAt, ?string $urgentReason = null, bool $enforce = true): void
    {
        $this->assertStatus($assembly, [AssemblyStatus::Draft, AssemblyStatus::Invited]);

        if (! $assembly->items()->exists()) {
            throw ValidationException::withMessages(['assembly' => __('assemblies.errors.no_agenda')]);
        }

        $reason = filled($urgentReason) ? trim($urgentReason) : null;
        $short = ! $this->noticeIsLongEnough($postedAt, $assembly);
        $restDay = RestDays::name($assembly->scheduled_at, $this->rules()->restDays);

        if ($enforce && ($short || $restDay !== null)) {
            if ($reason === null) {
                throw ValidationException::withMessages(['posted_at' => $short
                    ? __('assemblies.errors.short_notice', ['days' => $assembly->notice_days])
                    : __('assemblies.errors.rest_day', ['name' => $restDay])]);
            }

            if ($postedAt->addHours(24)->gt($assembly->scheduled_at)) {
                throw ValidationException::withMessages(['posted_at' => __('assemblies.errors.urgent_too_short')]);
            }
        }

        $assembly->update([
            'status' => AssemblyStatus::Invited, 'invitation_posted_at' => $postedAt,
            'urgent_reason' => ($short || $restDay !== null) ? $reason : null, // only kept when it was needed
        ]);

        $this->applyDominantOwner($assembly->refresh());
    }

    public function noticeIsLongEnough(CarbonImmutable $postedOn, Assembly $assembly): bool
    {
        return $postedOn->startOfDay()->addDays($assembly->notice_days)->lte($assembly->scheduled_at);
    }

    /** E-mail the invitation to every owner of the building that has an address. Returns the number of recipients. */
    public function sendInvitations(Assembly $assembly): int
    {
        $this->assertStatus($assembly, [AssemblyStatus::Invited]);

        $assembly->load('building', 'items');
        $emails = Person::whereHas('ownerships.unit', fn ($q) => $q->where('building_id', $assembly->building_id))
            ->whereNotNull('email')->pluck('email')->map(fn ($e) => mb_strtolower($e))->unique()->values();

        $sent = 0;
        foreach ($emails as $email) {
            if (NotificationPreferences::mailOptedOut($email, 'assemblies')) {
                continue;
            }

            $sent += SafeMail::to($email, new AssemblyInvitationNotification($assembly, $this->current->get()->name)) ? 1 : 0;
        }

        // Accounts of the building's owners also get a bell entry (their e-mail went out by address above).
        $userIds = Person::whereHas('ownerships.unit', fn ($q) => $q->where('building_id', $assembly->building_id))->whereNotNull('user_id')->pluck('user_id')->unique();
        foreach (User::whereIn('id', TenantMembership::where('status', MembershipStatus::Active)->whereIn('user_id', $userIds)->select('user_id'))->get() as $user) {
            SafeMail::user($user, new AssemblyInvitationNotification($assembly, $this->current->get()->name));
        }

        $assembly->update(['invitation_sent_at' => now()]);

        return $sent;
    }

    // ---- the meeting --------------------------------------------------------------------------------------------

    public function start(Assembly $assembly): void
    {
        $this->assertStatus($assembly, [AssemblyStatus::Invited]);

        $this->applyDominantOwner($assembly); // ownership may have changed since the invitation
        $assembly->update(['status' => AssemblyStatus::Held, 'held_at' => now()]);

        $this->notifyStarted($assembly);
    }

    /** Tell the building's owners that have an account that the meeting is on (a failing mail never stops the meeting). */
    private function notifyStarted(Assembly $assembly): void
    {
        $assembly->loadMissing('building');
        $active = fn ($q) => $q->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', today()))
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', today()));

        $userIds = Person::whereNotNull('user_id')
            ->whereHas('ownerships', fn ($q) => $q->where($active)->whereHas('unit', fn ($q) => $q->where('building_id', $assembly->building_id)))
            ->pluck('user_id')->unique();

        foreach (User::whereIn('id', TenantMembership::where('status', MembershipStatus::Active)->whereIn('user_id', $userIds)->select('user_id'))->get() as $user) {
            SafeMail::user($user, new AssemblyStartedNotification($assembly));
        }
    }

    /**
     * Set exactly which units are present. A unit counts once, no matter how many co-owners attend.
     *
     * @param  list<array{unit_id: string, attendee_person_id?: ?string, proxy_name?: ?string, proxy_kind?: ?string, proxy_form?: ?string, proxy_certification?: ?string, proxy_document?: ?string}>  $entries
     */
    public function syncAttendance(Assembly $assembly, array $entries): QuorumResult
    {
        $this->assertStatus($assembly, [AssemblyStatus::Held]);
        $this->assertMeetingOpen($assembly);

        // A unit that voted by a declaration is not present: it cannot be both.
        $declared = $assembly->declarations()->whereIn('unit_id', array_column($entries, 'unit_id'))->exists();
        if ($declared) {
            throw ValidationException::withMessages(['attendance' => __('assemblies.errors.declared_not_present')]);
        }

        $units = Unit::where('building_id', $assembly->building_id)->whereIn('id', array_column($entries, 'unit_id'))->with('ownerships')->get()->keyBy('id');
        if ($units->count() !== count(array_unique(array_column($entries, 'unit_id')))) {
            throw ValidationException::withMessages(['attendance' => __('assemblies.errors.unit_building')]);
        }

        ProxyRules::check($entries, $units);

        DB::transaction(function () use ($assembly, $entries, $units) {
            $present = array_column($entries, 'unit_id');

            // Units that are no longer present lose their votes with their attendance.
            $removed = $assembly->attendances()->whereNotIn('unit_id', $present)->pluck('unit_id');
            Vote::whereIn('unit_id', $removed)->whereIn('agenda_item_id', $assembly->items()->pluck('id'))->delete();
            $assembly->attendances()->whereNotIn('unit_id', $present)->delete();

            foreach ($entries as $e) {
                $attendance = $assembly->attendances()->firstOrNew(['unit_id' => $e['unit_id']]);
                $attendance->fill([
                    // The weight is frozen when the unit is first marked present; later edits of the unit do not change a held assembly.
                    'ideal_parts_snapshot' => $attendance->exists ? $attendance->ideal_parts_snapshot : $units[$e['unit_id']]->ideal_parts,
                    'attendee_person_id' => $e['attendee_person_id'] ?? null,
                    'proxy_name' => filled($e['proxy_name'] ?? null) ? trim($e['proxy_name']) : null,
                    // Without a proxy there is nothing more to keep; a certification only means something for a third person.
                    'proxy_kind' => filled($e['proxy_name'] ?? null) ? ($e['proxy_kind'] ?? null) : null,
                    'proxy_form' => filled($e['proxy_name'] ?? null) ? ($e['proxy_form'] ?? null) : null,
                    'proxy_certification' => filled($e['proxy_name'] ?? null) && ($e['proxy_kind'] ?? null) === ProxyKind::ThirdParty->value ? ($e['proxy_certification'] ?? null) : null,
                    'proxy_document' => filled($e['proxy_name'] ?? null) ? ($e['proxy_document'] ?? null) : null,
                    'arrived_at' => $attendance->arrived_at ?? now(),
                    // How the person took part: in the room or by the video conference. Without a choice, what was recorded stays.
                    'recorded_via' => in_array($e['via'] ?? null, ['in_person', 'online'], true) ? $e['via'] : ($attendance->recorded_via ?? 'in_person'),
                ]);
                // Identity is only established for people who join online, and means nothing once they are marked as present in the room.
                if ($attendance->recorded_via !== 'online') {
                    $attendance->fill(['identity_verified_at' => null, 'identity_verified_by' => null, 'identity_note' => null]);
                }
                $attendance->save();
            }
        });

        return $this->quorum($assembly);
    }

    /**
     * The manager establishes the identity of those who joined by the video conference (ЗУЕС чл. 16, ал. 1: the conference must guarantee it):
     * one row per online unit, with the way it was done («лична карта пред камерата», «познат на управителя»…). The first time a unit is confirmed
     * records who and when; changing the note later keeps them; unchecking clears all three.
     *
     * @param  list<array{unit_id: string, verified?: bool, note?: ?string}>  $entries
     */
    public function verifyOnlineIdentity(Assembly $assembly, array $entries, User $by): void
    {
        $this->assertStatus($assembly, [AssemblyStatus::Held]);
        $this->assertMeetingOpen($assembly);

        $rows = $assembly->attendances()->whereIn('unit_id', array_column($entries, 'unit_id'))->get()->keyBy('unit_id');
        foreach ($entries as $e) {
            if (! ($rows[$e['unit_id']] ?? null)?->isOnline()) {
                throw ValidationException::withMessages(['identity' => __('assemblies.errors.not_online')]);
            }
        }

        DB::transaction(function () use ($entries, $rows, $by) {
            foreach ($entries as $e) {
                $row = $rows[$e['unit_id']];
                $note = filled($e['note'] ?? null) ? trim($e['note']) : null;

                if (! ($e['verified'] ?? false)) {
                    $row->update(['identity_verified_at' => null, 'identity_verified_by' => null, 'identity_note' => null]);

                    continue;
                }

                $row->update([
                    'identity_verified_at' => $row->identity_verified_at ?? now(),
                    'identity_verified_by' => $row->identity_verified_at ? $row->identity_verified_by : $by->getKey(),
                    'identity_note' => $note,
                ]);
            }
        });
    }

    /**
     * An owner marks their own units present from the portal while the meeting is held. A unit that is already present is left as it is
     * (the first co-owner, or the manager, decides); the weight is frozen now, exactly as when the manager does it.
     *
     * @param  array<string, ?string>  $unitPersons  unit id => the person (owner, linked to this user) who attends for it
     * @return int how many units were newly marked present
     */
    public function selfCheckIn(Assembly $assembly, User $by, array $unitPersons): int
    {
        $this->assertStatus($assembly, [AssemblyStatus::Held]);
        $this->assertMeetingOpen($assembly);

        if ($assembly->declarations()->whereIn('unit_id', array_keys($unitPersons))->exists()) {
            throw ValidationException::withMessages(['attendance' => __('assemblies.errors.declared_not_present')]);
        }

        $units = Unit::where('building_id', $assembly->building_id)->whereIn('id', array_keys($unitPersons))->get();
        if ($units->count() !== count($unitPersons)) {
            throw ValidationException::withMessages(['attendance' => __('assemblies.errors.unit_building')]);
        }

        $added = 0;
        foreach ($units as $unit) {
            $attendance = $assembly->attendances()->firstOrCreate(['unit_id' => $unit->id], [
                'ideal_parts_snapshot' => $unit->ideal_parts, 'attendee_person_id' => $unitPersons[$unit->id],
                'arrived_at' => now(), 'recorded_by' => $by->getKey(), 'recorded_via' => 'online',
            ]);
            $added += $attendance->wasRecentlyCreated ? 1 : 0;
        }

        return $added;
    }

    /**
     * An owner votes for their present units from the portal, with ONE choice for all of them. A vote can be set or changed by whoever gave it and never taken from someone
     * else: once a co-owner (or the manager) has voted for the unit, only the manager can change it.
     *
     * @param  array<string, string>  $choices  unit id => for|against|abstain
     */
    public function selfVote(Assembly $assembly, AgendaItem $item, User $by, array $choices): void
    {
        $this->assertStatus($assembly, [AssemblyStatus::Held]);
        $this->assertMeetingOpen($assembly);

        if (! $item->decision_type->isVoted()) {
            throw ValidationException::withMessages(['votes' => __('assemblies.errors.informational')]);
        }

        // an owner has one choice per point, whatever the number of their objects (ЗУЕС gives the right to vote by идеални части)
        if (count(array_unique($choices)) > 1) {
            throw ValidationException::withMessages(['votes' => __('assemblies.errors.one_choice')]);
        }

        $attending = $assembly->attendances()->whereIn('unit_id', array_keys($choices))->get()->keyBy('unit_id');
        if ($attending->count() !== count($choices)) {
            throw ValidationException::withMessages(['votes' => __('assemblies.errors.not_present')]);
        }
        if ($this->excludedUnits($assembly, $item)->pluck('id')->intersect(array_keys($choices))->isNotEmpty()) {
            throw ValidationException::withMessages(['votes' => __('assemblies.errors.excluded_voter')]);
        }

        DB::transaction(function () use ($item, $choices, $attending, $by) {
            foreach ($choices as $unitId => $choice) {
                $existing = Vote::where('agenda_item_id', $item->id)->where('unit_id', $unitId)->first();

                if ($existing && ($existing->recorded_via !== 'online' || $existing->recorded_by !== $by->getKey())) {
                    if ($existing->choice === VoteChoice::from($choice)) {
                        continue; // already decided that way
                    }

                    throw ValidationException::withMessages(['votes' => __('assemblies.errors.vote_locked')]);
                }

                Vote::updateOrCreate(
                    ['agenda_item_id' => $item->id, 'unit_id' => $unitId],
                    ['choice' => VoteChoice::from($choice), 'ideal_parts_snapshot' => $attending[$unitId]->ideal_parts_snapshot, 'recorded_by' => $by->getKey(), 'recorded_via' => 'online'],
                );
            }
        });
    }

    public function quorum(Assembly $assembly): QuorumResult
    {
        return $this->quorum->evaluate($this->presentMicro($assembly), $this->totalMicro($assembly), $assembly->quorum_required_bp);
    }

    public function presentMicro(Assembly $assembly): int
    {
        return (int) $assembly->attendances()->pluck('ideal_parts_snapshot')->sum(fn ($v) => Decimals::toScaledInt($v, 6));
    }

    public function totalMicro(Assembly $assembly): int
    {
        return $assembly->totalIdealPartsMicro();
    }

    /**
     * Record the votes of the present units for one item. A null choice clears a unit's vote.
     *
     * @param  array<string, ?string>  $choices  unit id => for|against|abstain|null
     */
    public function syncVotes(Assembly $assembly, AgendaItem $item, array $choices, ?User $by): TallyResult
    {
        $this->assertStatus($assembly, [AssemblyStatus::Held]);
        $this->assertMeetingOpen($assembly);

        if (! $item->decision_type->isVoted()) {
            throw ValidationException::withMessages(['votes' => __('assemblies.errors.informational')]);
        }

        $attending = $assembly->attendances()->get()->keyBy('unit_id');
        $excluded = $this->excludedUnits($assembly, $item)->pluck('id');
        foreach ($choices as $unitId => $choice) {
            if (! $attending->has($unitId)) {
                throw ValidationException::withMessages(['votes' => __('assemblies.errors.not_present')]);
            }
            if (filled($choice) && $excluded->contains($unitId)) {
                throw ValidationException::withMessages(['votes' => __('assemblies.errors.excluded_voter')]);
            }
        }

        DB::transaction(function () use ($item, $choices, $attending, $by) {
            foreach ($choices as $unitId => $choice) {
                if ($choice === null || $choice === '') {
                    Vote::where('agenda_item_id', $item->id)->where('unit_id', $unitId)->delete();

                    continue;
                }

                // A vote that is not changed stays as it was (and keeps showing who gave it, e.g. an owner from the portal).
                $existing = Vote::where('agenda_item_id', $item->id)->where('unit_id', $unitId)->first();
                if ($existing && $existing->choice === VoteChoice::from($choice)) {
                    continue;
                }

                Vote::updateOrCreate(
                    ['agenda_item_id' => $item->id, 'unit_id' => $unitId],
                    ['choice' => VoteChoice::from($choice), 'ideal_parts_snapshot' => $attending[$unitId]->ideal_parts_snapshot, 'recorded_by' => $by?->getKey(), 'recorded_via' => 'in_person'],
                );
            }
        });

        return $this->tally($assembly, $item);
    }

    /**
     * The units whose owners do not vote on a decision about a person (ЗУЕС чл. 17, ал. 2, т. 2): the units that person owns. A co-owner of
     * such a unit is left out with it — the votes are per unit, not per share — which a lawyer may want read otherwise.
     *
     * @return Collection<int, Unit>
     */
    public function excludedUnits(Assembly $assembly, AgendaItem $item): Collection
    {
        if (! $item->decision_type->isAboutAPerson() || $item->affected_person_id === null) {
            return new Collection;
        }

        return Unit::where('building_id', $assembly->building_id)
            ->whereHas('ownerships', fn ($q) => $q->where('person_id', $item->affected_person_id)
                ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', today()))
                ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', today())))
            ->get();
    }

    public function tally(Assembly $assembly, AgendaItem $item): TallyResult
    {
        $excluded = $this->excludedUnits($assembly, $item);
        $votes = Vote::where('agenda_item_id', $item->id)->whereNotIn('unit_id', $excluded->pluck('id'))->get();

        // Votes by declaration come from units that are not present (чл. 17а): they weigh in the percentages of ALL идеални части but are not
        // part of the present ones, and while declarations are still accepted the units that have not voted yet may still change the outcome.
        $presentUnits = $assembly->attendances()->pluck('unit_id');
        $absentee = (int) $votes->whereNotIn('unit_id', $presentUnits)->sum(fn (Vote $v) => Decimals::toScaledInt($v->ideal_parts_snapshot, 6));
        $stillCounting = $item->non_attendance && $assembly->acceptsDeclarations()
            ? max(0, $this->totalMicro($assembly) - $this->presentMicro($assembly) - $absentee)
            : 0;
        $sums = $votes->groupBy(fn (Vote $v) => $v->choice->value)
            ->map(fn (Collection $rows) => (int) $rows->sum(fn (Vote $v) => Decimals::toScaledInt($v->ideal_parts_snapshot, 6)));

        // чл. 17, ал. 7: some decisions also need more than half of the NUMBER of objects (every object of the building counts, present or not).
        $byObjects = $item->also_by_objects && $item->decision_type->isVoted();
        $totalUnits = $byObjects ? Unit::where('building_id', $assembly->building_id)->count() : null;
        $forUnits = $byObjects ? $votes->where('choice', VoteChoice::For)->count() : null;
        $remainingUnits = $byObjects ? max(0, $assembly->attendances()->count() - $votes->count()) : 0;

        return $this->tally->evaluate(
            $item->decision_type,
            $sums['for'] ?? 0, $sums['against'] ?? 0, $sums['abstain'] ?? 0,
            $this->presentMicro($assembly), $this->totalMicro($assembly), $assembly->majority_bp,
            $forUnits, $totalUnits, $remainingUnits,
            $excluded->sum(fn (Unit $u) => Decimals::toScaledInt($u->ideal_parts, 6)),
            (int) $assembly->attendances()->whereIn('unit_id', $excluded->pluck('id'))->pluck('ideal_parts_snapshot')->sum(fn ($v) => Decimals::toScaledInt($v, 6)),
            $absentee, $stillCounting,
        );
    }

    // ---- voting without attending (ЗУЕС чл. 17а) -------------------------------------------------------------

    /** The assembly decided, at the meeting, that the points marked for it are also voted by declarations within 7 days. */
    public function allowNonAttendance(Assembly $assembly): void
    {
        $this->assertStatus($assembly, [AssemblyStatus::Held]);
        $this->assertMeetingOpen($assembly);

        if (! $assembly->items()->where('non_attendance', true)->exists()) {
            throw ValidationException::withMessages(['assembly' => __('assemblies.errors.no_non_attendance_items')]);
        }

        $assembly->update(['non_attendance_voting' => true, 'non_attendance_ends_on' => $assembly->nonAttendanceWindowEnds()]);
    }

    /** The meeting itself is over (attendance and votes are locked); declarations are still taken until the 7 days are out. */
    public function endMeeting(Assembly $assembly): void
    {
        $this->assertStatus($assembly, [AssemblyStatus::Held]);

        if (! $assembly->non_attendance_voting) {
            throw ValidationException::withMessages(['assembly' => __('assemblies.errors.end_without_declarations')]);
        }

        $assembly->update(['meeting_ended_at' => $assembly->meeting_ended_at ?? now()]);
    }

    /**
     * A unit votes by a signed declaration (чл. 17а, ал. 3–4): the manager records what was handed in. One per unit; recording again replaces it.
     *
     * @param  array{signer_name: string, form: string, document_ref: string, received_on: string}  $data
     * @param  array<string, ?string>  $choices  agenda item id => for|against|abstain (only the points marked for it)
     */
    public function recordDeclaration(Assembly $assembly, Unit $unit, array $data, array $choices, ?User $by): AbsenteeDeclaration
    {
        $this->assertStatus($assembly, [AssemblyStatus::Held]);

        if (! $assembly->acceptsDeclarations()) {
            throw ValidationException::withMessages(['declaration' => __('assemblies.errors.declarations_closed')]);
        }
        if ($unit->building_id !== $assembly->building_id) {
            throw ValidationException::withMessages(['declaration' => __('assemblies.errors.unit_building')]);
        }
        if ($assembly->attendances()->where('unit_id', $unit->id)->exists()) {
            throw ValidationException::withMessages(['unit_id' => __('assemblies.errors.present_not_declared')]);
        }

        $received = CarbonImmutable::parse($data['received_on']);
        if ($received->lt(CarbonImmutable::instance($assembly->held_at ?? $assembly->scheduled_at)->startOfDay()) || $received->gt($assembly->non_attendance_ends_on) || $received->isFuture()) {
            throw ValidationException::withMessages(['received_on' => __('assemblies.errors.declaration_date', ['until' => $assembly->non_attendance_ends_on->format('d.m.Y')])]);
        }

        $items = $assembly->items()->where('non_attendance', true)->get()->keyBy('id');
        $choices = array_filter($choices, fn ($c) => filled($c));
        if ($choices === [] || array_diff_key($choices, $items->all()) !== []) {
            throw ValidationException::withMessages(['choices' => __('assemblies.errors.declaration_choices')]);
        }

        return DB::transaction(function () use ($assembly, $unit, $data, $choices, $by) {
            $declaration = $assembly->declarations()->firstOrNew(['unit_id' => $unit->id]);
            $declaration->fill([
                'signer_name' => trim($data['signer_name']), 'form' => $data['form'], 'document_ref' => trim($data['document_ref']),
                'received_on' => $data['received_on'], 'recorded_by' => $by?->getKey(),
            ])->save();

            $declaration->votes()->delete();
            foreach ($choices as $itemId => $choice) {
                Vote::create([
                    'agenda_item_id' => $itemId, 'unit_id' => $unit->id, 'choice' => VoteChoice::from($choice), 'ideal_parts_snapshot' => $unit->ideal_parts,
                    'recorded_by' => $by?->getKey(), 'recorded_via' => 'written', 'declaration_id' => $declaration->id,
                ]);
            }

            return $declaration;
        });
    }

    public function removeDeclaration(AbsenteeDeclaration $declaration): void
    {
        $this->assertStatus($declaration->assembly, [AssemblyStatus::Held]);

        if (! $declaration->assembly->acceptsDeclarations()) {
            throw ValidationException::withMessages(['declaration' => __('assemblies.errors.declarations_closed')]);
        }

        $declaration->delete(); // its votes go with it
    }

    /** Freeze quorum and results. Without quorum nothing can be decided. */
    public function close(Assembly $assembly): void
    {
        $this->assertStatus($assembly, [AssemblyStatus::Held]);

        // Declarations are accepted for 7 days after the meeting: the result cannot be frozen before they are in (чл. 17а, ал. 3).
        if ($assembly->acceptsDeclarations()) {
            throw ValidationException::withMessages(['assembly' => __('assemblies.errors.declarations_open', ['until' => $assembly->non_attendance_ends_on->format('d.m.Y')])]);
        }

        DB::transaction(function () use ($assembly) {
            $quorum = $this->quorum($assembly);

            foreach ($assembly->items()->get() as $item) {
                if (! $quorum->reached) {
                    $item->update(['result' => 'no_decision', 'for_pct' => null, 'against_pct' => null, 'abstain_pct' => null]);

                    continue;
                }

                if (! $item->decision_type->isVoted()) {
                    $item->update(['result' => null, 'for_pct' => null, 'against_pct' => null, 'abstain_pct' => null]); // nothing was decided

                    continue;
                }

                $tally = $this->tally($assembly, $item);
                $item->update([
                    'result' => $tally->status === TallyResult::PENDING ? 'no_decision' : $tally->status,
                    'for_pct' => round($tally->forPct(), 4),
                    'against_pct' => round($tally->againstPct(), 4),
                    'abstain_pct' => round($tally->abstainPct(), 4),
                ]);
            }

            $assembly->update([
                'status' => AssemblyStatus::Closed, 'closed_at' => now(), 'total_ideal_parts' => Building::microToDecimal($quorum->totalMicro),
                'quorum_reached' => $quorum->reached, 'quorum_reached_pct' => round($quorum->percent(), 4),
            ]);
        });
    }

    public function cancel(Assembly $assembly, string $reason): void
    {
        $this->assertStatus($assembly, [AssemblyStatus::Draft, AssemblyStatus::Invited, AssemblyStatus::Held]);

        $assembly->update(['status' => AssemblyStatus::Cancelled, 'cancel_reason' => $reason]);
    }

    /**
     * After a meeting without quorum (ЗУЕС чл. 15): the first repeat session is held the same day, `repeat_delay_minutes` later, and is lawful with
     * at least `repeat_quorum_pct` (26%) present; if that one has no quorum either, the next one is held the next day at the same hour and is lawful
     * whatever the attendance. Each copies the agenda (the thresholds of чл. 17 stay as they are) and cannot be created while the previous one has a quorum.
     */
    public function createRepeatSession(Assembly $assembly, ?User $by): Assembly
    {
        $this->assertStatus($assembly, [AssemblyStatus::Closed]);

        if ($assembly->quorum_reached !== false) {
            throw ValidationException::withMessages(['assembly' => __('assemblies.errors.had_quorum')]);
        }
        if ($assembly->repeatSession()->exists()) {
            throw ValidationException::withMessages(['assembly' => __('assemblies.errors.repeat_exists')]);
        }
        // the next-day session needs no quorum, so there is nothing after it
        $second = $assembly->isRepeat() && $assembly->parent?->isRepeat();
        if ($second) {
            throw ValidationException::withMessages(['assembly' => __('assemblies.errors.repeat_exists')]);
        }

        $rules = $this->rules();
        $nextDay = $assembly->isRepeat(); // this one was already the session an hour later

        return DB::transaction(function () use ($assembly, $by, $rules, $nextDay) {
            $repeat = Assembly::create([
                'building_id' => $assembly->building_id, 'parent_assembly_id' => $assembly->id, 'type' => $assembly->type,
                'status' => AssemblyStatus::Invited,
                'scheduled_at' => $nextDay ? $assembly->scheduled_at->copy()->addDay() : $assembly->scheduled_at->copy()->addMinutes($rules->repeatDelayMinutes),
                'location' => $assembly->location, 'meeting_url' => $assembly->meeting_url, 'meeting_note' => $assembly->meeting_note, 'called_by_person_id' => $assembly->called_by_person_id,
                'invitation_posted_at' => $assembly->invitation_posted_at, // the original invitation announced the repeat sessions
                'agenda_notes' => $assembly->agenda_notes,
                'quorum_required_bp' => $nextDay ? 0 : $rules->repeatQuorumBp, 'majority_bp' => $assembly->majority_bp, 'notice_days' => $assembly->notice_days, 'created_by' => $by?->getKey(),
            ]);

            foreach ($assembly->items()->get() as $item) {
                $repeat->items()->create([
                    'position' => $item->position, 'title' => $item->title, 'description' => $item->description, 'decision_type' => $item->decision_type,
                    'proposal_text' => $item->proposal_text, 'related_fee_schedule_id' => $item->related_fee_schedule_id, 'affected_person_id' => $item->affected_person_id, 'also_by_objects' => $item->also_by_objects,
                ]);
            }

            return $repeat;
        });
    }

    /** @param list<AssemblyStatus> $allowed */
    private function assertStatus(Assembly $assembly, array $allowed): void
    {
        if (! in_array($assembly->status, $allowed, true)) {
            throw ValidationException::withMessages(['assembly' => __('assemblies.errors.invalid_state', ['status' => $assembly->status->label()])]);
        }
    }

    /** After the meeting itself is over only declarations still arrive. */
    private function assertMeetingOpen(Assembly $assembly): void
    {
        if ($assembly->meeting_ended_at !== null) {
            throw ValidationException::withMessages(['assembly' => __('assemblies.errors.meeting_ended')]);
        }
    }

    private function assertEditable(Assembly $assembly): void
    {
        if (! $assembly->isEditable()) {
            throw ValidationException::withMessages(['assembly' => __('assemblies.errors.locked')]);
        }
    }
}
