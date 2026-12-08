<?php

namespace App\Notifications;

use App\Models\Payment;
use App\Models\User;
use App\Notifications\Concerns\DeliversToUsers;
use App\Support\Money;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** To an owner's account: a payment for their unit was recorded; the receipt is in the portal. */
class PaymentReceivedNotification extends Notification
{
    use DeliversToUsers;

    public function __construct(private Payment $payment, private string $unitLabel) {}

    public function category(): string
    {
        return 'payments';
    }

    private function amount(): string
    {
        return str_replace('.', ',', Money::format($this->payment->amount_minor)).' '.($this->payment->currency === 'EUR' ? '€' : $this->payment->currency);
    }

    protected function inApp(User $user): array
    {
        return [
            'title' => __('notifications.payment.title', ['amount' => $this->amount()]),
            'body' => __('notifications.payment.body', ['receipt' => $this->payment->receipt_number, 'unit' => $this->unitLabel]),
            'url' => $this->tenantPath('tenant.portal.receipt', ['payment' => $this->payment->id]),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('notifications.payment.title', ['amount' => $this->amount()]))
            ->greeting(__('notifications.greeting'))
            ->line(__('notifications.payment.body', ['receipt' => $this->payment->receipt_number, 'unit' => $this->unitLabel]));
    }
}
