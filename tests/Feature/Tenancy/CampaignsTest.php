<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Assemblies\AssemblyService;
use App\Entitlements\Entitlement;
use App\Enums\CampaignStatus;
use App\Enums\ChargeStatus;
use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\Campaign;
use App\Models\Charge;
use App\Models\Entrance;
use App\Models\Fund;
use App\Models\Tenant;
use App\Models\TenantEntitlementOverride;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

class CampaignsTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private Building $building;

    /** @var list<Unit> */
    private array $units = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->inTenant($this->tenant, function () {
            $this->building = Building::factory()->create();
            foreach (['1' => '40', '2' => '35', '3' => '25'] as $number => $parts) {
                $this->units[] = Unit::factory()->create(['building_id' => $this->building->id, 'number' => (string) $number, 'ideal_parts' => $parts, 'area' => 50]);
            }
        });
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    private function fundId(string $kind = 'repair'): string
    {
        return $this->inTenant($this->tenant, fn () => Fund::where('building_id', $this->building->id)->where('kind', $kind)->value('id'));
    }

    private function payload(array $overrides = []): array
    {
        return [
            'building_id' => $this->building->id,
            'fund_id' => $this->fundId(),
            'name' => 'Ремонт на покрива',
            'calc_method' => 'split_by_ideal_parts',
            'amount' => '1000.01',
            'due_date' => '2026-12-31',
            ...$overrides,
        ];
    }

    private function campaign(array $overrides = []): Campaign
    {
        $this->actingAs($this->admin)->post($this->url('/campaigns'), $this->payload($overrides))->assertSessionHasNoErrors()->assertRedirect();

        return $this->inTenant($this->tenant, fn () => Campaign::latest('created_at')->latest('id')->firstOrFail());
    }

    private function launch(Campaign $campaign)
    {
        return $this->actingAs($this->admin)->post($this->url("/campaigns/{$campaign->id}/launch"));
    }

    public function test_a_draft_previews_and_launch_creates_charges_that_sum_exactly_to_the_target(): void
    {
        $campaign = $this->campaign();
        $this->assertSame(CampaignStatus::Draft, $campaign->status);
        $this->assertSame(100001, $campaign->target_minor);

        $this->actingAs($this->admin)->get($this->url("/campaigns/{$campaign->id}"))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('campaign.status', 'draft')->where('progress', null)->has('rows', 3));
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Charge::count()), 'a preview writes nothing');

        $this->launch($campaign)->assertRedirect()->assertSessionHasNoErrors();

        $charges = $this->inTenant($this->tenant, fn () => Charge::where('campaign_id', $campaign->id)->get());
        $this->assertCount(3, $charges);
        $this->assertSame(100001, $charges->sum('amount_minor'));
        $this->assertSame([40000 + 1, 35000, 25000], $charges->sortByDesc('amount_minor')->pluck('amount_minor')->all(), 'the rounding cent goes to the largest unit');
        $this->assertTrue($charges->every(fn (Charge $c) => $c->due_date->toDateString() === '2026-12-31' && $c->status === ChargeStatus::Open && $c->fee_schedule_id === null));
        $this->assertSame(CampaignStatus::Active, $campaign->fresh()->status);
    }

    public function test_launching_twice_does_not_duplicate_charges(): void
    {
        $campaign = $this->campaign();
        $this->launch($campaign)->assertSessionHasNoErrors();
        $this->launch($campaign)->assertSessionHasErrors('campaign');

        $this->assertSame(3, $this->inTenant($this->tenant, fn () => Charge::where('campaign_id', $campaign->id)->count()));
    }

    public function test_payments_go_to_the_campaign_fund_and_progress_follows(): void
    {
        $campaign = $this->campaign(['amount' => '100.00']);
        $this->launch($campaign);
        $unit = $this->units[0]; // 40 %

        $this->actingAs($this->admin)->post($this->url('/payments'), [
            'unit_id' => $unit->id, 'amount' => '40.00', 'method' => 'bank_transfer', 'received_on' => '2026-11-20',
        ])->assertSessionHasNoErrors();

        $this->assertSame(4000, $this->inTenant($this->tenant, fn () => Fund::find($this->fundId('repair'))->balanceMinor()));
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Fund::find($this->fundId('maintenance'))->balanceMinor()));

        $this->actingAs($this->admin)->get($this->url("/campaigns/{$campaign->id}"))->assertOk()
            ->assertInertia(fn (Assert $p) => $p
                ->where('progress.charged', '100.00')->where('progress.collected', '40.00')->where('progress.outstanding', '60.00')
                ->where('progress.paid_units', 1)->where('progress.units', 3)->where('progress.percent', 40));
        $this->actingAs($this->admin)->get($this->url('/campaigns'))->assertInertia(fn (Assert $p) => $p->where('campaigns.0.progress.percent', 40));
    }

    public function test_an_advance_on_the_unit_pays_the_new_campaign_charge(): void
    {
        $this->actingAs($this->admin)->post($this->url('/payments'), [
            'unit_id' => $this->units[0]->id, 'amount' => '25.00', 'method' => 'cash', 'received_on' => '2026-11-01',
        ])->assertSessionHasNoErrors(); // nothing to pay yet → advance

        $campaign = $this->campaign(['amount' => '100.00']);
        $this->launch($campaign);

        $charge = $this->inTenant($this->tenant, fn () => Charge::where('campaign_id', $campaign->id)->where('unit_id', $this->units[0]->id)->firstOrFail());
        $this->assertSame(2500, $charge->paid_minor);
        $this->assertSame(ChargeStatus::Partial, $charge->status);
    }

    public function test_only_drafts_can_be_edited_or_deleted(): void
    {
        $campaign = $this->campaign();
        $this->actingAs($this->admin)->put($this->url("/campaigns/{$campaign->id}"), $this->payload(['name' => 'Нов покрив']))->assertRedirect();
        $this->assertSame('Нов покрив', $campaign->fresh()->name);

        $this->launch($campaign);
        $this->actingAs($this->admin)->put($this->url("/campaigns/{$campaign->id}"), $this->payload(['name' => 'X']))->assertForbidden();
        $this->actingAs($this->admin)->get($this->url("/campaigns/{$campaign->id}/edit"))->assertForbidden();
        $this->actingAs($this->admin)->delete($this->url("/campaigns/{$campaign->id}"))->assertForbidden();

        $draft = $this->campaign(['name' => 'Чернова']);
        $this->actingAs($this->admin)->delete($this->url("/campaigns/{$draft->id}"))->assertRedirect($this->url('/campaigns'));
        $this->assertModelMissing($draft);
    }

    public function test_cancel_voids_unpaid_charges_but_is_refused_after_a_payment(): void
    {
        $campaign = $this->campaign(['amount' => '100.00']);
        $this->launch($campaign);
        $this->actingAs($this->admin)->post($this->url('/payments'), [
            'unit_id' => $this->units[1]->id, 'amount' => '10.00', 'method' => 'cash', 'received_on' => '2026-11-20',
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->post($this->url("/campaigns/{$campaign->id}/cancel"), ['reason' => 'Отказано'])->assertSessionHasErrors('campaign');
        $this->assertSame(CampaignStatus::Active, $campaign->fresh()->status);

        $second = $this->campaign(['name' => 'Асансьор']);
        $this->launch($second);
        $this->actingAs($this->admin)->post($this->url("/campaigns/{$second->id}/cancel"), ['reason' => 'Събранието отмени решението'])->assertSessionHasNoErrors();

        $this->assertSame(CampaignStatus::Cancelled, $second->fresh()->status);
        $this->assertTrue($this->inTenant($this->tenant, fn () => Charge::where('campaign_id', $second->id)->get()->every(fn (Charge $c) => $c->status === ChargeStatus::Void)));
    }

    public function test_close_keeps_unpaid_charges_collectible(): void
    {
        $campaign = $this->campaign();
        $this->close($campaign)->assertSessionHasErrors('campaign'); // a draft cannot be closed
        $this->launch($campaign);
        $this->close($campaign)->assertSessionHasNoErrors();

        $this->assertSame(CampaignStatus::Closed, $campaign->fresh()->status);
        $this->assertSame(3, $this->inTenant($this->tenant, fn () => Charge::where('campaign_id', $campaign->id)->where('status', ChargeStatus::Open)->count()));
    }

    private function close(Campaign $campaign)
    {
        return $this->actingAs($this->admin)->post($this->url("/campaigns/{$campaign->id}/close"));
    }

    /** @return array{0: Entrance, 1: Entrance} entrance А holds units 1 and 2, entrance Б unit 3 */
    private function entrances(): array
    {
        return $this->inTenant($this->tenant, function () {
            $a = Entrance::factory()->create(['building_id' => $this->building->id, 'name' => 'А']);
            $b = Entrance::factory()->create(['building_id' => $this->building->id, 'name' => 'Б']);
            $this->units[0]->update(['entrance_id' => $a->id]);
            $this->units[1]->update(['entrance_id' => $a->id]);
            $this->units[2]->update(['entrance_id' => $b->id]);

            return [$a, $b];
        });
    }

    public function test_a_campaign_for_one_entrance_charges_only_its_units_and_still_sums_exactly(): void
    {
        [$a] = $this->entrances();
        $campaign = $this->campaign(['applies_to' => 'entrances', 'target_ids' => [$a->id], 'decision_ref' => 'Протокол на ОС от 12.03, т. 4']);

        $this->actingAs($this->admin)->get($this->url("/campaigns/{$campaign->id}"))->assertInertia(fn (Assert $p) => $p
            ->has('rows', 2)->where('campaign.applies_to', 'entrances')->where('campaign.decision_ref', 'Протокол на ОС от 12.03, т. 4'));

        $this->launch($campaign)->assertSessionHasNoErrors();
        $charges = $this->inTenant($this->tenant, fn () => Charge::where('campaign_id', $campaign->id)->get());
        $this->assertEqualsCanonicalizing([$this->units[0]->id, $this->units[1]->id], $charges->pluck('unit_id')->all());
        $this->assertSame(100001, $charges->sum('amount_minor'));
        $this->assertSame([53334, 46667], $charges->sortByDesc('amount_minor')->pluck('amount_minor')->all(), 'split by 40:35 of the chosen units only');
    }

    public function test_a_campaign_for_chosen_units_charges_only_those(): void
    {
        $ids = [$this->units[0]->id, $this->units[2]->id];
        $assembly = $this->inTenant($this->tenant, fn () => app(AssemblyService::class)->create(['building_id' => $this->building->id, 'type' => 'extraordinary', 'scheduled_at' => now()->addDays(30), 'location' => 'Вход А'], null));
        $campaign = $this->campaign(['applies_to' => 'units', 'target_ids' => $ids, 'assembly_id' => $assembly->id]);

        $this->launch($campaign)->assertSessionHasNoErrors();
        $charges = $this->inTenant($this->tenant, fn () => Charge::where('campaign_id', $campaign->id)->get());
        $this->assertEqualsCanonicalizing($ids, $charges->pluck('unit_id')->all());
        $this->assertSame(100001, $charges->sum('amount_minor'));
    }

    public function test_a_partial_campaign_needs_targets_a_decision_and_targets_of_its_own_building(): void
    {
        [$a] = $this->entrances();
        $otherBuilding = $this->inTenant($this->tenant, fn () => Building::factory()->create());
        $foreignEntrance = $this->inTenant($this->tenant, fn () => Entrance::factory()->create(['building_id' => $otherBuilding->id]));
        $foreignUnit = $this->inTenant($this->tenant, fn () => Unit::factory()->create(['building_id' => $otherBuilding->id]));
        $post = fn (array $o) => $this->actingAs($this->admin)->post($this->url('/campaigns'), $this->payload($o));

        $post(['applies_to' => 'entrances', 'target_ids' => [$a->id]])->assertSessionHasErrors('decision_ref');
        $post(['applies_to' => 'entrances', 'target_ids' => [], 'decision_ref' => 'ОС'])->assertSessionHasErrors('target_ids');
        $post(['applies_to' => 'entrances', 'target_ids' => [$foreignEntrance->id], 'decision_ref' => 'ОС'])->assertSessionHasErrors('target_ids');
        $post(['applies_to' => 'units', 'target_ids' => [$foreignUnit->id], 'decision_ref' => 'ОС'])->assertSessionHasErrors('target_ids');
        $post(['applies_to' => 'unit_types', 'target_ids' => [$a->id], 'decision_ref' => 'ОС'])->assertSessionHasErrors('applies_to');
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Campaign::count()));

        // whole building: targets are dropped, no decision needed
        $whole = $this->campaign(['applies_to' => 'all_units', 'target_ids' => [$a->id]]);
        $this->assertNull($whole->target_ids);
        $this->assertFalse($whole->isPartial());
    }

    public function test_a_partial_draft_can_be_edited_back_to_the_whole_building(): void
    {
        [$a] = $this->entrances();
        $campaign = $this->campaign(['applies_to' => 'entrances', 'target_ids' => [$a->id], 'decision_ref' => 'ОС']);

        $this->actingAs($this->admin)->put($this->url("/campaigns/{$campaign->id}"), $this->payload(['applies_to' => 'all_units', 'decision_ref' => '']))->assertSessionHasNoErrors();
        $campaign->refresh();
        $this->assertNull($campaign->target_ids);
        $this->assertNull($campaign->decision_ref);
        $this->launch($campaign)->assertSessionHasNoErrors();
        $this->assertSame(3, $this->inTenant($this->tenant, fn () => Charge::where('campaign_id', $campaign->id)->count()));
    }

    public function test_validation(): void
    {
        $other = $this->inTenant($this->tenant, fn () => Building::factory()->create());
        $otherFund = $this->inTenant($this->tenant, fn () => Fund::where('building_id', $other->id)->value('id'));

        $post = fn (array $o) => $this->actingAs($this->admin)->post($this->url('/campaigns'), $this->payload($o));

        $post(['calc_method' => 'fixed_per_unit'])->assertSessionHasErrors('calc_method'); // a rate, not a total
        $post(['amount' => '0'])->assertSessionHasErrors('amount');
        $post(['amount' => 'abc'])->assertSessionHasErrors('amount');
        $post(['fund_id' => $otherFund])->assertSessionHasErrors('fund_id');
        $post(['due_date' => ''])->assertSessionHasErrors('due_date');
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Campaign::count()));
    }

    public function test_splitting_by_residents_with_nobody_living_there_cannot_be_launched(): void
    {
        $campaign = $this->campaign(['calc_method' => 'split_by_residents']);

        $this->launch($campaign)->assertSessionHasErrors('campaign');
        $this->assertSame(CampaignStatus::Draft, $campaign->fresh()->status);
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Charge::count()));
    }

    public function test_permissions(): void
    {
        $campaign = $this->campaign();
        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);
        $board = $this->addMember($this->tenant, SystemRole::Board);

        $this->actingAs($board)->get($this->url('/campaigns'))->assertOk();       // may look (charges.view)
        $this->actingAs($board)->post($this->url('/campaigns'), $this->payload())->assertForbidden();
        $this->actingAs($board)->post($this->url("/campaigns/{$campaign->id}/launch"))->assertForbidden();
        $this->assertSame(CampaignStatus::Draft, $campaign->fresh()->status);
        $this->assertContains($this->actingAs($cashier)->get($this->url('/campaigns'))->status(), [200, 403]);
    }

    public function test_other_tenants_cannot_see_or_run_a_campaign(): void
    {
        $campaign = $this->campaign();
        $this->launch($campaign);
        $other = $this->createTenant($otherAdmin = User::factory()->create());
        $base = "/app/t/{$other->slug}/campaigns/{$campaign->id}";

        $this->actingAs($otherAdmin)->get($base)->assertNotFound();
        $this->actingAs($otherAdmin)->get("{$base}/edit")->assertNotFound();
        $this->actingAs($otherAdmin)->post("{$base}/launch")->assertNotFound();
        $this->actingAs($otherAdmin)->post("{$base}/close")->assertNotFound();
        $this->actingAs($otherAdmin)->post("{$base}/cancel", ['reason' => 'x'])->assertNotFound();
        $this->actingAs($otherAdmin)->get("/app/t/{$other->slug}/campaigns")->assertOk()->assertInertia(fn (Assert $p) => $p->has('campaigns', 0));

        // nor can another tenant's building/fund be used for a campaign
        $this->actingAs($otherAdmin)->post("/app/t/{$other->slug}/campaigns", $this->payload())->assertSessionHasErrors(['building_id', 'fund_id']);
    }

    public function test_the_campaigns_feature_can_be_switched_off(): void
    {
        $campaign = $this->campaign();
        TenantEntitlementOverride::create(['tenant_id' => $this->tenant->id, 'key' => Entitlement::CAMPAIGNS, 'value' => false]);

        $this->actingAs($this->admin)->get($this->url('/campaigns'))->assertRedirect($this->url())->assertSessionHas('error');
        $this->launch($campaign)->assertRedirect($this->url());
        $this->assertSame(CampaignStatus::Draft, $campaign->fresh()->status);
    }
}
