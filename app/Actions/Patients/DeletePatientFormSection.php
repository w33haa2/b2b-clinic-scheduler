<?php

namespace App\Actions\Patients;

use App\Models\PatientFormSection;
use App\Support\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Removes a heading from a clinic's patient form.
 *
 * Deleting a heading never deletes a question. The fields under it move to
 * another heading — the one the caller names, or the one above it — so no
 * field, and therefore no answer, can be lost by tidying up the layout.
 *
 * The form always keeps one heading, because every field has to sit
 * somewhere.
 */
class DeletePatientFormSection
{
    public function handle(PatientFormSection $section, ?PatientFormSection $moveTo = null): void
    {
        $clinic = $section->clinic;

        if ($clinic->patientFormSections()->count() < 2) {
            throw ValidationException::withMessages([
                'patient_form_section' => __('A form needs at least one section. Rename this one instead of removing it.'),
            ]);
        }

        $destination = $moveTo ?? $this->neighbourOf($section);

        if ($destination->id === $section->id) {
            throw ValidationException::withMessages([
                'move_to' => __('Choose a different section to move these questions to.'),
            ]);
        }

        DB::transaction(function () use ($section, $destination): void {
            $this->moveFields($section, $destination);

            $section->delete();
        });
    }

    /**
     * Put every field under the destination heading, after what is already
     * there, keeping the order they were in.
     */
    private function moveFields(PatientFormSection $section, PatientFormSection $destination): void
    {
        $fields = $section->patientFormFields()->withTrashed()->orderBy('position')->orderBy('id')->get();

        if ($fields->isEmpty()) {
            return;
        }

        $position = (int) $destination->patientFormFields()->withTrashed()->max('position');

        ActivityLogger::quietly(function () use ($fields, $destination, &$position): void {
            foreach ($fields as $field) {
                $field->update([
                    'patient_form_section_id' => $destination->id,
                    'position' => ++$position,
                ]);
            }
        });

        app(ActivityLogger::class)->log(
            action: 'patient_form_section.emptied',
            subject: $destination,
            clinicId: $destination->clinic_id,
            label: $destination->name,
            context: ['from' => $section->name, 'fields' => $fields->count()],
        );
    }

    /**
     * The heading above this one, or the one below when it is already at the
     * top. Somewhere sensible to leave the questions when nobody said where.
     */
    private function neighbourOf(PatientFormSection $section): PatientFormSection
    {
        $others = $section->clinic->patientFormSections()
            ->inFormOrder()
            ->whereKeyNot($section->id)
            ->get();

        /** @var PatientFormSection */
        return $others->last(fn (PatientFormSection $other): bool => $other->position <= $section->position)
            ?? $others->firstOrFail();
    }
}
