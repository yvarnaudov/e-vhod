<?php

namespace App\Http\Requests;

use App\Domain\Epay\EpayService;
use App\Tenancy\TenantRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The building's account at ePay: the number ePay gave (КИН), its secret, and where it pays the money out. */
class EpayMerchantRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('tenant.settings.manage');
    }

    /** The number is copied from ePay's profile page: spaces and a lower-case "d" are not a different number. */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('merchant_id'))) {
            $this->merge(['merchant_id' => strtoupper(preg_replace('/\s+/', '', $this->input('merchant_id')))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $service = app(EpayService::class);
        $building = $service->building();
        $merchant = $building ? $service->merchantOf($building) : null;

        return [
            // КИН: ePay's client number — digits, with a "D" in front on demo.epay.bg —, one building each (checked against every organization, which is why the message is plain).
            'merchant_id' => ['required', 'regex:/^D?\d{1,12}$/', Rule::unique('epay_merchants', 'merchant_id')->ignore($merchant?->id)],
            'display_name' => ['nullable', 'string', 'max:120'],
            // Left empty, the stored secret is kept: it is never sent back to the browser.
            'secret' => [$merchant ? 'nullable' : 'required', 'string', 'min:8', 'max:128'],
            'bank_account_id' => ['nullable', 'required_if:active,true', 'required_if:active,1', TenantRule::exists('bank_accounts')->where('building_id', $building?->id)],
            'active' => ['boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'merchant_id.regex' => __('epay.validation.merchant_id'),
            'merchant_id.unique' => __('epay.validation.merchant_taken'),
            'bank_account_id.required_if' => __('epay.validation.bank_account'),
        ];
    }
}
