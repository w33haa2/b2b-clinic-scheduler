<?php

namespace App\Http\Requests\Clinic;

use App\Models\Clinic;
use App\Models\PatientFormSection;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Adds a heading to the clinic's patient form, or renames one.
 */
class PatientFormSectionRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => [
                $this->isMethod('POST') ? 'required' : 'sometimes',
                'string',
                'max:255',
                Rule::unique('patient_form_sections', 'name')
                    ->where('clinic_id', $this->clinic()->id)
                    ->ignore($this->section()?->id),
            ],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.unique' => __('This form already has a section with that name.'),
        ];
    }

    private function clinic(): Clinic
    {
        /** @var Clinic $clinic */
        $clinic = $this->route('clinic');

        return $clinic;
    }

    private function section(): ?PatientFormSection
    {
        /** @var PatientFormSection|null $section */
        $section = $this->route('patientFormSection');

        return $section;
    }
}
