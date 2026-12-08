<?php

namespace App\Http\Requests;

use App\Enums\FundKind;
use App\Models\Fund;
use App\Support\Money;
use App\Tenancy\TenantRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ExpenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('expenses.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'building_id' => ['required', TenantRule::exists('buildings', true)],
            'fund_id' => ['required', TenantRule::exists('funds')],
            'category_id' => ['required', TenantRule::exists('expense_categories')],
            'supplier_id' => ['nullable', TenantRule::exists('suppliers', true)],
            'amount' => ['required', fn ($a, $v, $fail) => (Money::isValid($v) && Money::parse($v) > 0) ?: $fail(__('fees.invalid_amount'))],
            'incurred_on' => ['required', 'date', 'before_or_equal:today'],
            'paid_on' => ['nullable', 'date', 'before_or_equal:today', 'after_or_equal:incurred_on'],
            'document_number' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:2000'],
            'decision_ref' => ['nullable', 'string', 'max:255'],
            'urgent_repair' => ['boolean'],
            'attachment' => ['nullable', 'file', 'max:5120', 'mimes:pdf,jpg,jpeg,png'],
            'remove_attachment' => ['boolean'],
        ];
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $fund = Fund::where('id', $this->fund_id)->where('building_id', $this->building_id)->first();
            if ($fund === null) {
                $validator->errors()->add('fund_id', __('fees.fund_mismatch'));

                return;
            }

            // The money of the fund «Ремонт и обновяване» is spent on a decision of the assembly (чл. 50, ал. 5); an urgent repair is paid at once (чл. 49, ал. 1).
            if ($fund->kind === FundKind::Repair && blank($this->decision_ref) && ! $this->boolean('urgent_repair')) {
                $validator->errors()->add('decision_ref', __('expenses.decision_required'));
            }
        }];
    }

    /** @return array<string, mixed> attributes for the Expense model (without paid_on / attachment) */
    public function attributesForModel(): array
    {
        $data = $this->safe()->only(['building_id', 'fund_id', 'category_id', 'supplier_id', 'incurred_on', 'document_number', 'description']);
        $data['decision_ref'] = filled($this->input('decision_ref')) ? trim($this->input('decision_ref')) : null;
        $data['urgent_repair'] = $this->boolean('urgent_repair');
        $data['supplier_id'] = $data['supplier_id'] ?? null;
        $data['amount_minor'] = Money::parse($this->input('amount'));

        return $data;
    }
}
