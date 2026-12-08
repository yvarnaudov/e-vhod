<?php

namespace App\Console\Commands;

use App\Enums\TenantStatus;
use App\Models\Document;
use App\Models\Person;
use App\Models\Tenant;
use App\Models\Unit;
use App\Tenancy\CurrentTenant;
use Illuminate\Console\Command;

/**
 * Rebuilds the search index organization by organization (scout:import cannot: the models need a tenant). With the
 * default `database` driver there is no index and this does nothing.
 */
class ReindexSearch extends Command
{
    protected $signature = 'search:reindex {--tenant= : Only this tenant slug (the index is not flushed first)}';

    protected $description = 'Rebuild the full-text search index of units, persons and documents';

    /** @var list<class-string> */
    private const MODELS = [Unit::class, Person::class, Document::class];

    public function handle(CurrentTenant $current): int
    {
        if (config('scout.driver') === 'database') {
            $this->info('The database driver searches the tables directly; nothing to index.');

            return self::SUCCESS;
        }

        $slug = $this->option('tenant');

        if (! $slug) {
            foreach (self::MODELS as $model) {
                (new $model)->searchableUsing()->flush(new $model);
            }
        }

        foreach (Tenant::where('status', '!=', TenantStatus::Suspended)->when($slug, fn ($q) => $q->where('slug', $slug))->get() as $tenant) {
            $current->run($tenant, function () {
                foreach (self::MODELS as $model) {
                    $model::makeAllSearchable();
                }
            });
            $this->line("Indexed {$tenant->slug}");
        }

        return self::SUCCESS;
    }
}
