<?php

namespace App\Services\Fields;

use Illuminate\Support\Facades\DB;

/**
 * Proves that a record exists, is a real record, and which organisation it belongs to (rule R3). The only table and column names that reach a query are the registry's.
 *
 * "A real record" means what the screen that lists it means: not soft-deleted, and not one of the logins a parent organisation's administrator is given inside a branch (the
 * delegate marker in `tbluser`). A record that fails either test is answered as "no such record", exactly like another organisation's record: the caller learns nothing.
 */
final class RecordLocator
{
    /** The organisation that owns the record, or null when there is no such record. */
    public function orgOf(Entity $entity, int $recordId): ?int
    {
        if ($recordId <= 0) {
            return null;
        }

        $org = $this->query($entity)->where($entity->idColumn, $recordId)->value($entity->orgColumn);

        return $org === null || (int) $org <= 0 ? null : (int) $org;
    }

    /** The first live record owned by this organisation, for a singleton upsert host route. */
    public function firstIdInOrg(Entity $entity, int $orgId): ?int
    {
        if ($orgId <= 0) {
            return null;
        }

        $id = $this->query($entity)
            ->where($entity->orgColumn, $orgId)
            ->orderBy($entity->idColumn)
            ->value($entity->idColumn);

        return $id === null ? null : (int) $id;
    }

    /**
     * Of these ids, the ones that are real records of THIS organisation (in the order given, without duplicates).
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public function idsInOrg(Entity $entity, int $orgId, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));

        if ($ids === [] || $orgId <= 0) {
            return [];
        }

        $found = $this->query($entity)->whereIn($entity->idColumn, $ids)->where($entity->orgColumn, $orgId)->pluck($entity->idColumn)->map(static fn ($id): int => (int) $id)->all();

        return array_values(array_intersect($ids, $found));
    }

    /** True when this record already has an answer saved for any custom field: a record that does is not "just made", whatever a request says. */
    public function hasAnswers(Entity $entity, int $recordId, int $orgId): bool
    {
        if (! FieldSchema::hasTable(FieldRepository::VALUES)) {
            return false;
        }

        return DB::table(FieldRepository::VALUES)->where('record_table', $entity->table)->where('record_id', $recordId)->where('sub_institute_id', $orgId)->exists();
    }

    /** @return \Illuminate\Database\Query\Builder */
    private function query(Entity $entity)
    {
        $query = DB::table($entity->table);

        if ($entity->deletedColumn !== null && FieldSchema::hasColumn($entity->table, $entity->deletedColumn)) {
            $query->whereNull($entity->deletedColumn);
        }

        // A column that exists on some hosts and not yet on others (live is migrated by hand): filtering on it when absent would be a 500, so it is only applied when there.
        if ($entity->excludeWhenSet !== null && FieldSchema::hasColumn($entity->table, $entity->excludeWhenSet)) {
            $query->whereNull($entity->excludeWhenSet);
        }

        return $query;
    }
}
