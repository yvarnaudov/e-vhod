<?php

namespace App\Support;

use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Sends notifications without ever breaking the action that triggered them.
 * If the mail server is down the failure is reported (logged) and the caller just learns it did not go out.
 */
final class SafeMail
{
    /** @return bool whether the notification was handed to the mailer */
    public static function to(string $email, BaseNotification $notification): bool
    {
        return self::attempt(fn () => Notification::route('mail', $email)->notify($notification));
    }

    /** @return bool whether the notification was handed to the mailer */
    public static function user(object $user, BaseNotification $notification): bool
    {
        return self::attempt(fn () => $user->notify($notification));
    }

    private static function attempt(callable $send): bool
    {
        try {
            $send();

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
