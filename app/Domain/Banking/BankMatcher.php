<?php

namespace App\Domain\Banking;

use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Payment;
use App\Models\Unit;
use Illuminate\Support\Collection;

/**
 * Suggests which unit an incoming bank transfer belongs to, in the order the spec describes:
 *  1. the payment reference names the unit ("ап. 12", "вх. А", "гараж 3");
 *  2. the counterparty IBAN was seen before on a payment for a unit;
 *  3. the counterparty name matches an owner.
 * Confidence: high (reference), medium (IBAN history, or reference contradicted by other evidence), low (name only).
 * Build once per account (it preloads the building) and call suggest() for each transaction.
 */
class BankMatcher
{
    public const HIGH = 'high';

    public const MEDIUM = 'medium';

    public const LOW = 'low';

    /** @var Collection<int, Unit> */
    private Collection $units;

    /** @var array<string, array<string, true>> normalized iban => set of unit ids paid from it before */
    private array $ibanHistory = [];

    /** @var array<string, list<string>> unit id => normalized owner names */
    private array $owners = [];

    private const MARKER_TYPES = [
        'ап' => ['apartment', 'maisonette', 'studio'], 'апартамент' => ['apartment', 'maisonette', 'studio'], 'ap' => ['apartment', 'maisonette', 'studio'],
        'apt' => ['apartment', 'maisonette', 'studio'], 'гараж' => ['garage'], 'гар' => ['garage'], 'мазе' => ['cellar'],
        'ателие' => ['studio'], 'магазин' => ['shop'], 'офис' => ['office'], 'обект' => null,
    ];

    public function __construct(BankAccount $account)
    {
        $this->units = Unit::where('building_id', $account->building_id)
            ->with(['type:id,code,name', 'entrance:id,name', 'ownerships.person:id,name'])->get();

        foreach ($this->units as $unit) {
            $this->owners[$unit->id] = $unit->ownerships->map(fn ($o) => self::normalizeName($o->person->name))->filter()->values()->all();
        }

        $history = BankTransaction::where('bank_account_id', $account->id)->whereNotNull('matched_payment_id')->whereNotNull('counterparty_iban')->get();
        $payments = Payment::whereIn('id', $history->pluck('matched_payment_id'))->pluck('unit_id', 'id');
        foreach ($history as $tx) {
            if (isset($payments[$tx->matched_payment_id])) {
                $this->ibanHistory[$tx->counterparty_iban][$payments[$tx->matched_payment_id]] = true;
            }
        }
    }

    public function suggest(BankTransaction $tx): ?MatchSuggestion
    {
        if (! $tx->isIncoming()) {
            return null;
        }

        $byReference = $this->byReference($tx->reference ?? '');
        $byIban = $tx->counterparty_iban ? array_keys($this->ibanHistory[$tx->counterparty_iban] ?? []) : [];
        $byName = $this->byName($tx->counterparty_name ?? '');

        $reasons = [];

        if (count($byReference) === 1) {
            $unit = $byReference[0];
            $reasons[] = 'reference';
            $confidence = self::HIGH;

            // Other evidence that points at a DIFFERENT unit makes the reference suspicious.
            $conflict = ($byIban && ! in_array($unit, $byIban, true)) || ($byName && ! in_array($unit, $byName, true));
            if ($conflict) {
                return new MatchSuggestion($unit, self::MEDIUM, [...$reasons, 'conflict']);
            }
            if (in_array($unit, $byIban, true)) {
                $reasons[] = 'iban';
            }
            if (in_array($unit, $byName, true)) {
                $reasons[] = 'name';
            }

            return new MatchSuggestion($unit, $confidence, $reasons);
        }

        if (count($byIban) === 1) {
            $unit = $byIban[0];
            $reasons[] = 'iban';
            if (in_array($unit, $byName, true)) {
                $reasons[] = 'name';

                return new MatchSuggestion($unit, self::HIGH, $reasons);
            }

            return new MatchSuggestion($unit, self::MEDIUM, $reasons);
        }

        if (count($byName) === 1) {
            return new MatchSuggestion($byName[0], self::LOW, ['name']);
        }

        return null;
    }

    /** Units named in the reference; empty when none or ambiguous matches cannot be narrowed to the markers used. @return list<string> */
    private function byReference(string $reference): array
    {
        $text = mb_strtolower($reference);
        $entrance = null;
        if (preg_match('/вх\.?\s*([a-zа-я0-9])\b/iu', $text, $m)) {
            $entrance = mb_strtolower($m[1]);
        }

        $found = [];
        preg_match_all('/(ап(?:артамент)?|гараж|гар|мазе|ателие|магазин|офис|обект|apt|ap)\.?\s*(?:№|n|no)?\.?\s*(\d+[a-zа-я]?)/iu', $text, $matches, PREG_SET_ORDER);

        foreach ($matches as [, $marker, $number]) {
            $types = self::MARKER_TYPES[$marker] ?? null;

            $candidates = $this->units->filter(fn (Unit $u) => mb_strtolower($u->number) === mb_strtolower($number)
                && ($types === null || in_array($u->type?->code, $types, true))
                && ($entrance === null || $u->entrance === null || mb_strtolower($u->entrance->name) === $entrance));

            foreach ($candidates as $unit) {
                $found[$unit->id] = true;
            }
        }

        return array_keys($found);
    }

    /** Units owned by someone whose name matches the counterparty (Cyrillic/Latin insensitive). @return list<string> */
    private function byName(string $counterparty): array
    {
        $needle = self::normalizeName($counterparty);
        if ($needle === '') {
            return [];
        }

        $found = [];
        foreach ($this->owners as $unitId => $names) {
            foreach ($names as $name) {
                if ($name === $needle || self::sameTokens($name, $needle)) {
                    $found[$unitId] = true;
                }
            }
        }

        return array_keys($found);
    }

    private static function sameTokens(string $a, string $b): bool
    {
        $x = explode(' ', $a);
        $y = explode(' ', $b);
        sort($x);
        sort($y);

        return count($x) >= 2 && $x === $y; // "petrov ivan" == "ivan petrov"
    }

    /** Lower-case Latin transliteration without punctuation: "Иван Петров" and "IVAN PETROV" compare equal. */
    public static function normalizeName(string $name): string
    {
        $map = [
            'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ж' => 'zh', 'з' => 'z', 'и' => 'i', 'й' => 'y',
            'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u',
            'ф' => 'f', 'х' => 'h', 'ц' => 'ts', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'sht', 'ъ' => 'a', 'ь' => 'y', 'ю' => 'yu', 'я' => 'ya',
        ];

        $latin = strtr(mb_strtolower($name), $map);
        $latin = preg_replace('/[^a-z ]+/', ' ', $latin);

        return trim(preg_replace('/\s+/', ' ', $latin));
    }
}
