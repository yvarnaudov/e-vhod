<?php

namespace App\Http\Resources;

use App\Models\Unit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Unit */
class UnitResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'building_id' => $this->building_id,
            'entrance_id' => $this->entrance_id,
            'unit_type_id' => $this->unit_type_id,
            'number' => $this->number,
            'floor' => $this->floor,
            'area' => $this->area,
            'ideal_parts' => $this->ideal_parts,
            'cadastre_id' => $this->cadastre_id,
            'resident_count_override' => $this->resident_count_override,
            'fee_multiplier' => $this->fee_multiplier,
            'fee_multiplier_note' => $this->fee_multiplier_note,
            'notes' => $this->notes,
            'building' => $this->whenLoaded('building', fn () => $this->building->only(['id', 'name'])),
            'entrance' => $this->whenLoaded('entrance', fn () => $this->entrance?->only(['id', 'name'])),
            'type' => $this->whenLoaded('type', fn () => $this->type->only(['id', 'name'])),
        ];
    }
}
