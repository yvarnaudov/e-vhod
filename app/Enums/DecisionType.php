<?php

namespace App\Enums;

/**
 * How an agenda item is decided (ЗУЕС чл. 17). The thresholds are legal requirements; verify them with a lawyer before relying on them.
 */
enum DecisionType: string
{
    case MajorityOfPresent = 'majority_of_present';   // чл. 17, ал. 3 (the default): more than the configured share (50%) of the идеални части PRESENT
    case MajorityOfAll = 'majority_of_all';           // чл. 17, ал. 2, т. 6, 7: more than the configured share (50%) of ALL идеални части
    case FiftyOneOfAll = 'fifty_one_of_all';          // чл. 17, ал. 2, т. 5, 8: at least 51% of ALL идеални части
    case ThreeQuartersOfAll = 'three_quarters_of_all'; // чл. 17, ал. 2, т. 3, 4: at least 75% of ALL идеални части
    case Unanimous = 'unanimous';                     // чл. 17, ал. 2, т. 1: 100% of ALL идеални части
    case Informational = 'informational';             // no vote
    case RemovalFromBuilding = 'removal_from_building'; // чл. 17, ал. 2, т. 2: at least 75% of the идеални части left after the person it is about is deducted; they do not vote
    case TwoThirdsOfAll = 'two_thirds_of_all';        // legacy (before the thresholds followed ЗУЕС): kept so old assemblies still read correctly, not offered any more

    public function label(): string
    {
        return __('enums.decision_type.'.$this->value);
    }

    public function isVoted(): bool
    {
        return $this !== self::Informational;
    }

    /** Only the decisions of чл. 17, ал. 2, т. 3–6 may also be voted without attending (чл. 17а, ал. 1). The system cannot tell т. 5 from т. 8 or т. 6 from т. 7, so the manager says which points they are. */
    public function allowsNonAttendance(): bool
    {
        return in_array($this, [self::ThreeQuartersOfAll, self::FiftyOneOfAll, self::MajorityOfAll], true);
    }

    /** The decision is about a person (чл. 45 ЗС): they must be named, and their own votes do not count. */
    public function isAboutAPerson(): bool
    {
        return $this === self::RemovalFromBuilding;
    }

    /** The rules that can be chosen for a new agenda item (the legacy one only while an item still uses it). @return list<self> */
    public static function offered(bool $withLegacy = false): array
    {
        return array_values(array_filter(self::cases(), fn (self $c) => $withLegacy || $c !== self::TwoThirdsOfAll));
    }
}
