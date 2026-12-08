<?php

namespace App\Notifications;

use App\Models\Signal;
use App\Models\User;
use App\Notifications\Concerns\DeliversToUsers;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Mail about a signal: to the reporter when its status changes, to a user when it is assigned to them. */
class SignalNotification extends Notification
{
    use DeliversToUsers;

    public function __construct(private Signal $signal, private string $kind) {}

    public function category(): string
    {
        return 'signals';
    }

    protected function inApp(User $user): array
    {
        $s = $this->signal;

        return [
            'title' => __("signals.mail.{$this->kind}.subject", ['title' => $s->title]),
            'body' => __("signals.mail.{$this->kind}.line", ['title' => $s->title, 'building' => $s->building->name, 'status' => $s->status->label()]),
            'url' => $user->hasPermission('signals.view')
                ? $this->tenantPath('tenant.signals.show', ['signal' => $s->id])
                : $this->tenantPath('tenant.portal.signals.show', ['signal' => $s->id]),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $s = $this->signal;

        return (new MailMessage)
            ->subject(__("signals.mail.{$this->kind}.subject", ['title' => $s->title]))
            ->greeting(__('signals.mail.greeting'))
            ->line(__("signals.mail.{$this->kind}.line", ['title' => $s->title, 'building' => $s->building->name, 'status' => $s->status->label()]))
            ->when($s->location, fn ($m) => $m->line(__('signals.mail.location', ['location' => $s->location])));
    }
}
