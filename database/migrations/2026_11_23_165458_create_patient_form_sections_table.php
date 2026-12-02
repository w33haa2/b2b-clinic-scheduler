<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Turns the heading a field was tagged with into a row of its own.
     *
     * A section used to be a string repeated on every field that sat under
     * it, so it only existed while something referenced it: an empty section
     * was unrepresentable, renaming one meant retyping it on each field, and
     * the order sections appeared in was a side effect of field positions.
     *
     * As a row a section can be made first and filled afterwards, renamed in
     * one place, and dragged as a unit. Field `position` therefore becomes
     * the order *within* a section, and the sections order themselves.
     */
    public function up(): void
    {
        Schema::create('patient_form_sections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clinic_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            // Printed under the heading, on every surface the form renders on.
            $table->string('description', 500)->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['clinic_id', 'name']);
            $table->index(['clinic_id', 'position']);
        });

        Schema::table('patient_form_fields', function (Blueprint $table) {
            // Nullable only long enough to backfill; a field always sits
            // under a heading, and the constraint below says so.
            $table->foreignId('patient_form_section_id')->nullable()->after('is_required');
            // How much of a row the field takes: full, half or third. A long
            // form is mostly short answers, and stacking them all full width
            // makes it taller than it needs to be.
            $table->string('width', 10)->default('full')->after('patient_form_section_id');
        });

        $this->backfill();

        Schema::table('patient_form_fields', function (Blueprint $table) {
            $table->dropColumn('section');
            $table->unsignedBigInteger('patient_form_section_id')->nullable(false)->change();
            // Restricting rather than cascading is the rule the app already
            // enforces: removing a heading moves its questions out first, so
            // no answer is ever lost to a layout change.
            $table->foreign('patient_form_section_id')->references('id')->on('patient_form_sections')->restrictOnDelete();
        });
    }

    /**
     * Give every heading a row, in the order it was being drawn in, and point
     * its fields at it. Soft-deleted fields come too, so restoring one still
     * lands it somewhere.
     */
    private function backfill(): void
    {
        $headings = DB::table('patient_form_fields')
            ->select('clinic_id', 'section')
            ->selectRaw('MIN(position) as first_position')
            ->groupBy('clinic_id', 'section')
            ->orderBy('clinic_id')
            ->orderBy('first_position')
            ->orderBy('section')
            ->get()
            ->groupBy('clinic_id');

        foreach ($headings as $clinicId => $rows) {
            foreach ($rows->values() as $position => $row) {
                $sectionId = DB::table('patient_form_sections')->insertGetId([
                    'clinic_id' => $clinicId,
                    'name' => $row->section,
                    'position' => $position,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                DB::table('patient_form_fields')
                    ->where('clinic_id', $clinicId)
                    ->where('section', $row->section)
                    ->update(['patient_form_section_id' => $sectionId]);

                $this->renumber($sectionId);
            }
        }
    }

    /**
     * Positions were global across the form; inside a section they start again
     * at zero, keeping the order the fields were already in.
     */
    private function renumber(int $sectionId): void
    {
        $ids = DB::table('patient_form_fields')
            ->where('patient_form_section_id', $sectionId)
            ->orderBy('position')
            ->orderBy('id')
            ->pluck('id');

        foreach ($ids as $position => $id) {
            DB::table('patient_form_fields')->where('id', $id)->update(['position' => $position]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('patient_form_fields', function (Blueprint $table) {
            $table->string('section')->default('Patient details')->after('is_required');
        });

        DB::table('patient_form_fields')
            ->join('patient_form_sections', 'patient_form_sections.id', '=', 'patient_form_fields.patient_form_section_id')
            ->update(['patient_form_fields.section' => DB::raw('patient_form_sections.name')]);

        Schema::table('patient_form_fields', function (Blueprint $table) {
            $table->dropForeign(['patient_form_section_id']);
            $table->dropColumn(['patient_form_section_id', 'width']);
        });

        Schema::dropIfExists('patient_form_sections');
    }
};
