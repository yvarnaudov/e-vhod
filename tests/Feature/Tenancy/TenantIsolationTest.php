<?php

namespace Tests\Feature\Tenancy;

use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\User;
use App\Tenancy\BelongsToTenant;
use App\Tenancy\CurrentTenant;
use App\Tenancy\TenantNotSetException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

class TenantIsolationTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    public function test_querying_a_tenant_model_without_a_tenant_throws(): void
    {
        $this->expectException(TenantNotSetException::class);

        Building::count();
    }

    public function test_creating_a_tenant_model_without_a_tenant_throws(): void
    {
        $this->expectException(TenantNotSetException::class);

        Building::factory()->create();
    }

    public function test_queries_are_scoped_to_the_current_tenant(): void
    {
        $a = $this->createTenant();
        $b = $this->createTenant();

        $this->inTenant($a, fn () => Building::factory()->count(2)->create());
        $this->inTenant($b, fn () => Building::factory()->create());

        $this->assertSame(2, $this->inTenant($a, fn () => Building::count()));
        $this->assertSame(1, $this->inTenant($b, fn () => Building::count()));
        $this->assertSame(3, app(CurrentTenant::class)->withoutTenancy(fn () => Building::count()));
    }

    public function test_tenant_id_is_assigned_automatically(): void
    {
        $a = $this->createTenant();

        $building = $this->inTenant($a, fn () => Building::factory()->create());

        $this->assertSame($a->id, $building->tenant_id);
    }

    public function test_user_cannot_open_another_tenants_pages(): void
    {
        $a = $this->createTenant($adminA = User::factory()->create());
        $b = $this->createTenant();

        $this->actingAs($adminA)->get("/app/t/{$a->slug}")->assertOk();
        $this->actingAs($adminA)->get("/app/t/{$b->slug}")->assertNotFound();
        $this->actingAs($adminA)->get('/app/t/does-not-exist')->assertNotFound();
    }

    public function test_building_uuid_from_another_tenant_returns_404_for_read_update_and_delete(): void
    {
        $a = $this->createTenant($adminA = User::factory()->create());
        $b = $this->createTenant();
        $foreign = $this->inTenant($b, fn () => Building::factory()->create());

        $this->actingAs($adminA)->get("/app/t/{$a->slug}/buildings/{$foreign->id}/details")->assertNotFound();
        $this->actingAs($adminA)->put("/app/t/{$a->slug}/buildings/{$foreign->id}", [
            'name' => 'Hacked', 'address' => 'x',
        ])->assertNotFound();
        $this->actingAs($adminA)->delete("/app/t/{$a->slug}/buildings/{$foreign->id}")->assertNotFound();

        $this->assertDatabaseHas('buildings', ['id' => $foreign->id, 'name' => $foreign->name, 'deleted_at' => null]);
    }

    public function test_building_choices_only_list_current_tenant_buildings(): void
    {
        $a = $this->createTenant($adminA = User::factory()->create());
        $b = $this->createTenant();
        $this->inTenant($a, fn () => Building::factory()->create(['name' => 'Мой блок']));
        $this->inTenant($b, fn () => Building::factory()->create(['name' => 'Чужд блок']));

        $this->actingAs($adminA)->get("/app/t/{$a->slug}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('buildingSwitcher.options', 1)
                ->where('buildingSwitcher.options.0.name', 'Мой блок'));
    }

    public function test_user_in_two_tenants_sees_only_the_current_tenants_data(): void
    {
        $user = User::factory()->create();
        $a = $this->createTenant($user);
        $b = $this->createTenant();
        $this->addMember($b, SystemRole::Manager, $user);

        $this->inTenant($a, fn () => Building::factory()->create(['name' => 'Блок А']));
        $this->inTenant($b, fn () => Building::factory()->create(['name' => 'Блок Б']));

        $this->actingAs($user)->get("/app/t/{$a->slug}")
            ->assertInertia(fn (Assert $page) => $page->has('buildingSwitcher.options', 1)->where('buildingSwitcher.options.0.name', 'Блок А'));
        $this->actingAs($user)->get("/app/t/{$b->slug}")
            ->assertInertia(fn (Assert $page) => $page->has('buildingSwitcher.options', 1)->where('buildingSwitcher.options.0.name', 'Блок Б'));
    }

    public function test_every_model_with_a_tenant_id_column_uses_the_tenant_trait(): void
    {
        $missing = [];

        foreach (glob(app_path('Models/*.php')) as $file) {
            $class = 'App\\Models\\'.basename($file, '.php');
            $model = new $class;

            if (Schema::hasColumn($model->getTable(), 'tenant_id')
                && ! defined($class.'::TENANT_UNSCOPED') // explicit, documented opt-out
                && ! in_array(BelongsToTenant::class, class_uses_recursive($class), true)) {
                $missing[] = $class;
            }
        }

        $this->assertSame([], $missing, 'Models with tenant_id must use BelongsToTenant.');
    }
}
