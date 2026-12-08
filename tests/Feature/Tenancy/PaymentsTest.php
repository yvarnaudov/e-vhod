<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Fees\ChargeGenerator;
use App\Domain\Payments\PaymentService;
use App\Enums\ChargeStatus;
use App\Enums\PaymentMethod;
use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\Charge;
use App\Models\FeeSchedule;
use App\Models\Fund;
use App\Models\FundTransaction;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Person;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\UnitType;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

class PaymentsTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private Building $building;

    private Unit $unit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->inTenant($this->tenant, function () {
            $this->building = Building::factory()->create();
            $this->unit = Unit::factory()->create(['building_id' => $this->building->id, 'number' => '1', 'ideal_parts' => 100]);
        });
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    private function charge(string $period, int $minor, ?Unit $unit = null, ?string $fundKind = null): Charge
    {
        return $this->inTenant($this->tenant, function () use ($period, $minor, $unit, $fundKind) {
            $schedule = null;
            if ($fundKind) {
                $schedule = FeeSchedule::create([
                    'building_id' => $this->building->id, 'fund_id' => Fund::where('building_id', $this->building->id)->where('kind', $fundKind)->value('id'),
                    'name' => "Fee $fundKind $period", 'kind' => 'maintenance', 'calc_method' => 'fixed_per_unit', 'amount_minor' => $minor,
                    'frequency' => 'monthly', 'starts_on' => '2020-01-01', 'due_day' => 10, 'applies_to' => 'all_units', 'active' => false,
                ]);
            }

            return Charge::create([
                'building_id' => $this->building->id, 'unit_id' => ($unit ?? $this->unit)->id, 'fee_schedule_id' => $schedule?->id,
                'period' => $period, 'description' => "Такса $period", 'amount_minor' => $minor, 'currency' => 'EUR',
                'due_date' => "$period-10", 'status' => ChargeStatus::Open, 'generated_at' => now(),
            ]);
        });
    }

    private function pay(string $amount, array $extra = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->admin)->post($this->url('/payments'), [
            'unit_id' => $this->unit->id, 'amount' => $amount, 'method' => 'bank_transfer', 'received_on' => '2026-03-15', ...$extra,
        ]);
    }

    private function payment(): Payment
    {
        return $this->inTenant($this->tenant, fn () => Payment::latest('created_at')->latest('receipt_number')->firstOrFail());
    }

    public function test_payment_is_allocated_to_the_oldest_charges_first(): void
    {
        // Spec acceptance: 30.00 on charges of 20.00 (Jan) and 20.00 (Feb) pays Jan, part-pays Feb, balance 10.00.
        $jan = $this->charge('2026-01', 2000);
        $feb = $this->charge('2026-02', 2000);

        $this->pay('30.00')->assertRedirect();

        $this->assertSame(ChargeStatus::Paid, $jan->fresh()->status);
        $this->assertSame(2000, $jan->fresh()->paid_minor);
        $this->assertSame(ChargeStatus::Partial, $feb->fresh()->status);
        $this->assertSame(1000, $feb->fresh()->paid_minor);
        $this->assertSame(0, $this->payment()->unallocated_minor);

        $this->actingAs($this->admin)->get($this->url("/units/{$this->unit->id}"))
            ->assertInertia(fn (Assert $p) => $p->where('statement.due', '10.00')->where('statement.outstanding', '10.00')->where('statement.credit', '0.00'));
    }

    public function test_overpayment_becomes_advance_and_is_applied_to_the_next_generated_charges(): void
    {
        $this->charge('2026-01', 2000);

        $this->pay('50.00')->assertRedirect();
        $payment = $this->payment();
        $this->assertSame(3000, $payment->unallocated_minor);

        $this->actingAs($this->admin)->get($this->url("/units/{$this->unit->id}"))
            ->assertInertia(fn (Assert $p) => $p->where('statement.credit', '30.00')->where('statement.due', '0.00'));

        // A schedule starting later generates a charge of 20.00 -> paid from the advance automatically.
        $schedule = $this->inTenant($this->tenant, fn () => FeeSchedule::create([
            'building_id' => $this->building->id, 'fund_id' => Fund::where('building_id', $this->building->id)->where('kind', 'maintenance')->value('id'),
            'name' => 'Поддръжка', 'kind' => 'maintenance', 'calc_method' => 'fixed_per_unit', 'amount_minor' => 2000,
            'frequency' => 'monthly', 'starts_on' => '2026-02-01', 'due_day' => 10, 'applies_to' => 'all_units', 'active' => true,
        ]));
        $this->inTenant($this->tenant, fn () => app(ChargeGenerator::class)->generate($schedule, '2026-02'));
        $this->inTenant($this->tenant, fn () => app(ChargeGenerator::class)->generate($schedule, '2026-03'));

        $charges = $this->inTenant($this->tenant, fn () => Charge::where('fee_schedule_id', $schedule->id)->orderBy('period')->get());
        $this->assertSame(ChargeStatus::Paid, $charges[0]->status);     // Feb: 20.00 from the advance
        $this->assertSame(ChargeStatus::Partial, $charges[1]->status);  // Mar: remaining 10.00 of the advance
        $this->assertSame(1000, $charges[1]->paid_minor);
        $this->assertSame(0, $payment->fresh()->unallocated_minor);
    }

    public function test_manual_allocation_overrides_the_automatic_one(): void
    {
        $jan = $this->charge('2026-01', 2000);
        $feb = $this->charge('2026-02', 2000);

        $this->pay('20.00', ['allocations' => [['charge_id' => $feb->id, 'amount' => '20.00']]])->assertRedirect();

        $this->assertSame(ChargeStatus::Open, $jan->fresh()->status);
        $this->assertSame(ChargeStatus::Paid, $feb->fresh()->status);
    }

    public function test_invalid_manual_allocations_are_rejected_and_nothing_is_saved(): void
    {
        $jan = $this->charge('2026-01', 2000);
        $other = $this->inTenant($this->tenant, fn () => Unit::factory()->create(['building_id' => $this->building->id, 'number' => '2']));
        $foreign = $this->charge('2026-01', 2000, $other);

        $this->pay('20.00', ['allocations' => [['charge_id' => $jan->id, 'amount' => '25.00']]])->assertSessionHasErrors('allocations');   // more than outstanding
        $this->pay('10.00', ['allocations' => [['charge_id' => $jan->id, 'amount' => '15.00']]])->assertSessionHasErrors('allocations');   // more than the payment
        $this->pay('10.00', ['allocations' => [['charge_id' => $foreign->id, 'amount' => '10.00']]])->assertSessionHasErrors('allocations'); // another unit's charge
        $this->pay('10.00', ['allocations' => [['charge_id' => $jan->id, 'amount' => '5'], ['charge_id' => $jan->id, 'amount' => '5']]])->assertSessionHasErrors('allocations');

        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Payment::count()));
        $this->assertSame(0, $jan->fresh()->paid_minor);
    }

    public function test_receipt_numbers_are_sequential_per_tenant_and_year(): void
    {
        $this->pay('1.00');
        $this->pay('1.00');
        $this->pay('1.00', ['received_on' => '2025-12-31']);

        $numbers = $this->inTenant($this->tenant, fn () => Payment::orderBy('receipt_number')->pluck('receipt_number')->all());
        $this->assertSame(['2025-000001', '2026-000001', '2026-000002'], $numbers);

        // Another tenant starts its own sequence.
        $other = $this->createTenant($otherAdmin = User::factory()->create());
        $otherUnit = $this->inTenant($other, function () {
            $b = Building::factory()->create();

            return Unit::factory()->create(['building_id' => $b->id, 'unit_type_id' => UnitType::first()->id]);
        });
        $this->actingAs($otherAdmin)->post("/app/t/{$other->slug}/payments", ['unit_id' => $otherUnit->id, 'amount' => '5', 'method' => 'cash', 'received_on' => '2026-03-01'])->assertRedirect();
        $this->assertSame('2026-000001', $this->inTenant($other, fn () => Payment::value('receipt_number')));
    }

    public function test_money_lands_in_the_fund_of_the_charge_and_voiding_reverses_it(): void
    {
        $this->charge('2026-01', 2000, fundKind: 'maintenance');
        $this->charge('2026-02', 1500, fundKind: 'repair');
        $repair = $this->inTenant($this->tenant, fn () => Fund::where('building_id', $this->building->id)->where('kind', 'repair')->first());
        $maintenance = $this->inTenant($this->tenant, fn () => Fund::where('building_id', $this->building->id)->where('kind', 'maintenance')->first());

        $this->pay('35.00')->assertRedirect();

        $balance = fn (Fund $f) => $this->inTenant($this->tenant, fn () => (int) FundTransaction::where('fund_id', $f->id)
            ->selectRaw("coalesce(sum(case when direction = 'in' then amount_minor else -amount_minor end), 0) as b")->value('b'));

        $this->assertSame(2000, $balance($maintenance));
        $this->assertSame(1500, $balance($repair));

        $payment = $this->payment();
        config(['buildings.require_active' => true]);
        $this->actingAs($this->admin)->get($this->url())
            ->assertInertia(fn (Assert $p) => $p->where('structure.funds.0.balance', fn ($v) => in_array($v, ['20.00', '15.00'], true)));

        $this->actingAs($this->admin)->post($this->url("/payments/{$payment->id}/void"), ['reason' => 'Сгрешена сума'])->assertSessionHas('success');

        $this->assertSame(0, $balance($maintenance));
        $this->assertSame(0, $balance($repair));
        $this->assertSame(4, $this->inTenant($this->tenant, fn () => FundTransaction::count())); // history is kept, never deleted
    }

    public function test_voiding_reopens_charges_and_clears_the_advance(): void
    {
        $jan = $this->charge('2026-01', 2000);
        $this->pay('50.00');
        $payment = $this->payment();
        $this->assertSame(ChargeStatus::Paid, $jan->fresh()->status);

        $this->actingAs($this->admin)->post($this->url("/payments/{$payment->id}/void"), ['reason' => 'Върнато'])->assertSessionHas('success');

        $this->assertSame(ChargeStatus::Open, $jan->fresh()->status);
        $this->assertSame(0, $jan->fresh()->paid_minor);
        $this->assertTrue($payment->fresh()->isVoid());
        $this->assertSame(0, $payment->fresh()->unallocated_minor);

        $this->actingAs($this->admin)->post($this->url("/payments/{$payment->id}/void"), ['reason' => 'Пак'])->assertSessionHas('error');
    }

    public function test_voiding_one_of_two_payments_keeps_the_other_applied(): void
    {
        $jan = $this->charge('2026-01', 3000);
        $this->pay('10.00');
        $first = $this->payment();
        $this->pay('15.00', ['received_on' => '2026-03-16']);

        $this->assertSame(2500, $jan->fresh()->paid_minor);
        $this->actingAs($this->admin)->post($this->url("/payments/{$first->id}/void"), ['reason' => 'x']);

        $this->assertSame(1500, $jan->fresh()->paid_minor);
        $this->assertSame(ChargeStatus::Partial, $jan->fresh()->status);
    }

    public function test_the_ledger_is_append_only(): void
    {
        $this->charge('2026-01', 2000, fundKind: 'maintenance');
        $this->pay('20.00');
        $entry = $this->inTenant($this->tenant, fn () => FundTransaction::firstOrFail());

        $this->expectException(\LogicException::class);
        $entry->update(['amount_minor' => 1]);
    }

    public function test_validation(): void
    {
        $this->pay('0')->assertSessionHasErrors('amount');
        $this->pay('abc')->assertSessionHasErrors('amount');
        $this->pay('10', ['method' => 'bitcoin'])->assertSessionHasErrors('method');
        $this->pay('10', ['received_on' => now()->addDay()->toDateString()])->assertSessionHasErrors('received_on');

        $other = $this->createTenant();
        $foreignPerson = $this->inTenant($other, fn () => Person::factory()->create());
        $this->pay('10', ['payer_person_id' => $foreignPerson->id])->assertSessionHasErrors('payer_person_id');
        $foreignUnit = $this->inTenant($other, fn () => Unit::factory()->create(['building_id' => Building::factory()->create()->id, 'unit_type_id' => UnitType::first()->id]));
        $this->pay('10', ['unit_id' => $foreignUnit->id])->assertSessionHasErrors('unit_id');

        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Payment::count()));
    }

    public function test_permissions_and_tenant_isolation(): void
    {
        $this->charge('2026-01', 2000);
        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);
        $board = $this->addMember($this->tenant, SystemRole::Board);

        $this->pay('5', as: $board)->assertForbidden();           // board can view, not record
        $this->pay('5', as: $cashier)->assertRedirect(); // cashier records
        $payment = $this->payment();

        $this->actingAs($board)->get($this->url('/payments'))->assertOk();
        $this->actingAs($cashier)->post($this->url("/payments/{$payment->id}/void"), ['reason' => 'x'])->assertForbidden(); // only admin voids
        $this->assertFalse($payment->fresh()->isVoid());

        $other = $this->createTenant($otherAdmin = User::factory()->create());
        $this->actingAs($otherAdmin)->get("/app/t/{$other->slug}/payments/{$payment->id}")->assertNotFound();
        $this->actingAs($otherAdmin)->get("/app/t/{$other->slug}/payments/{$payment->id}/receipt")->assertNotFound();
        $this->actingAs($otherAdmin)->post("/app/t/{$other->slug}/payments/{$payment->id}/void", ['reason' => 'x'])->assertNotFound();
    }

    public function test_allocation_preview_endpoint(): void
    {
        $this->charge('2026-01', 2000);
        $this->charge('2026-02', 2000);

        $this->actingAs($this->admin)->getJson($this->url("/payments/allocation-preview?unit={$this->unit->id}&amount=30"))
            ->assertOk()
            ->assertJsonPath('charges.0.suggested', '20.00')
            ->assertJsonPath('charges.1.suggested', '10.00')
            ->assertJsonPath('charges.0.overdue', true)
            ->assertJsonPath('remainder', '0.00')
            ->assertJsonPath('credit', '0.00');

        $this->actingAs($this->admin)->getJson($this->url("/payments/allocation-preview?unit={$this->unit->id}&amount=100"))->assertJsonPath('remainder', '60.00');
    }

    public function test_money_invariants_hold_after_random_payments_voids_and_new_charges(): void
    {
        mt_srand(11);
        $service = app(PaymentService::class);
        $units = $this->inTenant($this->tenant, fn () => collect([$this->unit])->merge(
            Unit::factory()->count(2)->create(['building_id' => $this->building->id])
        ));
        foreach ($units as $u) {
            foreach (range(1, 4) as $m) {
                $this->charge("2026-0$m", mt_rand(500, 5000), $u, mt_rand(0, 1) ? 'maintenance' : 'repair');
            }
        }

        $this->inTenant($this->tenant, function () use ($service, $units) {
            for ($i = 0; $i < 40; $i++) {
                $unit = $units->random();
                $service->record($unit, mt_rand(100, 9000), PaymentMethod::Cash, CarbonImmutable::parse('2026-03-01'));

                if ($i % 5 === 4) {
                    $service->void(Payment::whereNull('voided_at')->inRandomOrder()->first(), 'test');
                }
                if ($i % 9 === 8) { // a new charge appears -> advances are applied to it
                    $charge = $this->charge('2026-05', mt_rand(500, 3000), $unit);
                    $service->applyCredit($unit);
                }
            }

            $ledger = (int) FundTransaction::selectRaw("coalesce(sum(case when direction = 'in' then amount_minor else -amount_minor end), 0) as b")->value('b');
            $chargesPaid = (int) Charge::where('status', '!=', ChargeStatus::Void)->sum('paid_minor');
            $active = Payment::whereNull('voided_at');
            $allocated = (int) PaymentAllocation::whereHas('payment', fn ($q) => $q->whereNull('voided_at'))->sum('amount_minor');

            $this->assertSame($chargesPaid, $ledger, 'fund ledger must equal what charges say is paid');
            $this->assertSame($chargesPaid, $allocated, 'allocations of active payments must equal charges paid');
            $this->assertSame((int) $active->sum('amount_minor'), $allocated + (int) $active->sum('unallocated_minor'), 'every received cent is allocated or advance');

            foreach (Charge::all() as $c) {
                $this->assertLessThanOrEqual($c->amount_minor, $c->paid_minor, 'a charge is never overpaid');
                $this->assertSame(
                    (int) PaymentAllocation::where('charge_id', $c->id)->whereHas('payment', fn ($q) => $q->whereNull('voided_at'))->sum('amount_minor'),
                    $c->paid_minor,
                );
            }
        });
    }

    public function test_dashboard_shows_money_stats_only_to_those_who_may_see_them(): void
    {
        $this->charge('2020-01', 2000);                       // long overdue
        $this->charge('2099-01', 1000);                       // not due yet
        $this->pay('5.00', ['received_on' => now()->toDateString()])->assertRedirect();

        $this->actingAs($this->admin)->get($this->url())->assertInertia(fn (Assert $p) => $p
            ->where('stats.outstanding', '25.00')->where('stats.overdue', '15.00')->where('stats.debtors', 1)->where('stats.collected_month', '5.00'));

        $owner = $this->addMember($this->tenant, SystemRole::Owner);
        $this->actingAs($owner)->get($this->url())->assertInertia(fn (Assert $p) => $p->missing('stats.outstanding')->missing('stats.collected_month')->missing('stats.buildings'));
    }

    public function test_receipt_page_and_payment_list(): void
    {
        $this->charge('2026-01', 2000);
        $this->pay('20.00', ['reference' => 'Ап. 1 такса януари']);
        $payment = $this->payment();

        $this->actingAs($this->admin)->get($this->url("/payments/{$payment->id}/receipt"))
            ->assertOk()->assertSee('Разписка')->assertSee($payment->receipt_number)->assertSee('Ап. 1 такса януари')->assertSee('20,00');

        $this->pay('7.00');
        $second = $this->payment();
        $this->actingAs($this->admin)->post($this->url("/payments/{$second->id}/void"), ['reason' => 'x']);

        $this->actingAs($this->admin)->get($this->url('/payments'))
            ->assertInertia(fn (Assert $p) => $p->has('payments.data', 2)->where('total', '20.00')); // voided payments are not in the total
        $this->actingAs($this->admin)->get($this->url('/payments?status=void'))->assertInertia(fn (Assert $p) => $p->has('payments.data', 1));
        $this->actingAs($this->admin)->get($this->url('/payments?q=Ап.%201'))->assertInertia(fn (Assert $p) => $p->has('payments.data', 1));
    }
}
