<?php

namespace App\Notifications;

use App\Models\User;
use App\Notifications\Concerns\DeliversToUsers;
use App\Support\Money;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ChargeReminderNotification extends Notification
{
    use DeliversToUsers;

    /**
     * @param  list<array{description: string, due: string, amount: int}>  $charges
     * @param  array{bank: string, iban: string, holder: string}|null  $account
     */
    public function __construct(private string $building, private string $unit, private array $charges, private string $currency, private ?array $account, private ?string $unitId = null) {}

    public function category(): string
    {
        return 'charges';
    }

    /** The reminder e-mail goes out by contact address; an account only gets the bell entry. */
    protected function mailsUsers(): bool
    {
        return false;
    }

    protected function inApp(User $user): array
    {
        $total = array_sum(array_column($this->charges, 'amount'));

        return [
            'title' => __('notifications.charges.overdue_title', ['unit' => $this->unit]),
            'body' => __('notifications.charges.overdue_body', ['amount' => str_replace('.', ',', Money::format($total)).' '.($this->currency === 'EUR' ? '€' : $this->currency)]),
            'url' => $this->unitId ? $this->tenantPath('tenant.portal.unit', ['unit' => $this->unitId]) : $this->tenantPath('tenant.portal.home'),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject(__('reminders.subject', ['building' => $this->building, 'unit' => $this->unit]))
            ->greeting(__('reminders.greeting'))
            ->line(__('reminders.intro', ['building' => $this->building, 'unit' => $this->unit]));

        $total = 0;
        foreach ($this->charges as $c) {
            $mail->line(__('reminders.line', ['description' => $c['description'], 'due' => $c['due'], 'amount' => Money::format($c['amount']), 'currency' => $this->currency]));
            $total += $c['amount'];
        }

        $mail->line(__('reminders.total', ['amount' => Money::format($total), 'currency' => $this->currency]));

        if ($this->account) {
            $mail->line(__('reminders.pay_to', ['holder' => $this->account['holder'], 'bank' => $this->account['bank'], 'iban' => $this->account['iban']]))
                ->line(__('reminders.reference', ['reference' => $this->unit]));
        }

        return $mail->line(__('reminders.ignore'));
    }
}
