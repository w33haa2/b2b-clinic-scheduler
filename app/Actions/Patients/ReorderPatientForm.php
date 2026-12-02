<?php

namespace App\Actions\Patients;

use App\Models\Clinic;
use App\Models\PatientFormField;
use App\Models\PatientFormSection;
use App\Support\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Puts the form in the given order: the headings against each other, the
 * fields within and between them.
 *
 * One activity entry is written for the whole rearrangement rather than one
 * per row, so the history reads like what the user actually did.
 */
class ReorderPatientForm
{
    /**
     * @param  list<array{id: int, position?: int, section_id?: int}>  $order
     * @param  list<array{id: int, position?: int}>  $sections
     */
    public function handle(Clinic $clinic, array $order = [], array $sections = []): void
    {
        DB::transaction(function () use ($clinic, $order, $sections): void {
            ActivityLogger::quietly(function () use ($clinic, $order, $sections): void {
                $this->moveSections($clinic, $sections);
                $this->moveFields($clinic, $order);
            });

            app(ActivityLogger::class)->log(
                action: 'patient_form.reordered',
                clinicId: $clinic->id,
                label: $clinic->name,
                context: ['fields' => count($order), 'sections' => count($sections)],
            );
        });
    }

    /**
     * @param  list<array{id: int, position?: int}>  $sections
     */
    private function moveSections(Clinic $clinic, array $sections): void
    {
        if ($sections === []) {
            return;
        }

        $rows = $clinic->patientFormSections()->whereIn('id', array_column($sections, 'id'))->get()->keyBy('id');

        if ($rows->count() !== count($sections)) {
            throw ValidationException::withMessages([
                'sections' => __('That list includes a section this clinic does not have.'),
            ]);
        }

        foreach ($sections as $position => $row) {
            /** @var PatientFormSection $section */
            $section = $rows->get($row['id']);

            $section->update(['position' => $row['position'] ?? $position]);
        }
    }

    /**
     * @param  list<array{id: int, position?: int, section_id?: int}>  $order
     */
    private function moveFields(Clinic $clinic, array $order): void
    {
        if ($order === []) {
            return;
        }

        $fields = $clinic->patientFormFields()->whereIn('id', array_column($order, 'id'))->get()->keyBy('id');

        if ($fields->count() !== count($order)) {
            throw ValidationException::withMessages([
                'order' => __('That list includes a field this clinic does not have.'),
            ]);
        }

        $sectionIds = $clinic->patientFormSections()->pluck('id')->all();

        foreach ($order as $position => $row) {
            /** @var PatientFormField $field */
            $field = $fields->get($row['id']);
            $section = $row['section_id'] ?? null;

            if ($section !== null && ! in_array($section, $sectionIds, true)) {
                throw ValidationException::withMessages([
                    'order' => __('That list moves a field into a section this clinic does not have.'),
                ]);
            }

            $field->update([
                'position' => $row['position'] ?? $position,
                ...($section !== null ? ['patient_form_section_id' => $section] : []),
            ]);
        }
    }
}
