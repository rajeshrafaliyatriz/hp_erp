<?php

namespace App\Domain\Fields;

/**
 * Where a custom field is being shown. The resolver, the guard and the screens all name a surface with one of these strings, so a typo is a visible error instead of a field
 * that quietly vanishes. (Not in the brief's file list: added so the six strings live in one place; the resolver still takes plain strings.)
 *
 * Only `create` and `edit` let a person type an answer.
 */
final class Surface
{
    public const CREATE = 'create';

    public const EDIT = 'edit';

    public const DETAIL = 'detail';

    public const LIST = 'list';

    public const FILTER = 'filter';

    public const EXPORT = 'export';

    /** @return list<string> */
    public static function all(): array
    {
        return [self::CREATE, self::EDIT, self::DETAIL, self::LIST, self::FILTER, self::EXPORT];
    }

    public static function isValid(string $surface): bool
    {
        return in_array($surface, self::all(), true);
    }

    /** True for the two surfaces where an answer can be typed. */
    public static function isEditable(string $surface): bool
    {
        return $surface === self::CREATE || $surface === self::EDIT;
    }
}
