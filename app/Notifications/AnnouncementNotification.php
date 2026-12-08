<?php

namespace App\Notifications;

use App\Models\Announcement;
use App\Models\User;
use App\Notifications\Concerns\DeliversToUsers;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

class AnnouncementNotification extends Notification
{
    use DeliversToUsers;

    public function __construct(private Announcement $announcement, private string $organization) {}

    public function category(): string
    {
        return 'announcements';
    }

    /** The e-mail goes out by contact address; an account only gets the bell entry. */
    protected function mailsUsers(): bool
    {
        return false;
    }

    protected function inApp(User $user): array
    {
        return [
            'title' => $this->announcement->title,
            'body' => Str::limit(trim($this->announcement->body), 160),
            'url' => $this->tenantPath('tenant.portal.announcements.show', ['announcement' => $this->announcement->id]),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject($this->announcement->title)->greeting($this->announcement->title);

        foreach (preg_split('/\R{2,}/', trim($this->announcement->body)) as $paragraph) {
            $mail->line(Str::limit($paragraph, 1500));
        }

        $where = $this->announcement->building?->name ?? $this->organization;

        return $mail->line(__('announcements.mail.footer', ['where' => $where.($this->announcement->entrance ? ', '.__('announcements.entrance', ['name' => $this->announcement->entrance->name]) : '')]));
    }
}
