<?php

namespace Database\Factories;

use App\Enums\PatientFormFieldType;
use App\Enums\PatientFormFieldWidth;
use App\Models\Clinic;
use App\Models\PatientFormField;
use App\Models\PatientFormSection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A custom field a clinic added to its patient form. Built-in fields are
 * created by CreateDefaultPatientForm, not here.
 *
 * @extends Factory<PatientFormField>
 */
class PatientFormFieldFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $label = fake()->unique()->randomElement([
            'Allergies', 'Current medication', 'Emergency contact', 'Referred by',
            'Occupation', 'Insurance provider', 'Preferred language',
        ]).' '.fake()->unique()->numberBetween(1, 99999);

        return [
            'clinic_id' => Clinic::factory(),
            'key' => Str::of($label)->snake()->replaceMatches('/[^a-z0-9_]+/', '_')->value(),
            'label' => $label,
            'patient_form_field_type_id' => PatientFormFieldType::Text,
            'is_required' => false,
            'width' => PatientFormFieldWidth::Full,
            // The clinic's first heading, so a field made on its own still
            // lands somewhere the form can draw it.
            'patient_form_section_id' => fn (array $attributes): int => PatientFormSection::firstFor(
                Clinic::query()->findOrFail((int) $attributes['clinic_id']),
            )->id,
            'position' => fake()->numberBetween(10, 99),
            'patient_column' => null,
        ];
    }

    /**
     * Put the field under a heading of its own.
     */
    public function inSection(PatientFormSection|string $section): static
    {
        return $this->state(fn (array $attributes): array => [
            'patient_form_section_id' => $section instanceof PatientFormSection
                ? $section->id
                : PatientFormSection::firstOrCreate(
                    ['clinic_id' => $attributes['clinic_id'], 'name' => $section],
                )->id,
        ]);
    }

    /**
     * Make it share a row with its neighbours.
     */
    public function width(PatientFormFieldWidth $width): static
    {
        return $this->state(['width' => $width]);
    }

    /**
     * Make it a field of the given type.
     *
     * @param  list<string>  $options
     */
    public function type(PatientFormFieldType $type, array $options = []): static
    {
        return $this->state([
            'patient_form_field_type_id' => $type,
            'options' => $type->hasOptions() ? ($options ?: ['yes', 'no']) : null,
        ]);
    }

    public function required(): static
    {
        return $this->state(['is_required' => true]);
    }
}
