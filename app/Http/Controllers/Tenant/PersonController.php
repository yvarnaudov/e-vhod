<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Portal\PersonLinker;
use App\Domain\Privacy\PrivacyService;
use App\Entitlements\Entitlement;
use App\Entitlements\Entitlements;
use App\Entitlements\PortalSeats;
use App\Enums\SystemRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\PersonRequest;
use App\Jobs\InvitePortalMembers;
use App\Models\Invitation;
use App\Models\Person;
use App\Models\Role;
use App\Services\BulkPortalInvitation;
use App\Services\MemberInviter;
use App\Tenancy\CurrentTenant;
use App\Tenancy\TenantRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PersonController extends Controller
{
    public function index(Request $request, BulkPortalInvitation $bulk): Response
    {
        Gate::authorize('persons.view');

        $persons = Person::query()
            ->withCount('ownerships')
            ->when($request->query('q'), fn ($q, $term) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%{$term}%")->orWhere('email', 'like', "%{$term}%")->orWhere('phone', 'like', "%{$term}%")))
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString();

        $canInvite = $request->user()->can('members.manage') && Entitlements::current()->allows(Entitlement::PORTAL);

        $pending = Invitation::whereNull('accepted_at')->where('expires_at', '>', now())->pluck('email')->map(fn ($e) => mb_strtolower($e))->flip();

        return Inertia::render('Tenant/Persons/Index', [
            'persons' => $persons->through(fn (Person $p) => [
                ...$p->only(['id', 'name', 'phone', 'email', 'ownerships_count']),
                'portal' => $p->user_id ? 'active' : ($p->email && $pending->has(mb_strtolower($p->email)) ? 'invited' : null),
                'can_invite' => ! $p->user_id && filled($p->email) && $p->anonymised_at === null,
                'anonymised' => $p->anonymised_at !== null,
                'consent' => $p->gdpr_consent_at !== null,
            ]),
            'can' => ['privacy' => $request->user()->can('privacy.manage'), 'invite' => $canInvite],
            // Everybody in the organization who could be invited right now, not just this page.
            'invitable' => $canInvite ? count($bulk->plan()['invite']) : 0,
            'filters' => $request->only('q'),
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('persons.manage');

        return Inertia::render('Tenant/Persons/Form', ['person' => null]);
    }

    public function store(PersonRequest $request, PersonLinker $linker): RedirectResponse
    {
        $person = Person::create($this->withConsent($request->validated(), null));
        $linker->linkPerson($person);

        return redirect()->route('tenant.persons.index')->with('success', __('persons.created'));
    }

    public function edit(Person $person): Response
    {
        Gate::authorize('persons.manage');
        abort_if($person->anonymised_at !== null, 403, __('privacy.locked'));

        return Inertia::render('Tenant/Persons/Form', [
            'person' => $person->only(['id', 'name', 'phone', 'email', 'address', 'notes']) + ['consent' => $person->gdpr_consent_at !== null, 'consent_at' => $person->gdpr_consent_at?->format('d.m.Y')],
            'can' => ['privacy' => request()->user()->can('privacy.manage')],
        ]);
    }

    public function update(PersonRequest $request, Person $person, PersonLinker $linker): RedirectResponse
    {
        abort_if($person->anonymised_at !== null, 403, __('privacy.locked'));
        $person->update($this->withConsent($request->validated(), $person));
        $linker->linkPerson($person);

        return redirect()->route('tenant.persons.index')->with('success', __('persons.updated'));
    }

    /** The consent checkbox sets the timestamp once and clears it when withdrawn. @param array<string, mixed> $data @return array<string, mixed> */
    private function withConsent(array $data, ?Person $person): array
    {
        $consent = (bool) ($data['consent'] ?? false);
        unset($data['consent']);

        $data['gdpr_consent_at'] = $consent ? ($person?->gdpr_consent_at ?? now()) : null;

        return $data;
    }

    /** Machine-readable copy of everything held about the person (GDPR Art. 15). */
    public function export(Person $person, PrivacyService $privacy): StreamedResponse
    {
        Gate::authorize('privacy.manage');

        $data = $privacy->export($person);

        return response()->streamDownload(
            fn () => print json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'person-'.$person->id.'.json',
            ['Content-Type' => 'application/json'],
        );
    }

    public function anonymise(Person $person, PrivacyService $privacy): RedirectResponse
    {
        Gate::authorize('privacy.manage');

        try {
            $privacy->anonymise($person);
        } catch (\DomainException $e) {
            return back()->with('error', __('privacy.cannot_anonymise', ['reasons' => $e->getMessage()]));
        }

        // Its form is closed once the person is anonymised (it is asked from there): back to the list.
        return redirect()->route('tenant.persons.index')->with('success', __('privacy.anonymised'));
    }

    /** Invites the person to the portal with the "owner" role (or "resident" when they own nothing). */
    public function invitePortal(Request $request, Person $person, MemberInviter $inviter): RedirectResponse
    {
        Gate::authorize('members.manage');

        if ($person->anonymised_at !== null || blank($person->email)) {
            return back()->withErrors(['email' => __('portal.person_needs_email')]);
        }

        $owns = $person->ownerships()->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', today()))->exists();
        $role = Role::where('key', $owns ? SystemRole::Owner->value : SystemRole::Resident->value)->firstOrFail();

        $sent = $inviter->invite($person->email, $role, $request->user(), 'email');

        return $sent
            ? back()->with('success', __('members.invited', ['email' => $person->email]))
            : back()->with('warning', __('members.invited_mail_failed', ['email' => $person->email]));
    }

    /** Invites many persons at once: the ticked ones (`ids`) or everybody who can be invited (`all`). Roles are picked as for one person. */
    public function invitePortalBulk(Request $request, BulkPortalInvitation $bulk, CurrentTenant $current): RedirectResponse
    {
        Gate::authorize('members.manage');

        $entitlements = Entitlements::current();
        $entitlements->ensureAllows(Entitlement::PORTAL, 'invite');

        $data = $request->validate([
            'all' => ['sometimes', 'boolean'],
            'ids' => ['required_without:all', 'array', 'min:1', 'max:500'],
            'ids.*' => ['uuid', TenantRule::exists('persons', true)],
        ]);

        $plan = $bulk->plan($request->boolean('all') ? null : $data['ids']);
        $count = count($plan['invite']);

        if ($count === 0) {
            return back()->with('warning', __('portal.bulk_nobody'));
        }

        // All or nothing: a partial send would leave it unclear who got in.
        $limit = $entitlements->limit(Entitlement::MAX_PORTAL_USERS);
        $free = $limit === null ? null : max(0, $limit - PortalSeats::used());
        if ($free !== null && $count > $free) {
            throw ValidationException::withMessages(['invite' => __('portal.bulk_over_limit', ['count' => $count, 'free' => $free])]);
        }

        InvitePortalMembers::dispatch($current->id(), $request->user()->getKey(), $plan['invite']);

        $skipped = array_sum($plan['skipped']);

        return back()->with('success', __('portal.bulk_started', ['count' => $count]).($skipped ? ' '.__('portal.bulk_skipped', ['count' => $skipped]) : ''));
    }

    public function destroy(Person $person): RedirectResponse
    {
        Gate::authorize('persons.manage');

        $person->delete();

        return redirect()->route('tenant.persons.index')->with('success', __('persons.deleted'));
    }
}
