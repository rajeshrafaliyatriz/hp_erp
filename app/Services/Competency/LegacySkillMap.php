<?php

namespace App\Services\Competency;

use Illuminate\Support\Facades\DB;

/**
 * THE OLD-ID -> NEW-ID MAP of the legacy skill migration (L1, 7 Dec 2026; track L1-A). The table `legacy_skill_map` is the ONE place that records where an old row went, why it was held back and where it came
 * from (O*NET / SSG / ESCO letter and code). This class is its only writer.
 *
 * THE KEY. One row per (organisation, entity, legacy table, legacy id): the unique key `uq_lsm_legacy`. `sub_institute_id` is the organisation of the NEW row; 0 is the shared platform catalogue, which has
 * no organisation. A second run finds the row by that key and never writes another one (put()). Every row carries the `run_id` of the run that wrote it, so a run is taken back exactly by that id.
 *
 * NOTHING LEGACY IS EVER WRITTEN HERE OR ANYWHERE IN THE L1-A COMMANDS: the legacy tables are only read. R8 of the reconciliation proves it with a checksum.
 */
final class LegacySkillMap
{
    public const MAP = 'legacy_skill_map';

    public const REFERENCE = 'role_skill_reference';

    public const MIGRATION = '2027_01_10_092000_create_legacy_skill_map_tables';

    public const MAP_COLUMNS = [
        'id', 'sub_institute_id', 'entity', 'legacy_table', 'legacy_id', 'new_table', 'new_id', 'skip_reason', 'source_framework', 'source_code', 'source_sector', 'source_version',
        'catalogue_id', 'legacy_level', 'run_id', 'created_at', 'updated_at',
    ];

    public const REFERENCE_COLUMNS = [
        'id', 'sub_institute_id', 'jobrole_id', 'skill_item_id', 'required_level', 'competency_id', 'source_framework', 'source_code', 'legacy_row_id', 'run_id', 'created_at', 'updated_at',
    ];

    // what a map row stands for
    public const ENTITY_SKILL_ITEM = 'skill_item';

    public const ENTITY_SKILL_COMPETENCY = 'skill_competency';

    public const ENTITY_ROLE_SKILL = 'role_skill';

    public const ENTITY_RATING = 'rating';

    public const ENTITY_LEVEL_TEXT = 'level_text';

    public const ENTITY_TAXONOMY_LINK = 'taxonomy_link';

    public const ENTITY_CATALOGUE_REF = 'catalogue_ref';

    // why a row was HELD (`skip_reason`); a held row has no new id and is looked at again by the next run
    public const HELD_SKILL_NOT_IN_LIBRARY = 'skill_not_in_library';

    public const HELD_SKILL_AMBIGUOUS = 'skill_ambiguous';

    public const HELD_ROLE_UNRESOLVED = 'role_unresolved';

    public const HELD_ROLE_DELETED = 'role_deleted';

    public const HELD_LEVEL_TEXT = 'level_text';

    public const HELD_LEGACY_DELETED = 'legacy_deleted';

    // informational on a skill_item row (the item is still stamped; only its provenance is unknown)
    public const NO_CODE = 'no_code';

    public const CODE_NOT_IN_CATALOGUE = 'code_not_in_catalogue';

    // L1-B. Why an old matrix row (step M6) is held. A held row has no new id and is looked at again by the next run, except where noted.
    public const HELD_NO_TENANT = 'no_tenant';                 // the old row names no organisation: recorded under organisation 0, never copied into any

    public const HELD_NO_PERSON = 'no_person';                 // an organisation but no person

    public const HELD_NO_LEVEL = 'no_level';                   // a NULL or blank level: unmeasured is not zero

    public const HELD_NOT_A_SKILL = 'not_a_skill';             // the old row rates a knowledge, ability, attitude or behaviour item

    public const HELD_PERSON_MISSING = 'person_missing';       // no such person in that organisation

