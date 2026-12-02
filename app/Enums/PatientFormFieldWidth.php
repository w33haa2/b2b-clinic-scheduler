<?php

namespace App\Enums;

/**
 * How much of a row a field takes on the rendered form.
 *
 * A patient form is mostly short answers — a first name, an age, a phone —
 * and stacking every one of them full width makes the form far taller than
 * it needs to be. Narrower fields sit side by side instead.
 */
enum PatientFormFieldWidth: string
{
    case Full = 'full';
    case Half = 'half';
    case Third = 'third';

    /**
     * The share of a twelve-column row this width spans, which is what both
     * the builder canvas and the printed form lay out against.
     */
    public function columns(): int
    {
        return match ($this) {
            self::Full => 12,
            self::Half => 6,
            self::Third => 4,
        };
    }

    /**
     * Widths a field of this type can sensibly take. A long answer or a list
     * of choices needs the room, so it is always full width.
     *
     * @return list<self>
     */
    public static function availableFor(PatientFormFieldType $type): array
    {
        return match ($type) {
            PatientFormFieldType::Textarea,
            PatientFormFieldType::Multiselect,
            PatientFormFieldType::Radio => [self::Full],
            default => self::cases(),
        };
    }
}
