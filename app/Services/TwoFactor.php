<?php

namespace App\Services;

use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/**
 * Sign-in with a second factor: a time-based code (TOTP, RFC 6238) from an authenticator app, or one of the one-time recovery codes.
 *
 * Switching on is two steps: start() stores a new secret, confirm() switches the factor on once the app gives a valid code for it,
 * so a secret that was never scanned cannot lock anybody out.
 */
class TwoFactor
{
    /** How many recovery codes a user gets; each works once. */
    public const RECOVERY_CODES = 8;

    /** Codes of the step before and after the current one are accepted too: phones' clocks drift. */
    private const WINDOW = 1;

    /** No 0/O and 1/I: the codes are read off paper. */
    private const ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    public function __construct(private Google2FA $google2fa) {}

    /** Begins switching on (or starts over): a new secret, not in force until confirmed. */
    public function start(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => $this->google2fa->generateSecretKey(32),
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_step' => null,
        ])->save();
    }

    /**
     * Switches the factor on when the code fits the pending secret, and returns the recovery codes (shown once, only their hashes are kept).
     *
     * @return list<string>|null null when the code is wrong or nothing is pending
     */
    public function confirm(User $user, string $code): ?array
    {
        if ($user->two_factor_secret === null || $user->hasTwoFactor() || ! $this->acceptCode($user, $code)) {
            return null;
        }

        $user->forceFill(['two_factor_confirmed_at' => now()]);
        // A device that was remembered before is signed out at its next visit: it never gave a code.
        $user->setRememberToken(Str::random(60));
        $codes = $this->replaceRecoveryCodes($user);

        $this->journal($user, 'two_factor_enabled');

        return $codes;
    }

    public function disable(User $user): void
    {
        $wasOn = $user->hasTwoFactor();

        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_step' => null,
        ])->save();

        if ($wasOn) {
            $this->journal($user, 'two_factor_disabled');
        }
    }

    /** @return list<string> the new recovery codes; the old ones stop working */
    public function regenerateRecoveryCodes(User $user): array
    {
        $codes = $this->replaceRecoveryCodes($user);
        $this->journal($user, 'two_factor_recovery_regenerated');

        return $codes;
    }

    /** Checks a code from the app; each code (each 30-second step) is accepted once, even by two requests at the same moment. */
    public function acceptCode(User $user, string $code): bool
    {
        $code = preg_replace('/\s+/', '', $code);

        if ($user->two_factor_secret === null || ! preg_match('/^\d{6}$/', $code)) {
            return false;
        }

        $last = (int) $user->two_factor_last_step;
        $step = $this->google2fa->verifyKeyNewer($user->two_factor_secret, $code, $last, self::WINDOW);

        if (! is_int($step)) {
            return false;
        }

        // Only the request that moves the step forward wins; a replay of the same code finds it already moved.
        $moved = User::whereKey($user->getKey())
            ->where(fn ($q) => $q->whereNull('two_factor_last_step')->orWhere('two_factor_last_step', '<', $step))
            ->update(['two_factor_last_step' => $step]);

        if ($moved !== 1) {
            return false;
        }

        $user->two_factor_last_step = $step;
        $user->syncOriginalAttribute('two_factor_last_step');

        return true;
    }

    /** Uses up one recovery code. */
    public function acceptRecoveryCode(User $user, string $code): bool
    {
        $hash = self::hash($code);

        if (! $user->hasTwoFactor() || $hash === null) {
            return false;
        }

        $used = DB::transaction(function () use ($user, $hash) {
            $fresh = User::whereKey($user->getKey())->lockForUpdate()->first();
            $left = $fresh->two_factor_recovery_codes ?? [];
            $match = collect($left)->search(fn ($stored) => hash_equals($stored, $hash));

            if ($match === false) {
                return false;
            }

            unset($left[$match]);
            $fresh->forceFill(['two_factor_recovery_codes' => array_values($left)])->save();
            $user->setRawAttributes($fresh->getAttributes(), true);

            return true;
        });

        if ($used) {
            $this->journal($user, 'two_factor_recovery_used');
        }

        return $used;
    }

    public function recoveryCodesLeft(User $user): int
    {
        return count($user->two_factor_recovery_codes ?? []);
    }

    /** What the authenticator app reads: the issuer is the app's name, the account the user's e-mail. */
    public function uri(User $user): string
    {
        return $this->google2fa->getQRCodeUrl((string) config('app.name'), $user->email, $user->two_factor_secret);
    }

    /** The same as a QR code (inline SVG, without the XML declaration). */
    public function qrSvg(User $user): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle(192, 1), new SvgImageBackEnd)))->writeString($this->uri($user));

        return trim(preg_replace('/^<\?xml[^>]*\?>/', '', $svg));
    }

    /** The secret in groups of four, for typing it into an app by hand. */
    public function readableSecret(User $user): string
    {
        return trim(chunk_split((string) $user->two_factor_secret, 4, ' '));
    }

    /** @return list<string> */
    private function replaceRecoveryCodes(User $user): array
    {
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODES; $i++) {
            $codes[] = $this->randomGroup().'-'.$this->randomGroup();
        }

        $user->forceFill(['two_factor_recovery_codes' => array_map(fn ($c) => self::hash($c), $codes)])->save();

        return $codes;
    }

    private function randomGroup(): string
    {
        $group = '';
        for ($i = 0; $i < 5; $i++) {
            $group .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $group;
    }

    /** Recovery codes are compared without case, spaces and dashes, as people type them. */
    private static function hash(string $code): ?string
    {
        $normal = strtoupper(preg_replace('/[\s-]+/', '', $code));

        return preg_match('/^['.self::ALPHABET.']{10}$/', $normal) ? hash('sha256', $normal) : null;
    }

    private function journal(User $user, string $action): void
    {
        $details = $action === 'two_factor_recovery_used' ? ['count' => $this->recoveryCodesLeft($user)] : [];

        app(SignInJournal::class)->record($user, $action, $details);
    }
}
