<?php

namespace App\Notifications;

use App\Models\Assembly;
use App\Models\User;
use App\Notifications\Concerns\DeliversToUsers;
use App\Tenancy\CurrentTenant;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** "The general assembly of your building has started" — to the owners with an account, in the bell and/or by e-mail as they chose (category: assemblies). */
class AssemblyStartedNotification extends Notification
{
    use DeliversToUsers;

    public function __construct(private Assembly $assembly) {}

    public function category(): string
    {
        return 'assemblies';
    }

    /** Where the owner goes: the meeting page when they may take part from the portal, the portal home otherwise. */
    private function path(): string
    {
        return $this->canJoin()
            ? $this->tenantPath('tenant.portal.assemblies.show', ['assembly' => $this->assembly->id])
            : $this->tenantPath('tenant.portal.home');
    }

    private function canJoin(): bool
    {
        return (bool) (app(CurrentTenant::class)->get()->settings['portal_assembly'] ?? true);
    }

    private function body(): string
    {
        return __($this->canJoin() ? 'assemblies.started_notice.body_join' : 'assemblies.started_notice.body', ['type' => mb_strtolower($this->assembly->type->label()), 'location' => $this->assembly->location]);
    }

    protected function inApp(User $user): array
    {
        return ['title' => __('assemblies.started_notice.title', ['building' => $this->assembly->building->name]), 'body' => $this->body(), 'url' => $this->path()];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('assemblies.started_notice.title', ['building' => $this->assembly->building->name]))
            ->greeting(__('assemblies.mail.greeting'))
            ->line($this->body())
            ->action(__($this->canJoin() ? 'assemblies.started_notice.join' : 'assemblies.started_notice.open'), url($this->path()));
    }
}
