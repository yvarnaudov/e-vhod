<?php

namespace Database\Seeders;

use App\Domain\Campaigns\CampaignService;
use App\Domain\Payments\PaymentService;
use App\Enums\PaymentMethod;
use App\Models\Assembly;
use App\Models\Building;
use App\Models\Campaign;
use App\Models\Fund;
use App\Models\Tenant;
use App\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/** One launched campaign (partly paid) and one draft for the demo tenant "vitosha". Idempotent; run after DemoSeeder. */
class DemoCampaignSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('DemoCampaignSeeder must not run in production.');
        }

        $tenant = Tenant::where('slug', 'vitosha')->first();
        if (! $tenant) {
            $this->command?->warn('Demo tenant "vitosha" not found; run DemoSeeder first.');

            return;
        }

        app(CurrentTenant::class)->run($tenant, function () use ($tenant) {
            if (Campaign::exists()) {
                return;
            }

            $block = Building::where('name', 'Блок 12')->firstOrFail();
            $repair = Fund::where('building_id', $block->id)->where('kind', 'repair')->firstOrFail();
            $assembly = Assembly::where('building_id', $block->id)->orderByDesc('scheduled_at')->first();
            $due = CarbonImmutable::now()->addDays(20);
            $service = app(CampaignService::class);

            $roof = Campaign::create([
                'building_id' => $block->id, 'fund_id' => $repair->id, 'assembly_id' => $assembly?->id, 'name' => 'Ремонт на покрива',
                'description' => 'Хидроизолация и ремонт на покрива над вход Б, по решение на общото събрание.',
                'calc_method' => 'split_by_ideal_parts', 'target_minor' => 1200000, 'currency' => $tenant->currency, 'due_date' => $due,
            ]);
            $service->launch($roof);

            // A few units have already paid their share.
            $payments = app(PaymentService::class);
            // (Advances from the demo payments may already have covered some of them: pay only what is still owed.)
            $open = $roof->charges()->with('unit')->orderBy('unit_id')->get()->filter(fn ($c) => $c->outstandingMinor() > 0)->take(8);
            foreach ($open as $charge) {
                $payments->record($charge->unit, $charge->outstandingMinor(), PaymentMethod::BankTransfer, now()->subDays(2), null, ['reference' => 'Ремонт на покрива'], [$charge->id => $charge->outstandingMinor()]);
            }

            Campaign::create([
                'building_id' => $block->id, 'fund_id' => $repair->id, 'name' => 'Нов домофон',
                'calc_method' => 'split_equal', 'target_minor' => 180000, 'currency' => $tenant->currency, 'due_date' => $due->addMonths(2),
            ]);

            $this->command?->info('Demo campaigns created.');
        });
    }
}
