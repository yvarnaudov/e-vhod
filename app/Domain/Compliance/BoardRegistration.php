<?php

namespace App\Domain\Compliance;

use App\Enums\AssemblyStatus;
use App\Enums\AssemblyTemplate;
use App\Enums\FeeKind;
use App\Enums\OfficerPosition;
use App\Models\Assembly;
use App\Models\Building;
use App\Models\BuildingOfficer;
use App\Models\FeeSchedule;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * What the register of the етажна собственост holds about a building's board (ЗУЕС чл. 47е, ал. 1) and what the system still lacks to fill
 * it in. The registration itself is made at the municipality; this prepares the data and notices when it has changed since (чл. 23, ал. 1, т. 7).
 */
final class BoardRegistration
{
    /** The posts that make up the data of the register (the first group is the board, or the manager). */
    private const BOARD = [OfficerPosition::Chairman, OfficerPosition::BoardMember, OfficerPosition::Manager, OfficerPosition::HouseManager];

    public const NOT_REGISTERED = 'not_registered';

    /** Handed in at the municipality (date and incoming number entered), the code is not back yet. */
    public const SUBMITTED = 'submitted';

    public const CHANGED = 'changed';

    public const REGISTERED = 'registered';

    /**
     * @return array{
     *     board: list<BuildingOfficer>, controllers: list<BuildingOfficer>, cashiers: list<BuildingOfficer>,
     *     repair_fund_minor: int, units: int, missing: list<string>, state: string, election: ?Assembly, deadline: ?CarbonInterface
     * }
     */
    public static function for(Building $building, ?CarbonInterface $today = null): array
    {
        $today ??= today();

        $officers = $building->officers()->with('person:id,name,phone,email')->get()
            ->filter(fn (BuildingOfficer $o) => ($o->valid_from === null || $o->valid_from->lte($today)) && ($o->valid_to === null || $o->valid_to->gte($today)));
        $of = fn (array $positions) => $officers->filter(fn (BuildingOfficer $o) => in_array($o->position, $positions, true))->values()->all();

        $board = $of(self::BOARD);
        $controllers = $of([OfficerPosition::Controller]);
        $cashiers = $of([OfficerPosition::Cashier]);

        $schedules = FeeSchedule::where('building_id', $building->id)->where('kind', FeeKind::RepairFund)->where('active', true)->get();
        $repairFund = (int) $schedules->sum('amount_minor');
        $units = $building->units()->count();

        $missing = array_keys(array_filter([
            'cadastre_id' => blank($building->cadastre_id),
            // A professional manager takes the place of the board's members (чл. 47е, ал. 1).
            'board' => ! $building->professional_manager && $board === [],
            'controller' => $controllers === [],
            'cashier' => $cashiers === [],
            'phone' => ! $building->professional_manager && $board !== [] && collect($board)->every(fn ($o) => blank($o->person->phone)),
            'board_email' => blank($building->board_email),
            'repair_fund' => $repairFund === 0,
            'units' => $units === 0,
        ]));

        $changedAfter = $building->registered_on !== null && (
            $building->officers()->where('updated_at', '>', $building->registered_on->endOfDay())->exists()
            || $schedules->contains(fn (FeeSchedule $s) => $s->updated_at->gt($building->registered_on->endOfDay()))
        );

        $election = self::election($building);
        // The municipality is told within a month of the election; there is nothing to be late with once it is handed in or entered.
        $deadline = $election === null || $building->registry_submitted_on !== null || $building->registered_on !== null ? null : CarbonImmutable::instance($election->scheduled_at)->startOfDay()->addMonthNoOverflow();

        return [
            'election' => $election, 'deadline' => $deadline,
            'board' => $board, 'controllers' => $controllers, 'cashiers' => $cashiers, 'repair_fund_minor' => $repairFund, 'units' => $units,
            'missing' => $missing,
            'state' => $building->registered_on === null ? ($building->registry_submitted_on === null ? self::NOT_REGISTERED : self::SUBMITTED) : ($changedAfter ? self::CHANGED : self::REGISTERED),
        ];
    }

    /** The latest closed meeting that elected the board: its protocol is what the municipality asks for. */
    public static function election(Building $building): ?Assembly
    {
        return Assembly::where('building_id', $building->id)->where('template', AssemblyTemplate::BoardElection->value)->where('status', AssemblyStatus::Closed->value)
            ->orderByDesc('scheduled_at')->first();
    }

    /** The meeting that is being made ready for it (not yet closed), so the screen can point to it instead of offering a second one. */
    public static function planned(Building $building): ?Assembly
    {
        return Assembly::where('building_id', $building->id)->where('template', AssemblyTemplate::BoardElection->value)
            ->whereIn('status', [AssemblyStatus::Draft->value, AssemblyStatus::Invited->value, AssemblyStatus::Held->value])->orderByDesc('scheduled_at')->first();
    }
}
