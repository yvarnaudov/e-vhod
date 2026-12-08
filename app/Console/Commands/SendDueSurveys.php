<?php

namespace App\Console\Commands;

use App\Domain\Surveys\SurveyService;
use App\Enums\TenantStatus;
use App\Models\Tenant;
use App\Tenancy\CurrentTenant;
use Illuminate\Console\Command;

class SendDueSurveys extends Command
{
    protected $signature = 'surveys:send-due {--tenant= : Only this tenant slug}';

    protected $description = 'Close surveys whose time has run out and remind the owners who have not answered one that is about to';

    public function handle(SurveyService $service, CurrentTenant $current): int
    {
        $sent = 0;

        $tenants = Tenant::where('status', '!=', TenantStatus::Suspended)->when($this->option('tenant'), fn ($q, $slug) => $q->where('slug', $slug))->get();
        foreach ($tenants as $tenant) {
            $sent += $current->run($tenant, fn () => $service->sendDue());
        }

        $this->info("Survey notifications sent: {$sent}.");

        return self::SUCCESS;
    }
}
