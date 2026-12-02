<?php

namespace App\Models;

use App\Models\Concerns\RecordsActivity;
use Database\Factories\PatientFormSectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One heading on a clinic's patient form, and the fields under it.
 *
 * A section exists in its own right, so it can be created empty and filled
 * afterwards, renamed without touching its fields, and moved as a unit. The
 * fields inside it carry their own `position`, which orders them within the
 * section only — the sections order themselves.
 *
 * A clinic always keeps at least one, because every field has to sit
 * somewhere.
 *
 * @property int $id
 * @property int $clinic_id
 * @property string $name
 * @property string|null $description
 * @property int $position
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'description', 'position'])]
class PatientFormSection extends Model
{
    /** @use HasFactory<PatientFormSectionFactory> */
    use HasFactory, RecordsActivity;

    /**
     * The heading a clinic starts with when it has none.
     */
    public const DEFAULT_NAME = 'Patient details';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Clinic, $this>
     */
    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    /**
     * The live fields under this heading, in the order they are drawn.
     *
     * @return HasMany<PatientFormField, $this>
     */
    public function patientFormFields(): HasMany
    {
        return $this->hasMany(PatientFormField::class)->orderBy('position')->orderBy('id');
    }

    /**
     * The form's headings, top to bottom.
     *
     * @param  Builder<PatientFormSection>  $query
     */
    #[Scope]
    protected function inFormOrder(Builder $query): void
    {
        $query->orderBy('position')->orderBy('id');
    }

    /**
     * The heading a new field lands on when the caller did not name one: the
     * first on the form, or a fresh default if the clinic has none at all.
     */
    public static function firstFor(Clinic $clinic): self
    {
        $section = $clinic->patientFormSections()->inFormOrder()->first();

        if ($section !== null) {
            return $section;
        }

        /** @var self */
        return $clinic->patientFormSections()->create([
            'name' => self::DEFAULT_NAME,
            'position' => 0,
        ]);
    }

    public function activityEntity(): string
    {
        return 'patient_form_section';
    }

    public function activityLabel(): string
    {
        return $this->name;
    }

    /**
     * A section moving is worth its own entry, the way a field's move is:
     * "reordered the form" reads better than "changed position 2 to 0".
     *
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     */
    protected function activityAction(string $event, array $changes): string
    {
        if ($event === 'updated' && array_keys($changes) === ['position']) {
            return 'patient_form_section.moved';
        }

        return "patient_form_section.{$event}";
    }
}
