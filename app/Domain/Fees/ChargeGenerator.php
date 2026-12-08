<?php

namespace App\Domain\Fees;

use App\Domain\Payments\PaymentService;
use App\Enums\AppliesTo;
use App\Enums\ChargeStatus;
use App\Enums\Frequency;
use App\Models\Animal;
use App\Models\Charge;
use App\Models\FeeSchedule;
use App\Models\Occupancy;
use App\Models\Unit;
use App\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Turns a fee schedule into per-unit charges for a period ("YYYY-MM").
 * Generation is idempotent: the unique (unit, schedule, period) key means re-running never duplicates
 * and never overwrites a charge that already exists (its amount is a snapshot).
 */
class ChargeGenerator
{
    public function __construct(private FeeCalculator $calculator, private CurrentTenant $current) {}

    public static function isValidPeriod(string $period): bool
    {
        return (bool) preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period);
    }

    /** Is the schedule supposed to produce charges in this period? */
    public function isDue(FeeSchedule $schedule, string $period): bool
    {
        $this->assertPeriod($period);

        if (! $schedule->active) {
            return false;
        }

        $start = CarbonImmutable::parse($period.'-01');
        $first = CarbonImmutable::instance($schedule->starts_on)->startOfMonth();

        if ($start->lt($first) || ($schedule->ends_on && $start->gt($schedule->ends_on))) {
            return false;
        }

        $monthsSinceStart = (int) round($first->diffInMonths($start)); // Carbon 3 returns floats

        return match ($schedule->frequency) {
            Frequency::Monthly => true,
            Frequency::Quarterly => $monthsSinceStart % 3 === 0,
            Frequency::Yearly => $monthsSinceStart % 12 === 0,
            Frequency::OneOff => $monthsSinceStart === 0,
        };
    }

    public function dueDate(FeeSchedule $schedule, string $period): CarbonImmutable
    {
        $start = CarbonImmutable::parse($period.'-01');

        return $start->day(min($schedule->due_day, $start->daysInMonth));
    }

    /** @return Collection<int, Unit> */
    public function applicableUnits(FeeSchedule $schedule): Collection
    {
        return Unit::query()
            ->where('building_id', $schedule->building_id)
            ->when($schedule->applies_to === AppliesTo::UnitTypes, fn ($q) => $q->whereIn('unit_type_id', $schedule->target_ids ?? []))
            ->when($schedule->applies_to === AppliesTo::Entrances, fn ($q) => $q->whereIn('entrance_id', $schedule->target_ids ?? []))
            ->when($schedule->applies_to === AppliesTo::Units, fn ($q) => $q->whereKey($schedule->target_ids ?? []))
            ->with('entrance:id,name', 'type:id,name')
            ->orderBy('entrance_id')->orderByRaw('CAST(number AS UNSIGNED)')->orderBy('number')
            ->get();
    }

    /**
     * Amount per unit for the period, without writing anything.
     *
     * `residents` is who lives there; `heads` is how many people are charged for (per-person methods of management and maintenance fees only, otherwise null).
     *
     * @return list<array{unit: Unit, residents: int, heads: ?int, amount_minor: int}>
     */
    public function preview(FeeSchedule $schedule, string $period): array
    {
        $this->assertPeriod($period);

        $units = $this->applicableUnits($schedule);
        $residents = $this->residentCounts($units, CarbonImmutable::parse($period.'-01'));
        // The rules of чл. 51 are for management and maintenance costs; other fees and campaigns count the people who live there, as before.
        $perPerson = $schedule->calc_method->isPerPerson() && $schedule->kind?->isManagementCost() === true;
        $animals = $perPerson ? $this->animalCounts($units, CarbonImmutable::parse($period.'-01')) : [];
        $heads = $perPerson ? $units->mapWithKeys(fn (Unit $u) => [$u->id => self::billableHeads($residents[$u->id], $u->fee_multiplier, $animals[$u->id] ?? 0)])->all() : [];

        $facts = $units->map(fn (Unit $u) => new UnitFacts(
            $u->id,
            Decimals::toScaledInt($u->area, 2),
            Decimals::toScaledInt($u->ideal_parts, 6),
            $perPerson ? $heads[$u->id] : $residents[$u->id],
        ))->all();

        $amounts = $this->calculator->calculate($schedule->calc_method, $schedule->amount_minor, $facts);

        return $units->map(fn (Unit $u) => [
            'unit' => $u,
            'residents' => $residents[$u->id],
            'heads' => $perPerson ? $heads[$u->id] : null,
            'amount_minor' => $amounts[$u->id],
        ])->all();
    }

    /** @return array{created: int, skipped: int, zero: int} */
    public function generate(FeeSchedule $schedule, string $period): array
    {
        if (! $this->isDue($schedule, $period)) {
            return ['created' => 0, 'skipped' => 0, 'zero' => 0];
        }

        $rows = $this->preview($schedule, $period);
        $due = $this->dueDate($schedule, $period);
        $currency = $this->current->get()->currency;

        return DB::transaction(function () use ($schedule, $period, $rows, $due, $currency) {
            $existing = Charge::where('fee_schedule_id', $schedule->id)->where('period', $period)->pluck('unit_id')->flip();
            $created = $skipped = $zero = 0;
            $touchedUnits = [];

            foreach ($rows as $row) {
                if (isset($existing[$row['unit']->id])) {
                    $skipped++;

                    continue;
                }

                if ($row['amount_minor'] === 0) {
                    $zero++; // nothing to collect (e.g. nobody lives there for a per-resident fee)

                    continue;
                }

                Charge::create([
                    'building_id' => $schedule->building_id,
                    'unit_id' => $row['unit']->id,
                    'fee_schedule_id' => $schedule->id,
                    'period' => $period,
                    'description' => $schedule->name.' '.CarbonImmutable::parse($period.'-01')->format('m.Y'),
                    'amount_minor' => $row['amount_minor'],
                    'currency' => $currency,
                    'due_date' => $due,
                    'status' => ChargeStatus::Open,
                    'generated_at' => now(),
                ]);
                $touchedUnits[] = $row['unit'];
                $created++;
            }

            // Advance payments (аванс) are applied to the new charges automatically.
            $payments = app(PaymentService::class);
            foreach ($touchedUnits as $unit) {
                $payments->applyCredit($unit);
            }

            return compact('created', 'skipped', 'zero');
        });
    }

    /**
     * The people a per-person fee is charged for (ЗУЕС чл. 51): a unit with nobody living there, or used no more than 30 days a year,
     * pays as one person (ал. 1, ал. 9, т. 1); a business with outside visitors pays a multiple of the rate (ал. 5: ×3 to ×5, a reasoned
     * decision of the assembly). Animals that are taken out count as one person each on top (ал. 7).
     */
    public static function billableHeads(int $residents, int $multiplier = 1, int $animals = 0): int
    {
        return (max(1, $residents) + max(0, $animals)) * max(1, $multiplier);
    }

    /** Animals that are taken out and kept in the unit during the month (чл. 51, ал. 7). @return array<string, int> */
    private function animalCounts(Collection $units, CarbonImmutable $at): array
    {
        return Animal::query()
            ->whereIn('unit_id', $units->pluck('id'))->where('taken_out', true)
            ->where(fn ($q) => $q->whereNull('registered_on')->orWhere('registered_on', '<=', $at->endOfMonth()))
            ->where(fn ($q) => $q->whereNull('removed_on')->orWhere('removed_on', '>=', $at))
            ->groupBy('unit_id')->selectRaw('unit_id, count(*) as c')->pluck('c', 'unit_id')->map(fn ($c) => (int) $c)->all();
    }

    /**
     * People per unit for the period; a manual override wins. A child under 6 is not charged (ЗУЕС чл. 51, ал. 2): the occupancy
     * carries the day the child turns 6 (`fee_exempt_until`) and counts again from the month that starts on or after that day.
     *
     * @return array<string, int>
     */
    private function residentCounts(Collection $units, CarbonImmutable $at): array
    {
        $counts = Occupancy::query()
            ->whereIn('unit_id', $units->pluck('id'))
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $at->endOfMonth()))
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $at))
            ->where(fn ($q) => $q->whereNull('fee_exempt_until')->orWhere('fee_exempt_until', '<=', $at))
            ->groupBy('unit_id')->selectRaw('unit_id, count(*) as c')->pluck('c', 'unit_id');

        return $units->mapWithKeys(fn (Unit $u) => [$u->id => (int) ($u->resident_count_override ?? $counts[$u->id] ?? 0)])->all();
    }

    private function assertPeriod(string $period): void
    {
        if (! self::isValidPeriod($period)) {
            throw new InvalidArgumentException("Invalid period [{$period}], expected YYYY-MM.");
        }
    }
}
