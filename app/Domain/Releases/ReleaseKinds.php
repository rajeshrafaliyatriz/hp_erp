<?php

namespace App\Domain\Releases;

/**
 * The six kinds of change a line of a release can be (CONTRACT.md section 4), in the order the screen groups them, with the plain words a person reads for each.
 */
final class ReleaseKinds
{
    public const ALL = ['new', 'improved', 'fixed', 'security', 'deprecated', 'removed'];

    private const LABELS = [
        'new' => 'New feature',
        'improved' => 'Improvement',
        'fixed' => 'Fix',
        'security' => 'Security',
        'deprecated' => 'Deprecated',
        'removed' => 'Removed',
    ];

    public static function isKind(mixed $kind): bool
    {
        return is_string($kind) && in_array($kind, self::ALL, true);
    }

    public static function label(string $kind): string
    {
        return self::LABELS[$kind] ?? ucfirst($kind);
    }

    /** @return array<string, int> every kind, each at zero: a release with no fixes still says `fixed: 0`, so the shape never changes */
    public static function emptyCounts(): array
    {
        return array_fill_keys(self::ALL, 0);
    }
}
