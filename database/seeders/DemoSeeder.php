<?php

namespace Database\Seeders;

use App\Enums\OccupancyKind;
use App\Enums\OfficerPosition;
use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\BuildingOfficer;
use App\Models\Entrance;
use App\Models\Invitation;
use App\Models\Occupancy;
use App\Models\Ownership;
use App\Models\Person;
use App\Models\Plan;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\Unit;
use App\Models\UnitType;
use App\Models\User;
use App\Services\TenantProvisioner;
use App\Tenancy\CurrentTenant;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Demo data for looking around the app. Deterministic, safe to re-run on a fresh database.
 *
 * Accounts (password for all: "evhod-demo-2026", see DemoSeeder::PASSWORD):
 *   platform@example.com  super-admin (/admin)
 *   admin@example.com     Администратор of "Домоуправление Витоша" (Paid plan, 2 buildings)
 *   manager@example.com   Домоуправител of Витоша, also Касиер of "Малък блок" (tenant switcher demo)
 *   cashier@example.com   Касиер of Витоша (read-mostly)
 *   board@example.com     Управителен съвет of Витоша
 *   owner@example.com     Собственик (portal role) of Витоша; resident@example.com Обитател (see DemoPortalSeeder)
 *   cashier.owner@example.com  Касиер of Витоша who owns a home in Къща Опълченска 5 (see DemoPortalSeeder)
 *   free@example.com      Администратор of "Малък блок ЕС" (Free plan, building limit reached)
 */
class DemoSeeder extends Seeder
{
    /** The password of every demo account (for looking around only: never seed demo data on a public server). */
    public const PASSWORD = 'evhod-demo-2026';

    private const MALE = ['Иван', 'Георги', 'Петър', 'Димитър', 'Николай', 'Стефан', 'Борис', 'Васил', 'Христо', 'Александър', 'Живко', 'Тодор'];

    private const FEMALE = ['Мария', 'Елена', 'Анна', 'Ивана', 'Йорданка', 'Силвия', 'Десислава', 'Катерина', 'Теодора', 'Радостина', 'Виктория', 'Надежда'];

    private const SURNAMES = ['Петров', 'Георгиев', 'Иванов', 'Димитров', 'Николов', 'Стоянов', 'Костов', 'Тодоров', 'Христов', 'Маринов', 'Александров', 'Атанасов', 'Колев', 'Йорданов'];

