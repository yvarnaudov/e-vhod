<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Assemblies\AssemblyRules;
use App\Domain\Assemblies\RestDays;
use App\Domain\Reminders\ReminderService;
use App\Enums\TwoFactorPolicy;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\Money;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class OrganizationSettingsController extends Controller
{
    public function edit(CurrentTenant $current): Response
    {
        Gate::authorize('tenant.settings.manage');

        $tenant = $current->get();
        $threshold = $tenant->settings['expense_approval_threshold_minor'] ?? null;

        return Inertia::render('Tenant/Settings/Organization', [
            'organization' => [
                ...$tenant->only(['name', 'legal_name', 'eik', 'vat_number', 'address', 'city', 'phone', 'email', 'is_professional_manager', 'manager_register_number']),
                'manager_register_valid_to' => $tenant->manager_register_valid_to?->toDateString() ?? '',
                'manager_insurance_valid_to' => $tenant->manager_insurance_valid_to?->toDateString() ?? '',
                'currency' => $tenant->currency,
                'expense_approval_threshold' => $threshold === null ? '' : Money::format((int) $threshold),
                'bank_auto_confirm_high' => (bool) ($tenant->settings['bank_auto_confirm_high'] ?? false),
                'portal_show_funds' => (bool) ($tenant->settings['portal_show_funds'] ?? true),
                'portal_assembly' => (bool) ($tenant->settings['portal_assembly'] ?? true),
                'reminders' => app(ReminderService::class)->settings(),
                'audit_retention_months' => $tenant->settings['audit_retention_months'] ?? '',
                'two_factor' => TwoFactorPolicy::for($tenant)->value,
                'assembly' => [
                    'quorum_pct' => AssemblyRules::for($tenant)->quorumBp / 100,
                    'majority_pct' => AssemblyRules::for($tenant)->majorityBp / 100,
                    'notice_days' => AssemblyRules::for($tenant)->noticeDays,
                    'repeat_delay_minutes' => AssemblyRules::for($tenant)->repeatDelayMinutes,
                    'repeat_quorum_pct' => AssemblyRules::for($tenant)->repeatQuorumBp / 100,
                    'dominant_quorum_pct' => AssemblyRules::for($tenant)->dominantQuorumBp / 100,
                    'extra_rest_days' => implode("\n", AssemblyRules::for($tenant)->restDays),
                ],
            ],
        ]);
    }

    public function update(Request $request, CurrentTenant $current): RedirectResponse
    {
        Gate::authorize('tenant.settings.manage');

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'eik' => ['nullable', 'string', 'max:20'],
            'vat_number' => ['nullable', 'string', 'max:20'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email:rfc', 'max:255'],
            'is_professional_manager' => ['boolean'],
            'manager_register_number' => ['nullable', 'string', 'max:50'],
            'manager_register_valid_to' => ['nullable', 'date'],
            'manager_insurance_valid_to' => ['nullable', 'date'],
            'bank_auto_confirm_high' => ['boolean'],
            'portal_show_funds' => ['boolean'],
            'portal_assembly' => ['boolean'],
            'audit_retention_months' => ['nullable', 'integer', 'between:12,120'],
            'two_factor' => ['sometimes', Rule::enum(TwoFactorPolicy::class)],
            'reminders.enabled' => ['boolean'],
            'reminders.after_days' => ['nullable', 'integer', 'between:1,90'],
            'reminders.repeat_days' => ['nullable', 'integer', 'between:1,90'],
            'assembly.quorum_pct' => ['nullable', 'numeric', 'between:1,100'],
            'assembly.majority_pct' => ['nullable', 'numeric', 'between:1,100'],
            'assembly.notice_days' => ['nullable', 'integer', 'between:0,90'],
            'assembly.repeat_delay_minutes' => ['nullable', 'integer', 'between:0,1440'],
            'assembly.repeat_quorum_pct' => ['nullable', 'numeric', 'between:0,100'],
            'assembly.dominant_quorum_pct' => ['nullable', 'numeric', 'between:1,100'],
            'assembly.extra_rest_days' => ['nullable', 'string', 'max:5000', function ($a, $v, $fail) {
                $invalid = [];
                RestDays::parse($v, $invalid);
                if (! empty($invalid)) {
                    $fail(__('assemblies.errors.bad_rest_days', ['lines' => implode(', ', $invalid)]));
                }
            }],
            'expense_approval_threshold' => ['nullable', fn ($a, $v, $fail) => ($v === null || $v === '' || (Money::isValid($v) && Money::parse($v) >= 0)) ?: $fail(__('fees.invalid_amount'))],
        ]);

        $tenant = $current->get();
        $data['is_professional_manager'] = (bool) ($data['is_professional_manager'] ?? $tenant->is_professional_manager); // absent: unchanged
        $threshold = $data['expense_approval_threshold'] ?? null;
        $autoConfirm = (bool) ($data['bank_auto_confirm_high'] ?? false);
        $portalAssembly = (bool) ($data['portal_assembly'] ?? ($tenant->settings['portal_assembly'] ?? true)); // absent: unchanged
        $showFunds = (bool) ($data['portal_show_funds'] ?? ($tenant->settings['portal_show_funds'] ?? true)); // absent: unchanged
        $retention = $data['audit_retention_months'] ?? null;
        $assembly = $data['assembly'] ?? [];
        $reminders = $data['reminders'] ?? [];
        $twoFactorBefore = TwoFactorPolicy::for($tenant);
        $twoFactor = isset($data['two_factor']) ? TwoFactorPolicy::from($data['two_factor']) : $twoFactorBefore; // absent: unchanged
        unset($data['two_factor'], $data['audit_retention_months'], $data['expense_approval_threshold'], $data['bank_auto_confirm_high'], $data['portal_show_funds'], $data['portal_assembly'], $data['assembly'], $data['reminders']);

        $settings = $tenant->settings ?? [];
        $settings['bank_auto_confirm_high'] = $autoConfirm;
        $settings['portal_show_funds'] = $showFunds;
        $settings['portal_assembly'] = $portalAssembly;
        $settings['two_factor'] = $twoFactor->value;
        $retention === null || $retention === '' ? $settings = array_diff_key($settings, ['audit_retention_months' => 1]) : $settings['audit_retention_months'] = (int) $retention;
        if ($reminders !== []) {
            $settings['reminders'] = array_filter($reminders + ['enabled' => false], fn ($v) => $v !== null && $v !== '');
        }
        if (array_key_exists('extra_rest_days', $assembly)) {
            $assembly['extra_rest_days'] = RestDays::parse($assembly['extra_rest_days']); // text → list of dates
        }
        if ($assembly !== []) {
            // Only keep what was actually filled in; missing keys fall back to the defaults in AssemblyRules.
            $settings['assembly'] = array_filter($assembly, fn ($v) => $v !== null && $v !== '');
        }
        if ($threshold === null || $threshold === '') {
            unset($settings['expense_approval_threshold_minor']);
        } else {
            $settings['expense_approval_threshold_minor'] = Money::parse($threshold);
        }

        $tenant->update($data + ['settings' => $settings]);

        // Who must sign in with a second factor is a security rule: the journal keeps who changed it and when.
        if ($twoFactor !== $twoFactorBefore) {
            AuditLog::note('two_factor_policy', 'tenant', $tenant->getKey(), $tenant->name, ['two_factor' => $twoFactorBefore->label()], ['two_factor' => $twoFactor->label()]);
        }

        return back()->with('success', __('expenses.settings_saved'));
    }
}
