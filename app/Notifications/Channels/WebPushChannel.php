<?php

namespace App\Notifications\Channels;

use App\Models\User;
use App\Support\WebPush\WebPushSender;
use Illuminate\Notifications\Notification;

/** Delivers a notification to every device the user has subscribed (`toWebPush()` of the notification says what). */
class WebPushChannel
{
    public function __construct(private WebPushSender $sender) {}

    public function send(User $notifiable, Notification $notification): void
    {
        $payload = $notification->toWebPush($notifiable);

        foreach ($notifiable->pushSubscriptions()->get() as $device) {
            $this->sender->send($device, $payload);
        }
    }
}
