<?php

use App\Models\ClinicUser;
use App\Models\Patient;
use App\Models\PatientFieldValue;
use App\Models\PatientFormField;
use App\Models\PatientFormSection;
use Laravel\Sanctum\Sanctum;

/*
 * Headings on the patient form. Every clinic starts with three of them —
 * Personal details (five questions), Contact (three) and Notes (one) — and
 * a heading is a row of its own, so it can be empty, renamed in one place
 * and dragged as a unit.
 */

test('the headings come back in form order, each with its own questions', function () {
    $admin = ClinicUser::factory()->admin()->create();
    Sanctum::actingAs($admin->user);

    $this->getJson(route('clinic.patient-form.sections.index', $admin->clinic_id))
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.name', 'Personal details')
        ->assertJsonPath('data.0.position', 0)
        ->assertJsonCount(5, 'data.0.fields')
        ->assertJsonPath('data.0.fields.0.key', 'first_name')
        ->assertJsonPath('data.1.name', 'Contact')
        ->assertJsonPath('data.2.name', 'Notes')
        ->assertJsonCount(1, 'data.2.fields');
});

test('an admin adds a heading, it lands at the bottom, and the form draws it empty', function () {
    $admin = ClinicUser::factory()->admin()->create();
    Sanctum::actingAs($admin->user);

    $this->postJson(route('clinic.patient-form.sections.store', $admin->clinic_id), [
        'name' => 'Medical history',
        'description' => 'Anything the therapist should know before the first session.',
    ])->assertCreated()
        ->assertJsonPath('data.name', 'Medical history')
        ->assertJsonPath('data.description', 'Anything the therapist should know before the first session.')
        // Personal details, Contact and Notes already hold 0, 1 and 2.
        ->assertJsonPath('data.position', 3);

    // A heading is built before it is filled, so one with nothing in it is
    // still part of the form.
    $this->getJson(route('clinic.patient-form.show', $admin->clinic_id))
        ->assertOk()
        ->assertJsonCount(4, 'data.sections')
        ->assertJsonPath('data.sections.3.name', 'Medical history')
        ->assertJsonCount(0, 'data.sections.3.fields')
        ->assertJsonCount(9, 'data.fields');
});

