<?php

namespace App\Domain\Compliance;

use App\Models\Tenant;
use Carbon\CarbonInterface;

/**
 * What the register of professional managers (ЗУЕС чл. 47б–47в) asks of an organization that manages buildings as a business:
 * a certificate (valid up to 5 years) and a «Професионална отговорност» insurance renewed every year. This only watches the
 * dates the organization entered; it does not check the register. Which organizations count as professional managers is for a lawyer.
 */
final class ManagerRegistration
{
    public const CERTIFICATE = 'certificate';

    public const INSURANCE = 'insurance';

    public const MISSING = 'missing';

    public const EXPIRED = 'expired';

    public const EXPIRING = 'expiring';

    /** A date this close is "expiring": a renewal of the certificate alone takes the ministry up to 30 days (чл. 47в, ал. 1). */
    public const WARN_DAYS = 60;

    /**
     * What needs attention, most urgent first. Empty when the organization is not a professional manager or everything is in order.
     *
     * @return list<array{kind: string, state: string, date: ?string}>
     */
    public static function problems(Tenant $tenant, ?CarbonInterface $today = null): array
    {
        if (! $tenant->is_professional_manager) {
            return [];
        }

        $today ??= today();
        $problems = [];

        foreach ([
            self::CERTIFICATE => $tenant->manager_register_valid_to,
            self::INSURANCE => $tenant->manager_insurance_valid_to,
        ] as $kind => $validTo) {
            $state = self::state($validTo, $today);

            if ($state !== null) {
                $problems[] = ['kind' => $kind, 'state' => $state, 'date' => $validTo?->toDateString()];
            }
        }

        $rank = [self::EXPIRED => 0, self::MISSING => 1, self::EXPIRING => 2];
        usort($problems, fn ($a, $b) => $rank[$a['state']] <=> $rank[$b['state']]);

        return $problems;
    }

    /** One line for the head of a document: the register entry, as the organization gave it. Null when there is nothing to print. */
    public static function line(Tenant $tenant): ?string
    {
        if (! $tenant->is_professional_manager || blank($tenant->manager_register_number)) {
            return null;
        }

        $line = __('compliance.register_line', ['number' => $tenant->manager_register_number]);

        return $tenant->manager_register_valid_to
            ? $line.' '.__('compliance.register_valid_to', ['date' => $tenant->manager_register_valid_to->format('d.m.Y')])
            : $line;
    }

    private static function state(?CarbonInterface $validTo, CarbonInterface $today): ?string
    {
        if ($validTo === null) {
            return self::MISSING;
        }

        if ($validTo->lt($today->copy()->startOfDay())) {
            return self::EXPIRED;
        }

        return $validTo->lte($today->copy()->startOfDay()->addDays(self::WARN_DAYS)) ? self::EXPIRING : null;
    }
}
