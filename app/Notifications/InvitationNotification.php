<?php

namespace App\Notifications;

use App\Models\Invitation;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class InvitationNotification extends Notification
{
    public function __construct(private Invitation $invitation, private string $tenantName, private string $inviterName) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('invitations.mail.subject', ['tenant' => $this->tenantName]))
            ->greeting(__('invitations.mail.greeting'))
            ->line(__('invitations.mail.intro', ['inviter' => $this->inviterName, 'tenant' => $this->tenantName]))
            ->action(__('invitations.mail.action'), $this->invitation->url())
            ->line(__('invitations.mail.expires', ['days' => Invitation::VALID_DAYS]));
    }
}
