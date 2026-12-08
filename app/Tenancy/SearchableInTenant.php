<?php

namespace App\Tenancy;

use Laravel\Scout\Searchable;

/**
 * Full-text search for a tenant-owned model. One index per model holds every organization; each record carries its
 * `tenant_id` (a filterable attribute in Meilisearch) and every search is filtered by it — see GlobalSearch. Results are
 * resolved through the model's query, so the tenant and building scopes apply a second time.
 *
 * The `database` driver (the default, no extra service) searches the real columns with LIKE, so it must only be given
 * the text fields; engines with a separate index also need the filter attributes.
 */
trait SearchableInTenant
{
    use Searchable;

    /** The human-readable fields to search in. @return array<string, mixed> */
    abstract protected function searchableText(): array;

    /** @return array<string, mixed> */
    public function toSearchableArray(): array
    {
        if (config('scout.driver') === 'database') {
            return $this->searchableText();
        }

        return ['id' => $this->getKey(), 'tenant_id' => $this->tenant_id, 'building_id' => $this->building_id ?? null] + $this->searchableText();
    }
}
