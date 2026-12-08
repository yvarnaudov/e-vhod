<?php

namespace App\Domain\Search;

use App\Models\Document;
use App\Models\Person;
use App\Models\Unit;
use App\Models\User;
use App\Tenancy\CurrentTenant;

/**
 * Search across units, persons and documents, limited to what the user may open. Each engine query is filtered by
 * tenant_id; the records are then loaded through the models (tenant + building scopes), so a stale or foreign index
 * entry can never surface another organization's or building's data.
 */
class GlobalSearch
{
    public const MIN_LENGTH = 2;

    public const LIMIT = 10;

    public function __construct(private CurrentTenant $current) {}

    /** @return array{units: list<array<string, mixed>>, persons: list<array<string, mixed>>, documents: list<array<string, mixed>>} */
    public function run(User $user, string $term): array
    {
        $term = trim($term);
        $empty = ['units' => [], 'persons' => [], 'documents' => []];

        if (mb_strlen($term) < self::MIN_LENGTH) {
            return $empty;
        }

        $tenantId = $this->current->id();
        $find = fn (string $model) => $model::search($term)->where('tenant_id', $tenantId)->take(self::LIMIT);

        $results = $empty;

        if ($user->can('units.view')) {
            $results['units'] = $find(Unit::class)->query(fn ($q) => $q->with(['building:id,name', 'entrance:id,name', 'type:id,name']))->get()
                ->map(fn (Unit $u) => ['id' => $u->id, 'label' => $u->label(), 'building' => $u->building->name, 'name' => $u->name])->values()->all();
        }

        if ($user->can('persons.view')) {
            $results['persons'] = $find(Person::class)->query(fn ($q) => $q->with(['ownerships.unit.type:id,name', 'ownerships.unit.entrance:id,name', 'ownerships.unit.building:id,name']))->get()
                ->map(fn (Person $p) => [
                    'id' => $p->id, 'name' => $p->name, 'email' => $p->email, 'phone' => $p->phone, 'anonymised' => $p->anonymised_at !== null,
                    'units' => $p->ownerships->map(fn ($o) => $o->unit)->filter()->unique('id')->map(fn (Unit $u) => ['id' => $u->id, 'label' => $u->building->name.' · '.$u->label()])->values()->all(),
                ])->values()->all();
        }

        if ($user->can('documents.view') && $user->documentVisibilities($this->current->get()) === null) {
            $results['documents'] = $find(Document::class)->query(fn ($q) => $q->with('building:id,name'))->get()
                ->map(fn (Document $d) => ['id' => $d->id, 'name' => $d->name, 'file' => $d->original_name, 'building' => $d->building?->name, 'size' => $d->sizeLabel()])->values()->all();
        }

        return $results;
    }
}
