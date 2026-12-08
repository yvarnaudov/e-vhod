<?php

namespace Tests\Feature\Tenancy;

use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\Ownership;
use App\Models\Payment;
use App\Models\Person;
use App\Models\Plan;
use App\Models\Unit;
use App\Models\User;
use App\Tenancy\BuildingAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * The building switcher: an organization with two buildings, ALPHA and BRAVO. Staff always work in exactly one of them (the first of the
 * list until they pick another); it narrows every list, on top of the member's own limits, and never locks the organization-wide pages.
 */
class ActiveBuildingTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private $tenant;

    private User $admin;

    private array $b = [];

    private array $payment = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['buildings.require_active' => true]); // the older tests run without it; these are about it

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());

        $this->inTenant($this->tenant, function () {
            foreach (['ALPHA', 'BRAVO'] as $i => $name) {
                $this->b[$name] = Building::factory()->create(['name' => "{$name} house"]);
                $unit = Unit::factory()->create(['building_id' => $this->b[$name]->id, 'number' => (string) ($i + 1)]);
                $this->payment[$name] = Payment::create([
                    'building_id' => $this->b[$name]->id, 'unit_id' => $unit->id, 'amount_minor' => 500, 'unallocated_minor' => 500, 'currency' => 'EUR', 'method' => 'cash',
                    'received_on' => '2026-02-01', 'receipt_number' => "FIX-{$name}", 'reference' => "{$name} payment",
                ]);
            }
        });
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    /** The page's own data as text, without the switcher's list (which names every building on purpose). */
    private function pageData(User $user, string $path): string
    {
        $page = $this->actingAs($user)->get($this->url($path))->assertOk()->viewData('page');
        unset($page['props']['buildingSwitcher']);

        return json_encode($page['props']);
    }

    private function switchTo(User $user, ?string $buildingId): void
    {
        $this->actingAs($user)->post($this->url('/active-building'), ['building_id' => $buildingId, 'to' => 'dashboard'])->assertRedirect();
    }

    public function test_the_first_building_of_the_list_is_active_until_another_is_chosen(): void
    {
        $this->actingAs($this->admin)->get($this->url('/payments'))->assertInertia(fn (Assert $p) => $p->where('buildingSwitcher.active', $this->b['ALPHA']->id));

        $body = $this->pageData($this->admin, '/payments');
        $this->assertStringContainsString('ALPHA', $body);
        $this->assertStringNotContainsString('BRAVO', $body);
    }

    public function test_an_organization_with_one_building_works_in_it_without_choosing(): void
    {
        $single = $this->createTenant($owner = User::factory()->create());
        $only = $this->inTenant($single, fn () => Building::factory()->create(['name' => 'ONLY house']));

        $this->actingAs($owner)->get("/app/t/{$single->slug}/units")->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('buildingSwitcher.active', $only->id)->has('buildingSwitcher.options', 1));
    }

    public function test_choosing_a_building_narrows_every_list_to_it(): void
    {
        $this->switchTo($this->admin, $this->b['BRAVO']->id);

        $leaks = [];
        foreach (['/payments', '/units', '/charges?period=all', '/reports/debtors'] as $path) {
            $leaks[$path] = str_contains($this->pageData($this->admin, $path), 'ALPHA');
        }
        $this->assertSame([], array_keys(array_filter($leaks)), 'these pages still show the other building');
        $this->assertStringContainsString('BRAVO', $this->pageData($this->admin, '/payments'));

        $this->switchTo($this->admin, $this->b['ALPHA']->id);
        $this->assertStringNotContainsString('BRAVO', $this->pageData($this->admin, '/payments'));
    }

    public function test_the_debtors_and_collection_reports_are_about_the_active_building_and_say_so(): void
    {
        $this->switchTo($this->admin, $this->b['BRAVO']->id);

        foreach (['/reports/debtors', '/reports/collection'] as $path) {
            $page = $this->pageData($this->admin, $path);
            $this->assertStringContainsString('BRAVO', $page, $path);
            $this->assertStringNotContainsString('Всички сгради', $page, $path);
            $this->assertStringNotContainsString('ALPHA', $page, $path);
        }
    }

    public function test_a_building_must_be_given_there_is_no_all_buildings_choice(): void
    {
        $this->actingAs($this->admin)->post($this->url('/active-building'), ['building_id' => null])->assertSessionHasErrors('building_id');
        $this->actingAs($this->admin)->post($this->url('/active-building'), [])->assertSessionHasErrors('building_id');
    }

    public function test_a_record_of_the_other_building_is_not_found_while_a_building_is_active(): void
    {
        $this->actingAs($this->admin)->get($this->url("/payments/{$this->payment['ALPHA']->id}"))->assertOk();
        $this->actingAs($this->admin)->get($this->url("/payments/{$this->payment['BRAVO']->id}"))->assertNotFound();

        $this->switchTo($this->admin, $this->b['BRAVO']->id);

        $this->actingAs($this->admin)->get($this->url("/payments/{$this->payment['ALPHA']->id}"))->assertNotFound();
        $this->actingAs($this->admin)->get($this->url("/payments/{$this->payment['BRAVO']->id}"))->assertOk();
    }

    public function test_the_building_modal_lists_and_opens_every_building_whichever_is_active(): void
    {
        $this->actingAs($this->admin)->get($this->url('/'))->assertInertia(fn (Assert $p) => $p
            ->has('buildingSwitcher.options', 2)
            ->where('buildingSwitcher.options.0.name', fn ($name) => str_contains($name, 'ALPHA'))
            ->where('buildingSwitcher.options.1.name', fn ($name) => str_contains($name, 'BRAVO')));

        $this->actingAs($this->admin)->get($this->url("/buildings/{$this->b['BRAVO']->id}/details"))->assertOk(); // ALPHA is active
    }

    public function test_the_active_building_never_locks_the_organization_wide_pages(): void
    {
        foreach (['/members', '/roles', '/settings', '/audit-log'] as $path) {
            $this->actingAs($this->admin)->get($this->url($path))->assertOk();
        }

        // A member is given access to any building, not only the active one.
        $this->actingAs($this->admin)->get($this->url('/members'))->assertInertia(fn ($p) => $p->has('buildings', 2));
    }

    public function test_the_switcher_lists_every_building_the_member_may_see_even_while_one_is_active(): void
    {
        $this->switchTo($this->admin, $this->b['BRAVO']->id);

        $this->actingAs($this->admin)->get($this->url('/payments'))->assertInertia(fn (Assert $p) => $p
            ->where('buildingSwitcher.active', $this->b['BRAVO']->id)
            ->has('buildingSwitcher.options', 2)
            ->where('buildingSwitcher.options.0.name', 'ALPHA house'));

        // the building pages do not filter, and still show which building is active
        $this->actingAs($this->admin)->get($this->url('/payments'))->assertInertia(fn (Assert $p) => $p->where('buildingSwitcher.active', $this->b['BRAVO']->id));
    }

    public function test_a_member_limited_to_one_building_works_in_it_and_cannot_switch_to_another(): void
    {
        $scoped = $this->addMember($this->tenant, SystemRole::Manager, User::factory()->create());
        $this->inTenant($this->tenant, fn () => $scoped->membershipFor($this->tenant)->applyBuildingScope([$this->b['BRAVO']->id]));

        $this->actingAs($scoped)->get($this->url('/payments'))->assertInertia(fn (Assert $p) => $p->has('buildingSwitcher.options', 1)->where('buildingSwitcher.active', $this->b['BRAVO']->id));
        $this->assertStringNotContainsString('ALPHA', $this->pageData($scoped, '/payments'));

        $this->actingAs($scoped)->post($this->url('/active-building'), ['building_id' => $this->b['ALPHA']->id])->assertNotFound();
    }

    public function test_the_active_building_does_not_make_a_limited_member_less_limited_or_a_free_one_limited(): void
    {
        // Authorization still asks the role: a member limited by role is locked out of organization-wide pages, an unrestricted one is not.
        $scoped = $this->addMember($this->tenant, SystemRole::Manager, User::factory()->create());
        $this->inTenant($this->tenant, fn () => $scoped->membershipFor($this->tenant)->applyBuildingScope([$this->b['ALPHA']->id]));

        $this->actingAs($scoped)->get($this->url('/members'))->assertForbidden();
        $this->actingAs($this->admin)->get($this->url('/members'))->assertOk();
    }

    public function test_owners_and_residents_are_not_narrowed_and_get_no_switcher(): void
    {
        $this->tenant->update(['plan_id' => Plan::where('code', 'paid')->value('id')]); // the portal is a paid feature
        $owner = $this->addMember($this->tenant, SystemRole::Owner, User::factory()->create());

        $this->actingAs($owner)->get($this->url('/portal'))->assertInertia(fn (Assert $p) => $p->where('buildingSwitcher.active', null)->has('buildingSwitcher.options', 0));
    }

    public function test_a_building_of_another_organization_or_an_unknown_one_cannot_be_chosen(): void
    {
        $other = $this->createTenant(User::factory()->create());
        $foreign = $this->inTenant($other, fn () => Building::factory()->create(['name' => 'FOREIGN house']));

        $this->actingAs($this->admin)->post($this->url('/active-building'), ['building_id' => $foreign->id])->assertNotFound();
        $this->actingAs($this->admin)->post($this->url('/active-building'), ['building_id' => (string) Str::uuid()])->assertNotFound();
        $this->actingAs($this->admin)->post($this->url('/active-building'), ['building_id' => 'not-an-id'])->assertSessionHasErrors('building_id');
    }

    public function test_a_choice_that_is_no_longer_valid_falls_back_to_the_first_building(): void
    {
        $this->withSession([BuildingAccess::sessionKey($this->tenant->getKey()) => (string) Str::uuid()]);

        $this->actingAs($this->admin)->get($this->url('/payments'))->assertInertia(fn (Assert $p) => $p->where('buildingSwitcher.active', $this->b['ALPHA']->id));
        $this->assertSame($this->b['ALPHA']->id, session(BuildingAccess::sessionKey($this->tenant->getKey())));
    }

    public function test_the_choice_belongs_to_one_organization_only(): void
    {
        $second = $this->createTenant($this->admin);
        $theirs = $this->inTenant($second, fn () => Building::factory()->create(['name' => 'SECOND house']));
        $this->switchTo($this->admin, $this->b['BRAVO']->id);

        $this->actingAs($this->admin)->get("/app/t/{$second->slug}/payments")->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('buildingSwitcher.active', $theirs->id));
    }

    public function test_an_organization_without_buildings_still_works_and_adding_the_first_one_makes_it_active(): void
    {
        $empty = $this->createTenant($owner = User::factory()->create());

        $this->actingAs($owner)->get("/app/t/{$empty->slug}")->assertOk()->assertInertia(fn (Assert $p) => $p->where('buildingSwitcher.active', null));

        $created = $this->inTenant($empty, fn () => Building::factory()->create(['name' => 'FIRST house']));

        $this->actingAs($owner)->get("/app/t/{$empty->slug}")->assertInertia(fn (Assert $p) => $p->where('buildingSwitcher.active', $created->id));
    }

    public function test_the_active_building_narrows_persons_to_that_building_and_the_unlinked(): void
    {
        $this->inTenant($this->tenant, function () {
            $alpha = Person::factory()->create(['name' => 'ALPHA owner']);
            $bravo = Person::factory()->create(['name' => 'BRAVO owner']);
            $unit = fn (string $n) => Unit::where('building_id', $this->b[$n]->id)->firstOrFail();
            Ownership::create(['unit_id' => $unit('ALPHA')->id, 'person_id' => $alpha->id]);
            Ownership::create(['unit_id' => $unit('BRAVO')->id, 'person_id' => $bravo->id]);
        });

        $this->switchTo($this->admin, $this->b['ALPHA']->id);

        $body = $this->pageData($this->admin, '/persons');
        $this->assertStringContainsString('ALPHA owner', $body);
        $this->assertStringNotContainsString('BRAVO owner', $body);
    }
}
