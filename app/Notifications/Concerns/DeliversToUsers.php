<?php

namespace App\Notifications\Concerns;

use App\Entitlements\Entitlement;
use App\Entitlements\Entitlements;
use App\Models\User;
use App\Notifications\Channels\WebPushChannel;
use App\Notifications\NotificationPreferences;
use App\Support\WebPush\WebPushSender;
use App\Tenancy\CurrentTenant;

/**
 * For notifications that reach logged-in users: in the app (database channel) and/or by e-mail, as the user chose.
 * An address without an account (Notification::route('mail', …)) simply gets the e-mail.
 */
trait DeliversToUsers
{
    /** One of NotificationPreferences::categories(). */
    abstract public function category(): string;

    /** What the bell shows. @return array{title: string, body?: ?string, url?: ?string} */
    abstract protected function inApp(User $user): array;

    /** False when the mail already goes out by contact address (announcements, invitations), so an account must not get it twice. */
    protected function mailsUsers(): bool
    {
        return true;
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        if (! $notifiable instanceof User) {
            return ['mail'];
        }

        $channels = [];
        if (NotificationPreferences::allows($notifiable, $this->category(), NotificationPreferences::IN_APP)) {
            $channels[] = 'database';
        }

        if ($this->mailsUsers()
            && NotificationPreferences::allows($notifiable, $this->category(), NotificationPreferences::MAIL)
            && Entitlements::current()->allows(Entitlement::EMAIL_NOTIFICATIONS)) {
            $channels[] = 'mail';
        }

        if (NotificationPreferences::allows($notifiable, $this->category(), NotificationPreferences::PUSH)
            && app(WebPushSender::class)->configured()
            && $notifiable->pushSubscriptions()->exists()) {
            $channels[] = WebPushChannel::class;
        }

        return $channels;
    }

    /** @return array<string, mixed> */
    public function toDatabase(User $notifiable): array
    {
        return $this->inApp($notifiable) + ['body' => null, 'url' => null, 'category' => $this->category(), 'tenant_id' => app(CurrentTenant::class)->id()];
    }

    /** What the phone shows: the same title, body and link as the bell. The link is a path of the app; `tag` folds repeats of one kind into one. @return array<string, mixed> */
    public function toWebPush(User $notifiable): array
    {
        $bell = $this->inApp($notifiable);

        return [
            'title' => $bell['title'], 'body' => $bell['body'] ?? null, 'url' => $bell['url'] ?? route('home', absolute: false), 'tag' => $this->category(),
            'tenant_id' => app(CurrentTenant::class)->id(),
        ];
    }

    /** A path inside the current organization, valid outside a request too (commands have no URL defaults). */
    protected function tenantPath(string $route, array $parameters = []): string
    {
        return route($route, ['tenant' => app(CurrentTenant::class)->get()->slug, ...$parameters], absolute: false);
    }
}
