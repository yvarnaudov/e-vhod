<?php

namespace Database\Seeders;

use App\Models\Building;
use App\Models\Contract;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Tenancy\CurrentTenant;
use Illuminate\Database\Seeder;

/** Supplier contracts for the demo tenant "vitosha" (one about to end). Idempotent; run after DemoSeeder. */
class DemoContractSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('DemoContractSeeder must not run in production.');
        }

        $tenant = Tenant::where('slug', 'vitosha')->first();
        if (! $tenant) {
            $this->command?->warn('Demo tenant "vitosha" not found; run DemoSeeder first.');

            return;
        }

        app(CurrentTenant::class)->run($tenant, function () use ($tenant) {
            if (Contract::exists()) {
                return;
            }

            $block = Building::where('name', 'Блок 12')->firstOrFail();
            $make = fn (string $subject, string $supplier, int $startDaysAgo, ?int $endsInDays, ?int $amountMinor, int $notice = 30) => Contract::create([
                'building_id' => $block->id, 'supplier_id' => $this->supplier($supplier)->id, 'subject' => $subject, 'starts_on' => today()->subDays($startDaysAgo),
                'ends_on' => $endsInDays === null ? null : today()->addDays($endsInDays), 'amount_minor' => $amountMinor, 'currency' => $tenant->currency, 'renewal_notice_days' => $notice,
            ]);

            $make('Поддръжка на асансьори', 'Асансьори Про ЕООД', 335, 20, 18000);
            $make('Почистване на входовете', 'Чисто и Чудесно ЕТ', 90, 275, 9500, 60);
            $make('Застраховка на общите части', 'Застрахователна Компания АД', 200, 165, 24000);
            $make('Абонамент за домофонна система', 'Домофони Плюс', 500, null, 1500);
        });

        $this->command?->info('Demo contracts created.');
    }

    private function supplier(string $name): Supplier
    {
        return Supplier::firstOrCreate(['name' => $name]);
    }
}