    private int $seed = 42;

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('DemoSeeder must not run in production.');
        }

        if (User::where('email', 'platform@example.com')->exists()) {
            $this->command?->warn('Demo data already present, skipping.');

            return;
        }

        mt_srand($this->seed);

        $platform = $this->user('Платформен администратор', 'platform@example.com');
        $platform->forceFill(['is_platform_admin' => true])->save();

        $admin = $this->user('Иван Петров', 'admin@example.com');
        $manager = $this->user('Мария Георгиева', 'manager@example.com');
        $cashier = $this->user('Елена Стоянова', 'cashier@example.com');
        $board = $this->user('Георги Димитров', 'board@example.com');
        $owner = $this->user('Петър Николов', 'owner@example.com');
        $freeAdmin = $this->user('Анна Костова', 'free@example.com');

        $provisioner = app(TenantProvisioner::class);
        $current = app(CurrentTenant::class);

        // ---- Tenant 1: Paid plan, two buildings --------------------------------------------------
        $vitosha = $provisioner->create($admin, 'Домоуправление Витоша', 'vitosha', [
            'legal_name' => 'Домоуправление Витоша ЕООД',
            'eik' => '123456789',
            'city' => 'София',
            'email' => 'office@vitosha.example',
        ]);
        $vitosha->update(['plan_id' => Plan::where('code', 'paid')->value('id')]);

        $current->run($vitosha, function () use ($vitosha, $manager, $cashier, $board, $owner) {
            $this->member($vitosha, $manager, SystemRole::Manager);
            $this->member($vitosha, $cashier, SystemRole::Cashier);
            $this->member($vitosha, $board, SystemRole::Board);
            $this->member($vitosha, $owner, SystemRole::Owner);

            $this->bigBlock();
            $this->smallHouse();

            $role = fn (string $key) => Role::where('key', $key)->firstOrFail();
            Invitation::issue('nov.sobstvenik@example.com', $role('owner'), User::where('email', 'admin@example.com')->first());
            Invitation::issue('izteklo@example.com', $role('cashier'), User::where('email', 'admin@example.com')->first());
            Invitation::where('email', 'izteklo@example.com')->update(['expires_at' => now()->subDays(2)]);
        });

        // ---- Tenant 2: Free plan, one building (limit reached) ------------------------------------
        $small = $provisioner->create($freeAdmin, 'Малък блок ЕС', 'malak-blok', ['city' => 'Пловдив']);
        $current->run($small, function () use ($small, $manager) {
            $this->member($small, $manager, SystemRole::Cashier);
            $this->freeBlock();
        });

        $this->call([DemoFinanceSeeder::class, DemoPaymentsSeeder::class, DemoExpensesSeeder::class, DemoBankSeeder::class, DemoAssembliesSeeder::class, DemoCommunicationSeeder::class, DemoPortalSeeder::class]);

        // The history above is "old news": do not announce months of charges to the demo owners on the first daily run.
        // (The campaign below is launched afterwards and does announce itself, so the owner's bell is not empty.)
        DB::table('charges')->update(['notified_at' => now()]);

        $this->call([DemoCampaignSeeder::class, DemoContractSeeder::class]);

        $this->command?->info('Demo data created. Log in with admin@example.com / '.self::PASSWORD.'.');
    }

    private function user(string $name, string $email): User
    {
        $user = User::create(['name' => $name, 'email' => $email, 'password' => self::PASSWORD]);
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user;
    }

    private function member(Tenant $tenant, User $user, SystemRole $role): void
    {
        TenantMembership::create([
            'user_id' => $user->id,
            'role_id' => Role::where('key', $role->value)->value('id'),
            'status' => 'active',
        ]);
    }

    private function typeId(string $code): string
    {
        return UnitType::where('code', $code)->value('id');
    }

    private function person(?string $surname = null): Person
    {
        $female = mt_rand(0, 1) === 1;
        $first = $female ? self::FEMALE[array_rand(self::FEMALE)] : self::MALE[array_rand(self::MALE)];
        $first = str_replace('Йорданка', 'Йорданка', $first);
        $last = $surname ?? self::SURNAMES[array_rand(self::SURNAMES)];
        $last = $female ? $last.'а' : $last;

        return Person::create([
            'name' => "$first $last",
            'phone' => '08'.mt_rand(7, 9).mt_rand(100, 999).mt_rand(100, 999).mt_rand(0, 9),
            'email' => mt_rand(0, 2) > 0 ? Str::slug("$first $last", '.', 'bg').mt_rand(1, 99).'@example.com' : null,
        ]);
    }

    /** Split exactly 100 идеални части over the units proportionally to area (sums to 100.000000). */
    private function distributeIdealParts(array $areas): array
    {
        $total = array_sum($areas);
        $micro = array_map(fn ($a) => (int) round($a / $total * 100_000_000), $areas);
        $micro[array_key_last($micro)] += 100_000_000 - array_sum($micro);

        return array_map(fn ($m) => number_format($m / 1_000_000, 6, '.', ''), $micro);
    }

    private function addUnits(Building $building, array $specs): void
    {
        $parts = $this->distributeIdealParts(array_column($specs, 'area'));

        foreach ($specs as $i => $spec) {
            $unit = Unit::create([
                'building_id' => $building->id,
                'entrance_id' => $spec['entrance']?->id,
                'unit_type_id' => $this->typeId($spec['type']),
                'number' => (string) $spec['number'],
                'floor' => $spec['floor'],
                'area' => $spec['area'],
                'ideal_parts' => $parts[$i],
            ]);

            $this->owners($unit);
            if ($spec['type'] === 'apartment') {
                $this->residents($unit);
            }
        }
    }

    private function owners(Unit $unit): void
    {
        $roll = mt_rand(1, 10);

        if ($roll <= 7) {              // one owner
            $this->ownership($unit, $this->person(), 1, 1, true);
        } elseif ($roll <= 9) {        // spouses, 1/2 each
            $first = $this->person();
            $this->ownership($unit, $first, 1, 2, true);
            $this->ownership($unit, $this->person(preg_replace('/а$/u', '', explode(' ', $first->name)[1])), 1, 2, false);
        }
        // else: no owner entered yet (shows up as unfinished data)
    }

    private function ownership(Unit $unit, Person $person, int $num, int $den, bool $primary): void
    {
        Ownership::create([
            'unit_id' => $unit->id,
            'person_id' => $person->id,
            'share_numerator' => $num,
            'share_denominator' => $den,
            'valid_from' => '2018-01-01',
            'is_primary_contact' => $primary,
        ]);
    }

    private function residents(Unit $unit): void
    {
        $owner = $unit->ownerships()->with('person')->first()?->person;
        $count = mt_rand(0, 3);

        for ($i = 0; $i < $count; $i++) {
            $person = ($i === 0 && $owner) ? $owner : $this->person();
            $kind = ($i === 0 && $owner) ? OccupancyKind::OwnerResident : (mt_rand(0, 3) === 0 ? OccupancyKind::Tenant : OccupancyKind::Family);

            Occupancy::create(['unit_id' => $unit->id, 'person_id' => $person->id, 'kind' => $kind, 'valid_from' => '2022-01-01']);
        }
    }

    private function officer(Building $building, Person $person, OfficerPosition $position): void
    {
        BuildingOfficer::create(['building_id' => $building->id, 'person_id' => $person->id, 'position' => $position, 'valid_from' => '2025-01-01']);
    }

    /** 3 entrances × 6 floors × 2 apartments + 6 garages. */
    private function bigBlock(): void
    {
        $building = Building::create([
            'name' => 'Блок 12',
            'address' => 'ул. Лозенец 12',
            'city' => 'София',
            'postal_code' => '1164',
        ]);

        $entrances = [];
        foreach (['А', 'Б', 'В'] as $name) {
            $entrances[$name] = Entrance::create(['building_id' => $building->id, 'name' => $name, 'floors_count' => 6, 'has_elevator' => $name !== 'В']);
        }

        $areas = [48, 56, 64, 72, 85];
        $specs = [];
        $number = 1;
        foreach ($entrances as $entrance) {
            for ($floor = 1; $floor <= 6; $floor++) {
                for ($k = 0; $k < 2; $k++) {
                    $specs[] = ['entrance' => $entrance, 'type' => 'apartment', 'number' => $number++, 'floor' => $floor, 'area' => $areas[array_rand($areas)]];
                }
            }
        }
        for ($g = 1; $g <= 6; $g++) {
            $specs[] = ['entrance' => null, 'type' => 'garage', 'number' => $g, 'floor' => -1, 'area' => 18];
        }

        $this->addUnits($building, $specs);

        $chair = $this->person('Стоянов');
        $this->officer($building, $chair, OfficerPosition::Chairman);
        $this->officer($building, $this->person(), OfficerPosition::BoardMember);
        $this->officer($building, $this->person(), OfficerPosition::BoardMember);
        $this->officer($building, $this->person(), OfficerPosition::Controller);
    }

    /** 4 apartments of 25% each; one has a single 1/2 owner so the shares warning is visible. */
    private function smallHouse(): void
    {
        $building = Building::create([
            'name' => 'Къща Опълченска 5',
            'address' => 'ул. Опълченска 5',
            'city' => 'София',
            'postal_code' => '1303',
        ]);
        $entrance = Entrance::create(['building_id' => $building->id, 'name' => 'А', 'floors_count' => 4, 'has_elevator' => false]);

        foreach (range(1, 4) as $n) {
            $unit = Unit::create([
                'building_id' => $building->id,
                'entrance_id' => $entrance->id,
                'unit_type_id' => $this->typeId('apartment'),
                'number' => (string) $n,
                'floor' => $n,
                'area' => 70,
                'ideal_parts' => '25.000000',
            ]);

            if ($n === 4) {
                $this->ownership($unit, $this->person(), 1, 2, true); // other half missing -> warning
            } else {
                $this->ownership($unit, $this->person(), 1, 1, true);
            }
            $this->residents($unit);
        }

        $this->officer($building, $this->person(), OfficerPosition::HouseManager);
    }

    /** Free-plan tenant: one small building, already at the plan limit. */
    private function freeBlock(): void
    {
        $building = Building::create([
            'name' => 'Блок Тракия',
            'address' => 'бул. Хаджи Димитър 8',
            'city' => 'Пловдив',
        ]);

        $this->addUnits($building, array_map(fn ($n) => [
            'entrance' => null,
            'type' => 'apartment',
            'number' => $n,
            'floor' => (int) ceil($n / 2),
            'area' => 60,
        ], range(1, 4)));
    }
}
