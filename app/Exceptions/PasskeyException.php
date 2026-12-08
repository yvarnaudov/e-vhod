<?php

namespace App\Exceptions;

use RuntimeException;

/** A passkey ceremony that did not succeed; the message is for the user (lang/bg/passkeys.php). */
class PasskeyException extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }

    /** The signature, origin, challenge or user verification did not check out. */
    public static function invalid(): self
    {
        return new self(__('passkeys.errors.invalid'), 'invalid');
    }

    /** The options were never made in this session, were used already, or are too old. */
    public static function expired(): self
    {
        return new self(__('passkeys.errors.expired'), 'expired');
    }

    /** A passkey we do not know: removed from the account, or made for another site. The browser is told to forget it. */
    public static function unknown(): self
    {
        return new self(__('passkeys.errors.unknown'), 'unknown');
    }

    public static function duplicate(): self
    {
        return new self(__('passkeys.errors.duplicate'), 'duplicate');
    }
}
