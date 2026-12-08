<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\Money;
use App\Support\PlatformSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** What the platform admin keeps for every organization: the national minimum wage that the fund «Ремонт и обновяване» is measured against. */
class PlatformSettingsController extends Controller
{
    public function edit(): Response
    {
        $wage = PlatformSettings::minimumWageMinor();

        return Inertia::render('Admin/Settings', ['settings' => [
            'minimum_wage' => $wage === null ? '' : Money::format($wage),
            'minimum_wage_note' => PlatformSettings::get('minimum_wage_note', ''),
        ]]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'minimum_wage' => ['nullable', fn ($a, $v, $fail) => ($v === null || $v === '' || (Money::isValid($v) && Money::parse($v) > 0)) ?: $fail(__('fees.invalid_amount'))],
            'minimum_wage_note' => ['nullable', 'string', 'max:255'],
        ]);

        blank($data['minimum_wage'] ?? null) ? PlatformSettings::forget(PlatformSettings::MINIMUM_WAGE) : PlatformSettings::set(PlatformSettings::MINIMUM_WAGE, Money::parse($data['minimum_wage']));
        blank($data['minimum_wage_note'] ?? null) ? PlatformSettings::forget('minimum_wage_note') : PlatformSettings::set('minimum_wage_note', $data['minimum_wage_note']);

        return back()->with('success', __('admin.settings_saved'));
    }
}
