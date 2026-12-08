<?php

namespace Tests\Feature\Tenancy;

use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\Document;
use App\Models\Ownership;
use App\Models\Person;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

class SearchTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private Building $alpha;

    private Building $bravo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->inTenant($this->tenant, function () {
            $this->alpha = Building::factory()->create(['name' => 'ALPHA']);
            $this->bravo = Building::factory()->create(['name' => 'BRAVO']);
            $a = Unit::factory()->create(['building_id' => $this->alpha->id, 'number' => '41']);
            $b = Unit::factory()->create(['building_id' => $this->bravo->id, 'number' => '42']);
            $ivan = Person::factory()->create(['name' => 'Ivan Petrov', 'email' => 'ivan@example.com']);
            Ownership::create(['unit_id' => $a->id, 'person_id' => $ivan->id]);
            Ownership::create(['unit_id' => $b->id, 'person_id' => Person::factory()->create(['name' => 'Petrov Bravo-only'])->id]);
            Document::create(['building_id' => $this->alpha->id, 'name' => 'Petrov contract', 'category' => 'other', 'visibility' => 'staff', 'path' => 'x', 'original_name' => 'p.pdf', 'mime' => 'application/pdf', 'size' => 1]);
        });
    }

    private function search(string $q, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->admin)->get("/app/t/{$this->tenant->slug}/search?q=".urlencode($q));
    }

    public function test_finds_units_persons_and_documents_and_shows_a_persons_units(): void
    {
        $this->search('Petrov')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('results.persons', 2)->has('results.documents', 1)->has('results.units', 0)
            ->where('results.persons', fn ($persons) => collect($persons)->firstWhere('name', 'Ivan Petrov')['units'][0]['label'] === 'ALPHA · '.$this->unitLabel('41')));

        $this->search('41')->assertInertia(fn (Assert $p) => $p->has('results.units', 1)->where('results.units.0.building', 'ALPHA'));
        $this->search('42')->assertInertia(fn (Assert $p) => $p->has('results.units', 1)->where('results.units.0.building', 'BRAVO'));
        $this->search('ivan@example')->assertInertia(fn (Assert $p) => $p->has('results.persons', 1));
    }

    private function unitLabel(string $number): string
    {
        return $this->inTenant($this->tenant, fn () => Unit::with(['type', 'entrance'])->where('number', $number)->firstOrFail()->label());
    }

    public function test_short_or_empty_terms_search_nothing(): void
    {
        $this->search('P')->assertInertia(fn (Assert $p) => $p->where('too_short', true)->has('results.persons', 0));
        $this->search('')->assertInertia(fn (Assert $p) => $p->where('too_short', false)->has('results.units', 0));
    }

    public function test_other_organizations_are_never_found(): void
    {
        $other = $this->createTenant($otherAdmin = User::factory()->create());
        $this->inTenant($other, fn () => Person::factory()->create(['name' => 'Petrov Elsewhere']));

        $this->search('Petrov')->assertInertia(fn (Assert $p) => $p->has('results.persons', 2));
        $this->actingAs($otherAdmin)->get("/app/t/{$other->slug}/search?q=Petrov")->assertInertia(fn (Assert $p) => $p->has('results.persons', 1)->has('results.documents', 0));
    }

    public function test_results_follow_the_viewers_permissions_and_buildings(): void
    {
        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);   // sees units and persons, no documents
        $this->search('Petrov', $cashier)->assertInertia(fn (Assert $p) => $p->has('results.persons', 2)->has('results.documents', 0));

        $manager = $this->addMember($this->tenant, SystemRole::Manager);
        $this->inTenant($this->tenant, fn () => $manager->membershipFor($this->tenant)->applyBuildingScope([$this->alpha->id]));

        $body = $this->search('Petrov', $manager)->assertOk()->getContent();
        $this->assertStringNotContainsString('Bravo-only', $body);
        $this->assertStringContainsString('Ivan Petrov', $body);
        $this->search('42', $manager)->assertInertia(fn (Assert $p) => $p->has('results.units', 0));

        $resident = $this->addMember($this->tenant, SystemRole::Resident);
        $this->search('Petrov', $resident)->assertInertia(fn (Assert $p) => $p->has('results.persons', 0)->has('results.documents', 0));
    }

    public function test_the_index_payload_carries_the_tenant_for_external_engines(): void
    {
        $person = $this->inTenant($this->tenant, fn () => Person::where('name', 'Ivan Petrov')->firstOrFail());

        config(['scout.driver' => 'meilisearch']);
        $this->assertSame($this->tenant->id, $person->toSearchableArray()['tenant_id']);
        $this->assertSame(['name', 'email', 'phone'], array_keys(array_diff_key($person->toSearchableArray(), ['id' => 1, 'tenant_id' => 1, 'building_id' => 1])));

        config(['scout.driver' => 'database']);
        $this->assertSame(['name', 'email', 'phone'], array_keys($person->toSearchableArray()), 'the database driver must only see text columns');
    }

    public function test_the_service_filters_by_tenant_even_if_an_engine_returned_foreign_hits(): void
    {
        // A record of another organization is invisible to the model query, whatever an index might say.
        $other = $this->createTenant();
        $foreign = $this->inTenant($other, fn () => Person::factory()->create(['name' => 'Petrov Foreign']));

        $found = $this->inTenant($this->tenant, fn () => Person::query()->whereKey($foreign->id)->count());
        $this->assertSame(0, $found);
    }
}
