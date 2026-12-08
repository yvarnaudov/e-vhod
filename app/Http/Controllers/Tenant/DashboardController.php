<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Compliance\BoardRegistration;
use App\Domain\Compliance\DutyReminders;
use App\Domain\Compliance\ManagerRegistration;
use App\Entitlements\Entitlement;
use App\Entitlements\Entitlements;
use App\Enums\ChargeStatus;
use App\Http\Controllers\Controller;
use App\Models\Building;
use App\Models\Charge;
use App\Models\Contract;
use App\Models\Payment;
use App\Models\Signal;
use App\Models\Survey;
use App\Models\Unit;
use App\Models\User;
use App\Support\Money;
use App\Tenancy\BuildingAccess;
use App\Tenancy\CurrentTenant;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $user = $request->user();

        // Owners and residents have no staff dashboard: their home is the portal (when the plan includes it).
        if ($user->documentVisibilities(app(CurrentTenant::class)->get()) !== null && Entitlements::current()->allows(Entitlement::PORTAL)) {
            return redirect()->route('tenant.portal.home');
        }

        $stats = [];

        if ($user->can('charges.view')) {
            $open = Charge::whereIn('status', [ChargeStatus::Open, ChargeStatus::Partial]);
            $outstanding = (clone $open)->selectRaw('coalesce(sum(amount_minor - paid_minor), 0) as v')->value('v');
            $overdue = (clone $open)->whereDate('due_date', '<', today())->selectRaw('coalesce(sum(amount_minor - paid_minor), 0) as v')->value('v');
            $debtors = (clone $open)->whereDate('due_date', '<', today())->distinct()->count('unit_id');

            $stats += [
                'outstanding' => Money::format((int) $outstanding),
                'overdue' => Money::format((int) $overdue),
                'debtors' => $debtors,
                'top_debtors' => $this->topDebtors(),
                'debtors_report' => $user->can('reports.view'),
            ];
        }

        if ($user->can('signals.view')) {
            $stats['open_signals'] = Signal::whereIn('status', ['new', 'acknowledged', 'in_progress'])->count();
        }

        if ($user->can('surveys.view')) {
            // Open now: published, and not past its closing time (the hourly job may not have written that down yet).
            $stats['open_surveys'] = Survey::where('status', Survey::OPEN)->where(fn ($q) => $q->whereNull('closes_at')->orWhere('closes_at', '>', now()))->count();
        }

        if ($user->can('suppliers.manage')) {
            $stats['expiring_contracts'] = Contract::whereNotNull('ends_on')->whereDate('ends_on', '>=', today())->get()
                ->filter(fn (Contract $c) => $c->state() === Contract::EXPIRING)->count();
        }

        // Only those who can change the organization's details see (and can fix) a lapsing register entry or insurance.
        if ($user->can('tenant.settings.manage')) {
            $problems = ManagerRegistration::problems(app(CurrentTenant::class)->get());

            if ($problems !== []) {
                $stats['manager_register'] = $problems;
            }
        }

        // The deadlines ЗУЕС puts on the board: a mandate ending, a manager's contract ending, no assembly for a year.
        if ($user->can('assemblies.manage')) {
            $duties = collect(DutyReminders::due())->map(fn ($d) => [
                'text' => __("notifications.duty.{$d['key']}.title", $d['params'] + ['building' => $d['building']->name]).' — '.$d['building']->name,
                'href' => $d['kind'] === DutyReminders::PASSPORT ? route('tenant.passport.show', ['building' => $d['building']->id]) : null,
                'date' => $d['date']->toDateString(), 'overdue' => $d['date']->lt(today()),
            ])->values();

            if ($duties->isNotEmpty()) {
                $stats['duties'] = $duties;
            }
        }

        if ($user->can('payments.view')) {
            $stats['collected_month'] = Money::format((int) Payment::whereNull('voided_at')
                ->whereBetween('received_on', [now()->startOfMonth()->toDateString(), now()->endOfMonth()->toDateString()])->sum('amount_minor'));
        }

        return Inertia::render('Tenant/Dashboard', ['stats' => $stats, 'structure' => $this->structure($user)]);
    }

    /** How many of the biggest debtors the dashboard names. */
    private const TOP_DEBTORS = 5;

    /**
     * The units that owe the most that is overdue (due before today, still unpaid), biggest first, with who owns them now. Same rule as the
     * «Просрочено» figure above: the outstanding part of every open or part-paid charge whose due date has passed.
     *
     * @return list<array{id: string, unit: string, owners: string, amount: string, charges: int, since: string}>
     */
    private function topDebtors(): array
    {
        $rows = Charge::whereIn('status', [ChargeStatus::Open, ChargeStatus::Partial])->whereDate('due_date', '<', today())
            ->selectRaw('unit_id, sum(amount_minor - paid_minor) as owed, count(*) as charges, min(due_date) as since')
            ->groupBy('unit_id')->orderByDesc('owed')->limit(self::TOP_DEBTORS)->get();

        $units = Unit::whereIn('id', $rows->pluck('unit_id'))->with(['type:id,name', 'entrance:id,name', 'ownerships.person:id,name'])->get()->keyBy('id');

        return $rows->filter(fn ($r) => $units->has($r->unit_id))->map(function ($r) use ($units) {
            $unit = $units[$r->unit_id];

            return [
                'id' => $unit->id,
                'unit' => $unit->label(),
                'owners' => $unit->ownerships->filter->isActive()->map(fn ($o) => $o->person->name)->unique()->implode(', '),
                'amount' => Money::format((int) $r->owed),
                'charges' => (int) $r->charges,
                'since' => Carbon::parse($r->since)->toDateString(),
            ];
        })->values()->all();
    }

    /** The active building at a glance: its units, how far the ideal parts are allocated, and its funds. Null when no building is active or the member may not see them. */
    private function structure(User $user): ?array
    {
        $id = app(BuildingAccess::class)->chosen();

        if ($id === null || ! $user->can('buildings.view')) {
            return null;
        }

        $building = Building::find($id);

        if ($building === null) {
            return null;
        }

        $registry = $user->can('buildings.manage') ? BoardRegistration::for($building)['state'] : BoardRegistration::REGISTERED;

        return [
            'units' => $building->units()->count(),
            // Only for those who run the buildings: the board is not (or no longer correctly) entered in the register of the етажна собственост (чл. 47е).
            'registry' => $registry === BoardRegistration::REGISTERED ? null : $registry,
            // What the units' идеални части add up to: the whole the quorum and the majorities are counted against.
            'ideal_parts_total' => round($building->totalIdealPartsMicro() / 1_000_000, 6),
            'funds' => $building->funds()->orderBy('kind')->get()->map(fn ($f) => [
                'id' => $f->id, 'name' => $f->name, 'kind_label' => $f->kind->label(), 'currency' => $f->currency,
                'balance' => Money::format($f->balanceMinor()),
            ])->values(),
        ];
    }
}
