<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Campaigns\CampaignService;
use App\Domain\Portal\PortalAccess;
use App\Entitlements\Entitlement;
use App\Entitlements\Entitlements;
use App\Enums\AssemblyStatus;
use App\Enums\CampaignStatus;
use App\Enums\ChargeStatus;
use App\Enums\DocumentVisibility;
use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\AnnouncementRead;
use App\Models\Assembly;
use App\Models\BankAccount;
use App\Models\Charge;
use App\Models\Document;
use App\Models\EpayMerchant;
use App\Models\Fund;
use App\Models\Payment;
use App\Models\Signal;
use App\Models\Unit;
use App\Support\Iban;
use App\Support\Money;
use App\Tenancy\BuildingAccess;
use App\Tenancy\CurrentTenant;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The owner / resident portal (paid `feature.portal`). Everything is derived from {@see PortalAccess}: the units tied to
 * the people linked to the logged-in account. Balances and payments are shown to OWNERS only.
 */
class PortalController extends Controller
{
    public function __construct(private CurrentTenant $current) {}

    private function access(Request $request): PortalAccess
    {
        return PortalAccess::for($request->user());
    }

    public function home(Request $request): Response
    {
        $access = $this->access($request);
        $currency = $this->current->get()->currency;
        $owned = $access->ownedUnitIds();

        $outstanding = Charge::whereIn('unit_id', $owned)->whereIn('status', [ChargeStatus::Open, ChargeStatus::Partial])
            ->selectRaw('unit_id, sum(amount_minor - paid_minor) as due, sum(case when due_date < ? then amount_minor - paid_minor else 0 end) as overdue', [today()->toDateString()])
            ->groupBy('unit_id')->get()->keyBy('unit_id');
        $credit = Payment::whereIn('unit_id', $owned)->whereNull('voided_at')->selectRaw('unit_id, sum(unallocated_minor) as c')->groupBy('unit_id')->pluck('c', 'unit_id');
        $accounts = BankAccount::whereIn('building_id', $access->buildingIds())->orderByDesc('is_default')->get()->groupBy('building_id');
        $merchants = EpayMerchant::whereIn('building_id', $access->buildingIds())->where('active', true)->get()->keyBy('building_id');

        $units = $access->units()->map(function (array $row) use ($outstanding, $credit, $accounts, $merchants, $currency) {
            /** @var Unit $unit */
            $unit = $row['unit'];
            $isOwner = in_array('owner', $row['kinds'], true);
            $account = $accounts->get($unit->building_id)?->first();
            $merchant = $merchants->get($unit->building_id);

            return [
                'id' => $unit->id,
                'label' => $unit->label(),
                'building' => $unit->building->name,
                'kinds' => $row['kinds'],
                'share' => $row['share'] !== null && $row['share'] < 1 ? round($row['share'] * 100, 2).'%' : null,
                'owner' => $isOwner,
                'due' => $isOwner ? Money::format((int) ($outstanding[$unit->id]->due ?? 0)) : null,
                'overdue' => $isOwner ? Money::format((int) ($outstanding[$unit->id]->overdue ?? 0)) : null,
                'has_overdue' => $isOwner && (int) ($outstanding[$unit->id]->overdue ?? 0) > 0,
                'credit' => $isOwner ? Money::format((int) ($credit[$unit->id] ?? 0)) : null,
                'currency' => $currency,
                'pay' => $isOwner && $account ? [
                    'holder' => $account->account_holder, 'bank' => $account->bank_name, 'iban' => Iban::format($account->iban),
                    'reference' => $unit->label(), // the account is per building; the label is what BankMatcher recognises
                ] : null,
                // Paying at an EasyPay desk / in ePay.bg: the merchant to pick and the unit's own number. Only once the building's ePay is live.
                // «Плати с ePay» pays it online from here, for what is owed now (pay_online).
                'epay' => $isOwner && $merchant ? ['merchant' => $merchant->display_name ?: $unit->building->name, 'number' => $unit->payment_code, 'online' => (int) ($outstanding[$unit->id]->due ?? 0) > 0] : null,
            ];
        })->values();

        return Inertia::render('Tenant/Portal/Home', [
            'units' => $units,
            'announcements' => $this->announcements($request, $access)->limit(4)->get()->map(fn ($a) => $this->presentAnnouncement($a))->values(),
            'assembly' => $this->nextAssembly($access),
            'campaigns' => $this->campaigns($access),
            'funds' => $this->funds($access),
            'signals' => Signal::where('reported_by_user_id', $request->user()->getKey())->with('building:id,name')->latest()->limit(4)->get()
                ->map(fn (Signal $s) => ['id' => $s->id, 'title' => $s->title, 'status' => $s->status->value, 'status_label' => $s->status->label(), 'open' => $s->status->isOpen(), 'at' => $s->created_at->format('d.m.Y')])->values(),
            'documents' => $this->documents($request, $access)->limit(5)->get()->map(fn ($d) => $this->presentDocument($d))->values(),
            'linked' => $access->hasPerson(),
            'elsewhere' => $this->elsewhere($request),
        ]);
    }

