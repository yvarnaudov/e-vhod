<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Banking\BankMatcher;
use App\Domain\Campaigns\CampaignService;
use App\Domain\Payments\PaymentService;
use App\Entitlements\Entitlement;
use App\Enums\PaymentMethod;
use App\Enums\SystemRole;
use App\Models\Announcement;
use App\Models\Assembly;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Building;
use App\Models\BuildingOfficer;
use App\Models\Campaign;
use App\Models\Charge;
use App\Models\Document;
use App\Models\Entrance;
use App\Models\Fund;
use App\Models\FundTransaction;
use App\Models\Invitation;
use App\Models\Occupancy;
use App\Models\Ownership;
use App\Models\Payment;
use App\Models\Person;
use App\Models\Plan;
use App\Models\Role;
use App\Models\Signal;
use App\Models\Tenant;
use App\Models\TenantEntitlementOverride;
use App\Models\TenantMembership;
use App\Models\Unit;
use App\Models\User;
use App\Notifications\InvitationNotification;
use App\Notifications\SignalNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * M6: the owner / resident portal. Layout of the fixture:
 *   Building A (entrances 1, 2): unit 12 (entrance 1, Maria owns it), unit 20 (entrance 2, Georgi owns it, Maria's tenant Petar lives in 12)
 *   Building B: unit 5 (Ivan owns it)
 */
class PortalTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private User $maria;

    private User $petar;

    private Building $a;

    private Building $b;

    private Unit $u12;

    private Unit $u20;

    private Unit $u5;

    private Person $mariaPerson;

    private Entrance $e1;

    private Entrance $e2;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('local');

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->tenant->update(['plan_id' => Plan::where('code', 'paid')->value('id')]);

        $this->maria = User::factory()->create(['email' => 'maria@example.com']);
        $this->petar = User::factory()->create(['email' => 'petar@example.com']);
        $this->addMember($this->tenant, SystemRole::Owner, $this->maria);
        $this->addMember($this->tenant, SystemRole::Resident, $this->petar);

        $this->inTenant($this->tenant, function () {
            $this->a = Building::factory()->create(['name' => 'Блок А']);
            $this->b = Building::factory()->create(['name' => 'Блок Б']);
            $this->e1 = Entrance::create(['building_id' => $this->a->id, 'name' => '1']);
            $this->e2 = Entrance::create(['building_id' => $this->a->id, 'name' => '2']);
            $this->u12 = Unit::factory()->create(['building_id' => $this->a->id, 'entrance_id' => $this->e1->id, 'number' => '12']);
            $this->u20 = Unit::factory()->create(['building_id' => $this->a->id, 'entrance_id' => $this->e2->id, 'number' => '20']);
            $this->u5 = Unit::factory()->create(['building_id' => $this->b->id, 'number' => '5']);

            $this->mariaPerson = Person::factory()->create(['name' => 'Мария Иванова', 'email' => 'maria@example.com', 'user_id' => $this->maria->id]);
            $petarPerson = Person::factory()->create(['name' => 'Петър Тенант', 'email' => 'petar@example.com', 'user_id' => $this->petar->id]);
            $georgi = Person::factory()->create(['name' => 'Георги Георгиев', 'email' => 'georgi@example.com']);
            $ivan = Person::factory()->create(['name' => 'Иван Петров', 'email' => null]);

            Ownership::create(['unit_id' => $this->u12->id, 'person_id' => $this->mariaPerson->id]);
            Ownership::create(['unit_id' => $this->u20->id, 'person_id' => $georgi->id]);
            Ownership::create(['unit_id' => $this->u5->id, 'person_id' => $ivan->id]);
            Occupancy::create(['unit_id' => $this->u12->id, 'person_id' => $petarPerson->id, 'kind' => 'tenant']);

            BankAccount::create(['building_id' => $this->a->id, 'bank_name' => 'Тест банка', 'iban' => 'BG80BNBG96611020345678', 'account_holder' => 'Етажна собственост А', 'is_default' => true]);
        });
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}/portal{$path}";
    }

    private function charge(Unit $unit, int $amount, string $due, int $paid = 0, string $status = 'open'): Charge
    {
        return $this->inTenant($this->tenant, fn () => Charge::create([
            'building_id' => $unit->building_id, 'unit_id' => $unit->id, 'period' => substr($due, 0, 7), 'description' => 'Вноска '.$due,
            'amount_minor' => $amount, 'currency' => 'EUR', 'due_date' => $due, 'status' => $status, 'paid_minor' => $paid,
        ]));
    }

    private function payment(Unit $unit, int $amount, int $unallocated = 0): Payment
    {
        return $this->inTenant($this->tenant, fn () => Payment::create([
            'building_id' => $unit->building_id, 'unit_id' => $unit->id, 'amount_minor' => $amount, 'unallocated_minor' => $unallocated, 'currency' => 'EUR',
            'method' => 'cash', 'received_on' => '2026-03-01', 'receipt_number' => '2026-'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT),
        ]));
    }

    public function test_owners_see_running_campaigns_with_their_own_share_and_the_buildings_progress(): void
    {
        $campaign = $this->inTenant($this->tenant, function () {
            $c = Campaign::create([
                'building_id' => $this->a->id, 'fund_id' => Fund::where('building_id', $this->a->id)->where('kind', 'repair')->value('id'), 'name' => 'Нов покрив',
                'description' => 'По решение на събранието', 'calc_method' => 'split_equal', 'target_minor' => 20000, 'currency' => 'EUR', 'due_date' => '2026-12-31',
            ]);
            app(CampaignService::class)->launch($c);

            return $c;
        });
        // Georgi (unit 20) pays his half
        $this->inTenant($this->tenant, fn () => app(PaymentService::class)->record($this->u20, 10000, PaymentMethod::Cash, today()));

        $response = $this->actingAs($this->maria)->get($this->url(''))->assertOk();
        $response->assertInertia(fn (Assert $p) => $p
            ->has('campaigns', 1)->where('campaigns.0.name', 'Нов покрив')->where('campaigns.0.building', 'Блок А')
            ->has('campaigns.0.mine', 1)->where('campaigns.0.mine.0.amount', '100.00')->where('campaigns.0.mine.0.status', 'open')
            ->where('campaigns.0.progress.percent', 50)->where('campaigns.0.progress.collected', '100.00'));
        $this->assertStringNotContainsString('Георги', $response->getContent());

        // a resident owes nothing; a closed or cancelled campaign is no longer shown
        $this->actingAs($this->petar)->get($this->url(''))->assertInertia(fn (Assert $p) => $p->has('campaigns', 0));
        $this->inTenant($this->tenant, fn () => app(CampaignService::class)->close($campaign->fresh()));
        $this->actingAs($this->maria)->get($this->url(''))->assertInertia(fn (Assert $p) => $p->has('campaigns', 0));
    }

    public function test_campaigns_are_hidden_when_the_feature_is_off(): void
    {
        $this->inTenant($this->tenant, function () {
            $c = Campaign::create([
                'building_id' => $this->a->id, 'fund_id' => Fund::where('building_id', $this->a->id)->value('id'), 'name' => 'X', 'calc_method' => 'split_equal',
                'target_minor' => 1000, 'currency' => 'EUR', 'due_date' => '2026-12-31',
            ]);
            app(CampaignService::class)->launch($c);
        });
        TenantEntitlementOverride::create(['tenant_id' => $this->tenant->id, 'key' => Entitlement::CAMPAIGNS, 'value' => false]);

        $this->actingAs($this->maria)->get($this->url(''))->assertInertia(fn (Assert $p) => $p->has('campaigns', 0));
    }

    public function test_the_portal_needs_the_paid_plan_and_owners_land_there(): void
    {
        $this->actingAs($this->maria)->get("/app/t/{$this->tenant->slug}")->assertRedirect($this->url());

        $this->tenant->update(['plan_id' => Plan::free()->getKey()]);

        $this->actingAs($this->maria)->get($this->url())->assertRedirect("/app/t/{$this->tenant->slug}")->assertSessionHas('error');
        $this->actingAs($this->maria)->get("/app/t/{$this->tenant->slug}")->assertOk(); // no redirect loop: the plain dashboard renders
    }

    public function test_home_shows_only_the_users_own_units_with_balance_and_payment_details(): void
    {
        $this->charge($this->u12, 5000, now()->subDays(20)->toDateString());          // overdue 50.00
        $this->charge($this->u12, 3000, now()->addDays(10)->toDateString(), 1000, 'partial'); // not yet due, 20.00 left
        $this->charge($this->u12, 9999, now()->subDays(50)->toDateString(), 0, 'void');       // void: ignored
        $this->charge($this->u20, 7777, now()->subDays(5)->toDateString());                    // somebody else's
        $this->payment($this->u12, 2500, 2500);                                                // 25.00 advance

        $this->actingAs($this->maria)->get($this->url())->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Tenant/Portal/Home')
            ->where('linked', true)
            ->has('units', 1)
            ->where('units.0.id', $this->u12->id)
            ->where('units.0.owner', true)
            ->where('units.0.due', '70.00')
            ->where('units.0.overdue', '50.00')
            ->where('units.0.has_overdue', true)
            ->where('units.0.credit', '25.00')
            ->where('units.0.pay.iban', 'BG80 BNBG 9661 1020 3456 78')
            ->where('units.0.pay.holder', 'Етажна собственост А')
            ->where('units.0.pay.reference', $this->u12->fresh(['type', 'entrance'])->label()));
    }

    public function test_every_page_names_the_building_an_owner_lives_in_and_staff_get_none_of_it(): void
    {
        $this->actingAs($this->maria)->get($this->url())->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('portalBuildings', [$this->a->name]));

        $this->actingAs($this->admin)->get("/app/t/{$this->tenant->slug}")->assertInertia(fn (Assert $p) => $p
            ->where('portalBuildings', []));
    }

    public function test_owners_see_the_cash_of_their_buildings_by_fund_and_it_can_be_switched_off(): void
    {
        $this->inTenant($this->tenant, function () {
            $current = Fund::create(['building_id' => $this->a->id, 'name' => 'Текущ', 'kind' => 'maintenance', 'opening_balance_minor' => 10000, 'currency' => 'EUR']);
            Fund::create(['building_id' => $this->a->id, 'name' => 'Ремонт', 'kind' => 'repair', 'opening_balance_minor' => 5000, 'currency' => 'EUR']);
            Fund::create(['building_id' => $this->b->id, 'name' => 'Чуждо', 'kind' => 'maintenance', 'opening_balance_minor' => 99900, 'currency' => 'EUR']);
            FundTransaction::create(['fund_id' => $current->id, 'building_id' => $this->a->id, 'direction' => 'in', 'amount_minor' => 2500, 'occurred_on' => '2026-03-01', 'source_type' => 'adjustment', 'source_id' => $current->id]);
        });

        $this->actingAs($this->maria)->get($this->url())->assertInertia(fn (Assert $p) => $p
            ->has('funds', 1)
            ->where('funds.0.building', 'Блок А')
            ->where('funds.0.total', '175.00')
            ->has('funds.0.funds', 4) // the two every building starts with, plus these two
            ->where('funds.0.funds', fn ($rows) => collect($rows)->firstWhere('name', 'Текущ')['balance'] === '125.00'));

        $this->tenant->update(['settings' => ['portal_show_funds' => false]]);
        $this->actingAs($this->maria)->get($this->url())->assertInertia(fn (Assert $p) => $p->has('funds', 0));
    }

    public function test_residents_see_no_cash(): void
    {
        $this->inTenant($this->tenant, fn () => Fund::create(['building_id' => $this->a->id, 'name' => 'Текущ', 'kind' => 'maintenance', 'opening_balance_minor' => 10000, 'currency' => 'EUR']));

        $this->actingAs($this->petar)->get($this->url())->assertInertia(fn (Assert $p) => $p->has('funds', 0));
    }

    public function test_the_organization_page_tells_owners_and_residents_whom_to_call(): void
    {
        $this->inTenant($this->tenant, function () {
            $chairman = Person::factory()->create(['name' => 'Председател Петров', 'phone' => '0888 111 111', 'email' => 'chair@example.com']);
            $house = Person::factory()->create(['name' => 'Домоуправител Иванов', 'phone' => '0899 222 333', 'email' => null]);
            $nobody = Person::factory()->create(['name' => 'Без контакт', 'phone' => null, 'email' => null]);
            $gone = Person::factory()->create(['name' => 'Бивш управител', 'phone' => '0877 000 000']);
            $other = Person::factory()->create(['name' => 'Чужда сграда', 'phone' => '0877 999 999']);

            foreach ([[$chairman, 'chairman'], [$house, 'house_manager'], [$nobody, 'manager'], [$other, 'manager']] as [$person, $position]) {
                BuildingOfficer::create(['building_id' => $position === 'manager' && $person->is($other) ? $this->b->id : $this->a->id, 'person_id' => $person->id, 'position' => $position]);
            }
            BuildingOfficer::create(['building_id' => $this->a->id, 'person_id' => $gone->id, 'position' => 'manager', 'valid_from' => '2020-01-01', 'valid_to' => '2021-01-01']);
        });

        $this->tenant->update(['legal_name' => 'Домоуправление ЕООД', 'eik' => '123456789', 'phone' => null]);
        $page = "/app/t/{$this->tenant->slug}/organization";

        // Мария owns in Блок А: the house manager is chosen (not the chairman), one without any contact or out of office is skipped, Блок Б is not hers
        $this->actingAs($this->maria)->get($page)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Tenant/Organization/Show')->where('organization.legal_name', 'Домоуправление ЕООД')->missing('organization.phone')->where('can_edit', false)
            ->has('contacts', 1)->where('contacts.0.name', 'Домоуправител Иванов')->where('contacts.0.building', 'Блок А')->where('contacts.0.phone', '0899 222 333'));
        // a resident of the same building gets it too; staff see the organization's details (and may edit them) but are not given contacts
        $this->actingAs($this->petar)->get($page)->assertInertia(fn (Assert $p) => $p->has('contacts', 1));
        $this->actingAs($this->admin)->get($page)->assertInertia(fn (Assert $p) => $p->has('contacts', 0)->where('can_edit', true));

        // somebody who does not belong to the organization never sees it
        $this->actingAs(User::factory()->create())->get($page)->assertNotFound();
    }

    public function test_the_reference_shown_to_owners_is_recognised_by_the_bank_matcher(): void
    {
        $reference = $this->actingAs($this->maria)->get($this->url())->viewData('page')['props']['units'][0]['pay']['reference'];

        $suggestion = $this->inTenant($this->tenant, function () use ($reference) {
            $account = BankAccount::firstOrFail();
            $tx = BankTransaction::create([
                'bank_account_id' => $account->id, 'booked_on' => '2026-03-05', 'amount_minor' => 2500, 'currency' => 'EUR',
                'reference' => $reference, 'fingerprint' => hash('sha256', $reference), 'status' => 'unmatched',
            ]);

            return (new BankMatcher($account))->suggest($tx->fresh());
        });

        $this->assertSame($this->u12->id, $suggestion->unitId);
        $this->assertSame(BankMatcher::HIGH, $suggestion->confidence);
    }

    public function test_a_resident_sees_the_unit_but_no_money_and_a_staff_without_a_person_sees_an_empty_portal(): void
    {
        $this->charge($this->u12, 5000, now()->subDays(20)->toDateString());

        $this->actingAs($this->petar)->get($this->url())->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('units', 1)->where('units.0.owner', false)->where('units.0.due', null)->where('units.0.pay', null));

        $this->actingAs($this->admin)->get($this->url())->assertOk()->assertInertia(fn (Assert $p) => $p->where('linked', false)->has('units', 0));
    }

    public function test_ended_ownerships_do_not_count(): void
    {
        $this->inTenant($this->tenant, fn () => Ownership::where('unit_id', $this->u12->id)->update(['valid_to' => now()->subDay()]));

        $this->actingAs($this->maria)->get($this->url())->assertInertia(fn (Assert $p) => $p->has('units', 0));
    }

    public function test_unit_page_lists_charges_and_payments_for_owners_only(): void
    {
        $this->charge($this->u12, 5000, '2026-02-10');
        $this->payment($this->u12, 5000);
        $this->charge($this->u20, 1111, '2026-02-10');

        $this->actingAs($this->maria)->get($this->url("/units/{$this->u12->id}"))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Tenant/Portal/Unit')->has('charges', 1)->has('payments', 1)->where('charges.0.outstanding', '50.00'));

        $this->actingAs($this->maria)->get($this->url("/units/{$this->u20->id}"))->assertNotFound();   // not hers
        $this->actingAs($this->petar)->get($this->url("/units/{$this->u12->id}"))->assertNotFound();   // resident, not owner
    }

    public function test_receipts_are_available_for_own_units_only(): void
    {
        $mine = $this->payment($this->u12, 5000);
        $other = $this->payment($this->u20, 5000);

        $this->actingAs($this->maria)->get($this->url("/payments/{$mine->id}/receipt"))->assertOk();
        $this->actingAs($this->maria)->get($this->url("/payments/{$other->id}/receipt"))->assertNotFound();
        $this->actingAs($this->petar)->get($this->url("/payments/{$mine->id}/receipt"))->assertNotFound();
    }

    public function test_announcements_follow_building_entrance_schedule_and_expiry_and_are_marked_read(): void
    {
        $make = fn (array $a) => $this->inTenant($this->tenant, fn () => Announcement::create($a + ['title' => 'T', 'body' => 'B']));
        $all = $make(['title' => 'Всички']);
        $mineB = $make(['title' => 'Моята сграда', 'building_id' => $this->a->id]);
        $myEntrance = $make(['title' => 'Моят вход', 'building_id' => $this->a->id, 'entrance_id' => $this->e1->id]);
        $otherEntrance = $make(['title' => 'Друг вход', 'building_id' => $this->a->id, 'entrance_id' => $this->e2->id]);
        $otherBuilding = $make(['title' => 'Друга сграда', 'building_id' => $this->b->id]);
        $scheduled = $make(['title' => 'Бъдещо', 'publish_at' => now()->addDay()]);
        $expired = $make(['title' => 'Изтекло', 'publish_at' => now()->subDays(3), 'expires_at' => now()->subDay()]);

        $this->actingAs($this->maria)->get($this->url('/announcements'))->assertOk()->assertInertia(function (Assert $p) {
            $titles = collect($p->toArray()['props']['announcements']['data'])->pluck('title')->all();
            sort($titles);
            $this->assertSame(['Всички', 'Моят вход', 'Моята сграда'], $titles);
        });

        $this->actingAs($this->maria)->get($this->url("/announcements/{$otherEntrance->id}"))->assertNotFound();
        $this->actingAs($this->maria)->get($this->url("/announcements/{$otherBuilding->id}"))->assertNotFound();
        $this->actingAs($this->maria)->get($this->url("/announcements/{$scheduled->id}"))->assertNotFound();
        $this->actingAs($this->maria)->get($this->url("/announcements/{$expired->id}"))->assertNotFound();

        $this->actingAs($this->maria)->get($this->url("/announcements/{$myEntrance->id}"))->assertOk();
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => $myEntrance->reads()->where('user_id', $this->maria->id)->count()));
        $this->actingAs($this->maria)->get($this->url("/announcements/{$myEntrance->id}"))->assertOk();
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => $myEntrance->reads()->count()), 'reading twice must not duplicate');
    }

    public function test_documents_follow_role_visibility_building_and_never_expose_attachments(): void
    {
        $doc = fn (string $name, string $visibility, array $extra = []) => $this->inTenant($this->tenant, function () use ($name, $visibility, $extra) {
            Storage::disk('local')->put("f/{$name}", 'x');

            return Document::create($extra + ['name' => $name, 'category' => 'other', 'visibility' => $visibility, 'path' => "f/{$name}", 'original_name' => "{$name}.pdf", 'mime' => 'application/pdf', 'size' => 1]);
        });
        $staff = $doc('staff-only', 'staff');
        $owners = $doc('for-owners', 'owners');
        $residents = $doc('for-residents', 'residents');
        $foreign = $doc('other-building', 'residents', ['building_id' => $this->b->id]);
        $attached = $doc('attached', 'residents', ['documentable_type' => 'signal', 'documentable_id' => (string) Str::uuid()]);

        $names = fn (User $u) => collect($this->actingAs($u)->get($this->url('/documents'))->assertOk()->viewData('page')['props']['documents']['data'])->pluck('name')->sort()->values()->all();

        $this->assertSame(['for-owners', 'for-residents'], $names($this->maria));
        $this->assertSame(['for-residents'], $names($this->petar));

        $this->actingAs($this->maria)->get($this->url("/documents/{$owners->id}/download"))->assertOk();
        $this->actingAs($this->petar)->get($this->url("/documents/{$owners->id}/download"))->assertNotFound();
        foreach ([$staff, $foreign, $attached] as $d) {
            $this->actingAs($this->maria)->get($this->url("/documents/{$d->id}/download"))->assertNotFound();
        }
    }

    public function test_an_owner_can_report_a_signal_with_photos_and_staff_is_told(): void
    {
        $response = $this->actingAs($this->maria)->post($this->url('/signals'), [
            'building_id' => $this->a->id, 'unit_id' => $this->u12->id, 'category' => 'leak', 'title' => 'Тече тръба', 'description' => 'В мазето',
            'photos' => [UploadedFile::fake()->create('a.jpg', 100, 'image/jpeg'), UploadedFile::fake()->create('b.png', 100, 'image/png')],
        ]);

        $signal = $this->inTenant($this->tenant, fn () => Signal::firstOrFail());
        $response->assertRedirect($this->url("/signals/{$signal->id}"));

        $this->assertSame($this->maria->id, $signal->reported_by_user_id);
        $this->assertSame($this->mariaPerson->id, $signal->reporter_person_id);
        $this->assertSame('normal', $signal->priority->value);
        $this->assertSame(2, $this->inTenant($this->tenant, fn () => Document::attachedTo('signal', $signal->id)->where('visibility', 'staff')->count()));
        Notification::assertSentTo($this->admin, SignalNotification::class);
        Notification::assertNotSentTo($this->maria, SignalNotification::class);

        // Photos can be downloaded by the reporter although she has no documents permission.
        $photo = $this->inTenant($this->tenant, fn () => Document::attachedTo('signal', $signal->id)->firstOrFail());
        $this->actingAs($this->maria)->get($this->url("/documents/{$photo->id}/download"))->assertOk();
        $this->actingAs($this->petar)->get($this->url("/documents/{$photo->id}/download"))->assertNotFound();
    }

    public function test_signals_can_only_be_filed_for_own_buildings_and_units(): void
    {
        $post = fn (array $o) => $this->actingAs($this->maria)->post($this->url('/signals'), $o + ['category' => 'other', 'title' => 'X']);

        $post(['building_id' => $this->b->id])->assertSessionHasErrors('building_id');                                   // not her building
        $post(['building_id' => $this->a->id, 'unit_id' => $this->u20->id])->assertSessionHasErrors('unit_id');          // not her unit
        $post(['building_id' => $this->b->id, 'unit_id' => $this->u12->id])->assertSessionHasErrors('building_id');
        $post(['building_id' => $this->a->id])->assertRedirect();                                                         // common areas of her building
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => Signal::count()));
    }

    public function test_neighbours_see_every_signal_of_their_building_without_who_reported_it(): void
    {
        $this->actingAs($this->maria)->post($this->url('/signals'), ['building_id' => $this->a->id, 'unit_id' => $this->u12->id, 'category' => 'other', 'title' => 'Моят', 'photos' => [UploadedFile::fake()->create('a.jpg', 100, 'image/jpeg')]]);
        $this->actingAs($this->petar)->post($this->url('/signals'), ['building_id' => $this->a->id, 'category' => 'elevator', 'title' => 'Неговият']);
        $mine = $this->inTenant($this->tenant, fn () => Signal::where('title', 'Моят')->firstOrFail());
        $his = $this->inTenant($this->tenant, fn () => Signal::where('title', 'Неговият')->firstOrFail());
        $elsewhere = $this->inTenant($this->tenant, fn () => Signal::create(['building_id' => $this->b->id, 'category' => 'other', 'title' => 'В блок Б']));
        $this->inTenant($this->tenant, fn () => $his->update(['status' => 'resolved']));

        $this->inTenant($this->tenant, function () use ($mine) {
            $mine->comments()->create(['body' => 'Публичен', 'internal' => false, 'user_id' => $this->admin->id]);
            $mine->comments()->create(['body' => 'Вътрешен', 'internal' => true, 'user_id' => $this->admin->id]);
            $mine->comments()->create(['body' => 'От подателя', 'internal' => false, 'user_id' => $this->maria->id]);
        });

        // The building's list: both signals of building A (the open one first), none of building B; their own one marked.
        $this->actingAs($this->maria)->get($this->url('/signals'))->assertInertia(fn (Assert $p) => $p
            ->where('scope', 'building')->has('signals.data', 2)
            ->where('signals.data.0.title', 'Моят')->where('signals.data.0.mine', true)
            ->where('signals.data.1.title', 'Неговият')->where('signals.data.1.mine', false));
        $this->actingAs($this->maria)->get($this->url('/signals?scope=mine'))->assertInertia(fn (Assert $p) => $p->has('signals.data', 1)->where('signals.data.0.title', 'Моят'));
        $this->actingAs($this->maria)->get($this->url("/signals/{$elsewhere->id}"))->assertNotFound();

        // A neighbour's signal: what and where, its state and the public comments; not the unit, the photos or who reported it.
        $this->actingAs($this->petar)->get($this->url("/signals/{$mine->id}"))->assertInertia(fn (Assert $p) => $p
            ->where('signal.mine', false)->where('signal.unit', null)->has('signal.photos', 0)
            ->has('signal.comments', 2)->where('signal.comments.0.body', 'Публичен')
            ->where('signal.comments.1.user', __('portal.signal_reporter'))
            ->missing('signal.reporter'));
        $this->actingAs($this->petar)->post($this->url("/signals/{$mine->id}/comments"), ['body' => 'И при мен'])->assertNotFound();
        $photo = $this->inTenant($this->tenant, fn () => Document::attachedTo('signal', $mine->id)->firstOrFail());
        $this->actingAs($this->petar)->get($this->url("/documents/{$photo->id}/download"))->assertNotFound();

        // Their own: everything, their name on their comments, and they may write.
        $this->actingAs($this->maria)->get($this->url("/signals/{$mine->id}"))->assertInertia(fn (Assert $p) => $p
            ->where('signal.mine', true)->whereNot('signal.unit', null)->has('signal.photos', 1)
            ->has('signal.comments', 2)->where('signal.comments.1.user', $this->maria->name));
        $this->actingAs($this->maria)->post($this->url("/signals/{$mine->id}/comments"), ['body' => 'Благодаря', 'internal' => true])->assertRedirect();
        $this->assertFalse($this->inTenant($this->tenant, fn () => $mine->comments()->where('body', 'Благодаря')->value('internal')), 'a portal comment is never internal');
    }

    public function test_signals_can_be_searched_by_title_in_either_view(): void
    {
        $this->inTenant($this->tenant, function () {
            Signal::create(['building_id' => $this->a->id, 'category' => 'elevator', 'title' => 'Асансьорът не работи']);
            Signal::create(['building_id' => $this->a->id, 'category' => 'lighting', 'title' => 'Лампа', 'location' => 'до асансьора']);
            Signal::create(['building_id' => $this->a->id, 'category' => 'other', 'title' => 'Шум']);
            Signal::create(['building_id' => $this->b->id, 'category' => 'elevator', 'title' => 'Асансьор в блок Б']);
        });
        $this->actingAs($this->maria)->post($this->url('/signals'), ['building_id' => $this->a->id, 'category' => 'elevator', 'title' => 'Асансьорът пак']);

        $this->actingAs($this->maria)->get($this->url('/signals?q=сансьор'))->assertInertia(fn (Assert $p) => $p
            ->where('q', 'сансьор')->has('signals.data', 3));
        $this->actingAs($this->maria)->get($this->url('/signals?scope=mine&q=сансьор'))->assertInertia(fn (Assert $p) => $p
            ->has('signals.data', 1)->where('signals.data.0.title', 'Асансьорът пак'));
        $this->actingAs($this->maria)->get($this->url('/signals?q=няма-такъв'))->assertInertia(fn (Assert $p) => $p->has('signals.data', 0));
    }

    public function test_the_form_lists_what_is_already_open_in_their_buildings(): void
    {
        $this->inTenant($this->tenant, function () {
            Signal::create(['building_id' => $this->a->id, 'category' => 'elevator', 'title' => 'Асансьорът не работи']);
            Signal::create(['building_id' => $this->a->id, 'category' => 'other', 'title' => 'Решен', 'status' => 'resolved']);
            Signal::create(['building_id' => $this->b->id, 'category' => 'other', 'title' => 'В блок Б']);
        });

        $this->actingAs($this->maria)->get($this->url('/signals/create'))->assertInertia(fn (Assert $p) => $p
            ->has('open_signals', 1)->where('open_signals.0.title', 'Асансьорът не работи')->where('open_signals.0.building_id', $this->a->id));
    }

    public function test_signals_stay_inside_their_organization(): void
    {
        $other = $this->createTenant(User::factory()->create());
        $foreign = $this->inTenant($other, fn () => Signal::create(['building_id' => Building::factory()->create()->id, 'category' => 'other', 'title' => 'Чужд']));

        $this->actingAs($this->maria)->get($this->url('/signals'))->assertInertia(fn (Assert $p) => $p->has('signals.data', 0));
        $this->actingAs($this->maria)->get($this->url("/signals/{$foreign->id}"))->assertNotFound();
    }

    public function test_portal_users_still_cannot_use_staff_pages(): void
    {
        foreach (['/charges', '/payments', '/signals', '/members', '/persons', '/units', '/announcements', '/documents'] as $path) {
            $this->actingAs($this->maria)->get("/app/t/{$this->tenant->slug}{$path}")->assertForbidden();
        }
    }

    public function test_the_next_invited_assembly_of_my_buildings_is_shown(): void
    {
        $this->inTenant($this->tenant, function () {
            $mine = Assembly::create(['building_id' => $this->a->id, 'type' => 'regular', 'status' => 'invited', 'scheduled_at' => now()->addDays(10), 'location' => 'Фоайе']);
            $mine->items()->create(['position' => 1, 'title' => 'Ремонт на покрива', 'decision_type' => 'majority_of_all']);
            Assembly::create(['building_id' => $this->b->id, 'type' => 'regular', 'status' => 'invited', 'scheduled_at' => now()->addDays(3), 'location' => 'Чужда']);
            Assembly::create(['building_id' => $this->a->id, 'type' => 'regular', 'status' => 'draft', 'scheduled_at' => now()->addDays(2), 'location' => 'Чернова']);
        });

        $this->actingAs($this->maria)->get($this->url())->assertInertia(fn (Assert $p) => $p
            ->where('assembly.location', 'Фоайе')->where('assembly.items', ['Ремонт на покрива']));
    }

    public function test_accepting_a_portal_invitation_links_the_person_and_the_invite_button_picks_the_role(): void
    {
        $georgi = $this->inTenant($this->tenant, fn () => Person::where('email', 'georgi@example.com')->firstOrFail());

        $this->actingAs($this->admin)->post("/app/t/{$this->tenant->slug}/persons/{$georgi->id}/invite-portal")->assertSessionHas('success');
        $invitation = $this->inTenant($this->tenant, fn () => Invitation::where('email', 'georgi@example.com')->with('role')->firstOrFail());
        $this->assertSame('owner', $invitation->role->key);

        $fresh = $this->inTenant($this->tenant, fn () => Invitation::issue('georgi@example.com', $invitation->role, $this->admin));
        auth()->logout();
        $this->post("/app/invitations/{$fresh->plain_token}", ['name' => 'Георги', 'password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1'])->assertRedirect();

        $user = User::where('email', 'georgi@example.com')->firstOrFail();
        $this->assertSame($user->id, $this->inTenant($this->tenant, fn () => $georgi->fresh()->user_id));
        $this->actingAs($user)->get($this->url())->assertInertia(fn (Assert $p) => $p->has('units', 1)->where('units.0.id', $this->u20->id));
    }

    public function test_inviting_needs_an_email_the_paid_plan_and_a_permission(): void
    {
        $noEmail = $this->inTenant($this->tenant, fn () => Person::where('name', 'Иван Петров')->firstOrFail());
        $this->actingAs($this->admin)->post("/app/t/{$this->tenant->slug}/persons/{$noEmail->id}/invite-portal")->assertSessionHasErrors('email');

        $georgi = $this->inTenant($this->tenant, fn () => Person::where('email', 'georgi@example.com')->firstOrFail());
        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);
        $this->actingAs($cashier)->post("/app/t/{$this->tenant->slug}/persons/{$georgi->id}/invite-portal")->assertForbidden();

        $this->tenant->update(['plan_id' => Plan::free()->getKey()]);
        $this->actingAs($this->admin)->post("/app/t/{$this->tenant->slug}/persons/{$georgi->id}/invite-portal")->assertSessionHasErrors('email');
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Invitation::count()));
    }

    public function test_bulk_invite_picks_roles_and_skips_those_without_email_with_access_or_an_invitation(): void
    {
        $this->inTenant($this->tenant, function () {
            $tenant = Person::create(['name' => 'Нов Обитател', 'email' => 'Nov@Example.com']);
            Person::create(['name' => 'Вече поканен', 'email' => 'pending@example.com']);
            Invitation::issue('pending@example.com', Role::where('key', 'resident')->firstOrFail(), $this->admin);
            Occupancy::create(['unit_id' => $this->u20->id, 'person_id' => $tenant->id, 'kind' => 'tenant']);
        });

        $this->actingAs($this->admin)->post("/app/t/{$this->tenant->slug}/persons/invite-portal", ['all' => true])->assertSessionHas('success');

        $roles = $this->inTenant($this->tenant, fn () => Invitation::with('role')->get()->mapWithKeys(fn ($i) => [$i->email => $i->role->key])->all());
        $this->assertEqualsCanonicalizing(['pending@example.com' => 'resident', 'georgi@example.com' => 'owner', 'nov@example.com' => 'resident'], $roles);
        $this->assertSame('owner', $roles['georgi@example.com']);
        Notification::assertSentOnDemandTimes(InvitationNotification::class, 2);

        // Everybody is invited or has access now.
        $this->actingAs($this->admin)->post("/app/t/{$this->tenant->slug}/persons/invite-portal", ['all' => true])->assertSessionHas('warning');
    }

    public function test_bulk_invite_of_ticked_persons_only_touches_those(): void
    {
        $nov = $this->inTenant($this->tenant, fn () => Person::create(['name' => 'Нов', 'email' => 'nov@example.com']));
        $georgi = $this->inTenant($this->tenant, fn () => Person::where('email', 'georgi@example.com')->firstOrFail());

        $this->actingAs($this->admin)->post("/app/t/{$this->tenant->slug}/persons/invite-portal", ['ids' => [$nov->id]])->assertSessionHas('success');

        $this->assertSame(['nov@example.com'], $this->inTenant($this->tenant, fn () => Invitation::pluck('email')->all()));
        $this->assertNotNull($georgi);
    }

    public function test_bulk_invite_sends_nothing_when_the_portal_seats_do_not_suffice(): void
    {
        $this->inTenant($this->tenant, fn () => Person::create(['name' => 'Нов', 'email' => 'nov@example.com']));
        TenantEntitlementOverride::create(['tenant_id' => $this->tenant->id, 'key' => Entitlement::MAX_PORTAL_USERS, 'value' => 3]); // maria and petar already use two seats; two more people want in

        $this->actingAs($this->admin)->post("/app/t/{$this->tenant->slug}/persons/invite-portal", ['all' => true])->assertSessionHasErrors('invite');

        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Invitation::count()));
    }

    public function test_bulk_invite_needs_the_permission_the_plan_and_own_persons(): void
    {
        $georgi = $this->inTenant($this->tenant, fn () => Person::where('email', 'georgi@example.com')->firstOrFail());
        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);
        $this->actingAs($cashier)->post("/app/t/{$this->tenant->slug}/persons/invite-portal", ['all' => true])->assertForbidden();

        $other = $this->createTenant(User::factory()->create());
        $foreign = $this->inTenant($other, fn () => Person::factory()->create(['email' => 'foreign@example.com']));
        $this->actingAs($this->admin)->post("/app/t/{$this->tenant->slug}/persons/invite-portal", ['ids' => [$foreign->id]])->assertSessionHasErrors('ids.0');

        $this->tenant->update(['plan_id' => Plan::free()->getKey()]);
        $this->actingAs($this->admin)->post("/app/t/{$this->tenant->slug}/persons/invite-portal", ['ids' => [$georgi->id]])->assertSessionHasErrors('invite');

        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Invitation::count()));
        $this->assertSame(0, $this->inTenant($other, fn () => Invitation::count()));
    }

    public function test_a_person_saved_with_a_members_email_is_linked_automatically(): void
    {
        $member = $this->addMember($this->tenant, SystemRole::Owner, User::factory()->create(['email' => 'new@example.com']));

        $this->actingAs($this->admin)->post("/app/t/{$this->tenant->slug}/persons", ['name' => 'Нов Собственик', 'email' => 'NEW@example.com'])->assertRedirect();

        $this->assertSame($member->id, $this->inTenant($this->tenant, fn () => Person::where('name', 'Нов Собственик')->value('user_id')));
    }

    public function test_a_users_person_in_another_organization_gives_no_access_here(): void
    {
        $other = $this->createTenant(User::factory()->create());
        $this->inTenant($other, function () {
            $b = Building::factory()->create();
            $u = Unit::factory()->create(['building_id' => $b->id]);
            $p = Person::factory()->create(['email' => 'maria@example.com', 'user_id' => $this->maria->id]);
            Ownership::create(['unit_id' => $u->id, 'person_id' => $p->id]);
        });

        $this->actingAs($this->maria)->get("/app/t/{$other->slug}/portal")->assertNotFound(); // not a member there
        $this->actingAs($this->maria)->get($this->url())->assertInertia(fn (Assert $p) => $p->has('units', 1));
    }

    // ---- a member of staff who also owns a home -----------------------------------------------------------------

    /** A cashier who owns unit 5 of Блок Б, with Блок А chosen in the switcher. */
    private function cashierOwningInB(bool $onlyA = false): User
    {
        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);
        $this->inTenant($this->tenant, function () use ($cashier, $onlyA) {
            $person = Person::factory()->create(['name' => 'Касиерка', 'email' => $cashier->email, 'user_id' => $cashier->id]);
            Ownership::create(['unit_id' => $this->u5->id, 'person_id' => $person->id]);
            $onlyA && TenantMembership::where('user_id', $cashier->id)->firstOrFail()->applyBuildingScope([$this->a->id]);
        });
        $this->actingAs($cashier)->post("/app/t/{$this->tenant->slug}/active-building", ['building_id' => $this->a->id]);

        return $cashier;
    }

    public function test_staff_see_their_own_home_only_in_its_building_and_are_told_where_it_is(): void
    {
        $cashier = $this->cashierOwningInB();
        $url = "/app/t/{$this->tenant->slug}/portal";

        $this->actingAs($cashier)->get($url)->assertInertia(fn (Assert $p) => $p->has('units', 0)->where('linked', true)->where('auth.portal', false)
            ->where('elsewhere', [['id' => $this->b->id, 'name' => 'Блок Б', 'can_switch' => true]]));
        $this->actingAs($cashier)->get("$url/units/{$this->u5->id}")->assertNotFound();

        $this->actingAs($cashier)->post("/app/t/{$this->tenant->slug}/active-building", ['building_id' => $this->b->id]);
        $this->actingAs($cashier)->get($url)->assertInertia(fn (Assert $p) => $p->has('units', 1)->where('units.0.id', $this->u5->id)->where('elsewhere', [])->where('auth.portal', true));
    }

    public function test_staff_limited_to_other_buildings_are_told_they_have_no_access_to_their_homes_building(): void
    {
        $cashier = $this->cashierOwningInB(onlyA: true);

        $this->actingAs($cashier)->get("/app/t/{$this->tenant->slug}/portal")->assertInertia(fn (Assert $p) => $p->has('units', 0)
            ->where('elsewhere', [['id' => $this->b->id, 'name' => 'Блок Б', 'can_switch' => false]]));
    }

    public function test_an_owner_who_is_not_staff_is_never_told_about_other_buildings(): void
    {
        $this->actingAs($this->maria)->get("/app/t/{$this->tenant->slug}/portal")->assertInertia(fn (Assert $p) => $p->has('units', 1)->where('elsewhere', []));
    }
}
