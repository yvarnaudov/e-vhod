<?php

namespace App\Http\Controllers\Tenant;

use App\Entitlements\Entitlement;
use App\Entitlements\Entitlements;
use App\Http\Controllers\Controller;
use App\Notifications\NotificationPreferences;
use App\Support\WebPush\WebPushSender;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/** The bell: a user's in-app notifications of the current organization, and how they want to receive them. */
class NotificationController extends Controller
{
    public function __construct(private CurrentTenant $current) {}

    private function mine(Request $request)
    {
        return $request->user()->notifications()->where('data->tenant_id', $this->current->id());
    }

    public function index(Request $request): Response
    {
        $items = $this->mine($request)->latest()->paginate(25)->withQueryString();

        return Inertia::render('Tenant/Notifications/Index', [
            'notifications' => $items->through(fn (DatabaseNotification $n) => [
                'id' => $n->id,
                'title' => $n->data['title'] ?? '',
                'body' => $n->data['body'] ?? null,
                'category' => $n->data['category'] ?? null,
                'read' => $n->read_at !== null,
                'at' => $n->created_at->format('d.m.Y H:i'),
            ]),
        ]);
    }

    /** Marks one notification read and continues to what it is about. */
    public function open(Request $request, string $notification): RedirectResponse|SymfonyResponse
    {
        $n = $this->mine($request)->whereKey($notification)->firstOrFail();
        $n->markAsRead();

        $url = $n->data['url'] ?? null;
        $inside = route('tenant.dashboard', ['tenant' => $this->current->get()->slug], absolute: false).'/';

        // Bell entries stored before the app moved behind /app still carry the old address.
        $legacy = '/t/'.$this->current->get()->slug.'/';
        if (is_string($url) && str_starts_with($url, $legacy)) {
            $url = '/app'.$url;
        }

        // A full page visit: the target may be a plain HTML page (a receipt) that an Inertia visit could not show.
        return Inertia::location(is_string($url) && str_starts_with($url, $inside) ? $url : route('tenant.notifications.index'));
    }

    public function readAll(Request $request): RedirectResponse
    {
        $this->mine($request)->whereNull('read_at')->update(['read_at' => now()]);

        return back()->with('success', __('notifications.marked_all'));
    }

    public function preferences(Request $request): Response
    {
        return Inertia::render('Tenant/Notifications/Preferences', [
            'matrix' => NotificationPreferences::matrix($request->user()),
            'categories' => collect(NotificationPreferences::categories())->map(fn ($c) => ['key' => $c, 'label' => __("notifications.category.{$c}.label"), 'hint' => __("notifications.category.{$c}.hint")]),
            'mail_available' => Entitlements::current()->allows(Entitlement::EMAIL_NOTIFICATIONS),
            // Web push: null when the server has no VAPID keys. `devices` is how many of the user's devices are subscribed (this one is told apart in the browser).
            'push' => app(WebPushSender::class)->configured() ? ['public_key' => config('webpush.vapid.public_key'), 'devices' => $request->user()->pushSubscriptions()->count()] : null,
        ]);
    }

    public function updatePreferences(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'preferences' => ['required', 'array'],
            'preferences.*' => ['array'],
            'preferences.*.in_app' => ['boolean'],
            'preferences.*.mail' => ['boolean'],
            'preferences.*.push' => ['boolean'],
        ]);

        NotificationPreferences::save($request->user(), $data['preferences']);

        return back()->with('success', __('notifications.preferences_saved'));
    }
}