    public const HELD_SKILL_OTHER_TENANT = 'skill_other_tenant'; // the skill belongs to ANOTHER organisation (20 live rows)

    public const HELD_SKILL_DELETED = 'skill_deleted';

    public const HELD_SKILL_ARCHIVED = 'skill_archived';       // the skill itself is archived (review state Cancelled)

    public const HELD_SUPERSEDED = 'superseded';               // the same person and skill appear again on a newer old row

    public const HELD_WRAPPER_MISSING = 'wrapper_missing';     // step M4 has not made the skill's one-item competency yet

    public const HELD_WRAPPER_ARCHIVED = 'wrapper_archived';   // that competency is archived or deleted: never brought back by a migration

    public const HELD_WRAPPER_SHAPE = 'wrapper_shape';         // a SKILL-<id> competency exists but does not hold that skill's own item: never repaired

    public const HELD_NEWER_RATING = 'newer_rating';           // the person already has a rating on that item, as new as the old row or newer: never overwritten

    public const HELD_OLDER_RATING = 'older_rating';           // an older rating exists: also not overwritten without the owner's word

    public const HELD_ASSESSOR_SET = 'assessor_set';           // the writer refused: a manager's rating stands

    public const HELD_WOULD_LOWER = 'would_lower';             // the writer refused: it would lower a rating

    public const HELD_SAME_RATING = 'same_rating';             // the writer found the same value already there

    // L1-B. Why a group of level text (step M7) is held.
    public const HELD_DESCRIPTOR_CONFLICT = 'descriptor_conflict';

    public const HELD_DESCRIPTOR_TOO_LONG = 'descriptor_too_long';

    public const HELD_NO_DESCRIPTOR = 'no_descriptor';

    public const HELD_LEVEL_OUT_OF_SCALE = 'level_out_of_scale'; // level 6: the scale of the new model has five levels

    public const HELD_LEVEL_EXISTS = 'level_exists';           // somebody already wrote that level of the competency: never overwritten

    // informational on a skill_competency row: the one-item competency existed already and was reused
    public const WRAPPER_REUSED = 'wrapper_reused';

    /** The holds that are not a judgement about the data (a NULL level, a missing person, a deleted row): R6 does not count these rows among the ratings it expects. */
    public const ADMINISTRATIVE_HOLDS = [self::HELD_NO_LEVEL, self::HELD_NO_PERSON, self::HELD_LEGACY_DELETED];

    private const CHUNK = 500;

    /** Both tables, with every column the code writes: a same-named table of another shape counts as absent. */
    public static function available(): bool
    {
        return CompetencyTaxonomy::hasColumns(self::MAP, self::MAP_COLUMNS) && CompetencyTaxonomy::hasColumns(self::REFERENCE, self::REFERENCE_COLUMNS);
    }

    /** The id of one run: "dry-" or "run-", the time and four random characters, at most 32 characters (the column). */
    public static function newRunId(bool $dry): string
    {
        return ($dry ? 'dry-' : 'run-') . now()->format('Ymd-His') . '-' . substr(bin2hex(random_bytes(2)), 0, 4);
    }

    // ------------------------------------------------------------------ reads

    /**
     * The map rows of one organisation, one entity and one legacy table, by legacy id.
     *
     * @return array<int, object>
     */
    public static function existing(int $tenant, string $entity, string $legacyTable): array
    {
        if (! CompetencyTaxonomy::hasColumns(self::MAP, self::MAP_COLUMNS)) {
            return [];
        }

        $out = [];
        DB::table(self::MAP)->where('sub_institute_id', $tenant)->where('entity', $entity)->where('legacy_table', $legacyTable)->orderBy('id')
            ->get(['id', 'legacy_id', 'new_table', 'new_id', 'skip_reason', 'source_framework', 'source_code', 'source_sector', 'catalogue_id', 'legacy_level', 'run_id'])
            ->each(function ($row) use (&$out) {
                $out[(int) $row->legacy_id] = $row;
            });

        return $out;
    }

