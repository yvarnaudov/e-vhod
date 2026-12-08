<?php

namespace App\Notifications;

use App\Domain\Assemblies\AssemblyRules;
use App\Models\Assembly;
use App\Models\User;
use App\Notifications\Concerns\DeliversToUsers;
use App\Tenancy\CurrentTenant;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AssemblyInvitationNotification extends Notification
{
    use DeliversToUsers;

    public function __construct(private Assembly $assembly, private string $organization) {}

    public function category(): string
    {
        return 'assemblies';
    }

    protected function mailsUsers(): bool
    {
        return false;
    }

    protected function inApp(User $user): array
    {
        return [
            'title' => __('assemblies.mail.subject', ['building' => $this->assembly->building->name, 'date' => $this->assembly->scheduled_at->format('d.m.Y')]),
            'body' => __('assemblies.mail.when', ['date' => $this->assembly->scheduled_at->format('d.m.Y'), 'time' => $this->assembly->scheduled_at->format('H:i')]),
            'url' => $user->hasPermission('assemblies.view')
                ? $this->tenantPath('tenant.assemblies.show', ['assembly' => $this->assembly->id])
                : $this->tenantPath('tenant.portal.home'),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject(__('assemblies.mail.subject', ['building' => $this->assembly->building->name, 'date' => $this->assembly->scheduled_at->format('d.m.Y')]))
            ->greeting(__('assemblies.mail.greeting'))
            ->line(__('assemblies.mail.intro', ['organization' => $this->organization, 'building' => $this->assembly->building->name]))
            ->line(__('assemblies.mail.when', ['date' => $this->assembly->scheduled_at->format('d.m.Y'), 'time' => $this->assembly->scheduled_at->format('H:i')]))
            ->line(__('assemblies.mail.where', ['location' => $this->assembly->location]))
            ->line(__('assemblies.mail.agenda'));

        foreach ($this->assembly->items as $item) {
            $mail->line("{$item->position}. {$item->title}");
        }

        if ($this->assembly->hasVideo()) {
            $mail->line(__('assemblies.mail.video', ['url' => $this->assembly->meeting_url]));
            if (filled($this->assembly->meeting_note)) {
                $mail->line(__('assemblies.mail.video_note', ['note' => $this->assembly->meeting_note]));
            }
        }

        $rules = AssemblyRules::for(app(CurrentTenant::class)->get());

        return $mail->line(__('assemblies.invitation.quorum_notice', [
            'delay' => $rules->repeatDelayMinutes, 'repeat' => rtrim(rtrim(number_format($rules->repeatQuorumBp / 100, 2, ',', ''), '0'), ','),
        ]));
    }
}
