<?php

namespace App\Console\Commands;

use App\Domain\Reminders\ReminderService;
use App\Enums\TenantStatus;
use App\Models\Tenant;
use App\Tenancy\CurrentTenant;
use Illuminate\Console\Command;

class SendChargeReminders extends Command
{
    protected $signature = 'charges:remind {--tenant= : Only this tenant slug}';

    protected $description = 'E-mail owners about overdue charges, for organizations that enabled reminders';

    public function handle(ReminderService $reminders, CurrentTenant $current): int
    {
        $sent = 0;

        $tenants = Tenant::where('status', '!=', TenantStatus::Suspended)->when($this->option('tenant'), fn ($q, $slug) => $q->where('slug', $slug))->get();
        foreach ($tenants as $tenant) {
            $sent += $current->run($tenant, fn () => $reminders->run());
        }

        $this->info("Reminder e-mails sent: {$sent}.");

        return self::SUCCESS;
    }
}
