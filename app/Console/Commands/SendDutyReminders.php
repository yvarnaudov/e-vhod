<?php

namespace App\Console\Commands;

use App\Domain\Compliance\DutyReminders;
use App\Enums\TenantStatus;
use App\Models\Tenant;
use App\Tenancy\CurrentTenant;
use Illuminate\Console\Command;

class SendDutyReminders extends Command
{
    protected $signature = 'duties:remind {--tenant= : Only this tenant slug}';

    protected $description = 'Remind those who manage assemblies of the deadlines ЗУЕС puts on the board (mandates, a manager contract, the yearly assembly, the register)';

    public function handle(DutyReminders $reminders, CurrentTenant $current): int
    {
        $count = 0;

        $tenants = Tenant::where('status', '!=', TenantStatus::Suspended)->when($this->option('tenant'), fn ($q, $slug) => $q->where('slug', $slug))->get();
        foreach ($tenants as $tenant) {
            $count += $current->run($tenant, fn () => $reminders->run());
        }

        $this->info("Deadlines reminded about: {$count}.");

        return self::SUCCESS;
    }
}
