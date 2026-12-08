<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Privacy\PrivacyService;
use App\Enums\SystemRole;
use App\Models\AuditLog;
use App\Models\Building;
use App\Models\BuildingOfficer;
use App\Models\Charge;
use App\Models\Invitation;
use App\Models\Occupancy;
use App\Models\Ownership;
use App\Models\Payment;
use App\Models\Person;
use App\Models\Plan;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\Unit;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** M7: the change journal (audit.view) and the GDPR tools (privacy.manage). */
class AuditAndPrivacyTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private Building $building;

    private Unit $unit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create(['name' => 'Админ Админов']));
        $this->tenant->update(['plan_id' => Plan::where('code', 'paid')->value('id')]);
        $this->inTenant($this->tenant, function () {
            $this->building = Building::factory()->create();
            $this->unit = Unit::factory()->create(['building_id' => $this->building->id, 'number' => '4']);
        });
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    private function logs(array $where = [])
    {
        return $this->inTenant($this->tenant, fn () => AuditLog::where($where)->orderBy('created_at')->orderBy('id')->get());
    }

    // ---- journal ----------------------------------------------------------------------------------------------

    public function test_changes_are_journaled_with_who_what_and_old_new_values(): void
    {
        $this->actingAs($this->admin)->post($this->url('/persons'), ['name' => 'Мария Иванова', 'phone' => '0888111222'])->assertRedirect();
        $person = $this->inTenant($this->tenant, fn () => Person::where('name', 'Мария Иванова')->firstOrFail());
        $this->actingAs($this->admin)->put($this->url("/persons/{$person->id}"), ['name' => 'Мария Петрова', 'phone' => '0888999000'])->assertRedirect();

        [$created, $updated] = $this->logs(['auditable_id' => $person->id])->all();

        $this->assertSame(['created', $this->admin->id, 'Админ Админов', 'person'], [$created->action, $created->user_id, $created->user_name, $created->auditable_type]);
        $this->assertSame('Мария Иванова', $created->label);
        $this->assertSame('updated', $updated->action);
        $this->assertSame('Мария Иванова', $updated->old_values['name']);
        $this->assertSame('Мария Петрова', $updated->new_values['name']);
        $this->assertSame(['name', 'phone'], array_keys($updated->old_values), 'only changed attributes are stored');
        $this->assertSame('•••', $updated->new_values['phone'], 'personal contact data is masked in the journal');
        $this->assertArrayNotHasKey('updated_at', $updated->new_values);
    }

    public function test_noise_only_updates_and_ignored_models_do_not_create_entries(): void
    {
        $charge = $this->inTenant($this->tenant, fn () => Charge::create([
            'building_id' => $this->building->id, 'unit_id' => $this->unit->id, 'period' => '2026-03', 'description' => 'Вноска', 'amount_minor' => 1000,
            'currency' => 'EUR', 'due_date' => '2026-03-10', 'status' => 'open',
        ]));
        $this->assertCount(0, $this->logs(['auditable_type' => 'charge']), 'generated charges are not journaled on creation');

        $this->inTenant($this->tenant, fn () => $charge->update(['paid_minor' => 500, 'status' => 'partial']));
        $this->assertCount(0, $this->logs(['auditable_type' => 'charge']), 'payment allocation churn is ignored');

        $this->inTenant($this->tenant, fn () => $charge->update(['status' => 'void', 'void_reason' => 'Грешка']));
        $this->assertSame('Грешка', $this->logs(['auditable_type' => 'charge'])->first()->new_values['void_reason']);
    }

    public function test_deleting_and_permission_changes_are_journaled(): void
    {
        $role = $this->inTenant($this->tenant, fn () => Role::create(['key' => 'custom', 'name' => 'Помощник', 'is_system' => false]));
        $this->actingAs($this->admin)->put($this->url("/roles/{$role->id}"), ['name' => 'Помощник', 'permissions' => ['units.view', 'persons.view']])->assertRedirect();
        $this->actingAs($this->admin)->put($this->url("/roles/{$role->id}"), ['name' => 'Помощник', 'permissions' => ['units.view']])->assertRedirect();

        $changes = $this->logs(['action' => 'permissions_changed']);
        $this->assertCount(2, $changes);
        $this->assertSame(['permissions' => ['persons.view', 'units.view']], $changes[0]->new_values);
        $this->assertSame(['permissions' => ['units.view']], $changes[1]->new_values);

        $this->actingAs($this->admin)->delete($this->url("/roles/{$role->id}"))->assertRedirect();
        $this->assertSame('deleted', $this->logs(['auditable_type' => 'role'])->last()->action);
    }

    public function test_the_journal_is_append_only_and_tenant_scoped(): void
    {
        $this->inTenant($this->tenant, fn () => Person::factory()->create());
        $entry = $this->logs()->first();

        $this->expectException(\LogicException::class);
        $this->inTenant($this->tenant, fn () => $entry->update(['label' => 'x']));
    }

    public function test_viewer_needs_the_permission_filters_and_never_shows_other_organizations(): void
    {
        $this->inTenant($this->tenant, fn () => Person::factory()->create(['name' => 'Видим']));
        $other = $this->createTenant(User::factory()->create());
        $this->inTenant($other, fn () => Person::factory()->create(['name' => 'Чужд']));

        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);
        $board = $this->addMember($this->tenant, SystemRole::Board);

        $this->actingAs($cashier)->get($this->url('/audit-log'))->assertForbidden();

        $labels = fn (array $q = []) => collect($this->actingAs($board)->get($this->url('/audit-log?'.http_build_query($q)))->assertOk()->viewData('page')['props']['entries']['data'])->pluck('label')->all();

        $this->assertContains('Видим', $labels());
        $this->assertNotContains('Чужд', $labels());
        $this->assertSame(['Видим'], $labels(['q' => 'Видим']));
        $this->assertSame([], $labels(['type' => 'payment', 'q' => 'Видим']));
        $this->assertSame([], $labels(['to' => '2000-01-01']));

        $this->actingAs($board)->get($this->url('/audit-log'))->assertInertia(fn (Assert $p) => $p->component('Tenant/Audit/Index'));
    }

    public function test_retention_prunes_only_old_entries_of_organizations_that_set_it(): void
    {
        $other = $this->createTenant(User::factory()->create());
        $old = fn (Tenant $t) => $this->inTenant($t, function () {
            Person::factory()->create();
            DB::table('audit_logs')->where('tenant_id', app(CurrentTenant::class)->id())->update(['created_at' => now()->subMonths(30)]);
            Person::factory()->create();
        });
        $old($this->tenant);
        $old($other);

        $this->artisan('audit:prune')->assertSuccessful();
        $persons = fn (Tenant $t) => $this->inTenant($t, fn () => AuditLog::where('auditable_type', 'person')->count());
        $this->assertSame(2, $persons($this->tenant), 'nothing configured: nothing deleted');

        $this->tenant->update(['settings' => ['audit_retention_months' => 24]]);
        $this->artisan('audit:prune')->assertSuccessful();
        $this->assertSame(1, $persons($this->tenant));
        $this->assertSame(2, $persons($other), 'another organization without the setting keeps everything');
    }

    public function test_retention_setting_is_validated_and_clearable(): void
    {
        $save = fn (mixed $v) => $this->actingAs($this->admin)->put($this->url('/settings'), ['name' => 'Орг', 'audit_retention_months' => $v]);

        $save(3)->assertSessionHasErrors('audit_retention_months');
        $save(36)->assertSessionHasNoErrors();
        $this->assertSame(36, $this->tenant->fresh()->settings['audit_retention_months']);
        $save('')->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('audit_retention_months', $this->tenant->fresh()->settings ?? []);
    }

    // ---- consent ----------------------------------------------------------------------------------------------

    public function test_consent_is_recorded_kept_and_withdrawn(): void
    {
        $this->actingAs($this->admin)->post($this->url('/persons'), ['name' => 'Иван', 'consent' => true])->assertRedirect();
        $person = $this->inTenant($this->tenant, fn () => Person::firstOrFail());
        $given = $person->gdpr_consent_at;
        $this->assertNotNull($given);

        $this->travel(2)->days();
        $this->actingAs($this->admin)->put($this->url("/persons/{$person->id}"), ['name' => 'Иван', 'consent' => true])->assertRedirect();
        $this->assertEquals($given, $person->fresh()->gdpr_consent_at, 'saving again does not move the consent date');

        $this->actingAs($this->admin)->put($this->url("/persons/{$person->id}"), ['name' => 'Иван', 'consent' => false])->assertRedirect();
        $this->assertNull($person->fresh()->gdpr_consent_at);
    }

    // ---- export / anonymise -----------------------------------------------------------------------------------

    private function personWithHistory(): Person
    {
        return $this->inTenant($this->tenant, function () {
            $person = Person::factory()->create(['name' => 'Стоян Стоянов', 'email' => 'stoyan@example.com', 'phone' => '0877000111', 'notes' => 'позвъни вечер', 'gdpr_consent_at' => now()]);
            Ownership::create(['unit_id' => $this->unit->id, 'person_id' => $person->id, 'valid_to' => now()->subMonth()]);
            Payment::create([
                'building_id' => $this->building->id, 'unit_id' => $this->unit->id, 'payer_person_id' => $person->id, 'amount_minor' => 2500, 'currency' => 'EUR',
                'method' => 'cash', 'received_on' => '2026-02-01', 'receipt_number' => '2026-000001',
            ]);

            return $person;
        });
    }

    public function test_export_contains_everything_held_about_the_person_and_is_journaled(): void
    {
        $person = $this->personWithHistory();

        $response = $this->actingAs($this->admin)->get($this->url("/persons/{$person->id}/export"))->assertOk();
        $data = json_decode($response->streamedContent(), true);

        $this->assertSame('Стоян Стоянов', $data['person']['name']);
        $this->assertSame('stoyan@example.com', $data['person']['email']);
        $this->assertCount(1, $data['ownerships']);
        $this->assertSame('2026-000001', $data['payments_made'][0]['receipt_number']);
        $this->assertSame(25.0, (float) $data['payments_made'][0]['amount']);
        $this->assertNotEmpty($data['journal_entries']);
        $this->assertSame('person_exported', $this->logs(['action' => 'person_exported'])->first()->action);
    }

    public function test_anonymise_removes_identity_keeps_history_and_scrubs_the_journal(): void
    {
        $person = $this->personWithHistory();
        $this->actingAs($this->admin)->put($this->url("/persons/{$person->id}"), ['name' => 'Стоян Стоянов', 'email' => 'stoyan@example.com'])->assertRedirect();
        $portalUser = $this->addMember($this->tenant, SystemRole::Owner, User::factory()->create(['email' => 'stoyan@example.com']));
        $this->inTenant($this->tenant, function () use ($person, $portalUser) {
            $person->forceFill(['user_id' => $portalUser->id])->saveQuietly();
            Invitation::issue('stoyan@example.com', Role::where('key', 'owner')->first(), $this->admin);
        });

        $this->actingAs($this->admin)->post($this->url("/persons/{$person->id}/anonymise"))->assertSessionHas('success');

        $p = $this->inTenant($this->tenant, fn () => Person::findOrFail($person->id));
        $this->assertSame(PrivacyService::ANONYMOUS_NAME, $p->name);
        $this->assertNull($p->email);
        $this->assertNull($p->phone);
        $this->assertNull($p->notes);
        $this->assertNull($p->user_id);
        $this->assertNull($p->gdpr_consent_at);
        $this->assertNotNull($p->anonymised_at);

        // History stays, without a name; the portal login and open invitation are gone; the account itself is untouched.
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => Ownership::where('person_id', $p->id)->count()));
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => Payment::where('payer_person_id', $p->id)->count()));
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => TenantMembership::where('user_id', $portalUser->id)->count()));
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Invitation::count()));
        $this->assertNotNull(User::find($portalUser->id));

        // No trace of the old name/e-mail anywhere in this person's journal entries.
        $entries = $this->logs(['auditable_type' => 'person', 'auditable_id' => $p->id]);
        $this->assertGreaterThan(1, $entries->count());
        $this->assertStringNotContainsString('Стоян', json_encode($entries->toArray(), JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('stoyan@', json_encode($entries->toArray(), JSON_UNESCAPED_UNICODE));
        $this->assertSame('person_anonymised', $entries->last()->action);

        // Locked afterwards.
        $this->actingAs($this->admin)->get($this->url("/persons/{$p->id}/edit"))->assertForbidden();
        $this->actingAs($this->admin)->put($this->url("/persons/{$p->id}"), ['name' => 'Пак'])->assertForbidden();
        $this->actingAs($this->admin)->post($this->url("/persons/{$p->id}/anonymise"))->assertSessionHas('error');
    }

    public function test_people_with_an_active_role_cannot_be_anonymised(): void
    {
        $owner = $this->inTenant($this->tenant, function () {
            $p = Person::factory()->create(['name' => 'Текущ Собственик']);
            Ownership::create(['unit_id' => $this->unit->id, 'person_id' => $p->id]);

            return $p;
        });
        $resident = $this->inTenant($this->tenant, function () {
            $p = Person::factory()->create(['name' => 'Текущ Обитател']);
            Occupancy::create(['unit_id' => $this->unit->id, 'person_id' => $p->id, 'kind' => 'tenant']);

            return $p;
        });
        $officer = $this->inTenant($this->tenant, function () {
            $p = Person::factory()->create(['name' => 'Председател']);
            BuildingOfficer::create(['building_id' => $this->building->id, 'person_id' => $p->id, 'position' => 'chairman']);

            return $p;
        });

        foreach ([$owner, $resident, $officer] as $person) {
            $this->actingAs($this->admin)->post($this->url("/persons/{$person->id}/anonymise"))->assertSessionHas('error');
            $this->assertNull($person->fresh()->anonymised_at);
        }

        // Ending the ownership lifts the block.
        $this->inTenant($this->tenant, fn () => Ownership::where('person_id', $owner->id)->update(['valid_to' => now()->subDay()]));
        $this->actingAs($this->admin)->post($this->url("/persons/{$owner->id}/anonymise"))->assertSessionHas('success');
    }

    public function test_privacy_tools_need_their_own_permission_and_stay_inside_the_organization(): void
    {
        $person = $this->personWithHistory();
        $manager = $this->addMember($this->tenant, SystemRole::Manager); // persons.manage but not privacy.manage

        $this->actingAs($manager)->get($this->url("/persons/{$person->id}/export"))->assertForbidden();
        $this->actingAs($manager)->post($this->url("/persons/{$person->id}/anonymise"))->assertForbidden();

        $other = $this->createTenant($otherAdmin = User::factory()->create());
        $this->actingAs($otherAdmin)->get("/app/t/{$other->slug}/persons/{$person->id}/export")->assertNotFound();
        $this->actingAs($otherAdmin)->post("/app/t/{$other->slug}/persons/{$person->id}/anonymise")->assertNotFound();
    }

    public function test_privacy_notice_is_public(): void
    {
        $this->get('/app/privacy')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Privacy'));
    }
}
