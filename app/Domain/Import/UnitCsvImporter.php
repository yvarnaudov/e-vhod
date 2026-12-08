<?php

namespace App\Domain\Import;

use App\Models\Building;
use App\Models\Entrance;
use App\Models\Ownership;
use App\Models\Person;
use App\Models\Unit;
use App\Models\UnitType;
use Illuminate\Support\Facades\DB;

/**
 * Bulk import of units (and their first owner) into ONE building from a CSV file.
 *
 * Two phases, both driven by analyze(): the preview shows the result, and commit() re-analyzes the
 * stored file (never trusting the client) and writes everything in a single transaction.
 */
class UnitCsvImporter
{
    public const MAX_ROWS = 1000;

    /** canonical column => accepted header names (lower-case) */
    private const HEADERS = [
        'entrance' => ['entrance', 'вход'],
        'floor' => ['floor', 'етаж'],
        'type' => ['type', 'вид', 'тип'],
        'number' => ['number', 'номер', 'no'],
        'area' => ['area', 'площ'],
        'ideal_parts' => ['ideal_parts', 'идеални_части', 'идеални части', 'ид.части'],
        'owner_name' => ['owner_name', 'собственик'],
        'owner_phone' => ['owner_phone', 'телефон'],
        'owner_email' => ['owner_email', 'имейл', 'email'],
    ];

    /** @return array{filename: string, content: string} */
    public static function template(): array
    {
        $rows = [
            ['entrance', 'floor', 'type', 'number', 'area', 'ideal_parts', 'owner_name', 'owner_phone', 'owner_email'],
            ['А', '1', 'Апартамент', '1', '65,50', '1,234567', 'Иван Петров', '0888 123 456', 'ivan@example.com'],
            ['А', '1', 'Апартамент', '2', '72,00', '1,402000', 'Мария Георгиева', '', ''],
            ['А', '-1', 'Мазе', '1', '6,20', '0,090000', 'Иван Петров', '', 'ivan@example.com'],
        ];

        $content = "\xEF\xBB\xBF".implode("\r\n", array_map(fn ($r) => implode(';', $r), $rows))."\r\n";

        return ['filename' => 'units-import-example.csv', 'content' => $content];
    }

    public function analyze(string $contents, Building $building): ImportPreview
    {
        $preview = new ImportPreview;

        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents);
        $contents = str_replace(["\r\n", "\r"], "\n", $contents);
        $lines = array_values(array_filter(explode("\n", $contents), fn ($l) => trim($l, " \t;,") !== ''));

        if (count($lines) < 2) {
            $preview->fileError = __('import.empty_file');

            return $preview;
        }

        $delimiter = substr_count($lines[0], ';') >= substr_count($lines[0], ',') ? ';' : ',';
        $header = $this->mapHeader(str_getcsv($lines[0], $delimiter, '"', ''));

        foreach (['number'] as $required) {
            if (! in_array($required, $header, true)) {
                $preview->fileError = __('import.missing_column', ['column' => $required]);

                return $preview;
            }
        }

        if (count($lines) - 1 > self::MAX_ROWS) {
            $preview->fileError = __('import.too_many_rows', ['max' => self::MAX_ROWS]);

            return $preview;
        }

        $types = UnitType::get()->flatMap(fn ($t) => array_filter([
            mb_strtolower($t->name) => $t->id,
            mb_strtolower((string) $t->code) => $t->id,
        ]));
        $entrances = Entrance::where('building_id', $building->id)->get()->mapWithKeys(fn ($e) => [mb_strtolower($e->name) => $e->name]);
        $existing = Unit::where('building_id', $building->id)->with('entrance:id,name')->get()
            ->mapWithKeys(fn ($u) => [$this->key($u->entrance?->name, $u->unit_type_id, $u->number) => true]);

        $seen = [];
        $newEntrances = [];

        foreach (array_slice($lines, 1) as $i => $line) {
            $cells = str_getcsv($line, $delimiter, '"', '');
            $raw = [];
            foreach ($header as $index => $column) {
                if ($column !== null) {
                    $raw[$column] = trim((string) ($cells[$index] ?? ''));
                }
            }

            $errors = [];
            $number = $raw['number'] ?? '';
            if ($number === '' || mb_strlen($number) > 20) {
                $errors[] = __('import.bad_number');
            }

            $typeName = $raw['type'] ?? '';
            $typeId = $typeName === '' ? ($types['апартамент'] ?? null) : ($types[mb_strtolower($typeName)] ?? null);
            if ($typeId === null) {
                $errors[] = __('import.unknown_type', ['type' => $typeName]);
            }

            $floor = $raw['floor'] ?? '';
            if ($floor !== '' && (! preg_match('/^-?\d+$/', $floor) || abs((int) $floor) > 200)) {
                $errors[] = __('import.bad_floor');
            }

            $area = $this->decimal($raw['area'] ?? '');
            if ($area === false) {
                $errors[] = __('import.bad_area');
            }

            $parts = $this->decimal($raw['ideal_parts'] ?? '', default: '0');
            if ($parts === false) {
                $errors[] = __('import.bad_ideal_parts');
            }

            $email = mb_strtolower($raw['owner_email'] ?? '');
            if ($email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors[] = __('import.bad_email');
            }

            $entranceInput = $raw['entrance'] ?? '';
            $entrance = $entranceInput === '' ? null : ($entrances[mb_strtolower($entranceInput)] ?? $entranceInput);

            if (! $errors) {
                $key = $this->key($entrance, $typeId, $number);

                if (isset($existing[$key])) {
                    $errors[] = __('import.exists');
                } elseif (isset($seen[$key])) {
                    $errors[] = __('import.duplicate_in_file', ['line' => $seen[$key]]);
                }
                $seen[$key] ??= $i + 2;
            }

            if ($entrance !== null && ! isset($entrances[mb_strtolower($entrance)])) {
                $newEntrances[mb_strtolower($entrance)] = $entrance;
            }

            $preview->rows[] = [
                'line' => $i + 2,
                'errors' => $errors,
                'data' => [
                    'entrance' => $entrance,
                    'floor' => $floor === '' ? null : (int) $floor,
                    'unit_type_id' => $typeId,
                    'type' => $typeName,
                    'number' => $number,
                    'area' => $area === false ? null : ($area === '' ? null : $area),
                    'ideal_parts' => $parts === false ? '0' : $parts,
                    'owner_name' => $raw['owner_name'] ?? '',
                    'owner_phone' => $raw['owner_phone'] ?? '',
                    'owner_email' => $email,
                ],
            ];
        }

