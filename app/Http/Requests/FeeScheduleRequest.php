<?php

namespace App\Http\Requests;

use App\Enums\AppliesTo;
use App\Enums\CalcMethod;
use App\Enums\FeeKind;
use App\Enums\Frequency;
use App\Models\Entrance;
use App\Models\Fund;
use App\Models\Unit;
use App\Models\UnitType;
use App\Support\Money;
use App\Tenancy\TenantRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class FeeScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('fees.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'building_id' => ['required', TenantRule::exists('buildings', true)],
            'fund_id' => ['required', TenantRule::exists('funds')],
            'name' => ['required', 'string', 'max:255'],
            'kind' => ['required', Rule::enum(FeeKind::class)],
            'calc_method' => ['required', Rule::enum(CalcMethod::class)],
            'amount' => ['required', function ($attribute, $value, $fail) {
                if (! Money::isValid($value) || Money::parse($value) <= 0) {
                    $fail(__('fees.invalid_amount'));
                }
            }],
            'frequency' => ['required', Rule::enum(Frequency::class)],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'due_day' => ['required', 'integer', 'between:1,31'],
            'applies_to' => ['required', Rule::enum(AppliesTo::class)],
            'target_ids' => ['nullable', 'array'],
            'target_ids.*' => ['uuid'],
            'active' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'decision_ref' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $kind = FeeKind::from($this->kind);
            $method = CalcMethod::from($this->calc_method);

            if (! in_array($method, $kind->allowedMethods(), true)) {
                $validator->errors()->add('calc_method', __($kind === FeeKind::RepairFund ? 'fees.method_repair_fund' : 'fees.method_not_allowed'));
            } elseif ($kind->requiresDecision($method) && blank($this->decision_ref)) {
                $validator->errors()->add('decision_ref', __('fees.decision_required'));
            }

            if (! Fund::where('id', $this->fund_id)->where('building_id', $this->building_id)->exists()) {
                $validator->errors()->add('fund_id', __('fees.fund_mismatch'));
            }

            $appliesTo = AppliesTo::from($this->applies_to);
            if ($appliesTo === AppliesTo::AllUnits) {
                return;
            }

            $ids = array_values(array_unique($this->input('target_ids', [])));
            if ($ids === []) {
                $validator->errors()->add('target_ids', __('fees.targets_required'));

                return;
            }

            $valid = match ($appliesTo) {
                AppliesTo::Units => Unit::where('building_id', $this->building_id)->whereKey($ids)->count(),
                AppliesTo::Entrances => Entrance::where('building_id', $this->building_id)->whereKey($ids)->count(),
                default => UnitType::whereKey($ids)->count(),
            };

            if ($valid !== count($ids)) {
                $validator->errors()->add('target_ids', __('fees.targets_invalid'));
            }
        }];
    }

    /** Validated data in the shape of the model's attributes. @return array<string, mixed> */
    public function attributesForModel(): array
    {
        $data = $this->validated();
        $data['amount_minor'] = Money::parse($data['amount']);
        unset($data['amount']);

        $data['target_ids'] = $data['applies_to'] === AppliesTo::AllUnits->value ? null : array_values(array_unique($data['target_ids'] ?? []));
        $data['active'] = $data['active'] ?? false;

        return $data;
    }
}
