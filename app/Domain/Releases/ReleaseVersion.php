<?php

namespace App\Domain\Releases;

use InvalidArgumentException;

/**
 * A product version as this feature knows it (CONTRACT.md section 2): `MAJOR.MINOR.PATCH`, digits only, no leading zeros, each part at most six digits. No pre-release or build
 * suffix, no spaces, no trailing newline (the pattern is anchored with \A ... \z, because `$` would accept "1.0.0\n").
 *
 * The order is numeric by part, so 1.10.0 is above 1.9.0 (the order `version_compare` gives, and the one a string sort gets wrong). The database keeps the three parts in their own
 * columns for sorting and the text for display.
 */
final class ReleaseVersion
{
    public const PATTERN = '/\A(0|[1-9][0-9]{0,5})\.(0|[1-9][0-9]{0,5})\.(0|[1-9][0-9]{0,5})\z/';

    /** @return array{major: int, minor: int, patch: int}|null null when the text is not a version of this feature */
    public static function parse(string $version): ?array
    {
        if (preg_match(self::PATTERN, $version, $match) !== 1) {
            return null;
        }

        return ['major' => (int) $match[1], 'minor' => (int) $match[2], 'patch' => (int) $match[3]];
    }

    /** True for a version this feature accepts. */
    public static function isValid(mixed $version): bool
    {
        return is_string($version) && self::parse($version) !== null;
    }

    /**
     * -1, 0 or 1: the sign `version_compare($a, $b)` gives for two valid versions. A text that is not a valid version has no place in the order, so it is refused loudly rather
     * than sorted somewhere by accident.
     *
     * @throws InvalidArgumentException
     */
    public static function compare(string $a, string $b): int
    {
        $left = self::parse($a);
        $right = self::parse($b);

        if ($left === null || $right === null) {
            throw new InvalidArgumentException('Not a version: ' . ($left === null ? $a : $b));
        }

        return [$left['major'], $left['minor'], $left['patch']] <=> [$right['major'], $right['minor'], $right['patch']];
    }

    public static function format(int $major, int $minor, int $patch): string
    {
        return $major . '.' . $minor . '.' . $patch;
    }
}
