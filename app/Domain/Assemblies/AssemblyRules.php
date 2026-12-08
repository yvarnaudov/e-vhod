<?php

namespace App\Domain\Assemblies;

use App\Models\Tenant;

/**
 * The legal parameters of an assembly, per organization and configurable (Settings page).
 * Defaults follow ЗУЕС чл. 15 and 17 as read from its text (version ДВ бр. 81/2024) — they MUST be confirmed with a lawyer before real use.
 *  - quorum: at least 51% of all идеални части are present; the repeat session an hour later needs at least 26%; the one the next day needs none.
 *  - majority: "more than 50%" is used by the two kinds of decision that need more than half (of the present parts, or of all of them).
 */
final readonly class AssemblyRules
{
    public const DEFAULTS = ['quorum_pct' => 51, 'majority_pct' => 50, 'notice_days' => 7, 'repeat_delay_minutes' => 60, 'repeat_quorum_pct' => 26, 'dominant_quorum_pct' => 75];

    public function __construct(
        public int $quorumBp = 5100,
        public int $majorityBp = 5000,
        public int $noticeDays = 7,
        public int $repeatDelayMinutes = 60,
        public int $repeatQuorumBp = 2600,
        /** @var list<string> days (Y-m-d) the Council of Ministers declared rest days, on which no assembly is convened (ЗУЕС чл. 13, ал. 8) */
        public array $restDays = [],
        /** the quorum when one owner has more than 51 % of the идеални части (ЗУЕС чл. 15, ал. 4) */
        public int $dominantQuorumBp = 7500,
    ) {}

    public static function for(Tenant $tenant): self
    {
        $s = ($tenant->settings['assembly'] ?? []) + self::DEFAULTS;

        return new self(
            (int) round($s['quorum_pct'] * 100),
            (int) round($s['majority_pct'] * 100),
            (int) $s['notice_days'],
            (int) $s['repeat_delay_minutes'],
            (int) round($s['repeat_quorum_pct'] * 100),
            array_values((array) ($s['extra_rest_days'] ?? [])),
            (int) round($s['dominant_quorum_pct'] * 100),
        );
    }
}
