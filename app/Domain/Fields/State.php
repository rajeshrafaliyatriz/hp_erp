<?php

namespace App\Domain\Fields;

/**
 * The life of a definition. Only `active` ones are ever offered on a screen; `hidden` ones can be shown again by the organisation that owns them; `removed` ones are gone
 * from every screen. The answers already saved are kept in all three states.
 */
final class State
{
    public const ACTIVE = 'active';

    public const HIDDEN = 'hidden';

    public const REMOVED = 'removed';

    /** @return list<string> */
    public static function all(): array
    {
        return [self::ACTIVE, self::HIDDEN, self::REMOVED];
    }

    public static function isValid(string $state): bool
    {
        return in_array($state, self::all(), true);
    }
}
