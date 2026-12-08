<?php

namespace App\Http\Requests;

use App\Enums\AppliesTo;
use App\Enums\CalcMethod;
use App\Models\Assembly;
use App\Models\Entrance;
use App\Models\Fund;
use App\Models\Unit;
use App\Support\Money;
use App\Tenancy\CurrentTenant;
use App\Tenancy\TenantRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('fees.manage');
    }

    /** @return array<string, mixed> */
    protected function prepareForValidation(): void
    {
        $this->merge(['applies_to' => $this->input('applies_to') ?: AppliesTo::AllUnits->value]);
    }

    public function rules(): array
    {
        return [
            'building_id' => ['required', TenantRule::exists('buildings', true)],
            'fund_id' => ['required', TenantRule::exists('funds')],
            'assembly_id' => ['nullable', TenantRule::exists('assemblies')],
            'decision_ref' => ['nullable', 'string', 'max:255'],
            'applies_to' => ['required', Rule::in([AppliesTo::AllUnits->value, AppliesTo::Entrances->value, AppliesTo::Units->value])],
            'target_ids' => ['nullable', 'array'],
            'target_ids.*' => ['uuid'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'calc_method' => ['required', Rule::enum(CalcMethod::class)->only(self::splitMethods())],
            'amount' => ['required', function ($attribute, $value, $fail) {
                if (! Money::isValid($value) || Money::parse($value) <= 0) {
                    $fail(__('fees.invalid_amount'));
                }
            }],
            'due_date' => ['required', 'date'],
        ];
    }

    /** @return list<CalcMethod> */
    public static function splitMethods(): array
    {
        return array_values(array_filter(CalcMethod::cases(), fn (CalcMethod $m) => $m->isSplit()));
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            if (! Fund::where('id', $this->fund_id)->where('building_id', $this->building_id)->exists()) {
                $validator->errors()->add('fund_id', __('fees.fund_mismatch'));
            }

            $appliesTo = AppliesTo::from($this->applies_to);
            if ($appliesTo !== AppliesTo::AllUnits) {
                $ids = array_values(array_unique($this->input('target_ids', [])));
                $valid = $ids === [] ? 0 : ($appliesTo === AppliesTo::Units
                    ? Unit::where('building_id', $this->building_id)->whereKey($ids)->count()
                    : Entrance::where('building_id', $this->building_id)->whereKey($ids)->count());

                if ($ids === []) {
                    $validator->errors()->add('target_ids', __('fees.targets_required'));
                } elseif ($valid !== count($ids)) {
                    $validator->errors()->add('target_ids', __('fees.targets_invalid'));
                }

                // Repair costs are shared by ALL owners (чл. 48, ал. 3): a part of them needs the decision that stands behind it.
                if (blank($this->assembly_id) && blank($this->decision_ref)) {
                    $validator->errors()->add('decision_ref', __('campaigns.partial_needs_decision'));
                }
            }

            if ($this->assembly_id && ! Assembly::where('id', $this->assembly_id)->where('building_id', $this->building_id)->exists()) {
                $validator->errors()->add('assembly_id', __('campaigns.assembly_mismatch'));
            }
        }];
    }

    /** @return array<string, mixed> */
    public function attributesForModel(): array
    {
        $data = $this->validated();
        $data['target_minor'] = Money::parse($data['amount']);
        unset($data['amount']);
        $data['currency'] = app(CurrentTenant::class)->get()->currency;
        $data['target_ids'] = $data['applies_to'] === AppliesTo::AllUnits->value ? null : array_values(array_unique($data['target_ids'] ?? []));
        $data['decision_ref'] = filled($data['decision_ref'] ?? null) ? trim($data['decision_ref']) : null;

        return $data;
    }
}
