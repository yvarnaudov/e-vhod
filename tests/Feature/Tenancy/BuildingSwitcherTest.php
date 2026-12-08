<?php

namespace Tests\Feature\Tenancy;

use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\Concerns\SavesBuildings;
use Tests\TestCase;

/** Adding and editing buildings from the sidebar's switcher: a modal on the current page, no delete. */
class BuildingSwitcherTest extends TestCase
{
    use CreatesTenants, RefreshDatabase, SavesBuildings;

    private $tenant;

    private User $admin;

    private Building $alpha;

    private Building $bravo;

    private array $valid = ['name' => 'NEW house', 'address' => 'ul. Nova 1', 'city' => 'Sofia', 'postal_code' => '1000', 'notes' => 'from the switcher'];

    protected function setUp(): void
    {
        parent::setUp();

        config(['buildings.require_active' => true]);
        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->tenant->update(['plan_id' => Plan::where('code', 'paid')->value('id')]);

        $this->inTenant($this->tenant, function () {
            $this->alpha = Building::factory()->create(['name' => 'ALPHA house', 'address' => 'ul. Alpha 1']);
            $this->bravo = Building::factory()->create(['name' => 'BRAVO house', 'address' => 'ul. Bravo 2']);
        });
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    public function test_a_manager_gets_the_editable_fields_of_every_building_and_may_add(): void
    {
        $this->actingAs($this->admin)->get($this->url('/payments'))->assertInertia(fn (Assert $p) => $p
            ->where('buildingSwitcher.can.manage', true)
            ->where('buildingSwitcher.can.add', true)
            ->where('buildingSwitcher.limit_message', null)
            ->has('buildingSwitcher.options', 2)
            ->where('buildingSwitcher.options.1.address', 'ul. Bravo 2')
            ->missing('buildingSwitcher.options.1.total_ideal_parts')
            ->has('buildingSwitcher.options.1.notes'));
    }

    public function test_a_member_without_the_right_to_manage_buildings_only_sees_names_and_addresses(): void
    {
        $cashier = $this->addMember($this->tenant, SystemRole::Cashier, User::factory()->create());

        $this->actingAs($cashier)->get($this->url('/payments'))->assertInertia(fn (Assert $p) => $p
            ->where('buildingSwitcher.can.manage', false)
            ->where('buildingSwitcher.can.add', false)
            ->has('buildingSwitcher.options', 2)
            ->missing('buildingSwitcher.options.0.notes')
            ->missing('buildingSwitcher.options.0.total_ideal_parts'));
    }

    public function test_adding_from_the_switcher_stays_on_the_page_and_makes_the_new_building_active(): void
    {
        $response = $this->actingAs($this->admin)->from($this->url('/payments?page=2&building=x'))
            ->post($this->url('/buildings'), $this->valid + ['to' => 'here']);

        $response->assertRedirect($this->url('/payments'))->assertSessionHas('success');

        $new = Building::withoutGlobalScopes()->where('name', 'NEW house')->firstOrFail();
        $this->actingAs($this->admin)->get($this->url('/payments'))->assertInertia(fn (Assert $p) => $p->where('buildingSwitcher.active', $new->id)->has('buildingSwitcher.options', 3));
    }

    public function test_adding_while_on_a_page_about_one_record_goes_to_the_dashboard(): void
    {
        $this->actingAs($this->admin)->from($this->url('/payments/'.fake()->uuid()))
            ->post($this->url('/buildings'), $this->valid + ['to' => 'dashboard'])
            ->assertRedirect($this->url());
    }

    public function test_a_wrong_form_is_sent_back_with_its_errors_and_creates_nothing(): void
    {
        $this->actingAs($this->admin)->from($this->url('/payments'))
            ->post($this->url('/buildings'), ['name' => '', 'address' => ''])
            ->assertRedirect($this->url('/payments'))
            ->assertSessionHasErrors(['name', 'address']);

        $this->assertSame(2, Building::withoutGlobalScopes()->count());
    }

    public function test_editing_a_building_from_the_switcher_changes_it_and_stays_on_the_page(): void
    {
        $this->actingAs($this->admin)->from($this->url('/payments?page=3'))
            ->put($this->url("/buildings/{$this->bravo->id}"), ['name' => 'BRAVO renamed', 'address' => 'ul. Bravo 9'])
            ->assertRedirect($this->url('/payments?page=3'))->assertSessionHas('success');

        $this->assertSame('BRAVO renamed', $this->bravo->fresh()->name);
        $this->assertSame('ul. Bravo 9', $this->bravo->fresh()->address);

        // the active building is unchanged by editing another one
        $this->actingAs($this->admin)->get($this->url('/payments'))->assertInertia(fn (Assert $p) => $p->where('buildingSwitcher.active', $this->alpha->id)->where('buildingSwitcher.options.1.name', 'BRAVO renamed'));
    }

    public function test_the_plan_limit_stops_adding_and_the_switcher_says_why(): void
    {
        $this->tenant->update(['plan_id' => Plan::free()->getKey()]); // one building allowed, two exist

        $this->actingAs($this->admin)->get($this->url('/payments'))->assertInertia(fn (Assert $p) => $p
            ->where('buildingSwitcher.can.add', false)->where('buildingSwitcher.can.manage', true)->whereNot('buildingSwitcher.limit_message', null));

        $this->actingAs($this->admin)->from($this->url('/payments'))->post($this->url('/buildings'), $this->valid)->assertSessionHas('error');
        $this->assertSame(2, Building::withoutGlobalScopes()->count());
    }

    public function test_a_member_limited_to_some_buildings_can_edit_theirs_but_not_add(): void
    {
        $scoped = $this->addMember($this->tenant, SystemRole::Manager, User::factory()->create());
        $this->inTenant($this->tenant, fn () => $scoped->membershipFor($this->tenant)->applyBuildingScope([$this->alpha->id]));

        $this->actingAs($scoped)->get($this->url('/payments'))->assertInertia(fn (Assert $p) => $p->where('buildingSwitcher.can.manage', true)->where('buildingSwitcher.can.add', false)->has('buildingSwitcher.options', 1));
        $this->actingAs($scoped)->post($this->url('/buildings'), $this->valid)->assertForbidden();
        $this->actingAs($scoped)->put($this->url("/buildings/{$this->alpha->id}"), ['name' => 'ALPHA mine', 'address' => 'ul. A'])->assertRedirect();
        $this->actingAs($scoped)->put($this->url("/buildings/{$this->bravo->id}"), ['name' => 'stolen', 'address' => 'x'])->assertNotFound();
        $this->assertSame('ALPHA mine', $this->alpha->fresh()->name);
    }

    public function test_the_unit_types_tab_is_for_members_who_manage_units_and_its_list_is_only_fetched_when_asked(): void
    {
        $this->actingAs($this->admin)->get($this->url('/payments'))->assertInertia(fn (Assert $p) => $p
            ->where('buildingSwitcher.can.unit_types', true)
            ->missing('unitTypes') // not sent with the ordinary page
            ->reloadOnly('unitTypes', fn (Assert $r) => $r->has('unitTypes', 10)->where('unitTypes.0.builtin', true)->has('unitTypes.0.used')->has('unitTypes.0.in_schedules')));

        $cashier = $this->addMember($this->tenant, SystemRole::Cashier, User::factory()->create());

        $this->actingAs($cashier)->get($this->url('/payments'))->assertInertia(fn (Assert $p) => $p
            ->where('buildingSwitcher.can.unit_types', false)
            ->reloadOnly('unitTypes', fn (Assert $r) => $r->has('unitTypes', 0)));
    }

    public function test_a_save_from_the_modal_returns_to_the_page_it_was_made_on(): void
    {
        $types = $this->unitTypeRows($this->tenant);
        $save = fn (array $types) => $this->actingAs($this->admin)->from($this->url('/payments'))
            ->put($this->url("/buildings/{$this->alpha->id}"), ['name' => 'ALPHA', 'address' => 'ul. A', 'unit_types' => $types]);

        $save([...$types, ['name' => 'Складове']])->assertRedirect($this->url('/payments'))->assertSessionHas('success');
        $save([...$this->unitTypeRows($this->tenant), ['name' => 'складове']])->assertRedirect($this->url('/payments'))->assertSessionHasErrors('unit_types.11.name');
    }
}
