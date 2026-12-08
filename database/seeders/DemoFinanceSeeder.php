<?php

namespace Database\Seeders;

use App\Domain\Fees\ChargeGenerator;
use App\Models\Building;
use App\Models\FeeSchedule;
use App\Models\Fund;
use App\Models\Tenant;
use App\Models\UnitType;
use App\Support\Money;
use App\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Fee schedules and three months of generated charges for the demo tenant "vitosha".
 * Runs after DemoSeeder, and can be run alone on an already seeded database (idempotent).
 */
class DemoFinanceSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('DemoFinanceSeeder must not run in production.');
        }

        $tenant = Tenant::where('slug', 'vitosha')->first();
        if (! $tenant) {
            $this->command?->warn('Demo tenant "vitosha" not found; run DemoSeeder first.');

            return;
        }

        app(CurrentTenant::class)->run($tenant, function () {
            if (FeeSchedule::exists()) {
                $this->command?->warn('Demo fee schedules already present, skipping.');

                return;
            }

            $fund = fn (Building $b, string $kind) => Fund::where('building_id', $b->id)->where('kind', $kind)->value('id');
            $start = CarbonImmutable::now()->subMonths(2)->startOfMonth();

            $block = Building::where('name', 'Блок 12')->firstOrFail();
            $house = Building::where('name', 'Къща Опълченска 5')->firstOrFail();
            $garage = UnitType::where('code', 'garage')->value('id');

            $define = fn (Building $b, array $a) => FeeSchedule::create($a + [
                'building_id' => $b->id, 'frequency' => 'monthly', 'starts_on' => $start, 'due_day' => 10,
                'applies_to' => 'all_units', 'active' => true,
            ]);

            // Блок 12: 420.00 € a month for upkeep, split by идеални части.
            $define($block, ['fund_id' => $fund($block, 'maintenance'), 'name' => 'Поддръжка и управление', 'kind' => 'maintenance',
                'calc_method' => 'split_by_ideal_parts', 'amount_minor' => Money::parse('420'), 'decision_ref' => 'ОС от 15.01.2026, т. 4']);
            // Cleaning: 2.50 € per resident.
            $define($block, ['fund_id' => $fund($block, 'maintenance'), 'name' => 'Почистване', 'kind' => 'cleaning',
                'calc_method' => 'fixed_per_resident', 'amount_minor' => Money::parse('2.50')]);
            // Repair fund: 210.00 € a month in all (5.00 € per apartment on average), split by идеални части (чл. 50, ал. 2), garages excluded.
            $define($block, ['fund_id' => $fund($block, 'repair'), 'name' => 'Фонд Ремонт и обновяване', 'kind' => 'repair_fund',
                'calc_method' => 'split_by_ideal_parts', 'amount_minor' => Money::parse('210'), 'applies_to' => 'unit_types',
                'target_ids' => UnitType::where('code', 'apartment')->pluck('id')->all()]);
            // Garages: 4.00 € a month.
            $define($block, ['fund_id' => $fund($block, 'maintenance'), 'name' => 'Гаражи — почистване', 'kind' => 'custom',
                'calc_method' => 'fixed_per_unit', 'amount_minor' => Money::parse('4'), 'applies_to' => 'unit_types', 'target_ids' => [$garage]]);
            // Къща Опълченска: 60.00 € a month split equally, one-off roof collection split by area.
            $define($house, ['fund_id' => $fund($house, 'maintenance'), 'name' => 'Поддръжка', 'kind' => 'maintenance',
                'calc_method' => 'split_equal', 'amount_minor' => Money::parse('60'), 'decision_ref' => 'ОС от 20.01.2026, т. 2']);
            $define($house, ['fund_id' => $fund($house, 'repair'), 'name' => 'Ремонт на покрив', 'kind' => 'special', 'frequency' => 'one_off',
                'starts_on' => $start->addMonth(), 'calc_method' => 'split_by_area', 'amount_minor' => Money::parse('1200')]);

            $generator = app(ChargeGenerator::class);
            foreach (range(0, 2) as $i) {
                foreach (FeeSchedule::all() as $schedule) {
                    $generator->generate($schedule, $start->addMonths($i)->format('Y-m'));
                }
            }
        });

        $this->command?->info('Demo fee schedules and charges created.');
    }
}
