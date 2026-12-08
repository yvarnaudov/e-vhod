<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Assemblies\AssemblyService;
use App\Enums\AssemblyStatus;
use App\Http\Controllers\Controller;
use App\Models\Assembly;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/** Invitation (покана), attendance list (присъствен списък), protocol (протокол) and the notice that it is ready as PDF. Free on every plan. */
class AssemblyDocumentController extends Controller
{
    public function __construct(private AssemblyService $assemblies) {}

    public function show(Request $request, Assembly $assembly, string $kind): Response
    {
        Gate::authorize('assemblies.view');
        abort_unless(in_array($kind, ['invitation', 'attendance', 'protocol', 'notice'], true), 404);

        $status = $assembly->status;
        abort_if(in_array($kind, ['protocol', 'notice'], true) && $status !== AssemblyStatus::Closed, 404);
        abort_if($status === AssemblyStatus::Cancelled, 404);

        return Pdf::loadView("assemblies.pdf.{$kind}", $this->assemblies->documentData($assembly, $kind === 'protocol' && $request->boolean('copy')))
            ->setPaper('a4', $kind === 'attendance' ? 'landscape' : 'portrait')->download("assembly-{$kind}-".$assembly->scheduled_at->format('Ymd').($request->boolean('copy') ? '-copy' : '').'.pdf');
    }
}
