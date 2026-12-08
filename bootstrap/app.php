<?php

use App\Http\Middleware\EnsureAllBuildings;
use App\Http\Middleware\EnsureFeature;
use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\EnsureTwoFactor;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\IdentifyTenant;
use App\Http\Middleware\IgnoreActiveBuilding;
use App\Http\Middleware\UseLastTenant;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // ePay.bg's callbacks: stateless, signed, outside the web middleware group.
            Route::prefix('epay')->group(base_path('routes/epay.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Behind nginx and a TLS proxy in production: without this the app would build http:// links and drop the real client address.
        $middleware->trustProxies(at: env('TRUSTED_PROXIES') === '*' ? '*' : array_filter(explode(',', (string) env('TRUSTED_PROXIES', ''))));

        // ePay signs the exact values it sends: nothing may trim them or turn an empty one into null before the signature is checked.
        $middleware->trimStrings(except: [fn (Request $request) => $request->is('epay', 'epay/*')]);
        $middleware->convertEmptyStringsToNull(except: [fn (Request $request) => $request->is('epay', 'epay/*')]);

        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        $middleware->alias([
            'tenant' => IdentifyTenant::class,
            'last-tenant' => UseLastTenant::class,
            'platform' => EnsurePlatformAdmin::class,
            'feature' => EnsureFeature::class,
            'all-buildings' => EnsureAllBuildings::class,
            'any-building' => IgnoreActiveBuilding::class,
            'two-factor' => EnsureTwoFactor::class,
        ]);

        // The tenant must be known BEFORE route model binding runs, so bound models are tenant-scoped.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: IdentifyTenant::class);
        // The profile has no tenant in its address: the last one is entered at the same point, i.e. BEFORE the shared Inertia props are built (they read the tenant).
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: UseLastTenant::class);
        // The building pages lift the active building before their {building} is bound, so the building in the URL is found.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: IgnoreActiveBuilding::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
