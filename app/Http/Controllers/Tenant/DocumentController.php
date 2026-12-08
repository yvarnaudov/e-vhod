<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Documents\DocumentService;
use App\Enums\DocumentCategory;
use App\Enums\DocumentVisibility;
use App\Http\Controllers\Controller;
use App\Models\Building;
use App\Models\Document;
use App\Tenancy\BuildingAccess;
use App\Tenancy\CurrentTenant;
use App\Tenancy\TenantRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentController extends Controller
{
    private const MIMES = 'pdf,doc,docx,xls,xlsx,jpg,jpeg,png,txt,csv';

    public function __construct(private DocumentService $documents, private CurrentTenant $current) {}

    public function index(Request $request): Response
    {
        Gate::authorize('documents.view');

        $list = Document::query()->with(['building:id,name', 'uploader:id,name'])
            ->visibleIn($request->user()->documentVisibilities($this->current->get()))
            ->when($request->query('building'), fn ($q, $id) => $q->where('building_id', $id))
            ->when($request->query('category'), fn ($q, $c) => $q->where('category', $c))
            ->when($request->query('q'), fn ($q, $t) => $q->where('name', 'like', "%{$t}%"))
            ->when($request->query('scope') === 'library', fn ($q) => $q->whereNull('documentable_type'))
            ->latest()->paginate(25)->withQueryString();

        return Inertia::render('Tenant/Documents/Index', [
            'documents' => $list->through(fn (Document $d) => $this->present($d)),
            'filters' => $request->only(['building', 'category', 'q', 'scope']),
            'buildings' => Building::orderBy('name')->get(['id', 'name']),
            'categories' => $this->categories(),
            'used' => $this->documents->usedBytes(),
            'can' => ['manage' => $request->user()->can('documents.manage')],
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('documents.manage');

        return Inertia::render('Tenant/Documents/Form', [
            'document' => null, ...$this->formOptions(),
            'defaults' => ['building' => $request->query('building'), 'target' => $this->target($request->query('target_type'), $request->query('target_id'))],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('documents.manage');

        $data = $request->validate([
            ...$this->rules(),
            'file' => ['required', 'file', 'max:10240', 'mimes:'.self::MIMES],
            'target_type' => ['nullable', Rule::in(array_keys(Document::TARGETS)), 'required_with:target_id'],
            'target_id' => ['nullable', 'uuid', 'required_with:target_type'],
        ]);

        $target = null;
        if (! empty($data['target_type'])) {
            $target = $this->target($data['target_type'], $data['target_id']);
            abort_if($target === null, 422);
        }

        $this->documents->store($request->file('file'), [
            'name' => $data['name'], 'category' => $data['category'], 'visibility' => $data['visibility'],
            'building_id' => $data['building_id'] ?? $target['building_id'] ?? null,
            'documentable_type' => $target['type'] ?? null, 'documentable_id' => $target['id'] ?? null,
        ], $request->user());

        return redirect($target['url'] ?? route('tenant.documents.index'))->with('success', __('documents.uploaded'));
    }

    public function edit(Document $document): Response
    {
        Gate::authorize('documents.manage');
        app(BuildingAccess::class)->abortIfOrganizationWide($document->building_id);

        return Inertia::render('Tenant/Documents/Form', [
            'document' => [...$document->only(['id', 'name', 'building_id']), 'category' => $document->category->value, 'visibility' => $document->visibility->value, 'file_name' => $document->original_name],
            ...$this->formOptions($document->category), 'defaults' => [],
        ]);
    }

    public function update(Request $request, Document $document): RedirectResponse
    {
        Gate::authorize('documents.manage');
        app(BuildingAccess::class)->abortIfOrganizationWide($document->building_id);

        $document->update($request->validate($this->rules()));

        return redirect()->route('tenant.documents.index')->with('success', __('documents.updated'));
    }

    public function destroy(Document $document): RedirectResponse
    {
        Gate::authorize('documents.manage');
        app(BuildingAccess::class)->abortIfOrganizationWide($document->building_id);

        $this->documents->delete($document);

        // Asked from the document's own form, which is gone with it: back to the list.
        return redirect()->route('tenant.documents.index')->with('success', __('documents.deleted'));
    }

    /** Streams the file after checking permission and visibility. Files are never reachable by a public URL. */
    public function download(Request $request, Document $document): StreamedResponse
    {
        Gate::authorize('documents.view');

        $allowed = $request->user()->documentVisibilities($this->current->get());
        abort_if($allowed !== null && ! in_array($document->visibility->value, $allowed, true), 404);
        abort_unless(Storage::disk('local')->exists($document->path), 404);

        return Storage::disk('local')->download($document->path, $document->original_name);
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'category' => ['required', Rule::enum(DocumentCategory::class)],
            'visibility' => ['required', Rule::enum(DocumentVisibility::class)],
            'building_id' => [Rule::requiredIf(fn () => app(BuildingAccess::class)->isRestricted() && ! request()->filled('target_id')), 'nullable', TenantRule::exists('buildings', true)], // limited members cannot file organization-wide documents
        ];
    }

    /** Resolves "assembly"/"signal"/"contract" + id to the record it belongs to, or null. @return array{type: string, id: string, building_id: string, url: string, label: string}|null */
    private function target(?string $type, ?string $id): ?array
    {
        if (! $type || ! $id || ! isset(Document::TARGETS[$type])) {
            return null;
        }

        $model = Document::TARGETS[$type]::find($id);

        return $model ? [
            'type' => $type, 'id' => $model->getKey(), 'building_id' => $model->building_id,
            'url' => $type === 'passport'
                ? route('tenant.passport.show', ['building' => $model->building_id])
                : route('tenant.'.['assembly' => 'assemblies', 'signal' => 'signals', 'contract' => 'contracts', 'expense' => 'expenses'][$type].'.show', [$type => $model->getKey()]),
            'label' => __('documents.target_'.$type),
        ] : null;
    }

    /** @return array<string, mixed> */
    private function formOptions(?DocumentCategory $current = null): array
    {
        return [
            'buildings' => Building::orderBy('name')->get(['id', 'name']),
            'categories' => $this->categories($current),
            'visibilities' => $this->options(DocumentVisibility::class),
            'organization_wide' => ! app(BuildingAccess::class)->isRestricted(), // members limited to some buildings cannot file organization-wide documents
        ];
    }

    /**
     * The categories to choose from: «Технически паспорт» only while the passport is shown (config buildings.passport), or for a document
     * that already has it.
     *
     * @return list<array{value: string, label: string}>
     */
    private function categories(?DocumentCategory $current = null): array
    {
        return collect($this->options(DocumentCategory::class))
            ->reject(fn ($o) => $o['value'] === DocumentCategory::TechnicalPassport->value && ! config('buildings.passport') && $current !== DocumentCategory::TechnicalPassport)
            ->values()->all();
    }

    /** @return list<array{value: string, label: string}> */
    private function options(string $enum): array
    {
        return collect($enum::cases())->map(fn ($c) => ['value' => $c->value, 'label' => $c->label()])->all();
    }

    /** @return array<string, mixed> */
    private function present(Document $d): array
    {
        return [
            'id' => $d->id, 'name' => $d->name, 'category' => $d->category->value, 'category_label' => $d->category->label(),
            'visibility_label' => $d->visibility->label(), 'building' => $d->building?->name, 'size' => $d->sizeLabel(),
            'uploaded_by' => $d->uploader?->name, 'created_at' => $d->created_at->format('d.m.Y'), 'attached' => $d->documentable_type !== null,
            'original_name' => $d->original_name,
        ];
    }
}
