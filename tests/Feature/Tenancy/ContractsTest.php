<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Contracts\ContractReminders;
use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\Contract;
use App\Models\Document;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\ContractExpiringNotification;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

class ContractsTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private Building $building;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->inTenant($this->tenant, function () {
            $this->building = Building::factory()->create();
            $this->supplier = Supplier::create(['name' => 'Асансьори ЕООД']);
        });
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    private function payload(array $o = []): array
    {
        return [
            'building_id' => $this->building->id, 'supplier_id' => $this->supplier->id, 'subject' => 'Поддръжка на асансьор',
            'starts_on' => '2026-01-01', 'ends_on' => '2027-01-01', 'amount' => '120.00', 'renewal_notice_days' => 30, ...$o,
        ];
    }

    private function contract(array $o = []): Contract
    {
        $this->actingAs($this->admin)->post($this->url('/contracts'), $this->payload($o))->assertSessionHasNoErrors()->assertRedirect();

        return $this->inTenant($this->tenant, fn () => Contract::latest('created_at')->latest('id')->firstOrFail());
    }

    private function endsIn(int $days): string
    {
        return CarbonImmutable::today()->addDays($days)->toDateString();
    }

    public function test_crud_and_validation(): void
    {
        $contract = $this->contract();
        $this->assertSame(12000, $contract->amount_minor);

        $this->actingAs($this->admin)->get($this->url('/contracts'))->assertOk()->assertInertia(fn (Assert $p) => $p->has('contracts', 1)->where('contracts.0.supplier', 'Асансьори ЕООД'));
        $this->actingAs($this->admin)->get($this->url("/contracts/{$contract->id}"))->assertOk()->assertInertia(fn (Assert $p) => $p->where('contract.subject', 'Поддръжка на асансьор'));

        $this->actingAs($this->admin)->put($this->url("/contracts/{$contract->id}"), $this->payload(['subject' => 'Нов предмет', 'amount' => '']))->assertRedirect();
        $this->assertSame('Нов предмет', $contract->fresh()->subject);
        $this->assertNull($contract->fresh()->amount_minor);

        $post = fn (array $o) => $this->actingAs($this->admin)->post($this->url('/contracts'), $this->payload($o));
        $post(['ends_on' => '2025-12-31'])->assertSessionHasErrors('ends_on');
        $post(['subject' => ''])->assertSessionHasErrors('subject');
        $post(['renewal_notice_days' => 400])->assertSessionHasErrors('renewal_notice_days');
        $post(['amount' => 'abc'])->assertSessionHasErrors('amount');
        $post(['ends_on' => null])->assertSessionHasNoErrors(); // open-ended

        $this->actingAs($this->admin)->delete($this->url("/contracts/{$contract->id}"))->assertRedirect($this->url('/contracts'));
        $this->assertSoftDeleted($contract);
    }

    public function test_state_follows_the_end_date_and_notice_window(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-06-15'));

        $state = fn (?string $ends, int $notice = 30) => (new Contract(['ends_on' => $ends, 'renewal_notice_days' => $notice]))->state();

        $this->assertSame(Contract::OPEN_ENDED, $state(null));
        $this->assertSame(Contract::ACTIVE, $state('2026-08-01'));
        $this->assertSame(Contract::EXPIRING, $state('2026-07-15'));  // exactly 30 days left
        $this->assertSame(Contract::EXPIRING, $state('2026-06-15'));  // ends today
        $this->assertSame(Contract::EXPIRED, $state('2026-06-14'));
        $this->assertSame(Contract::ACTIVE, $state('2026-07-15', 10));
    }

    public function test_the_list_can_be_filtered_by_state(): void
    {
        $this->contract(['subject' => 'Скоро', 'ends_on' => $this->endsIn(10)]);
        $this->contract(['subject' => 'Далеч', 'ends_on' => $this->endsIn(200)]);
        $this->contract(['subject' => 'Безсрочен', 'ends_on' => null]);

        $this->actingAs($this->admin)->get($this->url('/contracts?state=expiring'))
            ->assertInertia(fn (Assert $p) => $p->has('contracts', 1)->where('contracts.0.subject', 'Скоро'));
        $this->actingAs($this->admin)->get($this->url('/contracts'))->assertInertia(fn (Assert $p) => $p->has('contracts', 3));
    }

    public function test_reminder_goes_once_per_end_date_to_those_who_manage_suppliers(): void
    {
        Notification::fake();
        $manager = $this->addMember($this->tenant, SystemRole::Manager);
        $board = $this->addMember($this->tenant, SystemRole::Board);
        $contract = $this->contract(['ends_on' => $this->endsIn(20)]);
        $this->contract(['subject' => 'Далеч', 'ends_on' => $this->endsIn(120)]);
        $this->contract(['subject' => 'Безсрочен', 'ends_on' => null]);
        $this->contract(['subject' => 'Изтекъл', 'starts_on' => '2020-01-01', 'ends_on' => '2020-12-31']);

        $run = fn () => $this->inTenant($this->tenant, fn () => app(ContractReminders::class)->run());

        $this->assertSame(1, $run());
        Notification::assertSentTo([$this->admin, $manager], ContractExpiringNotification::class, 1);
        Notification::assertNotSentTo($board, ContractExpiringNotification::class);
        Notification::assertSentToTimes($this->admin, ContractExpiringNotification::class, 1);

        $this->assertSame(0, $run(), 'a second run the same day sends nothing');
        Notification::assertSentToTimes($this->admin, ContractExpiringNotification::class, 1);

        // renewing for a year and then reaching the new window reminds again
        $this->actingAs($this->admin)->put($this->url("/contracts/{$contract->id}"), $this->payload(['ends_on' => $this->endsIn(365)]))->assertRedirect();
        $this->assertSame(0, $run());
        $this->travelTo(CarbonImmutable::today()->addDays(340));
        $this->assertSame(1, $run());
    }

    public function test_the_command_covers_every_tenant_and_skips_suspended_ones(): void
    {
        Notification::fake();
        $this->contract(['ends_on' => $this->endsIn(5)]);

        $other = $this->createTenant($otherAdmin = User::factory()->create());
        $this->inTenant($other, function () {
            $b = Building::factory()->create();
            $s = Supplier::create(['name' => 'Чужд']);
            Contract::create(['building_id' => $b->id, 'supplier_id' => $s->id, 'subject' => 'X', 'starts_on' => '2026-01-01', 'ends_on' => $this->endsIn(5)]);
        });
        $other->update(['status' => 'suspended']);

        $this->artisan('contracts:remind')->assertSuccessful();

        Notification::assertSentTo($this->admin, ContractExpiringNotification::class);
        Notification::assertNotSentTo($otherAdmin, ContractExpiringNotification::class);
    }

    public function test_documents_can_be_attached_to_a_contract(): void
    {
        $contract = $this->contract();

        $this->actingAs($this->admin)->get($this->url("/documents/create?target_type=contract&target_id={$contract->id}"))->assertOk();
        $this->actingAs($this->admin)->post($this->url('/documents'), [
            'name' => 'Договор подписан', 'category' => 'contract', 'visibility' => 'staff', 'target_type' => 'contract', 'target_id' => $contract->id,
            'file' => UploadedFile::fake()->create('dogovor.pdf', 50, 'application/pdf'),
        ])->assertRedirect($this->url("/contracts/{$contract->id}"));

        $this->actingAs($this->admin)->get($this->url("/contracts/{$contract->id}"))
            ->assertInertia(fn (Assert $p) => $p->has('documents', 1)->where('documents.0.name', 'Договор подписан'));
        $this->assertSame($this->building->id, $this->inTenant($this->tenant, fn () => Document::firstOrFail()->building_id));
    }

    public function test_the_dashboard_counts_expiring_contracts(): void
    {
        $this->contract(['ends_on' => $this->endsIn(10)]);
        $this->contract(['subject' => 'Далеч', 'ends_on' => $this->endsIn(300)]);

        $this->actingAs($this->admin)->get($this->url())->assertInertia(fn (Assert $p) => $p->where('stats.expiring_contracts', 1));
    }

    public function test_permissions(): void
    {
        $contract = $this->contract();
        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);   // may view (expenses.view), not manage
        $resident = $this->addMember($this->tenant, SystemRole::Resident);

        $this->actingAs($cashier)->get($this->url('/contracts'))->assertOk();
        $this->actingAs($cashier)->get($this->url("/contracts/{$contract->id}"))->assertOk();
        $this->actingAs($cashier)->post($this->url('/contracts'), $this->payload())->assertForbidden();
        $this->actingAs($cashier)->put($this->url("/contracts/{$contract->id}"), $this->payload())->assertForbidden();
        $this->actingAs($cashier)->delete($this->url("/contracts/{$contract->id}"))->assertForbidden();
        $this->actingAs($resident)->get($this->url('/contracts'))->assertForbidden();
    }

    public function test_other_tenants_cannot_touch_a_contract_or_use_its_supplier(): void
    {
        $contract = $this->contract();
        $other = $this->createTenant($otherAdmin = User::factory()->create());
        $base = "/app/t/{$other->slug}/contracts";

        $this->actingAs($otherAdmin)->get("{$base}/{$contract->id}")->assertNotFound();
        $this->actingAs($otherAdmin)->get("{$base}/{$contract->id}/edit")->assertNotFound();
        $this->actingAs($otherAdmin)->put("{$base}/{$contract->id}", $this->payload())->assertNotFound();
        $this->actingAs($otherAdmin)->delete("{$base}/{$contract->id}")->assertNotFound();
        $this->actingAs($otherAdmin)->get($base)->assertInertia(fn (Assert $p) => $p->has('contracts', 0));
        $this->actingAs($otherAdmin)->post($base, $this->payload())->assertSessionHasErrors(['building_id', 'supplier_id']);
    }
}