        $preview->newEntrances = array_values($newEntrances);
        // Sum in integer micro-units (no float drift, no bcmath dependency).
        $micro = array_sum(array_map(fn ($row) => (int) round((float) $row['data']['ideal_parts'] * 1_000_000), $preview->rows));
        $preview->idealPartsSum = number_format($micro / 1_000_000, 6, '.', '');

        return $preview;
    }

    /** @return array{units: int, entrances: int, persons: int} */
    public function commit(ImportPreview $preview, Building $building): array
    {
        if (! $preview->canCommit()) {
            throw new \LogicException('Cannot commit an import with errors.');
        }

        return DB::transaction(function () use ($preview, $building) {
            $entranceIds = Entrance::where('building_id', $building->id)->pluck('id', 'name')
                ->mapWithKeys(fn ($id, $name) => [mb_strtolower($name) => $id])->all();
            $createdEntrances = 0;
            $createdPersons = 0;
            $persons = [];

            foreach ($preview->rows as $row) {
                $d = $row['data'];

                $entranceId = null;
                if ($d['entrance'] !== null) {
                    $k = mb_strtolower($d['entrance']);
                    if (! isset($entranceIds[$k])) {
                        $entranceIds[$k] = Entrance::create(['building_id' => $building->id, 'name' => $d['entrance']])->id;
                        $createdEntrances++;
                    }
                    $entranceId = $entranceIds[$k];
                }

                $unit = Unit::create([
                    'building_id' => $building->id,
                    'entrance_id' => $entranceId,
                    'unit_type_id' => $d['unit_type_id'],
                    'number' => $d['number'],
                    'floor' => $d['floor'],
                    'area' => $d['area'],
                    'ideal_parts' => $d['ideal_parts'],
                ]);

                if ($d['owner_name'] !== '' || $d['owner_email'] !== '') {
                    $name = $d['owner_name'] !== '' ? $d['owner_name'] : $d['owner_email'];
                    $personKey = $d['owner_email'] !== '' ? 'e:'.$d['owner_email'] : 'n:'.mb_strtolower($name);

                    if (! isset($persons[$personKey])) {
                        $person = ($d['owner_email'] !== ''
                            ? Person::whereRaw('lower(email) = ?', [$d['owner_email']])->first()
                            : Person::whereRaw('lower(name) = ?', [mb_strtolower($name)])->first());

                        if (! $person) {
                            $person = Person::create([
                                'name' => $name,
                                'phone' => $d['owner_phone'] ?: null,
                                'email' => $d['owner_email'] ?: null,
                            ]);
                            $createdPersons++;
                        }
                        $persons[$personKey] = $person->id;
                    }

                    Ownership::create([
                        'unit_id' => $unit->id,
                        'person_id' => $persons[$personKey],
                        'share_numerator' => 1,
                        'share_denominator' => 1,
                        'is_primary_contact' => true,
                    ]);
                }
            }

            return ['units' => count($preview->rows), 'entrances' => $createdEntrances, 'persons' => $createdPersons];
        });
    }

    /** @return list<string|null> canonical column per CSV column index */
    private function mapHeader(array $cells): array
    {
        $lookup = [];
        foreach (self::HEADERS as $column => $aliases) {
            foreach ($aliases as $alias) {
                $lookup[$alias] = $column;
            }
        }

        return array_map(fn ($cell) => $lookup[mb_strtolower(trim((string) $cell))] ?? null, $cells);
    }

    /** Accepts "65,5", "65.50", "1 234,5". Returns '' when empty, false when invalid. */
    private function decimal(string $value, string $default = ''): string|false
    {
        $value = str_replace([' ', "\u{00A0}"], '', $value);

        if ($value === '') {
            return $default;
        }

        $value = str_replace(',', '.', $value);

        return is_numeric($value) && (float) $value >= 0 && (float) $value < 1e8 ? $value : false;
    }

    private function key(?string $entrance, ?string $typeId, string $number): string
    {
        return mb_strtolower((string) $entrance).'|'.$typeId.'|'.mb_strtolower($number);
    }
}
