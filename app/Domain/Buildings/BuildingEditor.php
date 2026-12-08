<?php

namespace App\Domain\Buildings;

use App\Domain\Compliance\DutyReminders;
use App\Domain\Drafts\DraftEditor;
use App\Enums\AppliesTo;
use App\Enums\OfficerPosition;
use App\Models\Building;
use App\Models\FeeSchedule;
use App\Models\Person;
use App\Models\Unit;
use App\Models\UnitType;
use App\Tenancy\BuildingAccess;
use App\Tenancy\TenantRule;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The building modal saves every tab at once: the building itself, its entry in the register, its entrances and officers, and the
 * organization's kinds of unit. Checked first, then written in one transaction, so a save changes all of it or nothing (DraftEditor).
 * A tab that is not sent is left as it is.
 */
class BuildingEditor extends DraftEditor
{
    /** @param  array<string, mixed>  $input */
    public function save(?Building $building, array $input): Building
    {
        $basic = $this->check('', $input, self::basicRules());
        $registry = $building && array_key_exists('registry', $input) ? $this->registry((array) $input['registry']) : null;
        $entrances = $building && array_key_exists('entrances', $input) ? $this->entrances($building, $input) : null;
        $officers = $building && array_key_exists('officers', $input) ? $this->officers($building, $input) : null;
        $types = array_key_exists('unit_types', $input) ? $this->unitTypes($input) : null;

        $this->failIfErrors();

        return DB::transaction(function () use ($building, $basic, $registry, $entrances, $officers, $types) {
            $building ? $building->update($basic) : $building = Building::create($basic);

            if ($registry !== null) {
                $building->update($registry);
            }
            if ($entrances !== null) {
                $this->sync($building->entrances(), ...$entrances, create: fn (array $row) => $row);
            }
            if ($officers !== null) {
                $this->sync($building->officers(), ...$officers, create: fn (array $row) => [
                    'person_id' => ($row['person_id'] ?? null) ?: Person::create(['name' => $row['new_person_name']])->getKey(),
                    'position' => $row['position'], 'valid_from' => $row['valid_from'] ?? null, 'valid_to' => $row['valid_to'] ?? null,
                ], update: fn (array $row) => collect($row)->only(['position', 'valid_from', 'valid_to'])->all());
            }
            if ($types !== null) {
                $this->sync(UnitType::query(), ...$types, create: fn (array $row) => ['name' => $row['name']]);
            }

            return $building;
        });
    }

