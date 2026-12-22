<?php

namespace App\Services\Fields;

use App\Domain\Fields\FieldDefinition;
use App\Domain\Fields\Scope;
use App\Domain\Fields\State;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reads the custom-field tables and hands the domain what it asks for: `FieldDefinition` objects. Nothing here decides who may see what (that is `FieldResolver`, rules R1 to R5); this
 * only loads, and loading too MANY candidates is harmless where loading too few would hide a field.
 *
 * Every read tolerates a new column or table being absent (code can reach a host before its migration): an absent `scope` reads as 'org', an absent meta table as "no extra rules", an
 * absent org-state table as "nothing switched on".
 *
 * A definition has three states, stored in two old columns: ACTIVE = `status 1`, HIDDEN = `status 0` and not deleted, REMOVED = `is_deleted 'Y'` (what the older screens did when they
 * "deleted" a field). Removed rows are never loaded: the old data stays in the table, it just has no screen.
 */
final class FieldRepository
{
    public const FIELDS = 'tblcustom_fields';

    public const OPTIONS = 'tblfields_data';

    public const META = 'g2g_field_meta';

    public const STATE = 'g2g_field_org_state';

    public const VALUES = 'g2g_custom_field_values';

    public function __construct(private readonly EntityRegistry $registry)
    {
    }

    /**
     * Every definition of this kind of record that organisation `$orgId` could see or manage: its own, its parent's group fields, the platform's, and the legacy "common to all".
     *
     * @return list<FieldDefinition>
     */
    public function candidates(Entity $entity, ?int $orgId, ?int $parentId): array
    {
        if ($orgId === null || ! FieldSchema::hasTable(self::FIELDS)) {
            return [];
        }

        $rows = $this->query($entity)
            ->where(function ($where) use ($orgId, $parentId): void {
                $where->where('f.sub_institute_id', $orgId)->orWhere('f.common_to_all', 1);

                if (FieldSchema::definitionColumns()) {
                    $where->orWhere('f.scope', Scope::PLATFORM);

                    if ($parentId !== null) {
                        $where->orWhere(fn ($group) => $group->where('f.sub_institute_id', $parentId)->where('f.scope', Scope::GROUP));
                    }
                }
            })
            ->orderBy('f.sort_order')
            ->orderBy('f.id')
            ->get();

        return $this->hydrate($rows, $entity);
    }

    /** The definition with this id (any organisation's: the caller decides whether the actor may know it exists), with its kind of record; null when it does not exist, is removed, or is on a table the registry does not know. */
    public function find(int $id): ?array
    {
        if ($id <= 0 || ! FieldSchema::hasTable(self::FIELDS)) {
            return null;
        }

        $row = $this->query(null)->where('f.id', $id)->first();

        if ($row === null) {
            return null;
        }

        $entity = $this->registry->findByTable((string) $row->table_name);

        if ($entity === null) {
            return null;
        }

        return ['entity' => $entity, 'definition' => $this->hydrate(collect([$row]), $entity)[0]];
    }

    /** Which offered (platform) fields this organisation has switched on or off. @return array<int, bool> field id => on */
    public function orgStates(?int $orgId): array
    {
        if ($orgId === null || ! FieldSchema::orgState()) {
            return [];
        }

        return DB::table(self::STATE)->where('sub_institute_id', $orgId)->pluck('enabled', 'field_id')->map(static fn ($on): bool => (int) $on === 1)->all();
    }

    /** How many saved, non-empty answers each field holds in THIS organisation. @param list<int> $fieldIds @return array<int, int> */
    public function answerCounts(int $orgId, array $fieldIds): array
    {
        if ($fieldIds === [] || ! FieldSchema::hasTable(self::VALUES)) {
            return [];
        }

        return DB::table(self::VALUES)
            ->where('sub_institute_id', $orgId)
            ->whereIn('field_id', $fieldIds)
            ->whereNotNull('value')
            ->where('value', '<>', '')
            ->selectRaw('field_id, COUNT(*) AS n')
            ->groupBy('field_id')
            ->pluck('n', 'field_id')
            ->map(static fn ($n): int => (int) $n)
            ->all();
    }