    /**
     * Staff see the portal of the building chosen in the switcher only (and only of buildings they may work in), so a member's own
     * home in another building is not shown. They are told where it is: whether they can switch to it, or have no access to it.
     *
     * @return list<array{id: string, name: string, can_switch: bool}>
     */
    private function elsewhere(Request $request): array
    {
        $buildings = app(BuildingAccess::class);

        if (! $buildings->narrows()) {
            return [];
        }

        $shown = PortalAccess::for($request->user())->units()->pluck('unit.building_id')->unique();

        return $buildings->lifted(fn () => PortalAccess::for($request->user())->units())
            ->map(fn (array $row) => $row['unit']->building)->unique('id')->reject(fn ($b) => $shown->contains($b->id))
            ->map(fn ($b) => ['id' => $b->id, 'name' => $b->name, 'can_switch' => $buildings->allows($b->id)])->values()->all();
    }

    /**
     * What is in the building's cash, per fund, for the buildings the user owns a unit in (residents see no money). Totals only.
     * The organization may switch it off in the settings; it is on unless it was switched off.
     *
     * @return list<array<string, mixed>>
     */
    private function funds(PortalAccess $access): array
    {
        $tenant = $this->current->get();
        if (! ($tenant->settings['portal_show_funds'] ?? true) || $access->ownedUnitIds() === []) {
            return [];
        }

        $buildingIds = $access->units()->filter(fn ($r) => in_array('owner', $r['kinds'], true))->map(fn ($r) => $r['unit']->building_id)->unique()->values()->all();

        return Fund::whereIn('building_id', $buildingIds)->with('building:id,name')->orderBy('name')->get()->groupBy('building_id')
            ->map(function ($funds) use ($tenant) {
                $rows = $funds->map(fn (Fund $f) => ['id' => $f->id, 'name' => $f->name, 'balance_minor' => $f->balanceMinor()]);

                return [
                    'building' => $funds->first()->building->name,
                    'currency' => $tenant->currency,
                    'funds' => $rows->map(fn ($r) => ['id' => $r['id'], 'name' => $r['name'], 'balance' => Money::format($r['balance_minor'])])->values(),
                    'total' => Money::format($rows->sum('balance_minor')),
                    'as_of' => today()->format('d.m.Y'),
                ];
            })->sortBy('building')->values()->all();
    }

