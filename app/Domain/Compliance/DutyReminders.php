<?php

namespace App\Domain\Compliance;

use App\Enums\AssemblyStatus;
use App\Enums\MembershipStatus;
use App\Enums\OfficerPosition;
use App\Models\Assembly;
use App\Models\Building;
use App\Models\BuildingOfficer;
use App\Models\PassportMeasure;
use App\Models\TechnicalPassport;
use App\Models\TenantMembership;
use App\Models\User;
use App\Notifications\DutyReminderNotification;
use App\Support\SafeMail;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The deadlines ЗУЕС puts on the board, as things to be reminded of:
 *  - a mandate of the board, the manager or the controller ends (they are elected for up to two years, чл. 19, ал. 2 and чл. 24, ал. 1) and the election
 *    meeting is called at the latest 7 days before it (чл. 23, ал. 1, т. 12а);
 *  - a professional manager's contract ends (up to two years; a new manager is chosen up to three months before, otherwise it is extended by up to
 *    three months, чл. 19, ал. 8–9);
 *  - the assembly was not held for a year (чл. 12, ал. 1; after a year any owner may convene it, ал. 5);
 *  - the technical passport: the assembly decides on its measures within 3 months of its issue, and each measure has a deadline (чл. 53);
 *  - the register of the етажна собственост: the municipality is told within a month of the election of the board and within 14 days of a change
 *    (чл. 47е; a fine for the chairman, чл. 56). Reminded when it starts, a week before and once it is late (BoardRegistration has the dates).
 * Each is reminded about once per date it falls on (the marker is the date), and shown on the dashboard for as long as it is near.
 */
final class DutyReminders
{
    public const MANDATE = 'mandate';

    public const CONTRACT = 'contract';

    public const ASSEMBLY = 'assembly';

    public const PASSPORT = 'passport';

    public const REGISTRY = 'registry';

    /** Days before the registry deadline of the second reminder. */
    public const REGISTRY_SOON_DAYS = 7;

    /** Days after the registry deadline it stays on the dashboard. */
    public const REGISTRY_LATE_DAYS = 90;

    /** Days before a passport deadline (the decision of the assembly, or a measure) that it starts to be shown and reminded of. */
    public const PASSPORT_LEAD_DAYS = 30;

    /** Days before a mandate ends that it starts to be shown and reminded of: room for the 7 days of the invitation and the meeting. */
    public const MANDATE_LEAD_DAYS = 45;

    /** Months before a professional manager's contract ends: the new manager is chosen 3 months before the end, so the reminder is a month earlier. */
    public const CONTRACT_LEAD_MONTHS = 4;

    /** Days before the year since the last assembly is full. */
    public const ASSEMBLY_LEAD_DAYS = 60;

    /** The posts that are elected for up to two years. */
    public static function termLimited(): array
    {
        return [OfficerPosition::Chairman, OfficerPosition::BoardMember, OfficerPosition::Manager, OfficerPosition::HouseManager, OfficerPosition::Controller];
    }

