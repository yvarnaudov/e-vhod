<?php

namespace App\Notifications;

use App\Models\User;

/**
 * Per-user choice of how each kind of event reaches them: in the app (the bell), by e-mail and/or as a push message on their phone. Everything is on by
 * default. The choice belongs to the person, so it holds in every organization they belong to.
 */
final class NotificationPreferences
{
    public const IN_APP = 'in_app';

    public const MAIL = 'mail';

    /** Web push to the user's phone or browser (only reaches devices they subscribed on the preferences page). */
    public const PUSH = 'push';

    /** Event categories a user can tune; translated in lang/bg/notifications.php. @return list<string> */
    public static function categories(): array
    {
        return ['signals', 'announcements', 'surveys', 'assemblies', 'payments', 'charges', 'contracts', 'duties', 'privacy'];
    }

    public static function allows(User $user, string $category, string $channel): bool
    {
        return (bool) ($user->notification_preferences[$category][$channel] ?? true);
    }

    /** Full matrix with defaults filled in. @return array<string, array{in_app: bool, mail: bool, push: bool}> */
    public static function matrix(User $user): array
    {
        $matrix = [];
        foreach (self::categories() as $category) {
            $matrix[$category] = [
                self::IN_APP => self::allows($user, $category, self::IN_APP),
                self::MAIL => self::allows($user, $category, self::MAIL),
                self::PUSH => self::allows($user, $category, self::PUSH),
            ];
        }

        return $matrix;
    }

    /** Categories absent from $input keep their value; within a category an absent channel means off (an unchecked box). @param array<string, array<string, mixed>> $input */
    public static function save(User $user, array $input): void
    {
        $saved = $user->notification_preferences ?? [];
        foreach (self::categories() as $category) {
            if (! array_key_exists($category, $input)) {
                continue; // not part of this submission: keep the user's earlier choice
            }

            $saved[$category] = [
                self::IN_APP => filter_var($input[$category][self::IN_APP] ?? false, FILTER_VALIDATE_BOOLEAN),
                self::MAIL => filter_var($input[$category][self::MAIL] ?? false, FILTER_VALIDATE_BOOLEAN),
                self::PUSH => filter_var($input[$category][self::PUSH] ?? false, FILTER_VALIDATE_BOOLEAN),
            ];
        }

        $user->forceFill(['notification_preferences' => $saved])->save();
    }

    /** Has the account behind this address switched e-mail off for the category? (Mails to contact addresses honour it.) */
    public static function mailOptedOut(string $email, string $category): bool
    {
        $user = User::where('email', $email)->first(['id', 'notification_preferences']);

        return $user !== null && ! self::allows($user, $category, self::MAIL);
    }
}