    /**
     * Running extraordinary collections the user owes a share of: their own share per unit, and how far the whole
     * building has got (totals only — nothing about other owners).
     *
     * @return list<array<string, mixed>>
     */
    private function campaigns(PortalAccess $access): array
    {
        if (! Entitlements::current()->allows(Entitlement::CAMPAIGNS) || $access->ownedUnitIds() === []) {
            return [];
        }

        $charges = Charge::whereIn('unit_id', $access->ownedUnitIds())->whereNotNull('campaign_id')->where('status', '!=', ChargeStatus::Void)
            ->whereHas('campaign', fn ($q) => $q->where('status', CampaignStatus::Active->value))
            ->with(['campaign.building:id,name', 'unit.type:id,name', 'unit.entrance:id,name'])->get();

        $service = app(CampaignService::class);

        return $charges->groupBy('campaign_id')->map(function ($rows) use ($service) {
            $campaign = $rows->first()->campaign;
            $progress = $service->progress($campaign);

            return [
                'id' => $campaign->id,
                'name' => $campaign->name,
                'description' => $campaign->description,
                'building' => $campaign->building->name,
                'due_date' => $campaign->due_date->format('d.m.Y'),
                'mine' => $rows->map(fn (Charge $c) => [
                    'unit' => $c->unit->label(), 'amount' => Money::format($c->amount_minor), 'paid' => Money::format($c->paid_minor),
                    'outstanding' => Money::format($c->outstandingMinor()), 'status' => $c->status->value, 'status_label' => $c->status->label(),
                ])->values(),
                'progress' => ['percent' => $progress['percent'], 'collected' => Money::format($progress['collected']), 'charged' => Money::format($progress['charged'])],
            ];
        })->sortBy('due_date')->values()->all();
    }

    public function unit(Request $request, Unit $unit): Response
    {
        abort_unless($this->access($request)->ownsUnit($unit->id), 404);

        $unit->load(['type:id,name', 'entrance:id,name', 'building:id,name']);

        $charges = Charge::where('unit_id', $unit->id)->where('status', '!=', ChargeStatus::Void)->orderByDesc('due_date')->limit(36)->get();
        $payments = Payment::where('unit_id', $unit->id)->whereNull('voided_at')->orderByDesc('received_on')->limit(36)->get();

        return Inertia::render('Tenant/Portal/Unit', [
            'unit' => ['id' => $unit->id, 'label' => $unit->label(), 'building' => $unit->building->name],
            'charges' => $charges->map(fn (Charge $c) => [
                'id' => $c->id, 'description' => $c->description, 'due_date' => $c->due_date->format('d.m.Y'), 'amount' => Money::format($c->amount_minor),
                'paid' => Money::format($c->paid_minor), 'outstanding' => Money::format($c->outstandingMinor()), 'status' => $c->status->value, 'status_label' => $c->status->label(),
                'overdue' => $c->outstandingMinor() > 0 && $c->due_date->isPast(),
            ])->values(),
            'payments' => $payments->map(fn (Payment $p) => [
                'id' => $p->id, 'receipt_number' => $p->receipt_number, 'received_on' => $p->received_on->format('d.m.Y'), 'amount' => Money::format($p->amount_minor),
                'method_label' => $p->method->label(),
            ])->values(),
            'currency' => $this->current->get()->currency,
        ]);
    }

    /** The receipt of a payment made for one of the user's own units. */
    public function receipt(Request $request, Payment $payment): View
    {
        abort_unless($this->access($request)->ownsUnit($payment->unit_id) && ! $payment->isVoid(), 404);

        $payment->load(['unit.type:id,name', 'unit.entrance:id,name', 'building:id,name', 'payer:id,name', 'recorder:id,name', 'allocations.charge:id,description']);

        return view('receipt', ['payment' => $payment, 'tenant' => $this->current->get()]);
    }

    private function announcements(Request $request, ?PortalAccess $access = null): Builder
    {
        return ($access ?? $this->access($request))->announcements()->with('building:id,name')->orderByDesc('pinned')->latest();
    }

    public function announcementIndex(Request $request): Response
    {
        $access = $this->access($request);
        $list = $this->announcements($request, $access)->paginate(15);
        $read = AnnouncementRead::where('user_id', $request->user()->getKey())->whereIn('announcement_id', $list->pluck('id'))->pluck('announcement_id')->all();

        return Inertia::render('Tenant/Portal/Announcements', [
            'announcements' => $list->through(fn ($a) => $this->presentAnnouncement($a) + ['read' => in_array($a->id, $read, true)]),
        ]);
    }

    public function announcementShow(Request $request, Announcement $announcement): Response
    {
        abort_unless($this->announcements($request)->whereKey($announcement->id)->exists(), 404);

        AnnouncementRead::firstOrCreate(['announcement_id' => $announcement->id, 'user_id' => $request->user()->getKey()], ['read_at' => now()]);

        return Inertia::render('Tenant/Portal/AnnouncementShow', [
            'announcement' => $this->presentAnnouncement($announcement->loadMissing('building:id,name')) + ['body' => $announcement->body],
        ]);
    }

