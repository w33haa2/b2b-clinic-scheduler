<?php

namespace App\Actions\Patients;

use App\Models\Clinic;
use App\Models\PatientFormSection;

/**
 * Adds a heading to a clinic's patient form, or renames one.
 *
 * A heading is safe to change: it groups questions, it is not one. Nothing
 * is stored against it, so unlike a field there is no answer to protect and
 * no confirmation to ask for.
 */
class SavePatientFormSection
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function handle(Clinic $clinic, array $attributes, ?PatientFormSection $section = null): PatientFormSection
    {
        if ($section !== null) {
            $section->update($attributes);

            return $section;
        }

        /** @var PatientFormSection */
        return $clinic->patientFormSections()->create([
            ...$attributes,
            // New headings land at the bottom, where the admin is working.
            'position' => (int) $clinic->patientFormSections()->max('position') + 1,
        ]);
    }
}
