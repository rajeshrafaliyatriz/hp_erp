<?php

namespace App\Domain\Audit\Legacy;

/**
 * ONE NUMBER SPACE FOR THE CENTRAL LIST.
 *
 * An entry of the audit API has one `id`. Events keep theirs (`g2g_event.id`). An entry that comes from the old trails (`g2g_audit_legacy`) has
 * `config('audit_legacy.id_offset') + g2g_audit_legacy.id`, a number no event reaches, so `GET /audit/events/{id}` can tell the two apart from the number alone and the
 * keyset order "newest first, then the larger id" is one well-defined order over both sources.
 */
final class LegacyIds
{
    public static function offset(): int
    {
        return (int) config('audit_legacy.id_offset', 1_000_000_000_000);
    }

    /** Does this entry id name an old-trail row? */
    public static function isLegacy(int $entryId): bool
    {
        return $entryId > self::offset();
    }

    public static function toEntryId(int $legacyId): int
    {
        return self::offset() + $legacyId;
    }

    /** The row id inside `g2g_audit_legacy` (zero or negative when the entry id is an event's: no legacy row has it). */
    public static function toLegacyId(int $entryId): int
    {
        return $entryId - self::offset();
    }
}
