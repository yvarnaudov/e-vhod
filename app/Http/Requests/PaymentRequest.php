<?php

namespace App\Http\Requests;

use App\Enums\PaymentMethod;
use App\Models\Charge;
use App\Support\Money;
use App\Tenancy\TenantRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class PaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('payments.record');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $positiveMoney = fn ($attribute, $value, $fail) => (Money::isValid($value) && Money::parse($value) > 0) ?: $fail(__('fees.invalid_amount'));

        return [
            'unit_id' => ['required', TenantRule::exists('units', true)],
            'amount' => ['required', $positiveMoney],
            'method' => ['required', Rule::enum(PaymentMethod::class)->except([PaymentMethod::Epay])],
            'received_on' => ['required', 'date', 'before_or_equal:today'],
            'reference' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:2000'],
            'payer_person_id' => ['nullable', TenantRule::exists('persons', true)],
            'allocations' => ['nullable', 'array'],
            'allocations.*.charge_id' => ['required', 'uuid'],
            'allocations.*.amount' => ['required', $positiveMoney],
        ];
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty() || ! $this->filled('allocations')) {
                return;
            }

            $ids = collect($this->input('allocations'))->pluck('charge_id');
            if ($ids->unique()->count() !== $ids->count()
                || Charge::whereIn('id', $ids)->where('unit_id', $this->unit_id)->count() !== $ids->count()) {
                $validator->errors()->add('allocations', __('payments.allocation_invalid'));
            }
        }];
    }

    /** charge id => minor units, or null when the cashier left the allocation to the system. @return array<string, int>|null */
    public function manualAllocations(): ?array
    {
        $rows = $this->input('allocations');

        if (empty($rows)) {
            return null;
        }

        return collect($rows)->mapWithKeys(fn ($r) => [$r['charge_id'] => Money::parse($r['amount'])])->all();
    }
}
