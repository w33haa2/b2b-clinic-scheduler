<?php

namespace App\Http\Resources;

use App\Models\PatientFormSection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PatientFormSection
 */
class PatientFormSectionResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'position' => $this->position,
            // Resolved to a plain list rather than left as a resource: nested
            // JsonResource objects come back wrapped in a "data" key when
            // Inertia serialises them, and the intake page reads a list.
            'fields' => $this->whenLoaded(
                'patientFormFields',
                fn (): array => PatientFormFieldResource::collection($this->patientFormFields)->resolve(),
            ),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
