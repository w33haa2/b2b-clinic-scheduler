<?php

namespace Database\Factories;

use App\Models\Clinic;
use App\Models\PatientFormSection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A heading on a clinic's patient form. The headings every clinic starts
 * with are created by CreateDefaultPatientForm, not here.
 *
 * @extends Factory<PatientFormSection>
 */
class PatientFormSectionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'clinic_id' => Clinic::factory(),
            'name' => fake()->unique()->randomElement([
                'Medical history', 'Parents and guardians', 'Insurance',
                'Emergency contact', 'Consent', 'Referral',
            ]).' '.fake()->unique()->numberBetween(1, 99999),
            'description' => null,
            'position' => fake()->numberBetween(10, 99),
        ];
    }
}
