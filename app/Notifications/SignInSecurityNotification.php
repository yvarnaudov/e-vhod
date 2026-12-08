<?php

namespace App\Notifications;

use Carbon\CarbonImmutable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * To the user themself whenever the way they sign in changes (two-factor on/off, new recovery codes, a sign-in with a recovery code,
 * a passkey added or removed): if it was not them, they learn it from the mail. Always sent, not subject to the notification preferences.
 * The texts are `sign_in.mail.<event>` in lang/bg/sign_in.php.
 */
class SignInSecurityNotification extends Notification
{
    /** Events that are good news when expected: no "if it was not you" line. */
    private const EXPECTED = ['two_factor_enabled', 'passkey_added'];

    /** @param  array<string, string|int>  $details  replacements for the body (count, name) */
    public function __construct(private string $event, private ?string $ip, private CarbonImmutable $at, private array $details = []) {}

    public function event(): string
    {
        return $this->event;
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $key = 'sign_in.mail.'.$this->event;
        $mail = (new MailMessage)
            ->subject(__($key.'.subject'))
            ->greeting(__('notifications.greeting'))
            ->line(__($key.'.body', $this->details + ['count' => 0, 'name' => '']))
            ->line(__('sign_in.mail.when', [
                'date' => $this->at->setTimezone('Europe/Sofia')->format('d.m.Y H:i'),
                'ip' => $this->ip ?? '—',
            ]));

        if (! in_array($this->event, self::EXPECTED, true)) {
            $mail->line(__('sign_in.mail.not_you'));
        }

        return $mail->action(__('sign_in.mail.action'), route('profile.edit'));
    }
}
