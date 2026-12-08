<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\RegisterRequest;
use App\Models\User;
use App\Services\TenantProvisioner;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class RegisteredUserController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Auth/Register');
    }

    /** Sign-up creates the user, a new tenant (organization) and its default roles. */
    public function store(RegisterRequest $request, TenantProvisioner $provisioner): RedirectResponse
    {
        $user = DB::transaction(function () use ($request, $provisioner) {
            $user = User::create($request->safe()->only(['name', 'email', 'password']));
            $user->forceFill(['terms_accepted_at' => now(), 'terms_version' => User::TERMS_VERSION])->save();

            $provisioner->create(
                $user,
                $request->string('organization_name')->toString(),
                $request->filled('slug') ? $request->string('slug')->toString() : null,
            );

            return $user;
        });

        event(new Registered($user));

        Auth::login($user);

        return redirect()->route('home');
    }
}
