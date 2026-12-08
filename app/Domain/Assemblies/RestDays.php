<?php

namespace App\Domain\Assemblies;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The days on which the general assembly may not be convened, «освен в неотложни случаи» (ЗУЕС чл. 13, ал. 8): the official holidays
 * (Кодекс на труда, чл. 154, ал. 1) and the days the Council of Ministers declares rest days. The first group is calculated; the second
 * changes every year by decree, so the organization lists those days in Settings. Weekends are not on the list — the law does not name them.
 */
final class RestDays
{
    /** month-day => name key (lang `assemblies.rest_days`) */
    private const FIXED = [
        '01-01' => 'new_year', '03-03' => 'liberation', '05-01' => 'labour', '05-06' => 'st_george', '05-24' => 'culture',
        '09-06' => 'unification', '09-22' => 'independence', '12-24' => 'christmas_eve', '12-25' => 'christmas', '12-26' => 'christmas_second',
    ];

    /**
     * The name of the holiday or rest day, or null for an ordinary day.
     *
     * @param  list<string>  $extra  days (Y-m-d) declared by the Council of Ministers
     */
    public static function name(CarbonInterface $date, array $extra = []): ?string
    {
        $day = CarbonImmutable::instance($date)->startOfDay();

        if (isset(self::FIXED[$day->format('m-d')])) {
            return __('assemblies.rest_days.'.self::FIXED[$day->format('m-d')]);
        }

        $easter = self::orthodoxEaster($day->year);
        foreach (['easter_friday' => -2, 'easter_saturday' => -1, 'easter' => 0, 'easter_monday' => 1] as $key => $offset) {
            if ($day->equalTo($easter->addDays($offset))) {
                return __('assemblies.rest_days.'.$key);
            }
        }

        return in_array($day->toDateString(), $extra, true) ? __('assemblies.rest_days.decree') : null;
    }

    /** Orthodox Easter Sunday (Gregorian date): Meeus' Julian algorithm, +13 days (valid 1900–2099). */
    public static function orthodoxEaster(int $year): CarbonImmutable
    {
        $a = $year % 4;
        $b = $year % 7;
        $c = $year % 19;
        $d = (19 * $c + 15) % 30;
        $e = (2 * $a + 4 * $b - $d + 34) % 7;
        $month = intdiv($d + $e + 114, 31);
        $day = ($d + $e + 114) % 31 + 1;

        return CarbonImmutable::create($year, $month, $day)->addDays(13);
    }

    /**
     * «2026-12-31\n01.01.2027» → the valid days as Y-m-d, sorted; `$invalid` gets the lines that are not dates.
     *
     * @param  list<string>  $invalid
     * @return list<string>
     */
    public static function parse(?string $text, array &$invalid = []): array
    {
        $days = [];
        foreach (preg_split('/[\r\n,;]+/', (string) $text) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $parsed = null;
            foreach (['Y-m-d', 'd.m.Y'] as $format) {
                try {
                    $candidate = CarbonImmutable::createFromFormat('!'.$format, $line);
                } catch (\Throwable) {
                    continue; // not this format
                }

                // 31.02.2026 would roll over to March: only a date that reads back the same is a date.
                if ($candidate !== false && $candidate->format($format) === $line) {
                    $parsed = $candidate->toDateString();
                    break;
                }
            }

            $parsed === null ? $invalid[] = $line : $days[] = $parsed;
        }

        $days = array_values(array_unique($days));
        sort($days);

        return $days;
    }
}
