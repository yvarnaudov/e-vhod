<?php

namespace App\Providers;

use App\Enums\Permission;
use App\Models\Building;
use App\Models\Person;
use App\Models\User;
use App\Tenancy\BuildingAccess;
use App\Tenancy\BuildingScope;
use App\Tenancy\CurrentTenant;
use App\Tenancy\PersonScope;
use App\Tenancy\ThroughParentScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped: a fresh instance per request / queued job, never leaking between them.
        $this->app->scoped(CurrentTenant::class);
        $this->app->scoped(BuildingAccess::class);
    }

    public function boot(): void
    {
        Vite::prefetch(concurrency: 3);

        $this->registerBuildingScopes();

        Model::preventLazyLoading(! $this->app->isProduction());

        Password::defaults(fn () => Password::min(8)->letters()->numbers());

        // One gate per permission key: Gate::allows('buildings.manage'), $user->can(...), @can in Vue via auth.can.
        foreach (Permission::cases() as $permission) {
            Gate::define($permission->value, fn (User $user) => $user->hasPermission($permission));
        }
    }

    /** The second tenancy layer: members limited to some buildings only see those (see BuildingAccess). */
    private function registerBuildingScopes(): void
    {
        foreach (BuildingAccess::DIRECT as $model => $orNull) {
            $model::addGlobalScope(new BuildingScope($model === Building::class ? 'id' : 'building_id', $orNull));
        }

        foreach (BuildingAccess::THROUGH as $model => [$foreignKey, $parent]) {
            $model::addGlobalScope(new ThroughParentScope($foreignKey, $parent));
        }

        Person::addGlobalScope(new PersonScope);
    }
}
