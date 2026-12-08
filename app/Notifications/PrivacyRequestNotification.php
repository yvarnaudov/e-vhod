<?php

namespace App\Notifications;

use App\Models\PrivacyRequest;
use App\Models\User;
use App\Notifications\Concerns\DeliversToUsers;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** To the people who handle personal data: an owner or resident asked for their data to be erased. */
class PrivacyRequestNotification extends Notification
{
    use DeliversToUsers;

    public function __construct(private PrivacyRequest $request) {}

    public function category(): string
    {
        return 'privacy';
    }

    protected function inApp(User $user): array
    {
        return [
            'title' => __('notifications.privacy.title'),
            'body' => __('notifications.privacy.body', ['name' => $this->request->person->name]),
            'url' => $this->tenantPath('tenant.privacy-requests.index'),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('notifications.privacy.title'))
            ->greeting(__('notifications.greeting'))
            ->line(__('notifications.privacy.body', ['name' => $this->request->person->name]));
    }
}