    public function documentIndex(Request $request): Response
    {
        $list = $this->documents($request, $this->access($request))
            ->when($request->query('q'), fn ($q, $t) => $q->where('name', 'like', "%{$t}%"))
            ->paginate(20)->withQueryString();

        return Inertia::render('Tenant/Portal/Documents', [
            'documents' => $list->through(fn ($d) => $this->presentDocument($d)),
            'filters' => $request->only('q'),
        ]);
    }

    /** Portal users have no `documents.view`; they get what their role may see plus the photos of their own signals. */
    public function documentDownload(Request $request, Document $document): StreamedResponse
    {
        $allowed = $this->documents($request, $this->access($request))->whereKey($document->id)->exists()
            || ($document->documentable_type === 'signal' && Signal::whereKey($document->documentable_id)->where('reported_by_user_id', $request->user()->getKey())->exists());

        abort_unless($allowed && Storage::disk('local')->exists($document->path), 404);

        return Storage::disk('local')->download($document->path, $document->original_name);
    }

    /** Library documents (not attachments) for the user's role and buildings. */
    private function documents(Request $request, PortalAccess $access): Builder
    {
        // A portal role sees what its role allows; staff who use the portal see what an owner / a resident would.
        $visibilities = $request->user()->documentVisibilities($this->current->get())
            ?? DocumentVisibility::forPortalRole($access->ownedUnitIds() ? 'owner' : 'resident');

        return Document::visibleIn($visibilities)->whereNull('documentable_type')->with('building:id,name')
            ->where(fn ($q) => $q->whereNull('building_id')->orWhereIn('building_id', $access->buildingIds()))->latest();
    }

    /** @return array<string, mixed>|null */
    private function nextAssembly(PortalAccess $access): ?array
    {
        if (! Entitlements::current()->allows(Entitlement::ASSEMBLIES)) {
            return null;
        }

        $mine = fn () => Assembly::whereIn('building_id', $access->buildingIds())->with(['building:id,name', 'items:id,assembly_id,position,title'])->orderBy('scheduled_at');
        // A meeting that is on right now comes first; otherwise the next invited one.
        $assembly = $mine()->where('status', AssemblyStatus::Held)->first()
            ?? $mine()->where('status', AssemblyStatus::Invited)->where('scheduled_at', '>=', now())->first();

        if (! $assembly) {
            return null;
        }

        // Owners get the meeting page (agenda, check-in and voting); residents only read about it here.
        $ownsHere = $access->units()->contains(fn ($r) => in_array('owner', $r['kinds'], true) && $r['unit']->building_id === $assembly->building_id);

        return [
            'id' => $assembly->id, 'building' => $assembly->building->name, 'type_label' => $assembly->type->label(),
            'at' => $assembly->scheduled_at->format('d.m.Y H:i'), 'location' => $assembly->location, 'has_video' => $assembly->hasVideo(),
            'items' => $assembly->items->pluck('title')->all(),
            'live' => $assembly->status === AssemblyStatus::Held,
            'href' => $ownsHere ? route('tenant.portal.assemblies.show', ['assembly' => $assembly->id]) : null,
        ];
    }

    /** @return array<string, mixed> */
    private function presentAnnouncement(Announcement $a): array
    {
        return [
            'id' => $a->id, 'title' => $a->title, 'pinned' => $a->pinned, 'building' => $a->building?->name,
            'excerpt' => str($a->body)->limit(160)->toString(), 'at' => ($a->publish_at ?? $a->created_at)->format('d.m.Y'),
        ];
    }

    /** @return array<string, mixed> */
    private function presentDocument(Document $d): array
    {
        return ['id' => $d->id, 'name' => $d->name, 'category_label' => $d->category->label(), 'building' => $d->building?->name, 'size' => $d->sizeLabel(), 'at' => $d->created_at->format('d.m.Y')];
    }
}
