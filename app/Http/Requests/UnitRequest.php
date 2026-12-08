<?php

namespace App\Http\Requests;

use App\Models\Entrance;
use App\Models\Unit;
use App\Tenancy\TenantRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UnitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('units.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'building_id' => ['required', TenantRule::exists('buildings', true)],
            'entrance_id' => ['nullable', TenantRule::exists('entrances')],
            'unit_type_id' => ['required', TenantRule::exists('unit_types')],
            'number' => ['required', 'string', 'max:20'],
            'floor' => ['nullable', 'integer', 'between:-5,200'],
            'area' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'ideal_parts' => ['required', 'numeric', 'min:0', 'max:999999'],
            'cadastre_id' => ['nullable', 'string', 'max:50'],
            'resident_count_override' => ['nullable', 'integer', 'min:0', 'max:50'],
            'fee_multiplier' => ['nullable', 'integer', 'in:1,3,4,5'],
            'fee_multiplier_note' => ['nullable', 'string', 'max:255', 'required_if:fee_multiplier,3,4,5'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            // The entrance must belong to the chosen building.
            if ($this->filled('entrance_id') && ! Entrance::where('id', $this->entrance_id)->where('building_id', $this->building_id)->exists()) {
                $validator->errors()->add('entrance_id', __('units.entrance_mismatch'));
            }

            // Same building + entrance + type + number would be a duplicate.
            $duplicate = Unit::query()
                ->where('building_id', $this->building_id)
                ->where('entrance_id', $this->entrance_id ?: null)
                ->where('unit_type_id', $this->unit_type_id)
                ->where('number', $this->number)
                ->when($this->route('unit'), fn ($q, $unit) => $q->whereKeyNot($unit->getKey()))
                ->exists();

            if ($duplicate) {
                $validator->errors()->add('number', __('units.duplicate'));
            }
        }];
    }
}
