<?php

namespace App\Notifications;

use App\Models\Contract;
use App\Models\User;
use App\Notifications\Concerns\DeliversToUsers;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** To the people who manage suppliers: a contract ends soon and the notice period has started. */
class ContractExpiringNotification extends Notification
{
    use DeliversToUsers;

    public function __construct(private Contract $contract) {}

    public function category(): string
    {
        return 'contracts';
    }

    /** @return array{subject: string, date: string, supplier: string, building: string, days: int} */
    private function params(): array
    {
        return [
            'subject' => $this->contract->subject,
            'date' => $this->contract->ends_on->format('d.m.Y'),
            'supplier' => $this->contract->supplier->name,
            'building' => $this->contract->building->name,
            'days' => $this->contract->renewal_notice_days,
        ];
    }

    protected function inApp(User $user): array
    {
        return [
            'title' => __('notifications.contract.title', $this->params()),
            'body' => __('notifications.contract.body', $this->params()),
            'url' => $this->tenantPath('tenant.contracts.show', ['contract' => $this->contract->id]),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('notifications.contract.title', $this->params()))
            ->greeting(__('notifications.greeting'))
            ->line(__('notifications.contract.body', $this->params()));
    }
}
