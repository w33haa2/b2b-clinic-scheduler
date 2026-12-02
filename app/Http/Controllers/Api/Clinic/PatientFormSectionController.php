<?php

namespace App\Http\Controllers\Api\Clinic;

use App\Actions\Patients\DeletePatientFormSection;
use App\Actions\Patients\SavePatientFormSection;
use App\Http\Controllers\Controller;
use App\Http\Requests\Clinic\PatientFormSectionRequest;
use App\Http\Resources\PatientFormSectionResource;
use App\Models\Clinic;
use App\Models\PatientFormSection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class PatientFormSectionController extends Controller
{
    /**
     * List the headings the clinic's patient form is divided into, in the
     * order they are drawn, each with the fields under it.
     */
    public function index(Clinic $clinic): AnonymousResourceCollection
    {
        return PatientFormSectionResource::collection(
            $clinic->patientFormSections()->with('patientFormFields')->inFormOrder()->get(),
        );
    }

    /**
     * Add a heading to the patient form.
     *
     * A heading can be created empty and filled afterwards, which is how a
     * form gets built: lay out the shape first, then the questions.
     */
    public function store(PatientFormSectionRequest $request, Clinic $clinic, SavePatientFormSection $save): PatientFormSectionResource
    {
        return new PatientFormSectionResource($save->handle($clinic, $request->validated()));
    }

    /**
     * Rename a heading, or change the note printed under it.
     */
    public function update(
        PatientFormSectionRequest $request,
        Clinic $clinic,
        PatientFormSection $patientFormSection,
        SavePatientFormSection $save,
    ): PatientFormSectionResource {
        return new PatientFormSectionResource($save->handle($clinic, $request->validated(), $patientFormSection));
    }

    /**
     * Remove a heading.
     *
     * The questions under it are never removed with it: they move to the
     * section given as `move_to`, or to the neighbouring one. The last
     * section on a form cannot be removed, because fields need a home.
     */
    public function destroy(
        Request $request,
        Clinic $clinic,
        PatientFormSection $patientFormSection,
        DeletePatientFormSection $delete,
    ): Response {
        $data = $request->validate([
            'move_to' => ['sometimes', 'nullable', 'integer', Rule::exists('patient_form_sections', 'id')->where('clinic_id', $clinic->id)],
        ]);

        $delete->handle(
            $patientFormSection,
            isset($data['move_to'])
                ? $clinic->patientFormSections()->whereKey((int) $data['move_to'])->firstOrFail()
                : null,
        );

        return response()->noContent();
    }
}
