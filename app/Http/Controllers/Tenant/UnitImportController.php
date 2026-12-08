<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Import\UnitCsvImporter;
use App\Http\Controllers\Controller;
use App\Models\Building;
use App\Tenancy\CurrentTenant;
use App\Tenancy\TenantRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class UnitImportController extends Controller
{
    public function __construct(private UnitCsvImporter $importer, private CurrentTenant $current) {}

    private function authorizeImport(): void
    {
        Gate::authorize('units.manage');
        Gate::authorize('persons.manage'); // the import may create owners
    }

    public function create(Request $request): Response
    {
        $this->authorizeImport();

        return Inertia::render('Tenant/Units/Import', [
            'buildings' => Building::orderBy('name')->get(['id', 'name']),
            'building_id' => $request->query('building'),
            'preview' => null,
        ]);
    }

    public function template(): StreamedResponse
    {
        $this->authorizeImport();

        $file = UnitCsvImporter::template();

        return response()->streamDownload(fn () => print ($file['content']), $file['filename'], ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function preview(Request $request): Response
    {
        $this->authorizeImport();

        $data = $request->validate([
            'building_id' => ['required', TenantRule::exists('buildings', true)],
            'file' => ['required', 'file', 'max:2048', 'extensions:csv,txt'],
        ]);

        $building = Building::findOrFail($data['building_id']);
        $contents = (string) file_get_contents($request->file('file')->getRealPath());

        if (! mb_check_encoding($contents, 'UTF-8')) {
            $contents = mb_convert_encoding($contents, 'UTF-8', 'Windows-1251'); // Excel on Windows
        }

        $preview = $this->importer->analyze($contents, $building);

        // Keep the file on the server; the commit step re-analyzes it, so the client never sends row data back.
        $token = (string) Str::uuid();
        Storage::disk('local')->put($this->path($token), $contents);

        return Inertia::render('Tenant/Units/Import', [
            'buildings' => Building::orderBy('name')->get(['id', 'name']),
            'building_id' => $building->id,
            'preview' => [
                'token' => $token,
                'file_error' => $preview->fileError,
                'can_commit' => $preview->canCommit(),
                'rows' => $preview->rows,
                'error_count' => $preview->errorCount(),
                'new_entrances' => $preview->newEntrances,
                'ideal_parts_sum' => $preview->idealPartsSum,
                'building_total' => $building->totalIdealParts(),
            ],
        ]);
    }

    public function commit(Request $request): RedirectResponse
    {
        $this->authorizeImport();

        $data = $request->validate([
            'building_id' => ['required', TenantRule::exists('buildings', true)],
            'token' => ['required', 'uuid'],
        ]);

        $path = $this->path($data['token']);
        abort_unless(Storage::disk('local')->exists($path), 404);

        $building = Building::findOrFail($data['building_id']);
        $preview = $this->importer->analyze(Storage::disk('local')->get($path), $building);

        if (! $preview->canCommit()) {
            return back()->with('error', __('import.cannot_commit'));
        }

        $result = $this->importer->commit($preview, $building);
        Storage::disk('local')->delete($path);

        return redirect()->route('tenant.units.index', ['building' => $building->id])
            ->with('success', __('import.done', $result));
    }

    /** Files are namespaced by tenant: a token from another tenant simply does not exist here. */
    private function path(string $token): string
    {
        return 'imports/'.$this->current->id().'/'.$token.'.csv';
    }
}
