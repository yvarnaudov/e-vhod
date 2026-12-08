<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Campaigns\CampaignService;
use App\Enums\AppliesTo;
use App\Http\Controllers\Controller;
use App\Http\Requests\CampaignRequest;
use App\Models\Assembly;
use App\Models\Building;
use App\Models\Campaign;
use App\Models\Charge;
use App\Models\Entrance;
use App\Models\Fund;
use App\Models\Unit;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class CampaignController extends Controller
{
    public function __construct(private CampaignService $campaigns) {}

    private function authorizeView(): void
    {
        abort_unless(Gate::any(['fees.manage', 'charges.view']), 403);
    }

    public function index(Request $request): Response
    {
        $this->authorizeView();

        return Inertia::render('Tenant/Campaigns/Index', [
            'campaigns' => Campaign::with('building:id,name')->orderByRaw("case status when 'active' then 0 when 'draft' then 1 else 2 end")
                ->orderByDesc('due_date')->get()->map(fn (Campaign $c) => [
                    'id' => $c->id,
                    'name' => $c->name,
                    'building' => $c->building->name,
                    'status' => $c->status->value,
                    'status_label' => $c->status->label(),
                    'target' => Money::format($c->target_minor),
                    'due_date' => $c->due_date->toDateString(),
                    'progress' => $c->isDraft() ? null : $this->progress($c),
                ]),
            'can' => ['manage' => $request->user()->can('fees.manage')],
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('fees.manage');

        return Inertia::render('Tenant/Campaigns/Form', ['campaign' => null, ...$this->formOptions(), 'defaults' => $request->only('building')]);
    }

    public function store(CampaignRequest $request): RedirectResponse
    {
        $campaign = Campaign::create($request->attributesForModel());

        return redirect()->route('tenant.campaigns.show', ['campaign' => $campaign->id])->with('success', __('campaigns.created'));
    }

    public function show(Request $request, Campaign $campaign): Response
    {
        $this->authorizeView();

        $campaign->load('building:id,name', 'fund:id,name', 'assembly');
        $draft = $campaign->isDraft();

        return Inertia::render('Tenant/Campaigns/Show', [
            'campaign' => [
                'id' => $campaign->id,
                'name' => $campaign->name,
                'description' => $campaign->description,
                'building' => $campaign->building->name,
                'fund' => $campaign->fund->name,
                'assembly' => $campaign->assembly ? $this->assemblyLabel($campaign->assembly) : null,
                'method' => $campaign->calc_method->label(),
                'applies_to' => $campaign->applies_to->value,
                'scope' => $this->scopeLabel($campaign),
                'decision_ref' => $campaign->decision_ref,
                'status' => $campaign->status->value,
                'status_label' => $campaign->status->label(),
                'target' => Money::format($campaign->target_minor),
                'due_date' => $campaign->due_date->toDateString(),
                'cancel_reason' => $campaign->cancel_reason,
            ],
            'progress' => $draft ? null : $this->progress($campaign),
            // A draft shows what each unit would pay; a launched campaign shows what it actually pays.
            'rows' => $draft
                ? collect($this->campaigns->preview($campaign))->map(fn ($r) => [
                    'unit_id' => $r['unit']->id, 'label' => $r['unit']->label(), 'amount' => Money::format($r['amount_minor']),
                    'paid' => null, 'status' => null, 'status_label' => null,
                ])->values()
                : $campaign->charges()->with(['unit.type:id,name', 'unit.entrance:id,name'])->orderBy('unit_id')->get()
                    ->sortBy(fn (Charge $c) => $c->unit->label(), SORT_NATURAL)->map(fn (Charge $c) => [
                        'unit_id' => $c->unit_id, 'label' => $c->unit->label(), 'amount' => Money::format($c->amount_minor),
                        'paid' => Money::format($c->paid_minor), 'status' => $c->status->value, 'status_label' => $c->status->label(),
                    ])->values(),
            'can' => [
                'manage' => $request->user()->can('fees.manage'),
                'run' => $request->user()->can('charges.generate'),
            ],
        ]);
    }

    public function edit(Campaign $campaign): Response
    {
        Gate::authorize('fees.manage');
        abort_unless($campaign->isDraft(), 403);

        return Inertia::render('Tenant/Campaigns/Form', [
            'campaign' => [
                'id' => $campaign->id, 'building_id' => $campaign->building_id, 'fund_id' => $campaign->fund_id, 'assembly_id' => $campaign->assembly_id,
                'name' => $campaign->name, 'description' => $campaign->description, 'calc_method' => $campaign->calc_method->value,
                'applies_to' => $campaign->applies_to->value, 'target_ids' => $campaign->target_ids ?? [], 'decision_ref' => $campaign->decision_ref ?? '',
                'amount' => Money::format($campaign->target_minor), 'due_date' => $campaign->due_date->toDateString(),
            ],
            ...$this->formOptions(),
            'defaults' => [],
        ]);
    }

    public function update(CampaignRequest $request, Campaign $campaign): RedirectResponse
    {
        abort_unless($campaign->isDraft(), 403); // once launched the charges are snapshots

        $campaign->update($request->attributesForModel());

        return redirect()->route('tenant.campaigns.show', ['campaign' => $campaign->id])->with('success', __('campaigns.updated'));
    }

    public function destroy(Campaign $campaign): RedirectResponse
    {
        Gate::authorize('fees.manage');
        abort_unless($campaign->isDraft(), 403);

        $campaign->delete();

        return redirect()->route('tenant.campaigns.index')->with('success', __('campaigns.deleted'));
    }

    public function launch(Campaign $campaign): RedirectResponse
    {
        Gate::authorize('charges.generate');

        $result = $this->campaigns->launch($campaign);

        return back()->with('success', __('campaigns.launched', $result));
    }

    public function close(Campaign $campaign): RedirectResponse
    {
        Gate::authorize('charges.generate');

        $this->campaigns->close($campaign);

        return back()->with('success', __('campaigns.closed'));
    }

    public function cancel(Request $request, Campaign $campaign): RedirectResponse
    {
        Gate::authorize('charges.generate');

        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $this->campaigns->cancel($campaign, $data['reason']);

        return back()->with('success', __('campaigns.cancelled'));
    }

    /** @return array<string, mixed> */
    private function progress(Campaign $campaign): array
    {
        $p = $this->campaigns->progress($campaign);

        return [
            'charged' => Money::format($p['charged']), 'collected' => Money::format($p['collected']), 'outstanding' => Money::format($p['outstanding']),
            'units' => $p['units'], 'paid_units' => $p['paid_units'], 'percent' => $p['percent'],
        ];
    }

    /** «Всички обекти» or the entrances / units it is limited to, by name. */
    private function scopeLabel(Campaign $campaign): string
    {
        $ids = $campaign->target_ids ?? [];

        return match ($campaign->applies_to) {
            AppliesTo::Entrances => $campaign->applies_to->label().': '.Entrance::whereKey($ids)->orderBy('name')->pluck('name')->implode(', '),
            AppliesTo::Units => $campaign->applies_to->label().': '.Unit::whereKey($ids)->with('type:id,name', 'entrance:id,name')->get()->sortBy(fn (Unit $u) => $u->label(), SORT_NATURAL)->map(fn (Unit $u) => $u->label())->implode(', '),
            default => $campaign->applies_to->label(),
        };
    }

    private function assemblyLabel(Assembly $a): string
    {
        return $a->type->label().' · '.$a->scheduled_at->format('d.m.Y');
    }

    /** @return array<string, mixed> */
    private function formOptions(): array
    {
        return [
            'buildings' => Building::orderBy('name')->get(['id', 'name']),
            'funds' => Fund::orderBy('name')->get(['id', 'name', 'building_id']),
            'assemblies' => Assembly::orderByDesc('scheduled_at')->get()->map(fn (Assembly $a) => ['id' => $a->id, 'building_id' => $a->building_id, 'label' => $this->assemblyLabel($a)]),
            'entrances' => Entrance::orderBy('name')->get(['id', 'name', 'building_id']),
            'units' => Unit::with('type:id,name', 'entrance:id,name')->get()->sortBy(fn (Unit $u) => $u->label(), SORT_NATURAL)->map(fn (Unit $u) => ['id' => $u->id, 'building_id' => $u->building_id, 'name' => $u->label()])->values(),
            'scopes' => collect([AppliesTo::AllUnits, AppliesTo::Entrances, AppliesTo::Units])->map(fn ($a) => ['value' => $a->value, 'label' => $a->label()])->values(),
            'methods' => collect(CampaignRequest::splitMethods())->map(fn ($m) => ['value' => $m->value, 'label' => $m->label()])->values(),
        ];
    }
}
