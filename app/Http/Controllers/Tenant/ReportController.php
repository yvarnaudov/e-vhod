<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Reports\Report;
use App\Domain\Reports\ReportService;
use App\Entitlements\Entitlement;
use App\Entitlements\Entitlements;
use App\Http\Controllers\Controller;
use App\Models\Building;
use App\Models\Fund;
use App\Support\Money;
use App\Tenancy\CurrentTenant;
use App\Tenancy\TenantRule;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class ReportController extends Controller
{
    /** type => which filters the report understands (b = the building the member works in, f = fund, p = period, mo = month, d = as-of date, y = year, m = minimum amount) */
    private const TYPES = [
        'monthly' => ['b', 'mo'],
        'book' => ['b'],
        'dogs' => ['b'],
        'cash-book' => ['b', 'f', 'p'],
        'income-expense' => ['b', 'p'],
        'debtors' => ['b', 'd', 'm'],
        'collection' => ['b', 'y'],
        'yearly' => ['b', 'y'],
    ];

    /** The monthly report is a duty of the board (ЗУЕС чл. 23, ал. 1, т. 3а, posted at the entrance), so its PDF is free on every plan. */
    private const FREE_PDF = ['monthly', 'book', 'dogs'];

    /** Reports that name the people of the building: only those who may see persons (the book may be seen by the board, чл. 7, ал. 4). */
    private const PERSONAL = ['book', 'dogs'];

    public function __construct(private ReportService $reports) {}

    public function index(): Response
    {
        Gate::authorize('reports.view');

        return Inertia::render('Tenant/Reports/Index', [
            'reports' => collect(array_keys(self::TYPES))->reject(fn ($type) => ! $this->mayRead($type))->map(fn ($type) => [
                'type' => $type, 'title' => __("reports.{$this->lang($type)}.title"), 'description' => __("reports.{$this->lang($type)}.description"),
            ])->values(),
        ]);
    }

    public function show(Request $request, string $type): Response|HttpResponse|RedirectResponse
    {
        Gate::authorize('reports.view');
        abort_unless(isset(self::TYPES[$type]), 404);
        abort_unless($this->mayRead($type), 403);

        $filters = self::TYPES[$type];
        $buildings = Building::orderBy('name')->get(['id', 'name']);
        $year = now()->year;

        $data = $request->validate([
            'building_id' => ['nullable', TenantRule::exists('buildings', true)],
            'fund_id' => ['nullable', TenantRule::exists('funds')],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'month' => ['nullable', 'date_format:Y-m'],
            'as_of' => ['nullable', 'date'],
            'year' => ['nullable', 'integer', 'between:2000,2100'],
            'min' => ['nullable', fn ($a, $v, $fail) => ($v === null || $v === '' || (Money::isValid($v) && Money::parse($v) >= 0)) ?: $fail(__('fees.invalid_amount'))],
            'format' => ['nullable', 'in:csv,pdf'],
        ]);

        $building = isset($data['building_id']) ? Building::find($data['building_id']) : (in_array('b', $filters, true) ? $buildings->first() : null);
        if (in_array('b', $filters, true) && ! $building) {
            return redirect()->route('tenant.reports.index')->with('error', __('reports.need_building'));
        }

        $from = CarbonImmutable::parse($data['from'] ?? "{$year}-01-01");
        $to = CarbonImmutable::parse($data['to'] ?? today()->toDateString());
        $asOf = CarbonImmutable::parse($data['as_of'] ?? today()->toDateString());
        $reportYear = (int) ($data['year'] ?? $year);
        $month = CarbonImmutable::parse(($data['month'] ?? today()->subMonthNoOverflow()->format('Y-m')).'-01'); // the month that has just ended

        $report = match ($type) {
            'monthly' => $this->reports->monthly($building, $month),
            'book' => $this->reports->book($building),
            'dogs' => $this->reports->dogs($building),
            'cash-book' => $this->reports->cashBook($building, isset($data['fund_id']) ? Fund::where('building_id', $building->id)->findOrFail($data['fund_id']) : null, $from, $to),
            'income-expense' => $this->reports->incomeExpense($building, $from, $to),
            'debtors' => $this->reports->debtors($building, $asOf, Money::parse($data['min'] ?? '')),
            'collection' => $this->reports->collection($building, $reportYear),
            'yearly' => $this->reports->yearly($building, $reportYear),
        };

        $name = Str::slug($type.'-'.($building?->name ?? 'all'), '-', 'bg').'-'.now()->format('Ymd');

        if (($data['format'] ?? null) === 'csv') {
            return response($report->toCsv(), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$name.'.csv"']);
        }

        $pdfAllowed = in_array($type, self::FREE_PDF, true) || Entitlements::current()->allows(Entitlement::REPORTS_PDF);

        if (($data['format'] ?? null) === 'pdf') {
            if (! $pdfAllowed) {
                return back()->with('error', __('entitlements.feature_locked', ['feature' => Entitlement::label(Entitlement::REPORTS_PDF)]));
            }

            return $this->pdf($report, $name);
        }

        return Inertia::render('Tenant/Reports/Show', [
            'type' => $type,
            'title' => $report->title,
            'subtitle' => $report->subtitle,
            'currency' => $report->currency,
            'sections' => $report->forDisplay(),
            'filters' => $filters,
            'values' => [
                'building_id' => $building?->id ?? '', 'fund_id' => $data['fund_id'] ?? '', 'from' => $from->toDateString(), 'to' => $to->toDateString(),
                'as_of' => $asOf->toDateString(), 'year' => $reportYear, 'min' => $data['min'] ?? '', 'month' => $month->format('Y-m'),
            ],
            'buildings' => $buildings,
            'funds' => Fund::orderBy('name')->get(['id', 'name', 'building_id']),
            'years' => $this->reports->years(),
            'pdf_allowed' => $pdfAllowed,
        ]);
    }

    private function pdf(Report $report, string $name): HttpResponse
    {
        return Pdf::loadView('reports.pdf', [
            'report' => $report, 'sections' => $report->forDisplay(), 'tenant' => app(CurrentTenant::class)->get(), 'generatedAt' => now(),
        ])->setPaper('a4', $report->landscape ? 'landscape' : 'portrait')->download($name.'.pdf');
    }

    private function mayRead(string $type): bool
    {
        return ! in_array($type, self::PERSONAL, true) || (Gate::allows('persons.view') && Gate::allows('units.view'));
    }

    private function lang(string $type): string
    {
        return str_replace('-', '_', $type);
    }
}
