<?php

namespace App\Notifications;

use App\Models\User;
use App\Notifications\Concerns\DeliversToUsers;
use App\Support\Money;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** To an owner's account: new charges were created for their unit(s). */
class NewChargesNotification extends Notification
{
    use DeliversToUsers;

    /** @param list<array{unit_id: string, unit: string, count: int, amount: int}> $units */
    public function __construct(private array $units, private string $currency) {}

    public function category(): string
    {
        return 'charges';
    }

    private function money(int $minor): string
    {
        return str_replace('.', ',', Money::format($minor)).' '.($this->currency === 'EUR' ? '€' : $this->currency);
    }

    /** @return list<string> */
    private function lines(): array
    {
        return array_map(fn ($u) => "{$u['unit']}: ".$this->money($u['amount']), $this->units);
    }

    protected function inApp(User $user): array
    {
        $total = array_sum(array_column($this->units, 'amount'));

        return [
            'title' => __('notifications.charges.title', ['amount' => $this->money($total)]),
            'body' => implode(' · ', $this->lines()),
            'url' => count($this->units) === 1
                ? $this->tenantPath('tenant.portal.unit', ['unit' => $this->units[0]['unit_id']])
                : $this->tenantPath('tenant.portal.home'),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject(__('notifications.charges.title', ['amount' => $this->money(array_sum(array_column($this->units, 'amount')))]))
            ->greeting(__('notifications.greeting'))
            ->line(__('notifications.charges.intro'));

        foreach ($this->lines() as $line) {
            $mail->line('• '.$line);
        }

        return $mail;
    }
}
