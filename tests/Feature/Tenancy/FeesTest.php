<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Fees\ChargeGenerator;
use App\Enums\ChargeStatus;
use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\Charge;
use App\Models\FeeSchedule;
use App\Models\Fund;
use App\Models\Occupancy;
use App\Models\Person;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\UnitType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

class FeesTest extends TestCase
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
                $this->units[] = Unit::factory()->create([
                    'building_id' => $this->building->id, 'number' => (string) $number, 'ideal_parts' => $parts, 'area' => 50,
                ]);
            }
        });
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    private function fundId(string $kind = 'maintenance', ?Building $building = null): string
    {
        return $this->inTenant($this->tenant, fn () => Fund::where('building_id', ($building ?? $this->building)->id)->where('kind', $kind)->value('id'));
    }

    private function payload(array $overrides = []): array
    {
        return [
            'building_id' => $this->building->id,
            'fund_id' => $this->fundId(),
            'name' => 'Поддръжка',
            'kind' => 'maintenance',
            'calc_method' => 'split_by_ideal_parts',
            'decision_ref' => 'ОС от 12.03.2026, т. 3',
            'amount' => '50.00',
            'frequency' => 'monthly',
            'starts_on' => '2026-01-01',
            'due_day' => 10,
            'applies_to' => 'all_units',
            'active' => true,
            ...$overrides,
        ];
    }

    private function schedule(array $overrides = []): FeeSchedule
    {
        $this->actingAs($this->admin)->post($this->url('/fee-schedules'), $this->payload($overrides))->assertSessionHasNoErrors();

        return $this->inTenant($this->tenant, fn () => FeeSchedule::latest('created_at')->latest('id')->firstOrFail());
    }

    private function generate(FeeSchedule $schedule, string $period): array
    {
        return $this->inTenant($this->tenant, fn () => app(ChargeGenerator::class)->generate($schedule->fresh(), $period));
    }

    private function charges(?string $period = null)
    {
        return $this->inTenant($this->tenant, fn () => Charge::when($period, fn ($q) => $q->where('period', $period))->get());
    }

    public function test_every_building_gets_two_funds(): void
    {
        $funds = $this->inTenant($this->tenant, fn () => Fund::where('building_id', $this->building->id)->get());

        $this->assertEqualsCanonicalizing(['maintenance', 'repair'], $funds->pluck('kind')->map->value->all());
        $this->assertSame('EUR', $funds->first()->currency);
    }

    public function test_schedule_crud_with_money_stored_in_minor_units(): void
    {
        $schedule = $this->schedule(['amount' => '12,50']);

        $this->assertSame(1250, $schedule->amount_minor);
        $this->assertTrue(Str::isUuid($schedule->id));

        $this->actingAs($this->admin)->put($this->url("/fee-schedules/{$schedule->id}"), $this->payload(['amount' => '15', 'name' => 'Нова']))->assertSessionHasNoErrors();
        $this->assertSame(1500, $schedule->fresh()->amount_minor);

        $this->actingAs($this->admin)->delete($this->url("/fee-schedules/{$schedule->id}"))->assertRedirect($this->url('/fee-schedules'));
        $this->assertModelMissing($schedule);
    }

    public function test_validation_rules(): void
    {
        $post = fn (array $o) => $this->actingAs($this->admin)->post($this->url('/fee-schedules'), $this->payload($o));

        $post(['amount' => '0'])->assertSessionHasErrors('amount');
        $post(['amount' => '1.234'])->assertSessionHasErrors('amount');
        $post(['amount' => 'abc'])->assertSessionHasErrors('amount');
        $post(['calc_method' => 'magic'])->assertSessionHasErrors('calc_method');
        $post(['due_day' => 32])->assertSessionHasErrors('due_day');
        $post(['ends_on' => '2025-01-01'])->assertSessionHasErrors('ends_on');
        $post(['applies_to' => 'units', 'target_ids' => []])->assertSessionHasErrors('target_ids');
    }

    public function test_fund_must_belong_to_the_building_and_tenant_references_are_enforced(): void
    {
        $otherBuilding = $this->inTenant($this->tenant, fn () => Building::factory()->create());
        $other = $this->createTenant();
        $foreignBuilding = $this->inTenant($other, fn () => Building::factory()->create());
        $foreignFund = $this->inTenant($other, fn () => Fund::where('building_id', $foreignBuilding->id)->first()->id);
        $foreignUnit = $this->inTenant($other, fn () => Unit::factory()->create(['building_id' => $foreignBuilding->id, 'unit_type_id' => UnitType::first()->id]));

        $post = fn (array $o) => $this->actingAs($this->admin)->post($this->url('/fee-schedules'), $this->payload($o));

        $post(['fund_id' => $this->fundId('maintenance', $otherBuilding)])->assertSessionHasErrors('fund_id');
        $post(['building_id' => $foreignBuilding->id])->assertSessionHasErrors('building_id');
        $post(['fund_id' => $foreignFund])->assertSessionHasErrors('fund_id');
        $post(['applies_to' => 'units', 'target_ids' => [$foreignUnit->id]])->assertSessionHasErrors('target_ids');
        $post(['applies_to' => 'unit_types', 'target_ids' => [Str::uuid()->toString()]])->assertSessionHasErrors('target_ids');

        $this->assertSame(0, $this->inTenant($this->tenant, fn () => FeeSchedule::count()));
    }

    public function test_generation_by_ideal_parts_sums_exactly_and_is_idempotent(): void
    {
        $schedule = $this->schedule(['amount' => '50.00']);

        $this->assertSame(['created' => 3, 'skipped' => 0, 'zero' => 0], $this->generate($schedule, '2026-03'));

        $charges = $this->charges('2026-03');
        $this->assertSame(5000, $charges->sum('amount_minor'));
        $this->assertEqualsCanonicalizing([2000, 1750, 1250], $charges->pluck('amount_minor')->all()); // 40% / 35% / 25% of 50.00
        $this->assertSame('2026-03-10', $charges->first()->due_date->toDateString());
        $this->assertSame(ChargeStatus::Open, $charges->first()->status);
        $this->assertSame('EUR', $charges->first()->currency);
        $this->assertSame('Поддръжка 03.2026', $charges->first()->description);

        // Re-running never duplicates or rewrites.
        $this->inTenant($this->tenant, fn () => $schedule->fresh()->update(['amount_minor' => 99999]));
        $this->assertSame(['created' => 0, 'skipped' => 3, 'zero' => 0], $this->generate($schedule, '2026-03'));
        $this->assertSame(5000, $this->charges('2026-03')->sum('amount_minor'));
    }

    public function test_frequency_and_validity_window(): void
    {
        $monthly = $this->schedule(['starts_on' => '2026-02-15', 'ends_on' => '2026-05-31']);
        $quarterly = $this->schedule(['name' => 'Q', 'frequency' => 'quarterly', 'starts_on' => '2026-01-01']);
        $yearly = $this->schedule(['name' => 'Y', 'frequency' => 'yearly', 'starts_on' => '2026-03-01']);
        $oneOff = $this->schedule(['name' => 'O', 'frequency' => 'one_off', 'starts_on' => '2026-04-01']);

        $generator = app(ChargeGenerator::class);
        $due = fn (FeeSchedule $s, string $p) => $generator->isDue($s, $p);

        $this->assertFalse($due($monthly, '2026-01'));   // before start
        $this->assertTrue($due($monthly, '2026-02'));    // start month
        $this->assertTrue($due($monthly, '2026-05'));
        $this->assertFalse($due($monthly, '2026-06'));   // after end

        $this->assertEquals([true, false, false, true, false], array_map(fn ($p) => $due($quarterly, $p), ['2026-01', '2026-02', '2026-03', '2026-04', '2026-05']));
        $this->assertEquals([false, true, false, true], array_map(fn ($p) => $due($yearly, $p), ['2026-02', '2026-03', '2026-04', '2027-03']));
        $this->assertEquals([false, true, false], array_map(fn ($p) => $due($oneOff, $p), ['2026-03', '2026-04', '2026-05']));
    }

    public function test_inactive_schedules_and_out_of_window_periods_create_nothing(): void
    {
        $inactive = $this->schedule(['active' => false]);
        $future = $this->schedule(['name' => 'F', 'starts_on' => '2027-01-01']);

        $this->assertSame(['created' => 0, 'skipped' => 0, 'zero' => 0], $this->generate($inactive, '2026-03'));
        $this->assertSame(['created' => 0, 'skipped' => 0, 'zero' => 0], $this->generate($future, '2026-03'));
        $this->assertCount(0, $this->charges());
    }

    public function test_due_day_is_clamped_to_the_length_of_the_month(): void
    {
        $schedule = $this->schedule(['due_day' => 31]);
        $generator = app(ChargeGenerator::class);

        $this->assertSame('2026-02-28', $generator->dueDate($schedule, '2026-02')->toDateString());
        $this->assertSame('2028-02-29', $generator->dueDate($schedule, '2028-02')->toDateString());
        $this->assertSame('2026-04-30', $generator->dueDate($schedule, '2026-04')->toDateString());
    }

    public function test_per_resident_fee_uses_residents_active_in_the_period_and_an_empty_unit_pays_as_one(): void
    {
        $this->inTenant($this->tenant, function () {
            $a = Person::factory()->create();
            $b = Person::factory()->create();
            Occupancy::create(['unit_id' => $this->units[0]->id, 'person_id' => $a->id, 'kind' => 'owner_resident', 'valid_from' => '2025-01-01']);
            Occupancy::create(['unit_id' => $this->units[0]->id, 'person_id' => $b->id, 'kind' => 'family', 'valid_from' => '2025-01-01', 'valid_to' => '2026-02-28']);
            $this->units[1]->update(['resident_count_override' => 3]);
            // unit 3 has nobody: by ЗУЕС чл. 51 an unoccupied unit pays as one person
        });

        $schedule = $this->schedule(['calc_method' => 'fixed_per_resident', 'amount' => '5.00']);

        $this->assertSame(['created' => 3, 'skipped' => 0, 'zero' => 0], $this->generate($schedule, '2026-03'));
        $byUnit = $this->charges('2026-03')->pluck('amount_minor', 'unit_id');
        $this->assertSame(500, $byUnit[$this->units[0]->id]);   // b moved out at end of February
        $this->assertSame(1500, $byUnit[$this->units[1]->id]);  // manual override of 3 residents
        $this->assertSame(500, $byUnit[$this->units[2]->id]);   // nobody lives there: one person

        // In January both residents counted.
        $this->generate($schedule, '2026-01');
        $this->assertSame(1000, $this->charges('2026-01')->firstWhere('unit_id', $this->units[0]->id)->amount_minor);
    }

    public function test_applies_to_selected_units_or_unit_types(): void
    {
        $garage = $this->inTenant($this->tenant, fn () => UnitType::where('code', 'garage')->first());
        $garageUnit = $this->inTenant($this->tenant, fn () => Unit::factory()->create([
            'building_id' => $this->building->id, 'number' => 'G1', 'unit_type_id' => $garage->id, 'ideal_parts' => 1,
        ]));

        $selected = $this->schedule(['name' => 'Избрани', 'calc_method' => 'fixed_per_unit', 'amount' => '3', 'applies_to' => 'units', 'target_ids' => [$this->units[0]->id, $this->units[2]->id]]);
        $garages = $this->schedule(['name' => 'Гаражи', 'calc_method' => 'fixed_per_unit', 'amount' => '4', 'applies_to' => 'unit_types', 'target_ids' => [$garage->id]]);

        $this->generate($selected, '2026-03');
        $this->generate($garages, '2026-03');

        $this->assertEqualsCanonicalizing([$this->units[0]->id, $this->units[2]->id], $this->charges('2026-03')->where('fee_schedule_id', $selected->id)->pluck('unit_id')->all());
        $this->assertSame([$garageUnit->id], $this->charges('2026-03')->where('fee_schedule_id', $garages->id)->pluck('unit_id')->all());
    }

    public function test_preview_endpoints_show_the_distribution_without_saving(): void
    {
        $this->actingAs($this->admin)->postJson($this->url('/fee-schedules/preview'), [...$this->payload(), 'period' => '2026-03'])
            ->assertOk()
            ->assertJsonPath('total', '50.00')
            ->assertJsonCount(3, 'rows');

        $this->assertSame(0, $this->inTenant($this->tenant, fn () => FeeSchedule::count()));

        $schedule = $this->schedule();
        $this->actingAs($this->admin)->get($this->url("/fee-schedules/{$schedule->id}?period=2026-03"))
            ->assertInertia(fn (Assert $p) => $p->where('is_due', true)->where('total', '50.00')->where('existing', 0)->has('rows', 3));
        $this->actingAs($this->admin)->get($this->url("/fee-schedules/{$schedule->id}?period=2025-01"))
            ->assertInertia(fn (Assert $p) => $p->where('is_due', false)->has('rows', 0));
    }

    public function test_generate_endpoints_and_manual_charges(): void
    {
        $schedule = $this->schedule();

        $this->actingAs($this->admin)->post($this->url("/fee-schedules/{$schedule->id}/generate"), ['period' => '2026-03'])->assertSessionHas('success');
        $this->actingAs($this->admin)->post($this->url("/fee-schedules/{$schedule->id}/generate"), ['period' => '2025-01'])->assertSessionHas('error');
        $this->actingAs($this->admin)->post($this->url('/charges/generate'), ['period' => '2026-04'])->assertRedirect($this->url('/charges?period=2026-04'));
        $this->assertCount(3, $this->charges('2026-04'));
        $this->actingAs($this->admin)->post($this->url('/charges/generate'), ['period' => 'oops'])->assertSessionHasErrors('period');

        $this->actingAs($this->admin)->get($this->url('/charges/create?unit='.$this->units[0]->id))
            ->assertOk()->assertInertia(fn ($p) => $p->component('Tenant/Charges/Create')->where('unit_id', $this->units[0]->id)->has('units'));
        // after saving it lands on the list of the charge's own month, where the new row can be seen
        $this->actingAs($this->admin)->post($this->url('/charges'), [
            'unit_id' => $this->units[0]->id, 'description' => 'Ремонт на врата', 'amount' => '20,00', 'due_date' => '2026-05-20',
        ])->assertSessionHasNoErrors()->assertRedirect($this->url('/charges?period=2026-05'));
        $manual = $this->charges('2026-05')->first();
        $this->assertSame(2000, $manual->amount_minor);
        $this->assertNull($manual->fee_schedule_id);
    }

    public function test_void_charge_rules(): void
    {
        $schedule = $this->schedule();
        $this->generate($schedule, '2026-03');
        [$open, $paid] = [$this->charges()->first(), $this->charges()->last()];
        $this->inTenant($this->tenant, fn () => $paid->update(['paid_minor' => 100, 'status' => ChargeStatus::Partial]));

        $this->actingAs($this->admin)->post($this->url("/charges/{$open->id}/void"), [])->assertSessionHasErrors('reason');
        $this->actingAs($this->admin)->post($this->url("/charges/{$open->id}/void"), ['reason' => 'Грешка'])->assertSessionHas('success');
        $this->assertSame(ChargeStatus::Void, $open->fresh()->status);
        $this->assertSame(0, $open->fresh()->outstandingMinor());

        $this->actingAs($this->admin)->post($this->url("/charges/{$paid->id}/void"), ['reason' => 'x'])->assertSessionHas('error');
        $this->assertSame(ChargeStatus::Partial, $paid->fresh()->status);
    }

    public function test_charge_list_filters_and_totals(): void
    {
        $this->generate($this->schedule(), '2026-03');
        $this->inTenant($this->tenant, fn () => Charge::query()->first()->update(['paid_minor' => 2000, 'status' => ChargeStatus::Paid]));

        $this->actingAs($this->admin)->get($this->url('/charges?period=2026-03'))->assertInertia(fn (Assert $p) => $p
            ->has('charges.data', 3)->where('totals.amount', '50.00')->where('totals.paid', '20.00')->where('totals.outstanding', '30.00'));
        $this->actingAs($this->admin)->get($this->url('/charges?period=2026-03&status=paid'))->assertInertia(fn (Assert $p) => $p->has('charges.data', 1));
        $this->actingAs($this->admin)->get($this->url('/charges?period=2026-04'))->assertInertia(fn (Assert $p) => $p->has('charges.data', 0));
    }

    public function test_unit_statement_shows_balance_and_overdue_amounts(): void
    {
        $schedule = $this->schedule(['amount' => '50.00', 'starts_on' => '2019-01-01']);
        $this->generate($schedule, '2020-01'); // long overdue
        $this->generate($schedule, '2099-01'); // not due yet
        $unit = $this->units[0];
        $this->inTenant($this->tenant, fn () => Charge::where('unit_id', $unit->id)->where('period', '2020-01')->update(['paid_minor' => 500, 'status' => ChargeStatus::Partial]));

        $this->actingAs($this->admin)->get($this->url("/units/{$unit->id}"))->assertInertia(fn (Assert $p) => $p
            ->has('statement.rows', 2)
            ->where('statement.due', '35.00')   // (20.00 - 5.00) + 20.00
            ->where('statement.overdue', '15.00')
            ->where('statement.currency', 'EUR')
            ->where('statement.can_view', true));
    }

    public function test_permissions(): void
    {
        $schedule = $this->schedule();
        $this->generate($schedule, '2026-03');
        $charge = $this->charges()->first();

        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);   // charges.view only
        $manager = $this->addMember($this->tenant, SystemRole::Manager);   // fees.manage + charges.generate
        $board = $this->addMember($this->tenant, SystemRole::Board);       // charges.view

        $this->actingAs($cashier)->get($this->url('/charges'))->assertOk();
        $this->actingAs($cashier)->get($this->url('/fee-schedules'))->assertOk();
        $this->actingAs($cashier)->get($this->url('/fee-schedules/create'))->assertForbidden();
        $this->actingAs($cashier)->post($this->url('/fee-schedules'), $this->payload())->assertForbidden();
        $this->actingAs($cashier)->post($this->url('/charges/generate'), ['period' => '2026-04'])->assertForbidden();
        $this->actingAs($cashier)->get($this->url('/charges/create'))->assertForbidden();
        $this->actingAs($cashier)->post($this->url("/charges/{$charge->id}/void"), ['reason' => 'x'])->assertForbidden();
        $this->actingAs($board)->get($this->url('/charges'))->assertOk();
        $this->actingAs($manager)->get($this->url('/fee-schedules/create'))->assertOk();
        $this->actingAs($manager)->post($this->url('/charges/generate'), ['period' => '2026-04'])->assertSessionHasNoErrors();
    }

    public function test_foreign_schedules_and_charges_return_404(): void
    {
        $other = $this->createTenant($otherAdmin = User::factory()->create());
        $foreignBuilding = $this->inTenant($other, fn () => Building::factory()->create());
        $foreignSchedule = $this->inTenant($other, fn () => FeeSchedule::create([
            'building_id' => $foreignBuilding->id, 'fund_id' => Fund::where('building_id', $foreignBuilding->id)->value('id'),
            'name' => 'X', 'kind' => 'maintenance', 'calc_method' => 'fixed_per_unit', 'amount_minor' => 100,
            'frequency' => 'monthly', 'starts_on' => '2026-01-01', 'due_day' => 5, 'applies_to' => 'all_units',
        ]));

        $this->actingAs($this->admin)->get($this->url("/fee-schedules/{$foreignSchedule->id}"))->assertNotFound();
        $this->actingAs($this->admin)->post($this->url("/fee-schedules/{$foreignSchedule->id}/generate"), ['period' => '2026-03'])->assertNotFound();
        $this->actingAs($this->admin)->delete($this->url("/fee-schedules/{$foreignSchedule->id}"))->assertNotFound();
    }

    public function test_generate_command_runs_for_every_active_tenant_and_skips_suspended_ones(): void
    {
        $this->schedule();

        $other = $this->createTenant($otherAdmin = User::factory()->create());
        $suspended = $this->createTenant();
        $suspended->update(['status' => 'suspended']);
        foreach ([$other, $suspended] as $tenant) {
            $this->inTenant($tenant, function () {
                $building = Building::factory()->create();
                Unit::factory()->create(['building_id' => $building->id, 'number' => '1', 'ideal_parts' => 100, 'unit_type_id' => UnitType::first()->id]);
                FeeSchedule::create([
                    'building_id' => $building->id, 'fund_id' => Fund::where('building_id', $building->id)->value('id'),
                    'name' => 'T', 'kind' => 'maintenance', 'calc_method' => 'fixed_per_unit', 'amount_minor' => 700,
                    'frequency' => 'monthly', 'starts_on' => '2026-01-01', 'due_day' => 5, 'applies_to' => 'all_units',
                ]);
            });
        }

        $this->artisan('charges:generate', ['--period' => '2026-03'])->assertSuccessful();

        $this->assertCount(3, $this->charges('2026-03'));
        $this->assertCount(1, $this->inTenant($other, fn () => Charge::all()));
        $this->assertCount(0, $this->inTenant($suspended, fn () => Charge::all()));

        $this->artisan('charges:generate', ['--period' => '2026-03'])->assertSuccessful(); // idempotent
        $this->assertCount(3, $this->charges('2026-03'));

        $this->artisan('charges:generate', ['--period' => '2026-13'])->assertFailed();
    }
}
