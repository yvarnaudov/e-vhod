<?php

namespace App\Notifications;

use App\Models\Building;
use App\Models\User;
use App\Notifications\Concerns\DeliversToUsers;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A deadline the law puts on the board is near (a mandate, a professional manager's contract, the yearly assembly, the register). Category: duties. */
class DutyReminderNotification extends Notification
{
    use DeliversToUsers;

    /** @param array<string, mixed> $params */
    public function __construct(private string $key, private Building $building, private array $params) {}

    public function category(): string
    {
        return 'duties';
    }

    /** @return array<string, mixed> */
    private function params(): array
    {
        return $this->params + ['building' => $this->building->name];
    }

    protected function inApp(User $user): array
    {
        return [
            'title' => __("notifications.duty.{$this->key}.title", $this->params()),
            'body' => __("notifications.duty.{$this->key}.body", $this->params()),
            'url' => match (true) {
                str_starts_with($this->key, 'passport') => $this->tenantPath('tenant.passport.show', ['building' => $this->building->id]),
                // The building's registry steps open from the dashboard (the building switcher), not from a page of their own.
                str_starts_with($this->key, 'registry') => $this->tenantPath('tenant.dashboard'),
                default => $this->tenantPath('tenant.assemblies.index'),
            },
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__("notifications.duty.{$this->key}.title", $this->params()))
            ->greeting(__('notifications.greeting'))
            ->line(__("notifications.duty.{$this->key}.body", $this->params()));
    }
}