    /** @return array<string, mixed> */
    public static function basicRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'address' => ['required', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:255'],
            'postal_code' => ['nullable', 'string', 'max:10'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /** The board's entry in the register (ЗУЕС чл. 47е): what the municipality needs, and the code and date it gave back. */
    private function registry(array $input): ?array
    {
        $data = $this->check('registry', $input, [
            'cadastre_id' => ['nullable', 'string', 'max:50'],
            'bulstat' => ['nullable', 'regex:/^(\d{9}|\d{13})$/'],
            'board_email' => ['nullable', 'email:rfc', 'max:255'],
            'registry_code' => ['nullable', 'string', 'max:50'],
            'registered_on' => ['nullable', 'date', 'before_or_equal:today'],
            'registry_submitted_on' => ['nullable', 'date', 'before_or_equal:today'],
            'registry_submitted_no' => ['nullable', 'string', 'max:50'],
            'professional_manager' => ['boolean'],
            'manager_contract_from' => ['nullable', 'date'],
            'manager_contract_to' => ['nullable', 'date', 'after_or_equal:manager_contract_from'],
        ], ['bulstat.regex' => __('buildings.bulstat_invalid')]);

        // The code and the date come together from the municipality.
        if ($data !== null && filled($data['registry_code'] ?? null) && blank($data['registered_on'] ?? null)) {
            $this->errors->add('registry.registered_on', __('buildings.registered_on_required'));
        }

        return $data === null ? null : $data + ['professional_manager' => (bool) ($data['professional_manager'] ?? false)];
    }

    /** @return array{rows: list<array<string, mixed>>, removed: list<string>}|null */
    private function entrances(Building $building, array $input): ?array
    {
        $existing = $building->entrances()->pluck('name', 'id');

        $rows = $this->rows('entrances', (array) $input['entrances'], [
            'id' => ['nullable', 'string', Rule::in($existing->keys())],
            'name' => ['required', 'string', 'max:50'],
            'floors_count' => ['nullable', 'integer', 'min:1', 'max:200'],
            'has_elevator' => ['boolean'],
        ]);
        $removed = $this->removed($input, 'entrances', $existing->keys());
        $this->distinct('entrances', $rows, $existing, $removed, __('buildings.entrance_name_taken'));

        return $rows === null ? null : ['rows' => $rows, 'removed' => $removed];
    }

    /** @return array{rows: list<array<string, mixed>>, removed: list<string>}|null */
    private function officers(Building $building, array $input): ?array
    {
        $ids = $building->officers()->pluck('id');
        $rows = $this->rows('officers', (array) $input['officers'], [
            'id' => ['nullable', 'string', Rule::in($ids)],
            'person_id' => ['nullable', 'required_without_all:id,new_person_name', TenantRule::exists('persons', true)],
            'new_person_name' => ['nullable', 'required_without_all:id,person_id', 'string', 'max:255'],
            'position' => ['required', Rule::enum(OfficerPosition::class)],
            'valid_from' => ['nullable', 'date'],
            'valid_to' => ['nullable', 'date', 'after_or_equal:valid_from'],
        ]);
        $removed = $this->removed($input, 'officers', $ids);

        foreach ($rows ?? [] as $i => $row) {
            // The board (the manager) and the controller are elected for up to two years (ЗУЕС чл. 19, ал. 2 and чл. 24, ал. 1).
            if (filled($row['valid_from'] ?? null) && filled($row['valid_to'] ?? null)
                && in_array(OfficerPosition::from($row['position']), DutyReminders::termLimited(), true)
                && CarbonImmutable::parse($row['valid_to'])->gt(CarbonImmutable::parse($row['valid_from'])->addYears(2))) {
                $this->errors->add("officers.$i.valid_to", __('buildings.officer_term'));
            }
            if (empty($row['id']) && empty($row['person_id']) && ! $this->user->can('persons.manage')) {
                throw new AuthorizationException;
            }
        }

        return $rows === null ? null : ['rows' => $rows, 'removed' => $removed];
    }

    /**
     * The organization's kinds of unit (apartment, garage…); one that a unit or a fee uses stays.
     *
     * @return array{rows: list<array<string, mixed>>, removed: list<string>}|null
     */
    private function unitTypes(array $input): ?array
    {
        if (! $this->user->can('units.manage')) {
            throw new AuthorizationException;
        }

        $existing = UnitType::pluck('name', 'id');
        $rows = $this->rows('unit_types', (array) $input['unit_types'], [
            'id' => ['nullable', 'string', Rule::in($existing->keys())],
            'name' => ['required', 'string', 'max:100'],
        ]);
        $removed = $this->removed($input, 'unit_types', $existing->keys());
        $this->distinct('unit_types', $rows, $existing, $removed, __('units.type_name_taken'));

        if (self::typeIdsInUse()->intersect($removed)->isNotEmpty()) {
            $this->errors->add('unit_types', __('units.type_in_use'));
        }

        return $rows === null ? null : ['rows' => $rows, 'removed' => $removed];
    }

    /** Every kind of unit with how many units have it and whether a fee schedule targets it (the modal's tab lists them). @return Collection<int, array<string, mixed>> */
    public static function unitTypeOverview(): Collection
    {
        [$used, $inSchedules] = app(BuildingAccess::class)->lifted(fn () => [
            Unit::selectRaw('unit_type_id, count(*) as c')->groupBy('unit_type_id')->pluck('c', 'unit_type_id'),
            FeeSchedule::where('applies_to', AppliesTo::UnitTypes->value)->pluck('target_ids')->flatten()->unique()->all(),
        ]);

        return UnitType::orderBy('name')->get()->map(fn (UnitType $t) => [
            'id' => $t->id, 'name' => $t->name, 'builtin' => $t->code !== null, 'used' => (int) ($used[$t->id] ?? 0),
            'in_schedules' => in_array($t->id, $inSchedules, true),
        ]);
    }

    /** Types a unit has or a fee schedule targets (deleting them would leave units without a kind, or silently change what a fee charges). @return Collection<int, string> */
    public static function typeIdsInUse(): Collection
    {
        // Every building's units count, also those of buildings the member does not work in.
        return app(BuildingAccess::class)->lifted(fn () => Unit::distinct()->pluck('unit_type_id')
            ->concat(FeeSchedule::where('applies_to', AppliesTo::UnitTypes->value)->pluck('target_ids')->flatten())
            ->unique()->values());
    }
}
