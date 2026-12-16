<?php

namespace App\Domain\Fields;

/**
 * Who owns a definition and how far it reaches (rule R1).
 *
 * `org`: owner is the organisation that made it, nobody else sees it. `group`: owner is a parent organisation, and its branches see it too. `platform`: owner is NULL (the
 * table's foreign key to `school_setup` forbids 0); an organisation sees it only after switching it on.
 */
final class Scope
{
    public const ORG = 'org';

    public const GROUP = 'group';

    public const PLATFORM = 'platform';

    /** @return list<string> */
    public static function all(): array
    {
        return [self::ORG, self::GROUP, self::PLATFORM];
    }

    public static function isValid(string $scope): bool
    {
        return in_array($scope, self::all(), true);
    }
}
