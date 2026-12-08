<?php

namespace App\Notifications;

use App\Models\Survey;
use App\Models\User;
use App\Notifications\Concerns\DeliversToUsers;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** To the owners of a building: a survey is open for their answers, or is about to close and their unit has not answered. */
class SurveyNotification extends Notification
{
    use DeliversToUsers;

    public const OPENED = 'opened';

    public const REMINDER = 'reminder';

    public function __construct(private Survey $survey, private string $kind) {}

    public function category(): string
    {
        return 'surveys';
    }

    protected function inApp(User $user): array
    {
        return [
            'title' => __("surveys.notify.{$this->kind}.title", ['title' => $this->survey->title]),
            'body' => $this->body(),
            'url' => $this->tenantPath('tenant.portal.surveys.show', ['survey' => $this->survey->id]),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__("surveys.notify.{$this->kind}.title", ['title' => $this->survey->title]))
            ->greeting($this->survey->title)
            ->line($this->body())
            ->action(__('surveys.notify.action'), url($this->tenantPath('tenant.portal.surveys.show', ['survey' => $this->survey->id])));
    }

    private function body(): string
    {
        $body = __("surveys.notify.{$this->kind}.body", ['building' => $this->survey->building?->name ?? '']);

        return $this->survey->closes_at === null
            ? $body
            : $body.' '.__('surveys.notify.until', ['date' => $this->survey->closes_at->setTimezone('Europe/Sofia')->format('d.m.Y H:i')]);
    }
}
