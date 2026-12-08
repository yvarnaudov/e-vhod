<?php

namespace App\Domain\Announcements;

use App\Entitlements\Entitlement;
use App\Entitlements\Entitlements;
use App\Enums\MembershipStatus;
use App\Models\Announcement;
use App\Models\Person;
use App\Models\TenantMembership;
use App\Models\User;
use App\Notifications\AnnouncementNotification;
use App\Notifications\NotificationPreferences;
use App\Support\SafeMail;
use App\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class AnnouncementService
{
    public function __construct(private CurrentTenant $current) {}

    /** The owners and residents the announcement is meant for. @return Builder<Person> */
    private function audience(Announcement $announcement): Builder
    {
        $inScope = fn ($units) => $units
            ->when($announcement->building_id, fn ($q) => $q->where('building_id', $announcement->building_id))
            ->when($announcement->entrance_id, fn ($q) => $q->where('entrance_id', $announcement->entrance_id));

        return Person::query()
            ->where(fn ($q) => $q
                ->whereHas('ownerships.unit', fn ($u) => $inScope($u))
                ->orWhereHas('occupancies', fn ($o) => $o->where(fn ($o) => $o->whereNull('valid_to')->orWhere('valid_to', '>=', today()))->whereHas('unit', fn ($u) => $inScope($u))));
    }

    /** Distinct e-mail addresses of the owners and residents the announcement is meant for. @return list<string> */
    public function recipients(Announcement $announcement): array
    {
        return $this->audience($announcement)->whereNotNull('email')
            ->pluck('email')->map(fn ($e) => mb_strtolower($e))->unique()->values()->all();
    }

    /** Accounts (portal users) linked to the audience: they get a bell entry. @return Collection<int, User> */
    public function recipientUsers(Announcement $announcement): Collection
    {
        $ids = $this->audience($announcement)->whereNotNull('user_id')->pluck('user_id')->unique();

        return User::whereIn('id', TenantMembership::where('status', MembershipStatus::Active)->whereIn('user_id', $ids)->select('user_id'))->get();
    }

    /** In-app notification for the audience's accounts, once per announcement. Returns how many accounts were notified. */
    public function notifyUsers(Announcement $announcement): int
    {
        if ($announcement->notified_at !== null) {
            return 0;
        }

        $announcement->loadMissing('building', 'entrance');
        $users = $this->recipientUsers($announcement);
        $notification = new AnnouncementNotification($announcement, $this->current->get()->name);

        foreach ($users as $user) {
            SafeMail::user($user, $notification);
        }

        $announcement->update(['notified_at' => now()]);

        return $users->count();
    }

    /** Sends the announcement by e-mail once (or again on request). Returns the number of recipients. */
    public function sendEmails(Announcement $announcement): int
    {
        if (! Entitlements::current()->allows(Entitlement::EMAIL_NOTIFICATIONS)) {
            return 0;
        }

        $announcement->loadMissing('building', 'entrance');
        $emails = $this->recipients($announcement);

        $sent = 0;
        foreach ($emails as $email) {
            if (NotificationPreferences::mailOptedOut($email, 'announcements')) {
                continue;
            }

            $sent += SafeMail::to($email, new AnnouncementNotification($announcement, $this->current->get()->name)) ? 1 : 0;
        }

        // Mark it as sent only if at least something went out (or nobody was meant to get it), so a mail outage is retried.
        if ($sent > 0 || $emails === []) {
            $announcement->update(['emailed_at' => now()]);
        }

        return $sent;
    }

    /** Announcements whose e-mail is due: wanted, not sent yet, published and not expired. */
    public function sendDue(): int
    {
        foreach (Announcement::published()->whereNull('notified_at')->get() as $announcement) {
            $this->notifyUsers($announcement);
        }

        $sent = 0;

        foreach (Announcement::published()->where('notify_by_email', true)->whereNull('emailed_at')->get() as $announcement) {
            $this->sendEmails($announcement);
            $sent++;
        }

        return $sent;
    }
}
