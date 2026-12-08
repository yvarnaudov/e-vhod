<?php

namespace App\Http\Requests;

use App\Enums\AssemblyTemplate;
use App\Enums\AssemblyType;
use App\Tenancy\TenantRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AssemblyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('assemblies.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'building_id' => ['required', TenantRule::exists('buildings', true)],
            'type' => ['required', Rule::enum(AssemblyType::class)],
            'template' => ['nullable', Rule::enum(AssemblyTemplate::class)],
            'scheduled_at' => ['required', 'date'],
            'location' => ['required', 'string', 'max:255'],
            'meeting_url' => ['nullable', 'url:https', 'max:500'],
            'meeting_note' => ['nullable', 'string', 'max:255'],
            'called_by_person_id' => ['nullable', TenantRule::exists('persons', true)],
            'agenda_notes' => ['nullable', 'string', 'max:5000'],
        ];
    }
}
