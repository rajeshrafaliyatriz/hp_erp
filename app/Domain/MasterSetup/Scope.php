<?php

namespace App\Domain\MasterSetup;

/**
 * The five levels a policy can be given to. The narrowest level that has a policy in force wins (employee, then department, then grade, then category, then the whole organisation);
 * a level with nothing in force, or whose latest version is "inherit", falls back to the next wider one. No level at all means the organisation is on the old, unconfigured path.
 *
 * A grade (the owner's answer of 24 Dec 2026) is a step of the organisation's own list "Designations and grades" and is given to people by its code. Only the areas that name it in their
 * `scopes()` accept it (today: Probation and notice); every other area keeps the levels it had.
 *
 * The organisation level has an EMPTY scope id (not NULL), so the unique index of the policy version table really is unique for it.
 */
final class Scope
{
    public const ORGANISATION = 'organisation';

    public const CATEGORY = 'category';

    public const GRADE = 'grade';

    public const DEPARTMENT = 'department';

    public const EMPLOYEE = 'employee';

    /** Narrowest first: the order the resolver asks. */
    public const NARROW_TO_WIDE = [self::EMPLOYEE, self::DEPARTMENT, self::GRADE, self::CATEGORY, self::ORGANISATION];

    public static function isValid(string $type): bool
    {
        return in_array($type, self::NARROW_TO_WIDE, true);
    }

    /**
     * The scope id as it is stored, or null when it is not acceptable for that level: a department and an employee are numeric ids, a category is the stored value of the
     * "Employee category" answer (letters, digits, dash, underscore, space), a grade is the code of a step of the grade list (letters, digits, dash, underscore; at most 64 characters),
     * the organisation has none.
     */
    public static function normaliseId(string $type, mixed $id): ?string
    {
        $text = trim((string) ($id ?? ''));

        return match ($type) {
            // The whole organisation has no id of its own: a client may send nothing, null or 0 for it, and all three mean the same thing. Stored as ''.
            self::ORGANISATION => ($text === '' || $text === '0') ? '' : null,
            self::DEPARTMENT, self::EMPLOYEE => ctype_digit($text) && (int) $text > 0 ? (string) (int) $text : null,
            self::CATEGORY => $text !== '' && strlen($text) <= 64 && preg_match('/^[\p{L}\p{N}_\- ]+$/u', $text) === 1 ? $text : null,
            self::GRADE => $text !== '' && mb_strlen($text) <= 64 && preg_match('/^[\p{L}\p{N}_\-]+$/u', $text) === 1 ? $text : null,
            default => null,
        };
    }
}