    /**
     * What is near or overdue today, with the date it is about.
     *
     * @return list<array{kind: string, building: Building, date: CarbonImmutable, key: string, params: array<string, mixed>, mark: callable}>
     */
    public static function due(?CarbonInterface $today = null): array
    {
        $today = CarbonImmutable::instance($today ?? today())->startOfDay();
        $buildings = Building::get()->keyBy('id');
        $items = [];

        // 1. A mandate that ends within the lead time (or ended in the last 90 days with nobody elected after it).
        $positions = array_map(fn ($p) => $p->value, self::termLimited());
        foreach (BuildingOfficer::whereIn('position', $positions)->whereNotNull('valid_to')->with('person:id,name')->get() as $o) {
            $end = CarbonImmutable::instance($o->valid_to)->startOfDay();
            $building = $buildings[$o->building_id] ?? null;

            if ($building === null || $end->lt($today->subDays(90)) || $end->gt($today->addDays(self::MANDATE_LEAD_DAYS))) {
                continue;
            }

            // already replaced: someone else holds the same post after this one ends
            $replaced = BuildingOfficer::where('building_id', $o->building_id)->where('position', $o->position->value)->whereKeyNot($o->id)
                ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>', $end->toDateString()))->exists();
            if ($replaced) {
                continue;
            }

            $items[] = [
                'kind' => self::MANDATE, 'building' => $building, 'date' => $end, 'key' => $end->lt($today) ? 'mandate_ended' : 'mandate',
                'params' => ['name' => $o->person->name, 'position' => $o->position->label(), 'date' => $end->format('d.m.Y'), 'convene' => $end->subDays(7)->format('d.m.Y')],
                'mark' => fn () => $o->forceFill(['reminded_for' => $end])->saveQuietly(), 'reminded' => $o->reminded_for?->toDateString() === $end->toDateString(),
            ];
        }

        // 2. A professional manager's contract.
        foreach ($buildings as $building) {
            $end = $building->managerContractEndsOn();
            if ($end === null || $end->lt($today->subMonths(3)) || $end->gt($today->addMonths(self::CONTRACT_LEAD_MONTHS))) {
                continue;
            }

            $items[] = [
                'kind' => self::CONTRACT, 'building' => $building, 'date' => $end, 'key' => $end->lt($today) ? 'contract_ended' : 'contract',
                'params' => ['date' => $end->format('d.m.Y'), 'choose' => $end->subMonths(3)->format('d.m.Y'), 'until' => $end->addMonths(3)->format('d.m.Y')],
                'mark' => fn () => $building->forceFill(['manager_contract_reminded_for' => $end])->saveQuietly(), 'reminded' => $building->manager_contract_reminded_for?->toDateString() === $end->toDateString(),
            ];
        }

        // 3. The yearly assembly: a year after the last one that was held (or after the building was entered, if none was).
        foreach ($buildings as $building) {
            $last = Assembly::where('building_id', $building->id)->whereIn('status', [AssemblyStatus::Held, AssemblyStatus::Closed])->max('scheduled_at');
            $since = CarbonImmutable::parse($last ?? $building->created_at)->startOfDay();
            $due = $since->addYear();

            // an assembly already on its way (invited) is the answer
            $planned = Assembly::where('building_id', $building->id)->where('status', AssemblyStatus::Invited)->whereDate('scheduled_at', '>=', $today)->exists();
            if ($planned || $due->gt($today->addDays(self::ASSEMBLY_LEAD_DAYS))) {
                continue;
            }

            $items[] = [
                'kind' => self::ASSEMBLY, 'building' => $building, 'date' => $due, 'key' => $due->lt($today) ? 'assembly_overdue' : 'assembly',
                'params' => ['date' => $due->format('d.m.Y'), 'last' => $last ? CarbonImmutable::parse($last)->format('d.m.Y') : null],
                'mark' => fn () => $building->forceFill(['assembly_reminded_for' => $due])->saveQuietly(), 'reminded' => $building->assembly_reminded_for?->toDateString() === $due->toDateString(),
            ];
        }

        // 4. The technical passport (чл. 53): the assembly decides on its measures within 3 months of the issue, and each measure has its own deadline.
        // Not while the passport is hidden (config buildings.passport).
        if (config('buildings.passport')) {
            foreach (TechnicalPassport::whereNotNull('issued_on')->get() as $passport) {
                $building = $buildings[$passport->building_id] ?? null;
                $due = $passport->decisionDueOn();

                if ($building !== null && $passport->needsDecision() && ! $due->lt($today->subDays(180)) && ! $due->gt($today->addDays(self::PASSPORT_LEAD_DAYS))) {
                    $items[] = [
                        'kind' => self::PASSPORT, 'building' => $building, 'date' => $due, 'key' => $due->lt($today) ? 'passport_decision_overdue' : 'passport_decision',
                        'params' => ['date' => $due->format('d.m.Y')],
                        'mark' => fn () => $passport->forceFill(['reminded_for' => $due])->saveQuietly(), 'reminded' => $passport->reminded_for?->toDateString() === $due->toDateString(),
                    ];
                }
            }

            foreach (PassportMeasure::where('status', PassportMeasure::OPEN)->whereNotNull('deadline')->get() as $measure) {
                $end = CarbonImmutable::instance($measure->deadline)->startOfDay();
                $building = $buildings[$measure->building_id] ?? null;

                if ($building === null || $end->lt($today->subDays(90)) || $end->gt($today->addDays(self::PASSPORT_LEAD_DAYS))) {
                    continue;
                }

                $items[] = [
                    'kind' => self::PASSPORT, 'building' => $building, 'date' => $end, 'key' => $end->lt($today) ? 'passport_measure_overdue' : 'passport_measure',
                    'params' => ['date' => $end->format('d.m.Y'), 'measure' => Str::limit($measure->description, 80)],
                    'mark' => fn () => $measure->forceFill(['reminded_for' => $end])->saveQuietly(), 'reminded' => $measure->reminded_for?->toDateString() === $end->toDateString(),
                ];
            }
        }

        // 5. The register: the first entry after the election, or a change after the entry.
        foreach ($buildings as $building) {
            $registration = BoardRegistration::for($building, $today);
            $deadline = $registration['deadline'];

            if ($deadline === null || $deadline->lt($today->subDays(self::REGISTRY_LATE_DAYS))) {
                continue;
            }

            $deadline = CarbonImmutable::instance($deadline);
            $late = $deadline->lt($today);
            $change = $registration['deadline_kind'] === BoardRegistration::DEADLINE_CHANGE;
            $since = $change ? $registration['changed_on']->format('d.m.Y') : $registration['election']?->scheduled_at->format('d.m.Y');
            // The stage it is at names the reminder: from the start (the deadline itself), the last week (a week before), late (the day after).
            $stage = $late ? $deadline->addDay() : ($deadline->subDays(self::REGISTRY_SOON_DAYS)->lte($today) ? $deadline->subDays(self::REGISTRY_SOON_DAYS) : $deadline);

            $items[] = [
                'kind' => self::REGISTRY, 'building' => $building, 'date' => $deadline,
                'key' => ($change ? 'registry_change' : 'registry').($late ? '_overdue' : ''),
                'params' => ['date' => $deadline->format('d.m.Y'), 'days' => max(0, (int) $today->diffInDays($deadline)), 'since' => $since],
                'mark' => fn () => $building->forceFill(['registry_reminded_for' => $stage])->saveQuietly(),
                'reminded' => $building->registry_reminded_for?->toDateString() === $stage->toDateString(),
            ];
        }

        usort($items, fn ($a, $b) => $a['date'] <=> $b['date']);

        return $items;
    }

    /** Sends what is due and not yet reminded about, to those who manage assemblies in that building. Returns how many reminders went out. */
    public function run(): int
    {
        $sent = 0;

        foreach (self::due() as $item) {
            if ($item['reminded']) {
                continue;
            }

            foreach (self::recipients($item['building']) as $user) {
                SafeMail::user($user, new DutyReminderNotification($item['key'], $item['building'], $item['params']));
            }

            ($item['mark'])();
            $sent++;
        }

        return $sent;
    }

    /** @return Collection<int, User> */
    public static function recipients(Building $building)
    {
        return User::whereIn('id', TenantMembership::where('status', MembershipStatus::Active)
            ->whereHas('role.permissions', fn ($q) => $q->where('permission', 'assemblies.manage'))->get()
            ->filter(fn (TenantMembership $m) => $m->scopedBuildingIds() === null || in_array($building->id, $m->scopedBuildingIds(), true))->pluck('user_id'))->get();
    }
}
