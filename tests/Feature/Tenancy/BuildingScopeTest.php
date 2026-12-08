<?php

namespace Tests\Feature\Tenancy;

use App\Enums\SystemRole;
use App\Models\Announcement;
use App\Models\Assembly;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Building;
use App\Models\BuildingOfficer;
use App\Models\Campaign;
use App\Models\Charge;
use App\Models\Contract;
use App\Models\Document;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FeeSchedule;
use App\Models\Fund;
use App\Models\Invitation;
use App\Models\MembershipBuilding;
use App\Models\Occupancy;
use App\Models\Ownership;
use App\Models\Payment;
use App\Models\Person;
use App\Models\Plan;
use App\Models\Role;
use App\Models\Signal;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\Unit;
use App\Models\User;
use App\Tenancy\BuildingAccess;
use App\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * Members can be limited to some buildings. Two buildings, ALPHA and BRAVO, each with a record of every kind; the
 * member is limited to ALPHA. Everything is marked with ASCII ALPHA / BRAVO so a leak is a plain string search in
 * the Inertia payload.
 */
class BuildingScopeTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private User $scoped;

    /** @var array<string, array<string, mixed>> */
    private array $d = ['ALPHA' => [], 'BRAVO' => []];

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->scoped = $this->addMember($this->tenant, SystemRole::Manager, User::factory()->create(['email' => 'scoped@example.com']));

        $this->inTenant($this->tenant, function () {
            $supplier = Supplier::create(['name' => 'Shared supplier']);

            foreach (['ALPHA', 'BRAVO'] as $name) {
                $b = Building::factory()->create(['name' => "{$name} house"]);
                $fund = Fund::where('building_id', $b->id)->where('kind', 'maintenance')->firstOrFail();
                $unit = Unit::factory()->create(['building_id' => $b->id, 'number' => $name === 'ALPHA' ? '1' : '2']);
                $owner = Person::factory()->create(['name' => "{$name} owner", 'email' => strtolower($name).'@example.com']);
                Ownership::create(['unit_id' => $unit->id, 'person_id' => $owner->id]);
                $resident = Person::factory()->create(['name' => "{$name} resident"]);
                Occupancy::create(['unit_id' => $unit->id, 'person_id' => $resident->id, 'kind' => 'tenant']);
                $officer = Person::factory()->create(['name' => "{$name} officer"]);
                BuildingOfficer::create(['building_id' => $b->id, 'person_id' => $officer->id, 'position' => 'chairman', 'valid_from' => '2026-01-01']);

                $account = BankAccount::create(['building_id' => $b->id, 'bank_name' => "{$name} Bank", 'iban' => $name === 'ALPHA' ? 'BG80BNBG96611020345678' : 'BG18RZBB91550123456789', 'account_holder' => "{$name} holder", 'is_default' => true]);
                $this->d[$name] = [
                    'building' => $b, 'fund' => $fund, 'unit' => $unit, 'owner' => $owner, 'resident' => $resident, 'officer' => $officer, 'account' => $account,
                    'schedule' => FeeSchedule::create([
                        'building_id' => $b->id, 'fund_id' => $fund->id, 'name' => "{$name} fee", 'kind' => 'maintenance', 'calc_method' => 'fixed_per_unit', 'amount_minor' => 1000,
                        'frequency' => 'monthly', 'starts_on' => '2026-01-01', 'due_day' => 10, 'applies_to' => 'all_units', 'active' => true,
                    ]),
                    'charge' => Charge::create([
                        'building_id' => $b->id, 'unit_id' => $unit->id, 'period' => '2026-01', 'description' => "{$name} charge", 'amount_minor' => 1000, 'currency' => 'EUR',
                        'due_date' => '2026-01-10', 'status' => 'open', 'paid_minor' => 0,
                    ]),
                    'payment' => Payment::create([
                        'building_id' => $b->id, 'unit_id' => $unit->id, 'amount_minor' => 500, 'unallocated_minor' => 500, 'currency' => 'EUR', 'method' => 'cash',
                        'received_on' => '2026-02-01', 'receipt_number' => $name === 'ALPHA' ? 'FIX-1' : 'FIX-2', 'reference' => "{$name} payment",
                    ]),
                    'expense' => Expense::create([
                        'building_id' => $b->id, 'fund_id' => $fund->id, 'category_id' => ExpenseCategory::firstOrFail()->id, 'supplier_id' => $supplier->id, 'amount_minor' => 700,
                        'currency' => 'EUR', 'incurred_on' => '2026-02-02', 'description' => "{$name} expense", 'status' => 'approved',
                    ]),
                    'transaction' => BankTransaction::create([
                        'bank_account_id' => $account->id, 'booked_on' => '2026-02-03', 'amount_minor' => 900, 'currency' => 'EUR', 'counterparty_name' => "{$name} payer",
                        'reference' => "{$name} transfer", 'fingerprint' => Str::random(20), 'status' => 'unmatched',
                    ]),
                    'assembly' => Assembly::create(['building_id' => $b->id, 'type' => 'regular', 'status' => 'draft', 'scheduled_at' => now()->addDays(20), 'location' => "{$name} hall"]),
                    'announcement' => Announcement::create(['building_id' => $b->id, 'title' => "{$name} news", 'body' => 'x', 'created_by' => $this->admin->id]),
                    'signal' => Signal::create(['building_id' => $b->id, 'category' => 'other', 'title' => "{$name} leak", 'priority' => 'normal', 'status' => 'new']),
                    'document' => Document::create([
                        'building_id' => $b->id, 'name' => "{$name} document", 'category' => 'other', 'visibility' => 'staff', 'path' => "tenants/x/{$name}.pdf", 'original_name' => 'a.pdf',
                        'mime' => 'application/pdf', 'size' => 10,
                    ]),
                    'contract' => Contract::create(['building_id' => $b->id, 'supplier_id' => $supplier->id, 'subject' => "{$name} contract", 'starts_on' => '2026-01-01', 'ends_on' => '2027-01-01']),
                    'campaign' => Campaign::create([
                        'building_id' => $b->id, 'fund_id' => $fund->id, 'name' => "{$name} campaign", 'calc_method' => 'split_equal', 'target_minor' => 10000, 'currency' => 'EUR', 'due_date' => '2026-12-31',
                    ]),
                ];
            }

            $this->d['ORG']['announcement'] = Announcement::create(['title' => 'ORG notice', 'body' => 'for everybody', 'created_by' => $this->admin->id]);
            $this->d['ORG']['document'] = Document::create(['name' => 'ORG document', 'category' => 'other', 'visibility' => 'staff', 'path' => 'tenants/x/org.pdf', 'original_name' => 'o.pdf', 'mime' => 'application/pdf', 'size' => 10]);
            $this->d['ORG']['loose'] = Person::factory()->create(['name' => 'LOOSE person']);   // not tied to any building yet
            $this->d['BOTH']['person'] = Person::factory()->create(['name' => 'BOTH person']);
            Ownership::create(['unit_id' => $this->d['ALPHA']['unit']->id, 'person_id' => $this->d['BOTH']['person']->id]);
            Ownership::create(['unit_id' => $this->d['BRAVO']['unit']->id, 'person_id' => $this->d['BOTH']['person']->id]);

            $this->scope($this->scoped, [$this->d['ALPHA']['building']->id]);
        });
    }

    /** @param list<string>|null $ids */
    private function scope(User $user, ?array $ids): void
    {
        $this->inTenant($this->tenant, fn () => $user->membershipFor($this->tenant)->applyBuildingScope($ids));
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    private function id(string $building, string $key): string
    {
        return $this->d[$building][$key]->id;
    }

    // ---- the lists ----------------------------------------------------------------------------------------------

    /** @return array<string, string> page => expected-visible marker */
    private function lists(): array
    {
        $a = $this->id('ALPHA', 'fund');

        return [
            '/' => 'stats', '/units' => 'ALPHA house', '/persons' => 'ALPHA owner', '/charges?period=all' => 'ALPHA house',
            '/payments' => 'ALPHA house', '/fee-schedules' => 'ALPHA fee', '/expenses' => 'ALPHA house', "/funds/{$a}" => 'ALPHA house', '/bank-accounts' => 'ALPHA Bank',
            '/assemblies' => 'ALPHA house', '/announcements' => 'ALPHA news', '/signals' => 'ALPHA leak', '/documents' => 'ALPHA document', '/contracts' => 'ALPHA contract',
            '/campaigns' => 'ALPHA campaign', '/reports/debtors' => 'ALPHA', '/reports/collection' => 'ALPHA', '/expenses/create' => 'Shared supplier',
        ];
    }

    public function test_no_list_shows_the_other_building(): void
    {
        foreach ($this->lists() as $path => $marker) {
            $response = $this->actingAs($this->scoped)->get($this->url($path));
            $response->assertOk();
            $body = $response->getContent();

            $this->assertFalse(str_contains($body, 'BRAVO'), "{$path} leaks the other building");
            $this->assertTrue(str_contains($body, $marker), "{$path} should still show the member's own building ({$marker})");
        }
    }

    public function test_an_unrestricted_member_sees_both_buildings(): void
    {
        foreach (['/', '/units', '/payments', '/signals', '/contracts', '/campaigns', '/bank-accounts'] as $path) {
            $body = $this->actingAs($this->admin)->get($this->url($path))->assertOk()->getContent();
            $this->assertStringContainsString('ALPHA', $body, $path);
            $this->assertStringContainsString('BRAVO', $body, $path);
        }
    }

    public function test_records_of_the_other_building_are_404_everywhere(): void
    {
        $b = fn (string $k) => $this->id('BRAVO', $k);
        $get = [
            "/buildings/{$b('building')}/details", "/units/{$b('unit')}", "/units/{$b('unit')}/edit", "/payments/{$b('payment')}",
            "/payments/{$b('payment')}/receipt", "/fee-schedules/{$b('schedule')}", "/fee-schedules/{$b('schedule')}/edit", "/expenses/{$b('expense')}", "/funds/{$b('fund')}",
            "/bank-accounts/{$b('account')}/edit", "/bank-accounts/{$b('account')}/transactions", "/assemblies/{$b('assembly')}", "/announcements/{$b('announcement')}",
            "/signals/{$b('signal')}", "/documents/{$b('document')}/download", "/documents/{$b('document')}/edit", "/contracts/{$b('contract')}", "/campaigns/{$b('campaign')}",
        ];
        foreach ($get as $path) {
            $this->actingAs($this->scoped)->get($this->url($path))->assertNotFound();
        }

        $this->actingAs($this->scoped)->put($this->url("/units/{$b('unit')}"), ['number' => '99'])->assertNotFound();
        $this->actingAs($this->scoped)->delete($this->url("/units/{$b('unit')}"))->assertNotFound();
        $this->actingAs($this->scoped)->post($this->url("/payments/{$b('payment')}/void"), ['reason' => 'x'])->assertNotFound();
        $this->actingAs($this->scoped)->post($this->url("/bank-transactions/{$b('transaction')}/ignore"))->assertNotFound();
        $this->actingAs($this->scoped)->post($this->url("/signals/{$b('signal')}/status"), ['status' => 'resolved'])->assertNotFound();
        $this->actingAs($this->scoped)->post($this->url("/campaigns/{$b('campaign')}/launch"))->assertNotFound();
        $this->actingAs($this->scoped)->post($this->url("/units/{$b('unit')}/ownerships"), ['person_id' => $this->id('ALPHA', 'owner')])->assertNotFound();
        $this->actingAs($this->scoped)->put($this->url("/buildings/{$b('building')}"), ['name' => 'X', 'address' => 'X', 'officers' => [], 'entrances' => [['name' => 'X']]])->assertNotFound();

        // own building is fine
        $this->actingAs($this->scoped)->get($this->url("/units/{$this->id('ALPHA', 'unit')}"))->assertOk();
        $this->actingAs($this->scoped)->get($this->url("/payments/{$this->id('ALPHA', 'payment')}"))->assertOk();
    }

    public function test_persons_follow_the_buildings_they_are_tied_to(): void
    {
        $names = fn (User $u) => collect($this->actingAs($u)->get($this->url('/persons'))->assertOk()->viewData('page')['props']['persons']['data'])->pluck('name')->sort()->values()->all();

        $this->assertSame(['ALPHA officer', 'ALPHA owner', 'ALPHA resident', 'BOTH person', 'LOOSE person'], $names($this->scoped));
        $this->assertCount(8, $names($this->admin));
    }

    public function test_the_other_buildings_data_cannot_be_referred_to_in_forms(): void
    {
        $post = fn (string $path, array $data) => $this->actingAs($this->scoped)->post($this->url($path), $data);
        $bravo = $this->d['BRAVO'];

        $post('/payments', ['unit_id' => $bravo['unit']->id, 'amount' => '5', 'method' => 'cash', 'received_on' => today()->toDateString()])->assertSessionHasErrors('unit_id');
        $post('/signals', ['building_id' => $bravo['building']->id, 'category' => 'other', 'title' => 'x'])->assertSessionHasErrors('building_id');
        $post('/contracts', [
            'building_id' => $bravo['building']->id, 'supplier_id' => Supplier::withoutGlobalScopes()->value('id'), 'subject' => 'x', 'starts_on' => '2026-01-01', 'renewal_notice_days' => 30,
        ])->assertSessionHasErrors('building_id');
        $post('/campaigns', [
            'building_id' => $bravo['building']->id, 'fund_id' => $bravo['fund']->id, 'name' => 'x', 'calc_method' => 'split_equal', 'amount' => '10', 'due_date' => '2026-12-31',
        ])->assertSessionHasErrors('building_id');
        $post('/campaigns', [
            'building_id' => $this->id('ALPHA', 'building'), 'fund_id' => $bravo['fund']->id, 'name' => 'x', 'calc_method' => 'split_equal', 'amount' => '10', 'due_date' => '2026-12-31',
        ])->assertSessionHasErrors('fund_id');
        $this->actingAs($this->scoped)->get($this->url("/reports/cash-book?building_id={$bravo['building']->id}"))->assertSessionHasErrors('building_id');
        $post("/units/{$this->id('ALPHA', 'unit')}/ownerships", ['person_id' => $bravo['owner']->id])->assertSessionHasErrors('person_id');

        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Campaign::where('name', 'x')->count() + Signal::where('title', 'x')->count() + Contract::where('subject', 'x')->count()));
    }

    public function test_the_member_can_work_in_their_own_building(): void
    {
        $alpha = $this->d['ALPHA'];

        $this->actingAs($this->scoped)->post($this->url('/signals'), ['building_id' => $alpha['building']->id, 'category' => 'other', 'priority' => 'normal', 'title' => 'New one'])->assertSessionHasNoErrors()->assertRedirect();
        $this->actingAs($this->scoped)->post($this->url('/payments'), ['unit_id' => $alpha['unit']->id, 'amount' => '5', 'method' => 'cash', 'received_on' => today()->toDateString()])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->actingAs($this->scoped)->post($this->url('/campaigns'), [
            'building_id' => $alpha['building']->id, 'fund_id' => $alpha['fund']->id, 'name' => 'Roof', 'calc_method' => 'split_equal', 'amount' => '10', 'due_date' => '2026-12-31',
        ])->assertSessionHasNoErrors()->assertRedirect();
    }

    public function test_organization_wide_pages_and_building_creation_are_closed(): void
    {
        foreach (['/members', '/roles', '/settings', '/audit-log'] as $path) {
            $this->actingAs($this->scoped)->get($this->url($path))->assertForbidden();
        }
        $this->actingAs($this->scoped)->post($this->url('/buildings'), ['name' => 'New'])->assertForbidden();
        $this->actingAs($this->scoped)->delete($this->url("/buildings/{$this->id('ALPHA', 'building')}"))->assertForbidden();
        $this->actingAs($this->scoped)->post($this->url('/members/invite'), ['email' => 'x@example.com', 'role_id' => 'x'])->assertForbidden();

        $this->actingAs($this->admin)->get($this->url('/members'))->assertOk();
    }

    public function test_organization_wide_announcements_and_documents_are_readable_but_not_editable(): void
    {
        $org = $this->d['ORG'];

        $this->actingAs($this->scoped)->get($this->url('/announcements'))->assertSee('ORG notice', false);
        $this->actingAs($this->scoped)->get($this->url('/documents'))->assertSee('ORG document', false);

        $this->actingAs($this->scoped)->put($this->url("/announcements/{$org['announcement']->id}"), ['title' => 'Hijack', 'body' => 'x'])->assertForbidden();
        $this->actingAs($this->scoped)->delete($this->url("/announcements/{$org['announcement']->id}"))->assertForbidden();
        $this->actingAs($this->scoped)->delete($this->url("/documents/{$org['document']->id}"))->assertForbidden();

        // and cannot publish new organization-wide ones
        $this->actingAs($this->scoped)->post($this->url('/announcements'), ['title' => 'For all', 'body' => 'x'])->assertSessionHasErrors('building_id');
        $this->actingAs($this->scoped)->post($this->url('/announcements'), ['title' => 'Mine', 'body' => 'x', 'building_id' => $this->id('ALPHA', 'building')])->assertSessionHasNoErrors();
    }

    public function test_a_restricted_member_with_no_buildings_sees_nothing(): void
    {
        $this->scope($this->scoped, []);

        $this->actingAs($this->scoped)->get($this->url('/units'))->assertOk()->assertInertia(fn (Assert $p) => $p->has('units.data', 0));
        $this->actingAs($this->scoped)->get($this->url('/'))->assertOk()->assertInertia(fn (Assert $p) => $p->has('buildingSwitcher.options', 0)->missing('stats.buildings'));

        // deleting the only building they were limited to does not widen the scope (restricted is a flag, not "empty = all")
        $this->scope($this->scoped, [$this->id('ALPHA', 'building')]);
        $this->inTenant($this->tenant, fn () => Building::find($this->id('ALPHA', 'building'))->forceDelete());
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => MembershipBuilding::count()));
        $this->assertTrue($this->inTenant($this->tenant, fn () => $this->scoped->membershipFor($this->tenant)->restricted));
        $this->actingAs($this->scoped)->get($this->url('/'))->assertOk()->assertInertia(fn (Assert $p) => $p->has('buildingSwitcher.options', 0));
    }

    public function test_the_dashboard_and_limits_count_the_right_things(): void
    {
        $this->actingAs($this->scoped)->get($this->url('/'))->assertInertia(fn (Assert $p) => $p->where('stats.open_signals', 1));
        $this->actingAs($this->admin)->get($this->url('/'))->assertInertia(fn (Assert $p) => $p->where('stats.open_signals', 2));

        // the plan's building limit is about the whole organization, not what this member sees
        $this->tenant->update(['plan_id' => Plan::where('code', 'free')->value('id')]);
        $this->scope($this->admin, null);
        $this->actingAs($this->admin)->get($this->url('/'))->assertInertia(fn (Assert $p) => $p->where('buildingSwitcher.can.add', false)->where('buildingSwitcher.limit_message', fn ($v) => $v !== null));
    }

    public function test_system_contexts_are_not_restricted(): void
    {
        $access = app(BuildingAccess::class);
        $access->restrictTo([$this->id('ALPHA', 'building')]);
        app(CurrentTenant::class)->set($this->tenant); // what IdentifyTenant does for a request

        $this->assertSame(1, Building::count());
        $this->assertSame(2, $this->inTenant($this->tenant, fn () => Building::count()), 'CurrentTenant::run acts as the organization');
        $this->assertSame(1, Building::count());
        $this->assertSame(2, $access->lifted(fn () => Building::count()));

        $access->restrictTo(null);
    }

    /** The guard for future models: a table with a building_id must be narrowed for limited members (or be exempt on purpose). */
    public function test_every_model_with_a_building_id_is_registered_for_the_building_scope(): void
    {
        $exempt = [MembershipBuilding::class]; // it IS the scope
        $missing = [];

        foreach (glob(app_path('Models/*.php')) as $file) {
            $class = 'App\\Models\\'.basename($file, '.php');
            $model = new $class;

            if (! $model instanceof Model || ! Schema::hasColumn($model->getTable(), 'building_id')) {
                continue;
            }

            if (! array_key_exists($class, BuildingAccess::DIRECT) && ! in_array($class, $exempt, true)) {
                $missing[] = $class;
            }
        }

        $this->assertSame([], $missing, 'Register these in BuildingAccess::DIRECT so limited members cannot see other buildings.');
    }

    // ---- managing the scope -------------------------------------------------------------------------------------

    private function membership(User $u): TenantMembership
    {
        return $this->inTenant($this->tenant, fn () => TenantMembership::where('user_id', $u->id)->firstOrFail());
    }

    public function test_an_admin_sets_and_changes_a_members_scope(): void
    {
        $m = $this->membership($this->scoped);
        $alpha = $this->id('ALPHA', 'building');
        $bravo = $this->id('BRAVO', 'building');
        $put = fn (array $o) => $this->actingAs($this->admin)->put($this->url("/members/{$m->id}"), ['role_id' => $m->role_id, 'status' => 'active', ...$o]);

        $put(['restricted' => true, 'building_ids' => [$alpha, $bravo]])->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing([$alpha, $bravo], $m->fresh()->scopedBuildingIds());

        $linkId = $this->inTenant($this->tenant, fn () => MembershipBuilding::where('building_id', $alpha)->value('id'));
        $put(['restricted' => true, 'building_ids' => [$alpha]])->assertSessionHasNoErrors();
        $this->assertSame([$alpha], $m->fresh()->scopedBuildingIds());
        $this->assertSame($linkId, $this->inTenant($this->tenant, fn () => MembershipBuilding::where('building_id', $alpha)->value('id')), 'unchanged links are kept, not recreated');

        $put(['restricted' => true, 'building_ids' => []])->assertSessionHasErrors('building_ids');
        $this->assertSame([$alpha], $m->fresh()->scopedBuildingIds());

        // a plain role/status change keeps the scope
        $this->actingAs($this->admin)->put($this->url("/members/{$m->id}"), ['role_id' => $m->role_id, 'status' => 'active'])->assertSessionHasNoErrors();
        $this->assertSame([$alpha], $m->fresh()->scopedBuildingIds());

        $put(['restricted' => false])->assertSessionHasNoErrors();
        $this->assertNull($m->fresh()->scopedBuildingIds());
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => MembershipBuilding::count()));
    }

    public function test_only_buildings_of_this_organization_can_be_chosen(): void
    {
        $other = $this->createTenant();
        $foreign = $this->inTenant($other, fn () => Building::factory()->create());
        $m = $this->membership($this->scoped);

        $this->actingAs($this->admin)->put($this->url("/members/{$m->id}"), ['role_id' => $m->role_id, 'status' => 'active', 'restricted' => true, 'building_ids' => [$foreign->id]])
            ->assertSessionHasErrors('building_ids.0');
    }

    public function test_an_invitation_carries_the_scope_to_the_new_member(): void
    {
        $role = $this->inTenant($this->tenant, fn () => Role::where('key', 'manager')->firstOrFail());
        $alpha = $this->id('ALPHA', 'building');

        $this->actingAs($this->admin)->post($this->url('/members/invite'), ['email' => 'new@example.com', 'role_id' => $role->id, 'restricted' => true, 'building_ids' => [$alpha]])
            ->assertSessionHasNoErrors();
        $invitation = $this->inTenant($this->tenant, fn () => Invitation::where('email', 'new@example.com')->firstOrFail());
        $this->assertTrue($invitation->restricted);

        $this->actingAs($this->admin)->post($this->url("/invitations/{$invitation->id}/resend"))->assertSessionHasNoErrors();
        $token = $this->inTenant($this->tenant, fn () => Invitation::where('email', 'new@example.com')->firstOrFail());
        $this->assertTrue($token->restricted, 'resending keeps the scope');

        $new = User::factory()->create(['email' => 'new@example.com']);
        $fresh = Invitation::issue('new@example.com', $role, $this->admin, [$alpha]);
        $this->actingAs($new)->post(route('invitations.accept', ['token' => $fresh->plain_token]))->assertRedirect();

        $this->assertSame([$alpha], $this->membership($new)->scopedBuildingIds());
        // (a fresh instance, as the next real request would have: the accepting one memoised its then-empty permissions)
        $this->actingAs(User::find($new->id))->get($this->url('/units'))->assertOk()->assertDontSee('BRAVO', false);
    }

    public function test_the_last_unrestricted_administrator_cannot_be_limited(): void
    {
        $adminMembership = $this->membership($this->admin);
        $alpha = $this->id('ALPHA', 'building');

        $this->actingAs($this->admin)->put($this->url("/members/{$adminMembership->id}"), [
            'role_id' => $adminMembership->role_id, 'status' => 'active', 'restricted' => true, 'building_ids' => [$alpha],
        ])->assertSessionHasErrors('membership');
        $this->assertNull($adminMembership->fresh()->scopedBuildingIds());

        // a restricted second administrator does not count as someone who can administer
        $second = $this->addMember($this->tenant, SystemRole::Admin, User::factory()->create());
        $this->scope($second, [$alpha]);
        $this->actingAs($this->admin)->put($this->url("/members/{$adminMembership->id}"), ['role_id' => $this->membership($this->scoped)->role_id, 'status' => 'active'])->assertSessionHasErrors('membership');
    }

    public function test_other_tenants_are_unaffected(): void
    {
        $other = $this->createTenant($otherAdmin = User::factory()->create());
        $this->inTenant($other, fn () => Building::factory()->create(['name' => 'OTHER house']));

        $this->actingAs($otherAdmin)->get("/app/t/{$other->slug}")->assertOk()->assertSee('OTHER house', false)->assertDontSee('ALPHA', false);
        $this->actingAs($this->scoped)->get($this->url('/'))->assertDontSee('OTHER', false);
    }
}
