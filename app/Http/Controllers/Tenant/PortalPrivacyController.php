<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Portal\PortalAccess;
use App\Domain\Privacy\PrivacyService;
use App\Enums\MembershipStatus;
use App\Http\Controllers\Controller;
use App\Models\Person;
use App\Models\PrivacyRequest;
use App\Models\TenantMembership;
use App\Models\User;
use App\Notifications\PrivacyRequestNotification;
use App\Support\SafeMail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * "Моите данни" for owners and residents: download everything the organization holds about the people linked to
 * their account (GDPR Art. 15/20) and ask for it to be erased (Art. 17). Erasure is a *request*: staff decide, because
 * a current owner's records must be kept by law; anonymising stays the staff action on the person.
 */
class PortalPrivacyController extends Controller
{
    /** @return Collection<int, Person> */
    private function persons(Request $request)
    {
        return Person::whereIn('id', PortalAccess::for($request->user())->personIds())->whereNull('anonymised_at')->orderBy('name')->get();
    }

    public function show(Request $request, PrivacyService $privacy): Response
    {
        $persons = $this->persons($request);
        $requests = PrivacyRequest::whereIn('person_id', $persons->pluck('id'))->latest()->get();

        return Inertia::render('Tenant/Portal/Privacy', [
            'persons' => $persons->map(fn (Person $p) => [
                'id' => $p->id, 'name' => $p->name, 'email' => $p->email, 'phone' => $p->phone,
                'open_request' => $requests->contains(fn ($r) => $r->person_id === $p->id && $r->isOpen()),
                'still_active' => $privacy->blockers($p) !== [],   // a current owner/resident: staff will likely have to keep the records
            ])->values(),
            'requests' => $requests->map(fn (PrivacyRequest $r) => [
                'id' => $r->id, 'person' => $persons->firstWhere('id', $r->person_id)?->name, 'status' => $r->status, 'status_label' => __("privacy.status.{$r->status}"),
                'message' => $r->message, 'response' => $r->response, 'at' => $r->created_at->format('Y-m-d'),
            ])->values(),
        ]);
    }

    public function export(Request $request, PrivacyService $privacy): StreamedResponse
    {
        $persons = $this->persons($request);
        abort_if($persons->isEmpty(), 404);

        $data = ['exported_at' => now()->toIso8601String(), 'people' => $persons->map(fn (Person $p) => $privacy->export($p))->all()];

        return response()->streamDownload(
            fn () => print json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'my-data.json',
            ['Content-Type' => 'application/json'],
        );
    }

    public function requestErasure(Request $request): RedirectResponse
    {
        $data = $request->validate(['person_id' => ['required', 'uuid'], 'message' => ['nullable', 'string', 'max:2000']]);

        $person = $this->persons($request)->firstWhere('id', $data['person_id']);
        abort_if($person === null, 404);

        if (PrivacyRequest::where('person_id', $person->id)->where('status', PrivacyRequest::OPEN)->exists()) {
            return back()->with('error', __('privacy.request_open_exists'));
        }

        $privacyRequest = PrivacyRequest::create(['person_id' => $person->id, 'user_id' => $request->user()->getKey(), 'message' => $data['message'] ?? null]);
        $privacyRequest->setRelation('person', $person);

        $handlers = User::whereIn('id', TenantMembership::where('status', MembershipStatus::Active)
            ->whereHas('role.permissions', fn ($q) => $q->where('permission', 'privacy.manage'))->select('user_id'))->get();
        foreach ($handlers as $handler) {
            SafeMail::user($handler, new PrivacyRequestNotification($privacyRequest));
        }

        return back()->with('success', __('privacy.request_sent'));
    }
}
