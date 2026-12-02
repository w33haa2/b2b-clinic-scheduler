import type { PatientFormFieldWidth } from '@/types';

/**
 * How a clinic's form is laid out, in one place, so the builder canvas, the
 * staff dialog, the public intake page and the printed form all agree.
 */

/** Human names for the widths offered in the builder. */
export const patientFormFieldWidthLabels: Record<
    PatientFormFieldWidth,
    string
> = {
    full: 'Full width',
    half: 'Half',
    third: 'Third',
};

/**
 * The share of a twelve-column row a width spans. Mirrors
 * `PatientFormFieldWidth::columns()` on the server, which the PDF prints
 * against.
 */
const columns: Record<PatientFormFieldWidth, number> = {
    full: 12,
    half: 6,
    third: 4,
};

/**
 * Tailwind's grid classes are written out in full rather than built from a
 * string, because the compiler only keeps the class names it can see.
 */
const spanClasses: Record<PatientFormFieldWidth, string> = {
    full: 'sm:col-span-12',
    half: 'sm:col-span-6',
    third: 'sm:col-span-4',
};

/**
 * The column span a field takes on a twelve-column row. Below `sm` every
 * field is full width: side-by-side inputs do not fit a phone.
 */
export function widthClass(width: PatientFormFieldWidth): string {
    return `col-span-12 ${spanClasses[width] ?? spanClasses.full}`;
}

export function widthColumns(width: PatientFormFieldWidth): number {
    return columns[width] ?? columns.full;
}

/** Widths a field of this type can take; the roomy ones are always full. */
export function widthsFor(type: string): PatientFormFieldWidth[] {
    return type === 'TEXTAREA' || type === 'MULTISELECT' || type === 'RADIO'
        ? ['full']
        : ['full', 'half', 'third'];
}
