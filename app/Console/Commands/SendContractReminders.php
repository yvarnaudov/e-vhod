<?php

namespace App\Console\Commands;

use App\Domain\Contracts\ContractReminders;
use App\Enums\TenantStatus;
use App\Models\Tenant;
use App\Tenancy\CurrentTenant;
use Illuminate\Console\Command;

class SendContractReminders extends Command
{
    protected $signature = 'contracts:remind {--tenant= : Only this tenant slug}';

    protected $description = 'Notify suppliers managers about contracts that are about to end';

    public function handle(ContractReminders $reminders, CurrentTenant $current): int
    {
        $count = 0;

        $tenants = Tenant::where('status', '!=', TenantStatus::Suspended)->when($this->option('tenant'), fn ($q, $slug) => $q->where('slug', $slug))->get();
        foreach ($tenants as $tenant) {
            $count += $current->run($tenant, fn () => $reminders->run());
        }

        $this->info("Contracts reminded about: {$count}.");

        return self::SUCCESS;
    }
}
