<?php

namespace App\Http\Controllers\Api\Clinic;

use App\Actions\Patients\ReorderPatientForm;
use App\Http\Controllers\Controller;
use App\Http\Resources\PatientFormFieldResource;
use App\Http\Resources\PatientFormSectionResource;
use App\Models\Clinic;
use App\Support\PatientFormSchema;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PatientFormController extends Controller
{
    /**
     * The clinic's patient form: its sections, and the fields under each.
     *
     * This is what the patient dialog, the intake link, the printable form
     * and the builder all render from, so they can never drift apart. A
     * section with no fields in it is still listed — the builder needs to
     * draw one the admin has just created, and everything else simply skips
     * it.
     */
    public function show(Clinic $clinic, PatientFormSchema $schema): JsonResponse
    {
        return response()->json(['data' => [
            'clinic' => ['id' => $clinic->id, 'name' => $clinic->name],
            'sections' => PatientFormSectionResource::collection($schema->sectionsFor($clinic))->resolve(),
            'fields' => PatientFormFieldResource::collection($schema->fieldsFor($clinic))->resolve(),
        ]]);
    }

    /**
     * Put the form in a new order.
     *
     * `sections` orders the headings; `order` orders the fields and says
     * which heading each one now sits under. Either may be sent on its own —
     * dragging a section only moves sections. One activity entry is written
     * for the whole rearrangement.
     */
    public function reorder(Request $request, Clinic $clinic, ReorderPatientForm $reorder): JsonResponse
    {
        $data = $request->validate([
            'order' => ['sometimes', 'array'],
            'order.*.id' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('patient_form_fields', 'id')->where('clinic_id', $clinic->id)->whereNull('deleted_at'),
            ],
            'order.*.position' => ['sometimes', 'integer', 'min:0'],
            'order.*.section_id' => [
                'sometimes',
                'integer',
                Rule::exists('patient_form_sections', 'id')->where('clinic_id', $clinic->id),
            ],
            'sections' => ['sometimes', 'array'],
            'sections.*.id' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('patient_form_sections', 'id')->where('clinic_id', $clinic->id),
            ],
            'sections.*.position' => ['sometimes', 'integer', 'min:0'],
        ]);

        $reorder->handle($clinic, $data['order'] ?? [], $data['sections'] ?? []);

        return $this->show($clinic, app(PatientFormSchema::class));
    }
}
