<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Assemblies\AssemblyService;
use App\Enums\AssemblyStatus;
use App\Enums\SystemRole;
use App\Models\AgendaItem;
use App\Models\Assembly;
use App\Models\Building;
use App\Models\Occupancy;
use App\Models\Ownership;
use App\Models\Person;
use App\Models\Plan;
use App\Models\Unit;
use App\Models\User;
use App\Models\Vote;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * Owners take part in the general assembly from the portal: they mark their own units present and vote for them while the meeting is held.
 * Building of 100 идеални части: A=40 (Мария, with Георги as co-owner), B=30 (Мария), C=30 (Иван, no account).
 */
class PortalAssemblyTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private $tenant;

    private User $admin;

    private User $maria;

    private User $georgi;

    private User $petar;

    private Building $building;

    /** @var array<string, Unit> */
    private array $u = [];

    private Assembly $assembly;

    private AgendaItem $item;

    private AgendaItem $info;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->tenant->update(['plan_id' => Plan::where('code', 'paid')->value('id')]);

        $this->maria = $this->addMember($this->tenant, SystemRole::Owner, User::factory()->create());
        $this->georgi = $this->addMember($this->tenant, SystemRole::Owner, User::factory()->create());
        $this->petar = $this->addMember($this->tenant, SystemRole::Resident, User::factory()->create());

        $this->inTenant($this->tenant, function () {
            $this->building = Building::factory()->create();
            foreach (['A' => 40, 'B' => 30, 'C' => 30] as $n => $parts) {
                $this->u[$n] = Unit::factory()->create(['building_id' => $this->building->id, 'number' => $n, 'ideal_parts' => $parts]);
            }
            $maria = Person::factory()->create(['name' => 'Мария', 'user_id' => $this->maria->id]);
            $georgi = Person::factory()->create(['name' => 'Георги', 'user_id' => $this->georgi->id]);
            $petar = Person::factory()->create(['name' => 'Петър', 'user_id' => $this->petar->id]);
            $ivan = Person::factory()->create(['name' => 'Иван']);
            Ownership::create(['unit_id' => $this->u['A']->id, 'person_id' => $maria->id, 'share_numerator' => 1, 'share_denominator' => 2]);
            Ownership::create(['unit_id' => $this->u['A']->id, 'person_id' => $georgi->id, 'share_numerator' => 1, 'share_denominator' => 2]);
            Ownership::create(['unit_id' => $this->u['B']->id, 'person_id' => $maria->id, 'share_numerator' => 1, 'share_denominator' => 1]);
            Ownership::create(['unit_id' => $this->u['C']->id, 'person_id' => $ivan->id, 'share_numerator' => 1, 'share_denominator' => 1]);
            Occupancy::create(['unit_id' => $this->u['C']->id, 'person_id' => $petar->id, 'kind' => 'tenant']);

            $service = app(AssemblyService::class);
            $this->assembly = $service->create(['building_id' => $this->building->id, 'type' => 'regular', 'scheduled_at' => now()->addDay(), 'location' => 'Вход А'], null);
            $service->syncAgenda($this->assembly, [
                ['title' => 'Ремонт на покрива', 'decision_type' => 'majority_of_all'],
                ['title' => 'Информация', 'decision_type' => 'informational'],
            ]);
            $service->invite($this->assembly->fresh(), CarbonImmutable::now()->subDays(10));
            $this->item = $this->assembly->items()->orderBy('position')->first();
            $this->info = $this->assembly->items()->where('decision_type', 'informational')->first();
        });
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}/portal/assemblies/{$this->assembly->id}{$path}";
    }

    private function start(): void
    {
        $this->inTenant($this->tenant, fn () => app(AssemblyService::class)->start($this->assembly->fresh()));
    }

    private function attend(User $as, array $units)
    {
        return $this->actingAs($as)->post($this->url('/attend'), ['unit_ids' => array_map(fn ($n) => $this->u[$n]->id, $units)]);
    }

    private function vote(User $as, string $unit, string $choice, ?AgendaItem $item = null)
    {
        return $this->actingAs($as)->put($this->url('/items/'.($item ?? $this->item)->id.'/vote'), ['votes' => [$this->u[$unit]->id => $choice]]);
    }

    public function test_owners_with_an_account_are_told_when_the_meeting_starts(): void
    {
        $this->start();

        foreach ([$this->maria, $this->georgi] as $owner) {
            $note = $owner->notifications()->sole();
            $this->assertSame('assemblies', $note->data['category']);
            $this->assertSame("/app/t/{$this->tenant->slug}/portal/assemblies/{$this->assembly->id}", $note->data['url']);
        }
        $this->assertCount(0, $this->petar->notifications);   // a resident has no voice in the meeting
        $this->assertCount(0, $this->admin->notifications);   // and neither has staff without a unit here
    }

    public function test_an_owner_who_switched_the_assemblies_bell_off_is_not_told_and_the_text_follows_the_setting(): void
    {
        $this->georgi->forceFill(['notification_preferences' => ['assemblies' => ['in_app' => false, 'mail' => false]]])->save();
        $this->tenant->update(['settings' => ['portal_assembly' => false]]);
        $this->start();

        $this->assertCount(0, $this->georgi->fresh()->notifications);
        $note = $this->maria->notifications()->sole();
        $this->assertSame("/app/t/{$this->tenant->slug}/portal", $note->data['url']);                // no joining from the portal: just the portal
        $this->assertStringNotContainsString('Включете се', $note->data['body']);
    }

    public function test_an_owner_marks_their_units_present_and_the_quorum_follows(): void
    {
        $this->start();

        $this->attend($this->maria, ['A', 'B'])->assertSessionHasNoErrors();

        $rows = $this->inTenant($this->tenant, fn () => $this->assembly->attendances()->get());
        $this->assertCount(2, $rows);
        $this->assertSame('online', $rows->first()->recorded_via);
        $this->assertSame($this->maria->id, $rows->first()->recorded_by);
        $this->assertEquals(40, $rows->firstWhere('unit_id', $this->u['A']->id)->ideal_parts_snapshot);
        $this->assertNotNull($rows->first()->attendee_person_id);

        $this->actingAs($this->maria)->get($this->url())->assertInertia(fn (Assert $p) => $p
            ->component('Tenant/Portal/Assembly')->where('quorum.present_pct', 70)->where('quorum.reached', true)->has('units', 2)->where('units.0.present', true));
    }

    public function test_only_own_units_and_only_while_the_meeting_is_held(): void
    {
        $this->attend($this->maria, ['A'])->assertSessionHasErrors('assembly'); // invited, not started yet

        $this->start();
        $this->attend($this->maria, ['C'])->assertSessionHasErrors('unit_ids.0');   // somebody else's unit
        $this->attend($this->petar, ['C'])->assertNotFound();                        // a resident has no voice
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => $this->assembly->attendances()->count()));
    }

    public function test_the_first_co_owner_decides_for_the_unit(): void
    {
        $this->start();
        $this->attend($this->maria, ['A']);
        $this->attend($this->georgi, ['A'])->assertSessionHasNoErrors(); // already present: untouched

        $row = $this->inTenant($this->tenant, fn () => $this->assembly->attendances()->sole());
        $this->assertSame($this->maria->id, $row->recorded_by);

        $this->vote($this->maria, 'A', 'for')->assertSessionHasNoErrors();
        $this->vote($this->georgi, 'A', 'against')->assertSessionHasErrors('votes'); // locked: Мария voted first
        $this->vote($this->georgi, 'A', 'for')->assertSessionHasNoErrors();           // same as already decided: fine
        $this->assertSame('for', $this->inTenant($this->tenant, fn () => Vote::sole())->choice->value);
    }

    public function test_a_voter_may_change_their_own_vote_while_the_meeting_is_held(): void
    {
        $this->start();
        $this->attend($this->maria, ['A']);
        $this->vote($this->maria, 'A', 'for');
        $this->vote($this->maria, 'A', 'against')->assertSessionHasNoErrors();

        $vote = $this->inTenant($this->tenant, fn () => Vote::sole());
        $this->assertSame('against', $vote->choice->value);
        $this->assertSame('online', $vote->recorded_via);
        $this->assertEquals(40, $vote->ideal_parts_snapshot);
    }

    public function test_one_choice_per_point_for_all_of_an_owners_units(): void
    {
        $this->start();
        $this->attend($this->maria, ['A', 'B']);

        // different answers for two of the owner's objects are refused...
        $this->actingAs($this->maria)->put($this->url('/items/'.$this->item->id.'/vote'), ['votes' => [$this->u['A']->id => 'for', $this->u['B']->id => 'against']])->assertSessionHasErrors('votes');
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Vote::count()));

        // ...one answer for all of them is one vote that weighs the sum of their идеални части
        $this->actingAs($this->maria)->put($this->url('/items/'.$this->item->id.'/vote'), ['votes' => [$this->u['A']->id => 'for', $this->u['B']->id => 'for']])->assertSessionHasNoErrors();
        $this->assertEquals(70, $this->inTenant($this->tenant, fn () => Vote::all()->sum('ideal_parts_snapshot')));
    }

    public function test_voting_needs_presence_and_a_voted_item(): void
    {
        $this->start();

        $this->vote($this->maria, 'A', 'for')->assertSessionHasErrors('votes'); // not marked present
        $this->attend($this->maria, ['A']);
        $this->vote($this->maria, 'A', 'for', $this->info)->assertSessionHasErrors('votes'); // informational
        $this->actingAs($this->maria)->put($this->url('/items/'.$this->item->id.'/vote'), ['votes' => [$this->u['A']->id => 'maybe']])->assertSessionHasErrors('votes.'.$this->u['A']->id);
        $this->vote($this->maria, 'C', 'for')->assertNotFound(); // not hers
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Vote::count()));
    }

    public function test_the_manager_can_still_correct_what_an_owner_did_and_unchanged_votes_keep_their_origin(): void
    {
        $this->start();
        $this->attend($this->maria, ['A']);
        $this->vote($this->maria, 'A', 'for');

        // the manager saves the same vote: nothing changes, it still says it came from the portal
        $this->actingAs($this->admin)->put("/app/t/{$this->tenant->slug}/assemblies/{$this->assembly->id}/items/{$this->item->id}/votes", ['votes' => [$this->u['A']->id => 'for']])->assertSessionHasNoErrors();
        $this->assertSame('online', $this->inTenant($this->tenant, fn () => Vote::sole())->recorded_via);

        // ...and can change it; from then on the owner cannot
        $this->actingAs($this->admin)->put("/app/t/{$this->tenant->slug}/assemblies/{$this->assembly->id}/items/{$this->item->id}/votes", ['votes' => [$this->u['A']->id => 'against']])->assertSessionHasNoErrors();
        $vote = $this->inTenant($this->tenant, fn () => Vote::sole());
        $this->assertSame('in_person', $vote->recorded_via);
        $this->vote($this->maria, 'A', 'for')->assertSessionHasErrors('votes');
    }

    public function test_the_page_shows_the_agenda_before_and_only_the_result_after_the_meeting(): void
    {
        $this->actingAs($this->maria)->get($this->url())->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('assembly.status', 'invited')->where('enabled', true)->has('items', 2)->where('quorum', null));

        $this->start();
        $this->attend($this->maria, ['A', 'B']);
        $this->vote($this->maria, 'A', 'for');
        $this->vote($this->maria, 'B', 'for');
        // while it is on, no running count is shown
        $this->actingAs($this->maria)->get($this->url())->assertInertia(fn (Assert $p) => $p->where('items.0.for_pct', null)->where('items.0.result', null)->where('items.0.my_votes.'.$this->u['A']->id.'.mine', true));

        $this->inTenant($this->tenant, fn () => app(AssemblyService::class)->close($this->assembly->fresh()));
        $this->actingAs($this->maria)->get($this->url())->assertInertia(fn (Assert $p) => $p->where('assembly.status', 'closed')->where('items.0.result', 'adopted')->where('items.0.for_pct', 70));
        $this->vote($this->maria, 'A', 'against')->assertSessionHasErrors('assembly'); // closed
    }

    public function test_non_owners_and_other_buildings_get_nothing(): void
    {
        $this->actingAs($this->petar)->get($this->url())->assertNotFound(); // a resident
        $this->actingAs($this->admin)->get($this->url())->assertNotFound(); // staff without a unit here
    }

    public function test_the_organization_can_switch_it_off(): void
    {
        $this->start();
        $this->tenant->update(['settings' => ['portal_assembly' => false]]);

        $this->attend($this->maria, ['A'])->assertForbidden();
        $this->actingAs($this->maria)->get($this->url())->assertInertia(fn (Assert $p) => $p->where('enabled', false));

        // the settings page keeps the choice when other settings are saved without it
        $this->actingAs($this->admin)->get("/app/t/{$this->tenant->slug}/settings")->assertInertia(fn (Assert $p) => $p->where('organization.portal_assembly', false));
    }

    public function test_the_home_page_leads_to_the_meeting_while_it_is_on(): void
    {
        $this->actingAs($this->maria)->get("/app/t/{$this->tenant->slug}/portal")->assertInertia(fn (Assert $p) => $p->where('assembly.live', false)->where('assembly.href', url($this->url())));

        $this->start();
        $this->actingAs($this->maria)->get("/app/t/{$this->tenant->slug}/portal")->assertInertia(fn (Assert $p) => $p->where('assembly.live', true)->where('assembly.href', url($this->url())));
        $this->actingAs($this->petar)->get("/app/t/{$this->tenant->slug}/portal")->assertInertia(fn (Assert $p) => $p->where('assembly.live', true)->where('assembly.href', null));
        $this->assertSame(AssemblyStatus::Held, $this->assembly->fresh()->status);
    }
}
