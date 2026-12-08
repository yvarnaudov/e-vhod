<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\PrivacyRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Staff side of the portal's erasure requests. Anonymising itself is done on the person (it can be refused while they are a current owner). */
class PrivacyRequestController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('privacy.manage');

        return Inertia::render('Tenant/PrivacyRequests/Index', [
            'requests' => PrivacyRequest::with(['person:id,name,anonymised_at', 'requester:id,name,email'])
                ->orderByRaw("case status when 'open' then 0 else 1 end")->latest()->limit(100)->get()
                ->map(fn (PrivacyRequest $r) => [
                    'id' => $r->id, 'person_id' => $r->person_id, 'person' => $r->person->name, 'anonymised' => $r->person->anonymised_at !== null,
                    'requester' => $r->requester?->email, 'message' => $r->message, 'status' => $r->status, 'status_label' => __("privacy.status.{$r->status}"),
                    'response' => $r->response, 'at' => $r->created_at->format('Y-m-d'),
                ]),
        ]);
    }

    public function update(Request $request, PrivacyRequest $privacyRequest): RedirectResponse
    {
        Gate::authorize('privacy.manage');
        abort_unless($privacyRequest->isOpen(), 422);

        $data = $request->validate(['status' => ['required', 'in:done,declined'], 'response' => ['required', 'string', 'max:2000']]);

        $privacyRequest->update($data + ['handled_by' => $request->user()->getKey(), 'handled_at' => now()]);

        return back()->with('success', __('privacy.request_handled'));
    }
}
