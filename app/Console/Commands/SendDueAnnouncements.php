<?php

namespace App\Console\Commands;

use App\Domain\Announcements\AnnouncementService;
use App\Enums\TenantStatus;
use App\Models\Tenant;
use App\Tenancy\CurrentTenant;
use Illuminate\Console\Command;

class SendDueAnnouncements extends Command
{
    protected $signature = 'announcements:send-due {--tenant= : Only this tenant slug}';

    protected $description = 'E-mail scheduled announcements whose publication time has come (once each)';

    public function handle(AnnouncementService $service, CurrentTenant $current): int
    {
        $sent = 0;

        $tenants = Tenant::where('status', '!=', TenantStatus::Suspended)->when($this->option('tenant'), fn ($q, $slug) => $q->where('slug', $slug))->get();
        foreach ($tenants as $tenant) {
            $sent += $current->run($tenant, fn () => $service->sendDue());
        }

        $this->info("Announcements e-mailed: {$sent}.");

        return self::SUCCESS;
    }
}
