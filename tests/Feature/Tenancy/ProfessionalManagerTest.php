<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Compliance\ManagerRegistration;
use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** ЗУЕС чл. 47б–47в: the register entry and the «Професионална отговорност» insurance of a professional manager. */
class ProfessionalManagerTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create(), 'Домоуправление Витоша');
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    private function manager(array $o = []): Tenant
    {
        $this->tenant->update(['is_professional_manager' => true, 'manager_register_number' => 'ПУ-2025-0042', ...$o]);

        return $this->tenant->refresh();
    }

    private function day(int $offset): string
    {
        return today()->addDays($offset)->toDateString();
    }

    public function test_the_entry_and_the_dates_are_saved_on_the_settings_page(): void
    {
        $this->actingAs($this->admin)->put($this->url('/settings'), [
            'name' => 'Домоуправление Витоша', 'is_professional_manager' => true, 'manager_register_number' => 'ПУ-2025-0042',
            'manager_register_valid_to' => '2030-03-01', 'manager_insurance_valid_to' => '2027-03-01',
        ])->assertRedirect();

        $tenant = $this->tenant->refresh();
        $this->assertTrue($tenant->is_professional_manager);
        $this->assertSame('ПУ-2025-0042', $tenant->manager_register_number);
        $this->assertSame('2030-03-01', $tenant->manager_register_valid_to->toDateString());
        $this->assertSame('2027-03-01', $tenant->manager_insurance_valid_to->toDateString());

        $this->actingAs($this->admin)->get($this->url('/settings'))->assertInertia(fn (Assert $p) => $p
            ->where('organization.is_professional_manager', true)->where('organization.manager_register_valid_to', '2030-03-01'));
    }

    public function test_dates_are_validated_and_can_be_cleared(): void
    {
        $this->actingAs($this->admin)->put($this->url('/settings'), ['name' => 'Х', 'manager_register_valid_to' => 'вчера'])
            ->assertSessionHasErrors('manager_register_valid_to');

        $this->manager(['manager_register_valid_to' => '2030-03-01', 'manager_insurance_valid_to' => '2027-03-01']);
        $this->actingAs($this->admin)->put($this->url('/settings'), ['name' => 'Х', 'is_professional_manager' => false, 'manager_register_valid_to' => '', 'manager_insurance_valid_to' => ''])->assertRedirect();

        $tenant = $this->tenant->refresh();
        $this->assertFalse($tenant->is_professional_manager);
        $this->assertNull($tenant->manager_register_valid_to);
        $this->assertNull($tenant->manager_insurance_valid_to);
    }

    public function test_saving_only_the_contact_details_leaves_the_entry_as_it_was(): void
    {
        $this->manager();

        $this->actingAs($this->admin)->put($this->url('/settings'), ['name' => 'Ново име'])->assertRedirect();

        $this->assertTrue($this->tenant->refresh()->is_professional_manager);
        $this->assertSame('ПУ-2025-0042', $this->tenant->manager_register_number);
    }

    public function test_only_those_who_manage_the_settings_may_change_it(): void
    {
        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);

        $this->actingAs($cashier)->put($this->url('/settings'), ['name' => 'Х', 'is_professional_manager' => true])->assertForbidden();
        $this->assertFalse($this->tenant->refresh()->is_professional_manager);
    }

    public function test_problems_are_missing_expired_and_expiring_dates_in_order_of_urgency(): void
    {
        $this->assertSame([], ManagerRegistration::problems($this->tenant), 'not a professional manager: nothing to watch');

        $this->manager(['manager_register_valid_to' => $this->day(ManagerRegistration::WARN_DAYS), 'manager_insurance_valid_to' => null]);
        $this->assertSame([
            ['kind' => 'insurance', 'state' => 'missing', 'date' => null],
            ['kind' => 'certificate', 'state' => 'expiring', 'date' => $this->day(ManagerRegistration::WARN_DAYS)],
        ], ManagerRegistration::problems($this->tenant));

        $this->manager(['manager_register_valid_to' => $this->day(ManagerRegistration::WARN_DAYS + 1), 'manager_insurance_valid_to' => $this->day(0)]);
        $this->assertSame([['kind' => 'insurance', 'state' => 'expiring', 'date' => $this->day(0)]], ManagerRegistration::problems($this->tenant), 'valid today is still valid; 61 days away is far enough');

        $this->manager(['manager_register_valid_to' => $this->day(-1), 'manager_insurance_valid_to' => $this->day(400)]);
        $this->assertSame([['kind' => 'certificate', 'state' => 'expired', 'date' => $this->day(-1)]], ManagerRegistration::problems($this->tenant));

        $this->manager(['manager_register_valid_to' => $this->day(-1), 'manager_insurance_valid_to' => null]);
        $this->assertSame(['expired', 'missing'], array_column(ManagerRegistration::problems($this->tenant), 'state'), 'an expired entry comes before a missing one');
    }

    public function test_the_time_of_day_does_not_move_the_boundary(): void
    {
        $this->manager(['manager_register_valid_to' => '2026-03-10', 'manager_insurance_valid_to' => '2027-03-10']);

        // 10.03.2026 is exactly 60 days after 09.01 (flagged, even late in the evening) and 61 days after 08.01 (not yet).
        $this->assertSame('expiring', ManagerRegistration::problems($this->tenant, CarbonImmutable::parse('2026-01-09 23:59:59'))[0]['state']);
        $this->assertSame([], ManagerRegistration::problems($this->tenant, CarbonImmutable::parse('2026-01-08 23:59:59')));
    }

    public function test_the_dashboard_warns_only_those_who_can_fix_it(): void
    {
        $this->manager(['manager_register_valid_to' => $this->day(-3), 'manager_insurance_valid_to' => null]);

        $this->actingAs($this->admin)->get($this->url())->assertInertia(fn (Assert $p) => $p
            ->has('stats.manager_register', 2)->where('stats.manager_register.0.state', 'expired')->where('stats.manager_register.1.state', 'missing'));

        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);
        $this->actingAs($cashier)->get($this->url())->assertInertia(fn (Assert $p) => $p->missing('stats.manager_register'));
    }

    public function test_the_dashboard_is_quiet_when_everything_is_in_order_or_it_is_not_a_professional_manager(): void
    {
        $this->actingAs($this->admin)->get($this->url())->assertInertia(fn (Assert $p) => $p->missing('stats.manager_register'));

        $this->manager(['manager_register_valid_to' => $this->day(900), 'manager_insurance_valid_to' => $this->day(200)]);
        $this->actingAs($this->admin)->get($this->url())->assertInertia(fn (Assert $p) => $p->missing('stats.manager_register'));
    }

    public function test_the_line_is_printed_only_with_a_number(): void
    {
        $this->assertNull(ManagerRegistration::line($this->tenant));

        $tenant = $this->manager(['manager_register_valid_to' => '2030-03-01']);
        $this->assertSame('Вписан в регистъра на професионалните управители на етажна собственост, удостоверение № ПУ-2025-0042 (валидно до 01.03.2030)', ManagerRegistration::line($tenant));

        $this->assertSame(
            'Вписан в регистъра на професионалните управители на етажна собственост, удостоверение № ПУ-2025-0042',
            ManagerRegistration::line($this->manager(['manager_register_valid_to' => null])),
        );

        $this->assertNull(ManagerRegistration::line($this->manager(['manager_register_number' => null])));
        $this->tenant->update(['is_professional_manager' => false, 'manager_register_number' => 'ПУ-2025-0042']);
        $this->assertNull(ManagerRegistration::line($this->tenant->refresh()), 'the number of an organization that is not a professional manager is not printed');
    }

    public function test_the_receipt_and_the_organization_page_show_the_entry(): void
    {
        $this->inTenant($this->tenant, function () {
            $building = Building::factory()->create();
            Unit::factory()->create(['building_id' => $building->id, 'number' => '1', 'ideal_parts' => 100]);
        });
        $unit = $this->inTenant($this->tenant, fn () => Unit::firstOrFail());
        $this->actingAs($this->admin)->post($this->url('/payments'), ['unit_id' => $unit->id, 'amount' => '20.00', 'method' => 'bank_transfer', 'received_on' => '2026-03-15'])->assertRedirect();
        $payment = $this->inTenant($this->tenant, fn () => Payment::firstOrFail());

        $this->actingAs($this->admin)->get($this->url("/payments/{$payment->id}/receipt"))->assertOk()->assertDontSee('регистъра на професионалните управители');

        $this->manager(['manager_register_valid_to' => '2030-03-01']);
        $this->actingAs($this->admin)->get($this->url("/payments/{$payment->id}/receipt"))->assertOk()->assertSee('удостоверение № ПУ-2025-0042');

        $resident = $this->addMember($this->tenant, SystemRole::Owner);
        $this->actingAs($resident)->get($this->url('/organization'))->assertInertia(fn (Assert $p) => $p
            ->where('organization.manager_register', fn ($v) => str_contains($v, 'ПУ-2025-0042')));
    }
}
