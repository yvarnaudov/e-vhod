<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Announcements\AnnouncementService;
use App\Entitlements\Entitlement;
use App\Entitlements\Entitlements;
use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\AnnouncementRead;
use App\Models\Building;
use App\Models\Entrance;
use App\Tenancy\BuildingAccess;
use App\Tenancy\CurrentTenant;
use App\Tenancy\TenantRule;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AnnouncementController extends Controller
{
    public function __construct(private AnnouncementService $announcements, private CurrentTenant $current) {}

    public function index(Request $request): Response
    {
        Gate::authorize('announcements.view');

        $list = Announcement::query()->with(['building:id,name', 'entrance:id,name'])
            ->when($request->query('building'), fn ($q, $id) => $q->where('building_id', $id))
            ->orderByDesc('pinned')->orderByRaw('coalesce(publish_at, created_at) desc')->paginate(25)->withQueryString();

        return Inertia::render('Tenant/Announcements/Index', [
            'announcements' => $list->through(fn (Announcement $a) => $this->present($a)),
            'filters' => $request->only('building'),
            'buildings' => Building::orderBy('name')->get(['id', 'name']),
            'can' => ['manage' => $request->user()->can('announcements.manage')],
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('announcements.manage');

        return Inertia::render('Tenant/Announcements/Form', ['announcement' => null, ...$this->formOptions(), 'defaults' => $request->only('building')]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('announcements.manage');

        $data = $this->validated($request);
        $announcement = Announcement::create($data + ['created_by' => $request->user()->getKey()]);

        if ($announcement->state() === 'published') {
            $this->announcements->notifyUsers($announcement); // the bell; a scheduled one is notified by the hourly command
        }

        $message = __('announcements.created');
        // Immediate announcements are e-mailed right away; scheduled ones by the hourly command.
        if ($announcement->notify_by_email && $announcement->state() === 'published') {
            $message .= ' '.__('announcements.emailed', ['count' => $this->announcements->sendEmails($announcement)]);
        }

        return redirect()->route('tenant.announcements.show', ['announcement' => $announcement->id])->with('success', $message);
    }

    public function show(Request $request, Announcement $announcement): Response
    {
        Gate::authorize('announcements.view');

        $announcement->load(['building:id,name', 'entrance:id,name', 'author:id,name']);
        AnnouncementRead::firstOrCreate(['announcement_id' => $announcement->id, 'user_id' => $request->user()->getKey()], ['read_at' => now()]);

        return Inertia::render('Tenant/Announcements/Show', [
            'announcement' => $this->present($announcement) + [
                'body' => $announcement->body, 'author' => $announcement->author?->name, 'reads' => $announcement->reads()->count(),
                'recipients' => $request->user()->can('announcements.manage') ? count($this->announcements->recipients($announcement)) : null,
            ],
            'can' => ['manage' => $request->user()->can('announcements.manage')],
        ]);
    }

    public function edit(Announcement $announcement): Response
    {
        Gate::authorize('announcements.manage');
        app(BuildingAccess::class)->abortIfOrganizationWide($announcement->building_id);

        return Inertia::render('Tenant/Announcements/Form', [
            'announcement' => [
                ...$announcement->only(['id', 'building_id', 'entrance_id', 'title', 'body', 'pinned', 'notify_by_email']),
                'publish_at' => $announcement->publish_at?->format('Y-m-d\TH:i'), 'expires_at' => $announcement->expires_at?->format('Y-m-d\TH:i'),
            ],
            ...$this->formOptions(), 'defaults' => [],
        ]);
    }

    public function update(Request $request, Announcement $announcement): RedirectResponse
    {
        Gate::authorize('announcements.manage');
        app(BuildingAccess::class)->abortIfOrganizationWide($announcement->building_id);

        $announcement->update($this->validated($request));

        return redirect()->route('tenant.announcements.show', ['announcement' => $announcement->id])->with('success', __('announcements.updated'));
    }

    public function destroy(Announcement $announcement): RedirectResponse
    {
        Gate::authorize('announcements.manage');
        app(BuildingAccess::class)->abortIfOrganizationWide($announcement->building_id);

        $announcement->delete();

        return redirect()->route('tenant.announcements.index')->with('success', __('announcements.deleted'));
    }

    public function send(Announcement $announcement): RedirectResponse
    {
        Gate::authorize('announcements.manage');
        app(BuildingAccess::class)->abortIfOrganizationWide($announcement->building_id);

        Entitlements::current()->ensureAllows(Entitlement::EMAIL_NOTIFICATIONS);
        abort_unless($announcement->state() === 'published', 422);

        return back()->with('success', __('announcements.emailed', ['count' => $this->announcements->sendEmails($announcement)]));
    }

    /** Printable notice for the entrance board. Free on every plan. */
    public function notice(Announcement $announcement): HttpResponse
    {
        Gate::authorize('announcements.view');

        $announcement->load(['building', 'entrance']);

        return Pdf::loadView('announcements.notice', ['announcement' => $announcement, 'tenant' => $this->current->get()])
            ->setPaper('a4')->download('notice-'.$announcement->created_at->format('Ymd').'.pdf');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'building_id' => [Rule::requiredIf(fn () => app(BuildingAccess::class)->isRestricted()), 'nullable', TenantRule::exists('buildings', true)], // members limited to some buildings cannot address everybody
            'entrance_id' => ['nullable', TenantRule::exists('entrances')],
            'title' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:10000'],
            'pinned' => ['boolean'],
            'publish_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date', 'after:publish_at'],
            'notify_by_email' => ['boolean'],
        ]);

        if (! empty($data['entrance_id'])) {
            if (empty($data['building_id']) || ! Entrance::where('id', $data['entrance_id'])->where('building_id', $data['building_id'])->exists()) {
                throw ValidationException::withMessages(['entrance_id' => __('announcements.entrance_mismatch')]);
            }
        }

        if (! empty($data['notify_by_email'])) {
            Entitlements::current()->ensureAllows(Entitlement::EMAIL_NOTIFICATIONS, 'notify_by_email');
        }

        // The form always submits the whole announcement: a missing field means "cleared".
        return $data + ['building_id' => null, 'entrance_id' => null, 'publish_at' => null, 'expires_at' => null, 'pinned' => false, 'notify_by_email' => false];
    }

    /** @return array<string, mixed> */
    private function present(Announcement $a): array
    {
        return [
            'id' => $a->id, 'title' => $a->title, 'excerpt' => Str::limit($a->body, 160), 'pinned' => $a->pinned,
            'building' => $a->building?->name, 'entrance' => $a->entrance?->name, 'state' => $a->state(), 'state_label' => __('announcements.states.'.$a->state()),
            'publish_at' => $a->publish_at?->format('Y-m-d H:i'), 'expires_at' => $a->expires_at?->format('Y-m-d H:i'),
            'created_at' => $a->created_at->format('Y-m-d H:i'), 'notify_by_email' => $a->notify_by_email, 'emailed_at' => $a->emailed_at?->format('Y-m-d H:i'),
        ];
    }

    /** @return array<string, mixed> */
    private function formOptions(): array
    {
        return [
            'buildings' => Building::orderBy('name')->get(['id', 'name']), 'entrances' => Entrance::orderBy('name')->get(['id', 'name', 'building_id']),
            'organization_wide' => ! app(BuildingAccess::class)->isRestricted(), // members limited to some buildings cannot address everybody
        ];
    }
}
