<?php

namespace Database\Seeders;

use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\Entrance;
use App\Models\Occupancy;
use App\Models\Ownership;
use App\Models\Person;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\Unit;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use Illuminate\Database\Seeder;

/**
 * Gives the demo portal users something to see: owner@example.com owns the first apartment of Блок 12, entrance А
 * (plus a garage), resident@example.com lives there. Idempotent; run after DemoSeeder + the finance seeders.
 */
class DemoPortalSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('DemoPortalSeeder must not run in production.');
        }

        $tenant = Tenant::where('slug', 'vitosha')->first();
        if (! $tenant) {
            $this->command?->warn('Demo tenant "vitosha" not found; run DemoSeeder first.');

            return;
        }

        app(CurrentTenant::class)->run($tenant, function () {
            $ownerUser = User::where('email', 'owner@example.com')->firstOrFail();
            $residentUser = User::firstOrCreate(
                ['email' => 'resident@example.com'],
                ['name' => 'Мартин Тенчев', 'password' => DemoSeeder::PASSWORD, 'email_verified_at' => now()],
            );

            TenantMembership::firstOrCreate(['user_id' => $residentUser->id], [
                'role_id' => Role::where('key', SystemRole::Resident->value)->firstOrFail()->id, 'status' => 'active',
            ]);

            $block = Building::where('name', 'Блок 12')->firstOrFail();
            $entrance = Entrance::where('building_id', $block->id)->where('name', 'А')->firstOrFail();
            $apartment = Unit::where('building_id', $block->id)->where('entrance_id', $entrance->id)->whereHas('type', fn ($q) => $q->where('code', 'apartment'))
                ->orderByRaw('CAST(number AS UNSIGNED)')->firstOrFail();
            $garage = Unit::where('building_id', $block->id)->whereHas('type', fn ($q) => $q->where('code', 'garage'))->orderByRaw('CAST(number AS UNSIGNED)')->first();

            $owner = Person::firstOrCreate(['user_id' => $ownerUser->id], ['name' => $ownerUser->name, 'email' => $ownerUser->email, 'phone' => '0888123456']);
            $resident = Person::firstOrCreate(['user_id' => $residentUser->id], ['name' => $residentUser->name, 'email' => $residentUser->email]);

            // The demo owner takes over the apartment (and the garage); previous demo owners of those units are closed.
            foreach (array_filter([$apartment, $garage]) as $unit) {
                Ownership::where('unit_id', $unit->id)->where('person_id', '!=', $owner->id)->whereNull('valid_to')->update(['valid_to' => '2025-12-31']);
                Ownership::firstOrCreate(['unit_id' => $unit->id, 'person_id' => $owner->id], ['valid_from' => '2026-01-01', 'is_primary_contact' => true]);
            }

            Occupancy::firstOrCreate(['unit_id' => $apartment->id, 'person_id' => $resident->id], ['kind' => 'tenant', 'valid_from' => '2026-01-01']);

            // A cashier who also owns a home, in the other building: the portal shows it only with Къща Опълченска 5 chosen in the switcher.
            $cashierOwner = User::firstOrCreate(
                ['email' => 'cashier.owner@example.com'],
                ['name' => 'Радослав Колев', 'password' => DemoSeeder::PASSWORD, 'email_verified_at' => now()],
            );
            TenantMembership::firstOrCreate(['user_id' => $cashierOwner->id], [
                'role_id' => Role::where('key', SystemRole::Cashier->value)->firstOrFail()->id, 'status' => 'active',
            ]);
            $house = Building::where('name', 'Къща Опълченска 5')->firstOrFail();
            $home = Unit::where('building_id', $house->id)->orderByRaw('CAST(number AS UNSIGNED) DESC')->firstOrFail();
            $cashierPerson = Person::firstOrCreate(['user_id' => $cashierOwner->id], ['name' => $cashierOwner->name, 'email' => $cashierOwner->email]);
            Ownership::where('unit_id', $home->id)->where('person_id', '!=', $cashierPerson->id)->whereNull('valid_to')->update(['valid_to' => '2025-12-31']);
            Ownership::firstOrCreate(['unit_id' => $home->id, 'person_id' => $cashierPerson->id], ['valid_from' => '2026-01-01', 'is_primary_contact' => true]);
        });

        $this->command?->info('Demo portal users: owner@example.com, resident@example.com, cashier.owner@example.com (a cashier who owns a home; password: '.DemoSeeder::PASSWORD.').');
    }
}
