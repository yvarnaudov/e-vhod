<?php

namespace App\Domain\Reports;

use App\Support\Money;

/**
 * A report as plain data: one or more tables of raw values (money = integer minor units, percent = float 0–100).
 * The same object feeds the screen, the CSV export and the PDF, so the three can never disagree.
 */
final class Report
{
    /** @var list<array{title: string, columns: list<array{key: string, label: string, type: string}>, rows: list<array<string, mixed>>, totals: ?array<string, mixed>}> */
    public array $sections = [];

    /** Lines for a signature at the foot of the printed report (e.g. «Председател на управителния съвет»), none by default. @var list<string> */
    public array $signatures = [];

    /** @param list<string> $subtitle lines under the title (building, period…) */
    public function __construct(public string $title, public array $subtitle, public string $currency, public bool $landscape = false) {}

    /**
     * @param  list<array{0: string, 1: string, 2?: string}>  $columns  [key, label, type = text|date|money|int|percent]
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>|null  $totals
     */
    public function section(string $title, array $columns, array $rows, ?array $totals = null): self
    {
        $this->sections[] = [
            'title' => $title,
            'columns' => array_map(fn ($c) => ['key' => $c[0], 'label' => $c[1], 'type' => $c[2] ?? 'text'], $columns),
            'rows' => $rows,
            'totals' => $totals,
        ];

        return $this;
    }

    /** Human-readable cell: "1 234,56", "85,3 %", dates as dd.mm.yyyy. */
    public static function display(mixed $value, string $type): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return match ($type) {
            'money' => number_format($value / 100, 2, ',', ' '),
            'int' => (string) $value,
            'percent' => number_format($value, 1, ',', ' ').' %',
            'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value) ? date('d.m.Y', strtotime($value)) : (string) $value,
            default => (string) $value,
        };
    }

    /** Machine-readable cell for CSV. */
    public static function raw(mixed $value, string $type): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return match ($type) {
            'money' => Money::format((int) $value),
            'percent' => number_format($value, 1, '.', ''),
            default => (string) $value,
        };
    }

    /** @return list<array<string, mixed>> sections prepared for the screen and the PDF template */
    public function forDisplay(): array
    {
        return array_map(function (array $section) {
            $format = fn (array $row) => collect($section['columns'])->mapWithKeys(
                fn ($c) => [$c['key'] => self::display($row[$c['key']] ?? null, $c['type'])]
            )->all();

            return [
                'title' => $section['title'],
                'columns' => array_map(fn ($c) => ['key' => $c['key'], 'label' => $c['label'], 'align' => in_array($c['type'], ['money', 'int', 'percent'], true) ? 'right' : 'left'], $section['columns']),
                'rows' => array_map($format, $section['rows']),
                'totals' => $section['totals'] ? $format($section['totals']) : null,
            ];
        }, $this->sections);
    }

    public function toCsv(): string
    {
        $lines = [];
        $put = function (array $cells) use (&$lines) {
            $lines[] = implode(';', array_map(fn ($c) => '"'.str_replace('"', '""', (string) $c).'"', $cells));
        };

        $put([$this->title]);
        foreach ($this->subtitle as $line) {
            $put([$line]);
        }

        foreach ($this->sections as $section) {
            $lines[] = '';
            $put([$section['title']]);
            $put(array_column($section['columns'], 'label'));

            foreach ($section['rows'] as $row) {
                $put(array_map(fn ($c) => self::raw($row[$c['key']] ?? null, $c['type']), $section['columns']));
            }
            if ($section['totals']) {
                $put(array_map(fn ($c) => self::raw($section['totals'][$c['key']] ?? null, $c['type']), $section['columns']));
            }
        }

        return "\xEF\xBB\xBF".implode("\r\n", $lines)."\r\n";
    }
}