    /** @return Builder */
    private function query(?Entity $entity)
    {
        $select = ['f.*'];
        $query = DB::table(self::FIELDS . ' as f')->where('f.is_deleted', 'N');

        if ($entity !== null) {
            $query->where('f.table_name', $entity->table);
        }

        if (FieldSchema::meta()) {
            $query->leftJoin(self::META . ' as m', 'm.field_id', '=', 'f.id');
            array_push($select, 'm.view_roles as m_view_roles', 'm.edit_roles as m_edit_roles', 'm.sensitive as m_sensitive', 'm.section_key as m_section_key', 'm.origin_sub_institute_id as m_origin');

            if (FieldSchema::metaPreset()) {
                $select[] = 'm.preset as m_preset';
            }
        }

        return $query->select($select);
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return list<FieldDefinition>
     */
    private function hydrate(Collection $rows, ?Entity $entity): array
    {
        if ($rows->isEmpty()) {
            return [];
        }

        $options = $this->optionsFor($rows->pluck('id')->map(static fn ($id): int => (int) $id)->all());
        $hasScope = FieldSchema::definitionColumns();
        $out = [];

        foreach ($rows as $row) {
            $rowEntity = $entity ?? $this->registry->findByTable((string) $row->table_name);
            $scope = $hasScope && Scope::isValid((string) ($row->scope ?? '')) ? (string) $row->scope : Scope::ORG;
            $owner = $row->sub_institute_id !== null && (int) $row->sub_institute_id > 0 ? (int) $row->sub_institute_id : null;
            $origin = isset($row->m_origin) && (int) $row->m_origin > 0 ? (int) $row->m_origin : null;
            $help = $hasScope ? trim((string) ($row->help_text ?? '')) : '';
            $help = $help !== '' ? $help : trim((string) ($row->field_message ?? ''));
            $section = isset($row->m_section_key) && $row->m_section_key !== '' ? (string) $row->m_section_key : null;

            $out[] = new FieldDefinition(
                id: (int) $row->id,
                entity: $rowEntity?->key ?? (string) $row->table_name,
                key: (string) $row->field_name,
                label: (string) $row->field_label,
                type: (string) $row->field_type,
                scope: $scope,
                ownerOrgId: $owner,
                state: (int) $row->status === 1 ? State::ACTIVE : State::HIDDEN,
                required: (int) $row->required === 1,
                sortOrder: (int) ($row->sort_order ?? 0),
                helpText: $help !== '' ? $help : null,
                options: $options[(int) $row->id] ?? [],
                numberMin: self::text($row->min_value ?? null),
                numberMax: self::text($row->max_value ?? null),
                preset: self::text($row->m_preset ?? null),
                pattern: self::text($row->validation_pattern ?? null),
                viewRoles: self::roles($row->m_view_roles ?? null),
                editRoles: self::roles($row->m_edit_roles ?? null),
                sensitive: isset($row->m_sensitive) && (int) $row->m_sensitive === 1,
                section: $rowEntity !== null ? $rowEntity->section($section) : $section,
                legacyCommonToAll: (int) ($row->common_to_all ?? 0) === 1,
                originOrgId: $origin,
            );
        }

        return $out;
    }

    /**
     * The choices of a set of fields, in the order they were entered (the table has no order column: the id is the order).
     *
     * @param  list<int>  $fieldIds
     * @return array<int, list<array{value: string, label: string, active: bool}>>
     */
    private function optionsFor(array $fieldIds): array
    {
        if ($fieldIds === [] || ! FieldSchema::hasTable(self::OPTIONS)) {
            return [];
        }

        $hasFlag = FieldSchema::optionActive();
        $out = [];

        foreach (DB::table(self::OPTIONS)->whereIn('field_id', $fieldIds)->orderBy('id')->get() as $row) {
            $out[(int) $row->field_id][] = [
                'value' => (string) $row->display_value,
                'label' => (string) $row->display_text,
                'active' => ! $hasFlag || (int) ($row->is_active ?? 1) === 1,
            ];
        }

        return $out;
    }

    private static function text(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : $text;
    }

    /** @return list<string> */
    public static function roles(mixed $csv): array
    {
        if ($csv === null || trim((string) $csv) === '') {
            return [];
        }

        $roles = array_map(static fn (string $r): string => strtolower(trim($r)), explode(',', (string) $csv));

        return array_values(array_unique(array_filter($roles, static fn (string $r): bool => $r !== '')));
    }
}