    /** One map row by its unique key, or null. */
    public static function lookup(int $tenant, string $entity, string $legacyTable, int $legacyId): ?object
    {
        return DB::table(self::MAP)->where('sub_institute_id', $tenant)->where('entity', $entity)->where('legacy_table', $legacyTable)->where('legacy_id', $legacyId)->first();
    }

    /**
     * The references of one organisation by "jobrole_id|skill_item_id".
     *
     * @return array<string, object>
     */
    public static function references(int $tenant): array
    {
        if (! CompetencyTaxonomy::hasColumns(self::REFERENCE, self::REFERENCE_COLUMNS)) {
            return [];
        }

        $out = [];
        DB::table(self::REFERENCE)->where('sub_institute_id', $tenant)->orderBy('id')
            ->get(['id', 'jobrole_id', 'skill_item_id', 'required_level', 'competency_id', 'legacy_row_id', 'run_id'])
            ->each(function ($row) use (&$out) {
                $out[(int) $row->jobrole_id . '|' . (int) $row->skill_item_id] = $row;
            });

        return $out;
    }

    // ------------------------------------------------------------------ writes (the caller holds the transaction)

    /**
     * Write ONE map row unless its key is already there: the row that exists is returned and is NOT changed. This is what keeps a second run from writing a duplicate.
     *
     * @param  array<string, mixed>  $row  sub_institute_id, entity, legacy_table, legacy_id, run_id and any of the other columns
     * @return array{id: int, created: bool}
     */
    public static function put(array $row): array
    {
        $found = self::lookup((int) $row['sub_institute_id'], (string) $row['entity'], (string) $row['legacy_table'], (int) $row['legacy_id']);
        if ($found !== null) {
            return ['id' => (int) $found->id, 'created' => false];
        }

        return ['id' => (int) DB::table(self::MAP)->insertGetId(self::complete($row)), 'created' => true];
    }

    /**
     * Change ONE map row that a run has looked at again (a held row that can now be migrated, or the other way): its outcome columns, the run that did it and its time. The key never changes.
     * The organisation is in the WHERE, so a run for one organisation cannot touch another's row.
     *
     * @param  array<string, mixed>  $values  any of new_table, new_id, skip_reason, source_framework, source_code, source_sector, catalogue_id, legacy_level
     */
    public static function refresh(int $id, int $tenant, array $values, string $runId): void
    {
        $allowed = array_intersect_key($values, array_flip(['new_table', 'new_id', 'skip_reason', 'source_framework', 'source_code', 'source_sector', 'catalogue_id', 'legacy_level']));
        DB::table(self::MAP)->where('id', $id)->where('sub_institute_id', $tenant)->update($allowed + ['run_id' => $runId, 'updated_at' => now()]);
    }

    /**
     * Write many NEW map rows, in chunks of 500. The caller has already left out the keys that exist (the unique key is the safety net: a duplicate stops the transaction, it is never swallowed).
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public static function insertMany(array $rows): int
    {
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            DB::table(self::MAP)->insert(array_map(fn (array $row) => self::complete($row), $chunk));
        }

        return count($rows);
    }

    /**
     * Write many NEW reference rows, in chunks of 500.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public static function insertReferences(array $rows): int
    {
        $now = now();
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            DB::table(self::REFERENCE)->insert(array_map(fn (array $row) => $row + ['competency_id' => null, 'created_at' => $now, 'updated_at' => $now], $chunk));
        }

        return count($rows);
    }

    /** @param array<string, mixed> $row */
    private static function complete(array $row): array
    {
        $now = now();

        return $row + [
            'new_table' => null, 'new_id' => null, 'skip_reason' => null, 'source_framework' => null, 'source_code' => null, 'source_sector' => null, 'source_version' => null,
            'catalogue_id' => null, 'legacy_level' => null, 'created_at' => $now, 'updated_at' => $now,
        ];
    }
}
