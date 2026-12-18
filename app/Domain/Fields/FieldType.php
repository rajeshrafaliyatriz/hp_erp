<?php

namespace App\Domain\Fields;

/**
 * What kind of answer a field takes. These strings are stored in `tblcustom_fields.field_type`.
 *
 * `yesno` is stored as "yes" / "no". `dropdown` picks one of the choices; `pickmany` picks several and is stored as `|a|b|`. `checkbox` (a single choice value, checked like a
 * `dropdown`) and `file` (kept as free text) are legacy: they are read and saved for the rows that already have them and are never offered for a new field.
 */
final class FieldType
{
    public const TEXT = 'text';

    public const TEXTAREA = 'textarea';

    public const NUMBER = 'number';

    public const DATE = 'date';

    public const YESNO = 'yesno';

    public const DROPDOWN = 'dropdown';

    public const PICKMANY = 'pickmany';

    public const PHONE = 'phone';

    public const EMAIL = 'email';

    public const CHECKBOX = 'checkbox';

    public const FILE = 'file';

    /** Every type the validator understands, legacy ones included. @return list<string> */
    public static function all(): array
    {
        return [
            self::TEXT, self::TEXTAREA, self::NUMBER, self::DATE, self::YESNO, self::DROPDOWN,
            self::PICKMANY, self::PHONE, self::EMAIL, self::CHECKBOX, self::FILE,
        ];
    }

    /** The types the editor may offer when somebody makes a NEW field. @return list<string> */
    public static function offeredForNew(): array
    {
        return array_values(array_diff(self::all(), [self::CHECKBOX, self::FILE]));
    }

    public static function isValid(string $type): bool
    {
        return in_array($type, self::all(), true);
    }

    /** True for the types whose answer must be one of the field's declared choices. */
    public static function hasChoices(string $type): bool
    {
        return in_array($type, [self::DROPDOWN, self::PICKMANY, self::CHECKBOX], true);
    }
}
