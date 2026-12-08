<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneAuditLog extends Command
{
    protected $signature = 'audit:prune';

    protected $description = 'Delete journal entries older than each organization\'s retention setting (default: keep forever)';

    public function handle(): int
    {
        $deleted = 0;

        foreach (Tenant::all() as $tenant) {
            $months = (int) ($tenant->settings['audit_retention_months'] ?? 0);
            if ($months < 12) {
                continue; // not configured (or nonsensically short): keep everything
            }

            // Plain query on purpose: model-level deletes are blocked, retention is the one legitimate way entries disappear.
            $deleted += DB::table('audit_logs')->where('tenant_id', $tenant->id)->where('created_at', '<', now()->subMonths($months))->delete();
        }

        $this->info("Deleted {$deleted} journal entries.");

        return self::SUCCESS;
    }
}
