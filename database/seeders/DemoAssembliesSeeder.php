<?php

namespace Database\Seeders;

use App\Domain\Assemblies\AssemblyService;
use App\Domain\Assemblies\RestDays;
use App\Models\Assembly;
use App\Models\Building;
use App\Models\Person;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Three assemblies for the demo tenant "vitosha":
 *  - Блок 12: a held and closed regular assembly with quorum and decisions of different kinds,
 *  - Блок 12: the next one, invited and waiting,
 *  - Къща Опълченска 5: a meeting WITHOUT quorum, closed, followed by its repeat session (held and closed).
 * Idempotent; run after DemoSeeder.
 */
class DemoAssembliesSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('DemoAssembliesSeeder must not run in production.');
        }

        $tenant = Tenant::where('slug', 'vitosha')->first();
        if (! $tenant) {
            $this->command?->warn('Demo tenant "vitosha" not found; run DemoSeeder first.');

            return;
        }

        app(CurrentTenant::class)->run($tenant, function () {
            if (Assembly::exists()) {
                $this->command?->warn('Demo assemblies already present, skipping.');

                return;
            }

            $service = app(AssemblyService::class);
            $admin = User::where('email', 'admin@example.com')->first();
            $block = Building::where('name', 'Блок 12')->firstOrFail();
            $house = Building::where('name', 'Къща Опълченска 5')->firstOrFail();
            $chair = Person::whereHas('ownerships.unit', fn ($q) => $q->where('building_id', $block->id))->orderBy('name')->first();
            $now = CarbonImmutable::now();

            // 1. Блок 12, held a month and a half ago.
            $past = $service->create(['building_id' => $block->id, 'type' => 'regular', 'scheduled_at' => $now->subDays(45)->setTime(18, 30), 'location' => 'Вход А, партер', 'called_by_person_id' => $chair?->id, 'agenda_notes' => 'Годишно редовно събрание.'], $admin);
            $service->syncAgenda($past, [
                ['title' => 'Отчет на управителния съвет за изминалата година', 'decision_type' => 'majority_of_present', 'proposal_text' => 'Общото събрание приема отчета на УС.'],
                ['title' => 'Увеличаване на месечната такса за поддръжка', 'decision_type' => 'majority_of_present', 'also_by_objects' => true, 'proposal_text' => 'Месечната такса за поддръжка се увеличава с 10 %.'],
                ['title' => 'Избор на нов контрольор', 'decision_type' => 'majority_of_present', 'also_by_objects' => true, 'proposal_text' => 'За контрольор се избира собственикът на ап. 7.'],
                ['title' => 'Разни', 'decision_type' => 'informational'],
            ]);
            $service->invite($past, $now->subDays(60), enforce: false);
            $service->start($past);

            $units = Unit::where('building_id', $block->id)->with('ownerships.person:id,name')->orderBy('entrance_id')->orderByRaw('CAST(number AS UNSIGNED)')->get();
            $present = collect();
            $parts = 0.0;
            foreach ($units as $unit) {
                if ($parts / (float) $block->totalIdealParts() > 0.68 || $unit->ownerships->isEmpty()) {
                    continue;
                }
                $present->push($unit);
                $parts += (float) $unit->ideal_parts;
            }
            $service->syncAttendance($past, $present->map(fn (Unit $u, int $i) => [
                'unit_id' => $u->id, 'attendee_person_id' => $u->ownerships->first()->person->id,
                ...($i === 2 ? ['proxy_name' => 'Стефан Колев', 'proxy_kind' => 'third_party', 'proxy_form' => 'written', 'proxy_certification' => 'notary', 'proxy_document' => 'пълн. от 12.03'] : []),
            ])->all());

            foreach ($past->items()->get() as $n => $item) {
                if (! $item->decision_type->isVoted()) {
                    continue;
                }
                $choices = [];
                foreach ($present->values() as $i => $unit) {
                    // Item 1 passes easily, item 2 (two thirds) just fails because a handful vote against, item 3 passes.
                    $choices[$unit->id] = match ($n) {
                        0 => 'for',
                        1 => $i % 4 === 0 ? 'against' : 'for',
                        default => $i % 7 === 0 ? 'abstain' : 'for',
                    };
                }
                $service->syncVotes($past, $item, $choices, $admin);
            }
            $service->close($past);

            // 2. Блок 12, the next one is announced.
            // Three weeks ahead, moved past any holiday: an assembly may not be called on one (ЗУЕС чл. 13, ал. 8), and invite() refuses it.
            $nextOn = $now->addDays(21)->setTime(19, 0);
            while (RestDays::name($nextOn) !== null) {
                $nextOn = $nextOn->addDay();
            }
            $next = $service->create(['building_id' => $block->id, 'type' => 'extraordinary', 'scheduled_at' => $nextOn, 'location' => 'Вход Б, партер', 'called_by_person_id' => $chair?->id], $admin);
            $service->syncAgenda($next, [
                ['title' => 'Ремонт на покрива — избор на изпълнител', 'decision_type' => 'fifty_one_of_all', 'proposal_text' => 'Възлага се ремонтът на покрива на фирма „Строй Ремонт“ ООД.'],
                ['title' => 'Допълнителна вноска за ремонта', 'decision_type' => 'fifty_one_of_all'],
            ]);
            $service->invite($next, $now->subDays(10));

            // 3. Къща Опълченска 5: no quorum, then the repeat session an hour later.
            $houseUnits = Unit::where('building_id', $house->id)->orderByRaw('CAST(number AS UNSIGNED)')->get();
            $first = $service->create(['building_id' => $house->id, 'type' => 'regular', 'scheduled_at' => $now->subDays(20)->setTime(19, 0), 'location' => 'Двор на къщата'], $admin);
            $service->syncAgenda($first, [['title' => 'Боядисване на фасадата', 'decision_type' => 'majority_of_present', 'proposal_text' => 'Фасадата се боядисва през лятото.']]);
            $service->invite($first, $now->subDays(40), enforce: false);
            $service->start($first);
            $service->syncAttendance($first, [['unit_id' => $houseUnits[0]->id]]);   // 25 % — not enough
            $service->close($first);

            $repeat = $service->createRepeatSession($first, $admin);
            $service->start($repeat);
            $service->syncAttendance($repeat, [['unit_id' => $houseUnits[0]->id], ['unit_id' => $houseUnits[1]->id]]);
            $service->syncVotes($repeat, $repeat->items()->first(), [$houseUnits[0]->id => 'for', $houseUnits[1]->id => 'for'], $admin);
            $service->close($repeat);
        });

        $this->command?->info('Demo assemblies created.');
    }
}
