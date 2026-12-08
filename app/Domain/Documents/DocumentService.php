<?php

namespace App\Domain\Documents;

use App\Entitlements\Entitlement;
use App\Entitlements\Entitlements;
use App\Models\Document;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class DocumentService
{
    public function __construct(private CurrentTenant $current) {}

    public function usedBytes(): int
    {
        return (int) Document::sum('size');
    }

    /**
     * Store an uploaded file in the tenant's private folder.
     *
     * @param  array{name: string, category: string, visibility: string, building_id?: ?string, documentable_type?: ?string, documentable_id?: ?string}  $attributes
     */
    public function store(UploadedFile $file, array $attributes, ?User $by): Document
    {
        $this->ensureWithinStorageLimit($file->getSize());

        $path = $file->store('tenants/'.$this->current->id().'/documents', 'local');

        return Document::create($attributes + [
            'path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime' => $file->getClientMimeType() ?: 'application/octet-stream',
            'size' => $file->getSize(),
            'uploaded_by' => $by?->getKey(),
        ]);
    }

    public function delete(Document $document): void
    {
        Storage::disk('local')->delete($document->path);
        $document->delete();
    }

    /** The plan's `storage_mb` limit (null = unlimited) counts everything uploaded to the documents library. */
    private function ensureWithinStorageLimit(int $incomingBytes): void
    {
        $limitMb = Entitlements::current()->limit(Entitlement::STORAGE_MB);

        if ($limitMb !== null && $this->usedBytes() + $incomingBytes > $limitMb * 1_048_576) {
            throw ValidationException::withMessages(['file' => __('documents.storage_full', ['mb' => $limitMb])]);
        }
    }
}