test('a heading with no name, or a name the form already uses, is refused with 422', function (array $payload, string $message) {
    $admin = ClinicUser::factory()->admin()->create();
    PatientFormSection::factory()->for($admin->clinic)->create(['name' => 'Medical']);
    Sanctum::actingAs($admin->user);

    $this->postJson(route('clinic.patient-form.sections.store', $admin->clinic_id), $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name' => $message]);

    expect($admin->clinic->patientFormSections()->count())->toBe(4);
})->with([
    'no name at all' => [[], 'The name field is required.'],
    'a name this form already uses' => [['name' => 'Medical'], 'This form already has a section with that name.'],
]);

test('two clinics can each have a heading of the same name', function () {
    $mine = ClinicUser::factory()->admin()->create();
    PatientFormSection::factory()->for($mine->clinic)->create(['name' => 'Medical']);
    $theirs = ClinicUser::factory()->admin()->create();
    Sanctum::actingAs($theirs->user);

    $this->postJson(route('clinic.patient-form.sections.store', $theirs->clinic_id), ['name' => 'Medical'])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Medical');

    expect(PatientFormSection::query()->where('name', 'Medical')->count())->toBe(2);
});

test('renaming a heading renames it everywhere the form is drawn, and leaves its questions alone', function () {
    $admin = ClinicUser::factory()->admin()->create();
    $section = PatientFormSection::factory()->for($admin->clinic)->create(['name' => 'Medical', 'position' => 3]);
    $field = PatientFormField::factory()->for($admin->clinic)->inSection($section)
        ->create(['key' => 'allergies', 'label' => 'Allergies', 'position' => 0]);
    Sanctum::actingAs($admin->user);

    $this->patchJson(route('clinic.patient-form.sections.update', [$admin->clinic_id, $section]), [
        'name' => 'Medical history',
    ])->assertOk()->assertJsonPath('data.name', 'Medical history');

    $this->getJson(route('clinic.patient-form.show', $admin->clinic_id))
        ->assertOk()
        ->assertJsonPath('data.sections.3.name', 'Medical history')
        ->assertJsonPath('data.sections.3.fields.0.key', 'allergies')
        // The flat list carries the heading's name too, so the printed form
        // and the intake page cannot show the old one.
        ->assertJsonPath('data.fields.9.section', 'Medical history');

    expect($field->refresh()->patient_form_section_id)->toBe($section->id)
        ->and($field->label)->toBe('Allergies')
        ->and($field->position)->toBe(0);
});

test('removing a heading moves its questions to the one named, after what is already there', function () {
    $admin = ClinicUser::factory()->admin()->create();
    $medical = PatientFormSection::factory()->for($admin->clinic)->create(['name' => 'Medical', 'position' => 3]);
    $notes = $admin->clinic->patientFormSections()->where('name', 'Notes')->sole();
    $allergies = PatientFormField::factory()->for($admin->clinic)->inSection($medical)
        ->create(['key' => 'allergies', 'label' => 'Allergies', 'position' => 0]);
    PatientFormField::factory()->for($admin->clinic)->inSection($medical)
        ->create(['key' => 'medication', 'label' => 'Medication', 'position' => 1]);
    PatientFieldValue::factory()->create([
        'patient_form_field_id' => $allergies->id,
        'patient_id' => Patient::factory()->for($admin->clinic)->create()->id,
        'value' => 'Penicillin',
    ]);
    Sanctum::actingAs($admin->user);

    $this->deleteJson(route('clinic.patient-form.sections.destroy', [$admin->clinic_id, $medical]), [
        'move_to' => $notes->id,
    ])->assertNoContent();

    $this->assertModelMissing($medical);

    // Appended under the question Notes already held, in the order they were
    // asked in, so neither a question nor an answer is lost by tidying up.
    expect($notes->patientFormFields()->pluck('key')->all())->toBe(['notes', 'allergies', 'medication'])
        ->and($admin->clinic->patientFormFields()->count())->toBe(11);

    $this->assertDatabaseHas('patient_field_values', ['patient_form_field_id' => $allergies->id, 'value' => 'Penicillin']);
    $this->assertDatabaseHas('activity_logs', ['action' => 'patient_form_section.emptied', 'subject_label' => 'Notes']);
});

test('removing a heading with nowhere named leaves its questions with the neighbour', function (string $name, string $key, string $neighbour) {
    $admin = ClinicUser::factory()->admin()->create();
    $section = $admin->clinic->patientFormSections()->where('name', $name)->sole();
    Sanctum::actingAs($admin->user);

    $this->deleteJson(route('clinic.patient-form.sections.destroy', [$admin->clinic_id, $section]))->assertNoContent();

    $moved = $admin->clinic->patientFormFields()->where('key', $key)->sole();

    expect($moved->patientFormSection->name)->toBe($neighbour)
        ->and($admin->clinic->patientFormFields()->count())->toBe(9);
})->with([
    'the heading above' => ['Contact', 'email', 'Personal details'],
    'the heading below, for the first one' => ['Personal details', 'first_name', 'Contact'],
]);

test('the last heading on a form cannot be removed, and is refused with 422', function () {
    $admin = ClinicUser::factory()->admin()->create();
    [$personal, $contact, $notes] = $admin->clinic->patientFormSections()->inFormOrder()->get()->all();
    Sanctum::actingAs($admin->user);

    $this->deleteJson(route('clinic.patient-form.sections.destroy', [$admin->clinic_id, $notes]))->assertNoContent();
    $this->deleteJson(route('clinic.patient-form.sections.destroy', [$admin->clinic_id, $contact]))->assertNoContent();

    $this->deleteJson(route('clinic.patient-form.sections.destroy', [$admin->clinic_id, $personal]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'patient_form_section' => 'A form needs at least one section. Rename this one instead of removing it.',
        ]);

    $this->assertModelExists($personal);
    expect($admin->clinic->patientFormFields()->count())->toBe(9);
});

test('a heading on another clinic form is out of reach, and answers 404', function () {
    $foreign = PatientFormSection::factory()->create(['name' => 'Insurance']);
    $admin = ClinicUser::factory()->admin()->create();
    Sanctum::actingAs($admin->user);

    $this->patchJson(route('clinic.patient-form.sections.update', [$admin->clinic_id, $foreign]), ['name' => 'Mine'])
        ->assertNotFound();
    $this->deleteJson(route('clinic.patient-form.sections.destroy', [$admin->clinic_id, $foreign]))->assertNotFound();

    expect($foreign->refresh()->name)->toBe('Insurance');
});

test('questions cannot be moved onto another clinic heading when a section is removed', function () {
    $foreign = PatientFormSection::factory()->create();
    $admin = ClinicUser::factory()->admin()->create();
    $contact = $admin->clinic->patientFormSections()->where('name', 'Contact')->sole();
    Sanctum::actingAs($admin->user);

    $this->deleteJson(route('clinic.patient-form.sections.destroy', [$admin->clinic_id, $contact]), [
        'move_to' => $foreign->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('move_to');

    $this->assertModelExists($contact);
    expect($foreign->patientFormFields()->count())->toBe(0);
});

test('reordering only the headings moves them and leaves the questions where they are', function () {
    $admin = ClinicUser::factory()->admin()->create();
    $sections = $admin->clinic->patientFormSections()->inFormOrder()->get()->keyBy('name');
    Sanctum::actingAs($admin->user);

    $this->putJson(route('clinic.patient-form.reorder', $admin->clinic_id), [
        'sections' => [
            ['id' => $sections['Notes']->id, 'position' => 0],
            ['id' => $sections['Contact']->id, 'position' => 1],
            ['id' => $sections['Personal details']->id, 'position' => 2],
        ],
    ])->assertOk()
        ->assertJsonPath('data.sections.0.name', 'Notes')
        ->assertJsonPath('data.sections.2.name', 'Personal details')
        ->assertJsonPath('data.fields.0.key', 'notes')
        ->assertJsonPath('data.fields.4.key', 'first_name');

    expect($sections['Personal details']->patientFormFields()->pluck('key')->all())
        ->toBe(['first_name', 'middle_name', 'last_name', 'birth_date', 'sex']);
});

test('reordering only the questions moves them between headings and leaves the headings alone', function () {
    $admin = ClinicUser::factory()->admin()->create();
    $contact = $admin->clinic->patientFormSections()->where('name', 'Contact')->sole();
    $fields = $admin->clinic->patientFormFields()->pluck('id', 'key');
    Sanctum::actingAs($admin->user);

    $this->putJson(route('clinic.patient-form.reorder', $admin->clinic_id), [
        'order' => [
            ['id' => $fields['notes'], 'position' => 0, 'section_id' => $contact->id],
            ['id' => $fields['email'], 'position' => 1],
            ['id' => $fields['phone'], 'position' => 2],
            ['id' => $fields['address'], 'position' => 3],
        ],
    ])->assertOk()
        ->assertJsonPath('data.sections.0.name', 'Personal details')
        ->assertJsonPath('data.sections.1.name', 'Contact')
        ->assertJsonCount(4, 'data.sections.1.fields')
        ->assertJsonPath('data.sections.1.fields.0.key', 'notes')
        // Notes is empty now, and still drawn.
        ->assertJsonCount(0, 'data.sections.2.fields')
        ->assertJsonPath('data.fields.5.key', 'notes');
});

test('one request can move a heading and a question at the same time', function () {
    $admin = ClinicUser::factory()->admin()->create();
    $sections = $admin->clinic->patientFormSections()->inFormOrder()->get()->keyBy('name');
    $fields = $admin->clinic->patientFormFields()->pluck('id', 'key');
    Sanctum::actingAs($admin->user);

    $this->putJson(route('clinic.patient-form.reorder', $admin->clinic_id), [
        'sections' => [
            ['id' => $sections['Notes']->id, 'position' => 0],
            ['id' => $sections['Personal details']->id, 'position' => 1],
            ['id' => $sections['Contact']->id, 'position' => 2],
        ],
        'order' => [
            ['id' => $fields['notes'], 'position' => 0],
            ['id' => $fields['address'], 'position' => 1, 'section_id' => $sections['Notes']->id],
        ],
    ])->assertOk()
        ->assertJsonPath('data.sections.0.name', 'Notes')
        ->assertJsonCount(2, 'data.sections.0.fields')
        ->assertJsonPath('data.sections.0.fields.1.key', 'address')
        ->assertJsonPath('data.fields.0.key', 'notes')
        ->assertJsonPath('data.fields.1.key', 'address')
        ->assertJsonPath('data.fields.2.key', 'first_name');

    $this->assertDatabaseHas('activity_logs', ['action' => 'patient_form.reordered', 'clinic_id' => $admin->clinic_id]);
});

test('a question added without a heading joins the first one on the form', function () {
    $admin = ClinicUser::factory()->admin()->create();
    $personal = $admin->clinic->patientFormSections()->where('name', 'Personal details')->sole();
    Sanctum::actingAs($admin->user);

    $this->postJson(route('clinic.patient-form.fields.store', $admin->clinic_id), [
        'label' => 'Referred by',
        'type' => 'TEXT',
    ])->assertCreated()
        ->assertJsonPath('data.section_id', $personal->id)
        ->assertJsonPath('data.section', 'Personal details');
});

test('a new question lands at the bottom of its own heading, not of the whole form', function () {
    $admin = ClinicUser::factory()->admin()->create();
    $personal = $admin->clinic->patientFormSections()->where('name', 'Personal details')->sole();
    Sanctum::actingAs($admin->user);

    $this->postJson(route('clinic.patient-form.fields.store', $admin->clinic_id), [
        'label' => 'Nickname',
        'type' => 'TEXT',
        'section_id' => $personal->id,
    ])->assertCreated()
        // Personal details already asks five questions, at 0 to 4.
        ->assertJsonPath('data.position', 5);

    $this->getJson(route('clinic.patient-form.show', $admin->clinic_id))
        ->assertOk()
        ->assertJsonPath('data.sections.0.fields.5.key', 'nickname')
        ->assertJsonPath('data.fields.5.key', 'nickname');
});

test('a question that needs the whole row is given it, whatever width was asked for', function (string $type, string $asked, string $expected) {
    $admin = ClinicUser::factory()->admin()->create();
    Sanctum::actingAs($admin->user);

    $this->postJson(route('clinic.patient-form.fields.store', $admin->clinic_id), [
        'label' => 'Reason for visit',
        'type' => $type,
        'options' => ['yes', 'no'],
        'width' => $asked,
    ])->assertCreated()->assertJsonPath('data.width', $expected);

    $this->assertDatabaseHas('patient_form_fields', ['key' => 'reason_for_visit', 'width' => $expected]);
})->with([
    'a long answer needs the room' => ['TEXTAREA', 'half', 'full'],
    'a checklist needs the room' => ['MULTISELECT', 'half', 'full'],
    'radio buttons need the room' => ['RADIO', 'third', 'full'],
    'a short answer keeps the width asked for' => ['TEXT', 'half', 'half'],
]);

test('a clinic worker can read the form but not build its headings', function () {
    $worker = ClinicUser::factory()->worker()->create();
    $section = $worker->clinic->patientFormSections()->inFormOrder()->first();
    Sanctum::actingAs($worker->user);

    $this->getJson(route('clinic.patient-form.show', $worker->clinic_id))->assertOk();

    $this->getJson(route('clinic.patient-form.sections.index', $worker->clinic_id))->assertForbidden();
    $this->postJson(route('clinic.patient-form.sections.store', $worker->clinic_id), ['name' => 'Mine'])->assertForbidden();
    $this->patchJson(route('clinic.patient-form.sections.update', [$worker->clinic_id, $section]), ['name' => 'Mine'])->assertForbidden();
    $this->deleteJson(route('clinic.patient-form.sections.destroy', [$worker->clinic_id, $section]))->assertForbidden();
});

test('adding, renaming and removing a heading is written to the activity log', function () {
    $admin = ClinicUser::factory()->admin()->create();
    Sanctum::actingAs($admin->user);

    $id = $this->postJson(route('clinic.patient-form.sections.store', $admin->clinic_id), ['name' => 'Medical'])
        ->assertCreated()
        ->json('data.id');

    $this->patchJson(route('clinic.patient-form.sections.update', [$admin->clinic_id, $id]), ['name' => 'Medical history'])->assertOk();
    $this->deleteJson(route('clinic.patient-form.sections.destroy', [$admin->clinic_id, $id]))->assertNoContent();

    $this->assertDatabaseHas('activity_logs', ['action' => 'patient_form_section.created', 'subject_label' => 'Medical']);
    $this->assertDatabaseHas('activity_logs', ['action' => 'patient_form_section.updated', 'subject_label' => 'Medical history']);
    $this->assertDatabaseHas('activity_logs', ['action' => 'patient_form_section.deleted', 'subject_label' => 'Medical history']);
});
