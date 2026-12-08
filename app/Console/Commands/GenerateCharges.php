<?php

namespace App\Console\Commands;

use App\Domain\Fees\ChargeDigest;
use App\Domain\Fees\ChargeGenerator;
use App\Enums\TenantStatus;
use App\Models\FeeSchedule;
use App\Models\Tenant;
use App\Tenancy\CurrentTenant;
use Illuminate\Console\Command;

class GenerateCharges extends Command
{
    protected $signature = 'charges:generate {--period= : YYYY-MM (default: current month)} {--tenant= : Only this tenant slug}';

    protected $description = 'Generate charges from active fee schedules for every tenant (idempotent)';

    public function handle(ChargeGenerator $generator, CurrentTenant $current): int
    {
        $period = $this->option('period') ?: now()->format('Y-m');

        if (! ChargeGenerator::isValidPeriod($period)) {
            $this->error('Period must look like 2026-03.');

            return self::FAILURE;
        }

        $tenants = Tenant::query()
            ->where('status', '!=', TenantStatus::Suspended)
            ->when($this->option('tenant'), fn ($q, $slug) => $q->where('slug', $slug))
            ->get();

        $totals = ['created' => 0, 'skipped' => 0, 'zero' => 0];

        foreach ($tenants as $tenant) {
            $current->run($tenant, function () use ($generator, $period, &$totals) {
                foreach (FeeSchedule::where('active', true)->get() as $schedule) {
                    foreach ($generator->generate($schedule, $period) as $k => $n) {
                        $totals[$k] += $n;
                    }
                }
                app(ChargeDigest::class)->send();   // one "new charges" notification per owner account
            });
        }

        $this->info("Period {$period}: created {$totals['created']}, already existed {$totals['skipped']}, zero amount {$totals['zero']}.");

        return self::SUCCESS;
    }
}
