<?php

namespace Tests\Feature\Tenancy;

use App\Enums\SystemRole;
use App\Models\Assembly;
use App\Models\Building;
use App\Models\Document;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantEntitlementOverride;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

class DocumentsTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private Building $building;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->building = $this->inTenant($this->tenant, fn () => Building::factory()->create());
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    private function upload(array $o = [], ?UploadedFile $file = null, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->admin)->post($this->url('/documents'), [
            'name' => 'Правилник', 'category' => 'regulation', 'visibility' => 'staff', 'building_id' => $this->building->id,
            'file' => $file ?? UploadedFile::fake()->create('pravilnik.pdf', 120, 'application/pdf'), ...$o,
        ]);
    }

    private function document(): Document
    {
        return $this->inTenant($this->tenant, fn () => Document::latest('created_at')->latest('id')->firstOrFail());
    }

    public function test_upload_stores_the_file_in_a_tenant_folder_with_metadata(): void
    {
        $this->upload()->assertRedirect($this->url('/documents'))->assertSessionHas('success');

        $d = $this->document();
        $this->assertTrue(Str::isUuid($d->id));
        $this->assertStringStartsWith("tenants/{$this->tenant->id}/documents/", $d->path);
        Storage::disk('local')->assertExists($d->path);
        $this->assertSame(['Правилник', 'regulation', 'staff', 'pravilnik.pdf'], [$d->name, $d->category->value, $d->visibility->value, $d->original_name]);
        $this->assertSame($this->admin->id, $d->uploaded_by);
        $this->assertSame($this->building->id, $d->building_id);
    }

    public function test_validation_and_isolation_of_references(): void
    {
        $other = $this->createTenant();
        $foreignBuilding = $this->inTenant($other, fn () => Building::factory()->create());

        $this->upload(file: UploadedFile::fake()->create('virus.exe', 10))->assertSessionHasErrors('file');
        $this->upload(file: UploadedFile::fake()->create('huge.pdf', 11000, 'application/pdf'))->assertSessionHasErrors('file');
        $this->upload(['name' => ''])->assertSessionHasErrors('name');
        $this->upload(['visibility' => 'everyone'])->assertSessionHasErrors('visibility');
        $this->upload(['building_id' => $foreignBuilding->id])->assertSessionHasErrors('building_id');
        $this->upload(['target_type' => 'assembly'])->assertSessionHasErrors('target_id');
        $this->upload(['target_type' => 'moon', 'target_id' => Str::uuid()->toString()])->assertSessionHasErrors('target_type');

        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Document::count()));
    }

    public function test_documents_can_be_attached_to_an_assembly_of_this_tenant_only(): void
    {
        $assembly = $this->inTenant($this->tenant, fn () => Assembly::create(['building_id' => $this->building->id, 'type' => 'regular', 'scheduled_at' => '2026-06-15 18:00', 'location' => 'x']));
        $other = $this->createTenant();
        $foreign = $this->inTenant($other, fn () => Assembly::create(['building_id' => Building::factory()->create()->id, 'type' => 'regular', 'scheduled_at' => '2026-06-15 18:00', 'location' => 'x']));

        $this->upload(['building_id' => null, 'target_type' => 'assembly', 'target_id' => $assembly->id, 'category' => 'protocol'])
            ->assertRedirect($this->url("/assemblies/{$assembly->id}"));

        $d = $this->document();
        $this->assertSame(['assembly', $assembly->id, $this->building->id], [$d->documentable_type, $d->documentable_id, $d->building_id]); // building taken from the assembly

        $this->upload(['target_type' => 'assembly', 'target_id' => $foreign->id])->assertStatus(422);
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => Document::count()));

        $this->actingAs($this->admin)->get($this->url("/assemblies/{$assembly->id}"))
            ->assertInertia(fn (Assert $p) => $p->has('documents', 1)->where('documents.0.name', 'Правилник')->where('can_documents.manage', true));
        $this->actingAs($this->admin)->get($this->url('/documents?scope=library'))->assertInertia(fn (Assert $p) => $p->has('documents.data', 0));
        $this->actingAs($this->admin)->get($this->url('/documents'))->assertInertia(fn (Assert $p) => $p->has('documents.data', 1));
    }

    public function test_edit_delete_and_download(): void
    {
        $this->upload();
        $d = $this->document();

        $this->actingAs($this->admin)->put($this->url("/documents/{$d->id}"), ['name' => 'Нов правилник', 'category' => 'contract', 'visibility' => 'owners', 'building_id' => null])->assertSessionHasNoErrors();
        $this->assertSame(['Нов правилник', 'contract', 'owners', null], [$d->fresh()->name, $d->fresh()->category->value, $d->fresh()->visibility->value, $d->fresh()->building_id]);

        $this->actingAs($this->admin)->get($this->url("/documents/{$d->id}/download"))->assertOk()->assertDownload('pravilnik.pdf');

        $this->actingAs($this->admin)->delete($this->url("/documents/{$d->id}"))->assertSessionHas('success');
        Storage::disk('local')->assertMissing($d->path);
        $this->assertModelMissing($d);
        $this->actingAs($this->admin)->get($this->url("/documents/{$d->id}/download"))->assertNotFound();
    }

    public function test_list_filters(): void
    {
        $this->upload(['name' => 'Договор асансьор', 'category' => 'contract']);
        $this->upload(['name' => 'Протокол ОС', 'category' => 'protocol', 'building_id' => null]);

        $get = fn (string $q) => $this->actingAs($this->admin)->get($this->url("/documents$q"));
        $get('')->assertInertia(fn (Assert $p) => $p->has('documents.data', 2));
        $get('?category=contract')->assertInertia(fn (Assert $p) => $p->has('documents.data', 1)->where('documents.data.0.name', 'Договор асансьор'));
        $get("?building={$this->building->id}")->assertInertia(fn (Assert $p) => $p->has('documents.data', 1));
        $get('?q=Протокол')->assertInertia(fn (Assert $p) => $p->has('documents.data', 1));
    }

    public function test_the_storage_limit_of_the_plan_is_enforced(): void
    {
        TenantEntitlementOverride::create(['tenant_id' => $this->tenant->id, 'key' => 'storage_mb', 'value' => 1]);

        $this->upload(file: UploadedFile::fake()->create('a.pdf', 600, 'application/pdf'))->assertSessionHasNoErrors();
        $this->upload(file: UploadedFile::fake()->create('b.pdf', 600, 'application/pdf'))->assertSessionHasErrors('file');
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => Document::count()));

        // Unlimited again -> fine.
        TenantEntitlementOverride::where('key', 'storage_mb')->update(['value' => null]);
        $this->upload(file: UploadedFile::fake()->create('c.pdf', 600, 'application/pdf'))->assertSessionHasNoErrors();
    }

    public function test_visibility_decides_what_portal_roles_may_download(): void
    {
        $this->upload(['name' => 'Вътрешен', 'visibility' => 'staff']);
        $staff = $this->document();
        $this->upload(['name' => 'За собственици', 'visibility' => 'owners']);
        $owners = $this->document();
        $this->upload(['name' => 'За всички', 'visibility' => 'residents']);
        $residents = $this->document();

        // The portal (M6) will give owners and residents the documents.view permission; visibility then narrows what they see.
        foreach (['owner', 'resident'] as $key) {
            $role = $this->inTenant($this->tenant, fn () => Role::where('key', $key)->firstOrFail());
            $this->inTenant($this->tenant, fn () => $role->permissions()->create(['permission' => 'documents.view']));
        }
        $owner = $this->addMember($this->tenant, SystemRole::Owner);
        $resident = $this->addMember($this->tenant, SystemRole::Resident);
        $dl = fn (User $u, Document $d) => $this->actingAs($u)->get($this->url("/documents/{$d->id}/download"));

        $dl($owner, $staff)->assertNotFound();
        $dl($owner, $owners)->assertOk();
        $dl($owner, $residents)->assertOk();
        $dl($resident, $owners)->assertNotFound();
        $dl($resident, $residents)->assertOk();

        $this->actingAs($owner)->get($this->url('/documents'))->assertInertia(fn (Assert $p) => $p->has('documents.data', 2));
        $this->actingAs($resident)->get($this->url('/documents'))->assertInertia(fn (Assert $p) => $p->has('documents.data', 1)->where('documents.data.0.name', 'За всички'));
        $this->actingAs($this->admin)->get($this->url('/documents'))->assertInertia(fn (Assert $p) => $p->has('documents.data', 3));
    }

    public function test_permissions_and_tenant_isolation(): void
    {
        $this->upload();
        $d = $this->document();
        $board = $this->addMember($this->tenant, SystemRole::Board);        // documents.view
        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);    // no documents rights
        $manager = $this->addMember($this->tenant, SystemRole::Manager);    // documents.manage

        $this->actingAs($board)->get($this->url('/documents'))->assertOk();
        $this->actingAs($board)->get($this->url("/documents/{$d->id}/download"))->assertOk();
        $this->upload(as: $board)->assertForbidden();
        $this->actingAs($board)->delete($this->url("/documents/{$d->id}"))->assertForbidden();
        $this->actingAs($cashier)->get($this->url('/documents'))->assertForbidden();
        $this->upload(as: $manager)->assertRedirect();

        $other = $this->createTenant($otherAdmin = User::factory()->create());
        $this->actingAs($otherAdmin)->get("/app/t/{$other->slug}/documents/{$d->id}/download")->assertNotFound();
        $this->actingAs($otherAdmin)->delete("/app/t/{$other->slug}/documents/{$d->id}")->assertNotFound();
        $this->actingAs($otherAdmin)->get("/app/t/{$other->slug}/documents/{$d->id}/edit")->assertNotFound();
        Storage::disk('local')->assertExists($d->path);
    }
}
