<?php

namespace App\Support\WebPush;

use App\Models\PushSubscription;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Throwable;

/**
 * Sends one push message to one device. The only place that talks to the push services, so tests replace it
 * (`app()->instance(WebPushSender::class, …)`). A device the push service no longer knows (404/410) is forgotten.
 */
class WebPushSender
{
    /** Push is offered only when the server has a key pair and the arithmetic extension the encryption library needs (it refuses to run without one). */
    public function configured(): bool
    {
        return (bool) (config('webpush.vapid.public_key') && config('webpush.vapid.private_key') && (extension_loaded('gmp') || extension_loaded('bcmath')));
    }

    /** @param array<string, mixed> $payload title, body, url, tag… (read by public/sw.js) */
    public function send(PushSubscription $device, array $payload): bool
    {
        if (! $this->configured()) {
            return false;
        }

        try {
            $webPush = new WebPush(['VAPID' => [
                'subject' => config('webpush.vapid.subject'),
                'publicKey' => config('webpush.vapid.public_key'),
                'privateKey' => config('webpush.vapid.private_key'),
            ]]);

            $report = $webPush->sendOneNotification(
                Subscription::create(['endpoint' => $device->endpoint, 'publicKey' => $device->p256dh, 'authToken' => $device->auth, 'contentEncoding' => $device->content_encoding]),
                json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ['TTL' => config('webpush.ttl')],
            );

            if ($report->isSubscriptionExpired()) {
                $device->delete();

                return false;
            }

            if ($report->isSuccess()) {
                $device->forceFill(['last_used_at' => now()])->saveQuietly();
            }

            return $report->isSuccess();
        } catch (Throwable $e) {
            report($e); // a push never breaks the action that caused it

            return false;
        }
    }
}
