<?php

namespace App\Services\Competency;

use Illuminate\Support\Facades\DB;

/**
 * "WHAT SKILLS DOES THIS ROLE NEED, AT WHICH LEVEL?" - the one place the AI assistant's reports and the person list ask it (L1-C, 7 Dec 2026).
 *
 * THE OLD WAY. The old role-skill table `s_user_skill_jobrole` (87,804 rows) named the skill and the role by TEXT; its `skill_id` is NULL on every row, so nothing could be joined by key.
 * THE NEW WAY. L1-A migrated every row it could resolve into `role_skill_reference` (organisation + role id + skill item id + level 1-5, a NON-ENFORCING reference). A reference HR has promoted
 * (`competency_id` set) is a real requirement in `jobrole_competency_map`, and that level - the one HR may have changed - is the one shown.
 *
 * Every answer is "null" or "empty" when the reference table is missing, and `skillsOf...` answer null when the role has no reference rows: the caller then runs its old query as a LABELLED
 * fallback. Nothing here writes, and nothing of another organisation is read (the organisation is on every join).
 */
final class RoleSkillRequirementSource
{
    public const TABLE = 'role_skill_reference';

    private const COLUMNS = ['id', 'sub_institute_id', 'jobrole_id', 'skill_item_id', 'required_level', 'competency_id'];

    public static function available(): bool
    {
        return CompetencyTaxonomy::hasColumns(self::TABLE, self::COLUMNS);
    }

    /**
     * Role id => [skill id => required level], for the roles of ONE organisation.
     *
     * @param  list<int|string>  $roleIds
     * @return array<int, array<int, int>>
     */
    public static function byRoleIds(int|string|null $tenant, array $roleIds): array
    {
        $roleIds = array_values(array_unique(array_filter(array_map('intval', $roleIds))));
        if ($roleIds === [] || $tenant === null || !self::available()) {
            return [];
        }

        $out = [];
        foreach (array_chunk($roleIds, 500) as $chunk) {
            foreach (self::base($tenant)->whereIn('r.jobrole_id', $chunk)->orderBy('r.jobrole_id')->orderBy('r.skill_item_id')->get(['r.jobrole_id', 'r.skill_item_id', 'r.required_level', 'r.competency_id', 'm.required_proficiency']) as $row) {
                $out[(int) $row->jobrole_id][(int) $row->skill_item_id] = self::levelOf($row);
            }
        }

        return $out;
    }

    /**
     * The skills of a role found by its NAME, with the level and the library's own words. null when the role has no reference rows (or there is no table).
     *
     * @return list<array{skill_id: int, skill: string, proficiency_level: int, category: ?string, sub_category: ?string, description: ?string}>|null
     */
    public static function skillsOfRoleName(int|string|null $tenant, string $roleName): ?array
    {
        if ($tenant === null || trim($roleName) === '' || !self::available()) {
            return null;
        }

        $rows = self::base($tenant)
            ->join('s_user_jobrole as j', function ($join) {
                $join->on('j.id', '=', 'r.jobrole_id')->on('j.sub_institute_id', '=', 'r.sub_institute_id');
            })
            ->join('s_users_skills as s', function ($join) {
                $join->on('s.id', '=', 'r.skill_item_id')->on('s.sub_institute_id', '=', 'r.sub_institute_id');
            })
            ->where('j.jobrole', $roleName)
            ->whereNull('j.deleted_at')
            ->whereNull('s.deleted_at')
            ->orderBy('s.title')->orderBy('s.id')
            ->get(['s.id as skill_id', 's.title as skill', 's.category', 's.sub_category', 's.description', 'r.required_level', 'r.competency_id', 'm.required_proficiency']);

        $skills = [];
        foreach ($rows as $row) {
            $level = self::levelOf($row);
            $id = (int) $row->skill_id;
            // two roles of the same name may both name a skill: one entry, the higher level
            if (isset($skills[$id]) && $skills[$id]['proficiency_level'] >= $level) {
                continue;
            }
            $skills[$id] = [
                'skill_id' => $id, 'skill' => (string) $row->skill, 'proficiency_level' => $level,
                'category' => $row->category, 'sub_category' => $row->sub_category, 'description' => $row->description,
            ];
        }

        return $skills === [] ? null : array_values($skills);
    }

    /**
     * The skills of a role found by its id: id and title, in the shape the person list answers with. null when the role has no reference rows (or there is no table).
     *
     * @return list<array{id: int, skill_name: string}>|null
     */
    public static function skillsOfRoleId(int|string|null $tenant, int|string $roleId): ?array
    {
        if ($tenant === null || (int) $roleId <= 0 || !self::available()) {
            return null;
        }

        $rows = self::base($tenant)
            ->join('s_users_skills as s', function ($join) {
                $join->on('s.id', '=', 'r.skill_item_id')->on('s.sub_institute_id', '=', 'r.sub_institute_id');
            })
            ->where('r.jobrole_id', (int) $roleId)
            ->whereNull('s.deleted_at')
            ->orderBy('s.id')
            ->distinct()
            ->get(['s.id', 's.title']);

        if ($rows->isEmpty()) {
            return null;
        }

        return $rows->map(fn ($row) => ['id' => (int) $row->id, 'skill_name' => (string) $row->title])->all();
    }

    /**
     * The rows of the Directory "Jobrole Skill" tab for ONE role: the reference rows with the skill's library words, the role's own descriptor (kept on the old row) and the framework
     * letter and code. `jobrole_skill_id` is the key of the OLD row when there is one (a tick the tab saved against it still lines up), else the reference's own id.
     *
     * @return list<array<string, mixed>>
     */
    public static function tabRows(int|string|null $tenant, int $roleId): array
    {
        if ($tenant === null || $roleId <= 0 || !self::available()) {
            return [];
        }

        $rows = self::base($tenant)
            ->join('s_users_skills as s', function ($join) {
                $join->on('s.id', '=', 'r.skill_item_id')->on('s.sub_institute_id', '=', 'r.sub_institute_id');
            })
            ->leftJoin('s_user_jobrole as j', function ($join) {
                $join->on('j.id', '=', 'r.jobrole_id')->on('j.sub_institute_id', '=', 'r.sub_institute_id');
            })
            ->leftJoin('s_user_skill_jobrole as l', function ($join) {
                $join->on('l.id', '=', 'r.legacy_row_id')->on('l.sub_institute_id', '=', 'r.sub_institute_id');
            })
            ->where('r.jobrole_id', $roleId)
            ->whereNull('s.deleted_at')
            ->orderBy('s.title')->orderBy('r.id')
            ->get([
                'r.id as reference_id', 'r.legacy_row_id', 'r.required_level', 'r.competency_id', 'm.required_proficiency', 'r.source_framework', 'r.source_code',
                's.id as skill_id', 's.title', 's.category', 's.sub_category', 's.description',
                'j.jobrole as jobrole', 'l.proficiency_description as role_description', 'l.type as legacy_type', 'l.skill_code as legacy_code',
            ]);

        return $rows->map(fn ($row) => [
            'reference_id' => (int) $row->reference_id,
            'jobrole_skill_id' => (int) ($row->legacy_row_id ?: $row->reference_id),
            'jobrole' => $row->jobrole,
            'skill' => (string) $row->title,
            'skill_id' => (int) $row->skill_id,
            'title' => (string) $row->title,
            'category' => $row->category,
            'sub_category' => $row->sub_category,
            'description' => $row->description,
            'role_description' => $row->role_description,
            'proficiency_level' => (string) self::levelOf($row),
            'skill_type' => $row->source_framework ?: $row->legacy_type,
            'skill_code' => $row->source_code ?: $row->legacy_code,
            'source' => 'reference',
        ])->all();
    }

    /**
     * The roles that need ONE skill, for the skill drawer's "mapped roles": every reference row of the skill with the role's own words, and the old row's sector, track and level text
     * (kept on the old row). `id` is the key of the OLD row when there is one, else the reference's own id. Sorted by role name.
     *
     * @return list<array<string, mixed>>
     */
    public static function rolesOfSkill(int|string|null $tenant, int $skillId): array
    {
        if ($tenant === null || $skillId <= 0 || !self::available()) {
            return [];
        }

        return self::base($tenant)
            ->join('s_user_jobrole as j', function ($join) {
                $join->on('j.id', '=', 'r.jobrole_id')->on('j.sub_institute_id', '=', 'r.sub_institute_id');
            })
            ->join('s_users_skills as s', function ($join) {
                $join->on('s.id', '=', 'r.skill_item_id')->on('s.sub_institute_id', '=', 'r.sub_institute_id');
            })
            ->leftJoin('s_user_skill_jobrole as l', function ($join) {
                $join->on('l.id', '=', 'r.legacy_row_id')->on('l.sub_institute_id', '=', 'r.sub_institute_id');
            })
            ->where('r.skill_item_id', $skillId)
            ->whereNull('j.deleted_at')
            ->orderBy('j.jobrole')->orderBy('r.id')
            ->get([
                'r.id as reference_id', 'r.legacy_row_id', 'r.jobrole_id', 'r.required_level', 'r.competency_id', 'm.required_proficiency', 'r.source_framework', 'r.source_code',
                'j.jobrole', 'j.description as role_description', 'j.jobrole_category',
                's.id as skill_id', 's.title', 's.category', 's.sub_category',
                'l.sector', 'l.track', 'l.proficiency_description',
            ])
            ->map(fn ($row) => [
                'reference_id' => (int) $row->reference_id,
                'id' => (int) ($row->legacy_row_id ?: $row->reference_id),
                'sector' => $row->sector,
                'track' => $row->track,
                'jobrole' => (string) $row->jobrole,
                'jobrole_id' => (int) $row->jobrole_id,
                'skill' => (string) $row->title,
                'skill_id' => (int) $row->skill_id,
                'skillTitle' => (string) $row->title,
                'category' => $row->category,
                'sub_category' => $row->sub_category,
                'jobrole_category' => $row->jobrole_category,
                'description' => $row->role_description,
                'type' => $row->source_framework,
                'skill_code' => $row->source_code,
                'proficiency_level' => (string) self::levelOf($row),
                'proficiency_description' => $row->proficiency_description,
                'source' => 'reference',
            ])->all();
    }

    /**
     * The OLD role-skill rows that the given reference rows stand for (the row each was made from and the duplicates collapsed into it), whatever role they name, so the drawer's old-table
     * answer can leave them out. Same idea as migratedLegacyRowIds(), but for one skill.
     *
     * @param  list<int>  $referenceIds
     * @return list<int>
     */
    public static function legacyRowIdsOfReferences(int|string|null $tenant, array $referenceIds): array
    {
        if ($tenant === null || $referenceIds === [] || !self::available()) {
            return [];
        }

        $ids = DB::table(self::TABLE)->where('sub_institute_id', $tenant)->whereIn('id', $referenceIds)->whereNotNull('legacy_row_id')->pluck('legacy_row_id')->all();

        if (CompetencyTaxonomy::hasColumns('legacy_skill_map', ['sub_institute_id', 'entity', 'legacy_table', 'legacy_id', 'new_table', 'new_id'])) {
            $ids = array_merge($ids, DB::table('legacy_skill_map')
                ->where('sub_institute_id', $tenant)
                ->where('entity', 'role_skill')
                ->where('legacy_table', 's_user_skill_jobrole')
                ->where('new_table', self::TABLE)
                ->whereIn('new_id', $referenceIds)
                ->pluck('legacy_id')->all());
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        return $ids;
    }

    /**
     * The OLD role-skill rows of a role that the migration has turned into the given reference rows, collapsed duplicates included (they share one reference row). The old-table readers leave
     * these out so nothing shows twice; what is NOT in this list (held back, or not migrated yet) is still read from the old table, labelled 'legacy'.
     *
     * @param  list<int>  $referenceIds
     * @return list<int>
     */
    public static function migratedLegacyRowIds(int|string|null $tenant, int $roleId, array $referenceIds): array
    {
        if ($tenant === null || $referenceIds === [] || !self::available()) {
            return [];
        }

        $ids = DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('jobrole_id', $roleId)->whereIn('id', $referenceIds)->whereNotNull('legacy_row_id')->pluck('legacy_row_id')->all();

        if (CompetencyTaxonomy::hasColumns('legacy_skill_map', ['sub_institute_id', 'entity', 'legacy_table', 'legacy_id', 'new_table', 'new_id'])) {
            $ids = array_merge($ids, DB::table('legacy_skill_map as m')
                ->join('s_user_skill_jobrole as l', function ($join) {
                    $join->on('l.id', '=', 'm.legacy_id')->on('l.sub_institute_id', '=', 'm.sub_institute_id');
                })
                ->where('m.sub_institute_id', $tenant)
                ->where('m.entity', 'role_skill')
                ->where('m.legacy_table', 's_user_skill_jobrole')
                ->where('m.new_table', self::TABLE)
                ->whereIn('m.new_id', $referenceIds)
                ->where('l.jobrole_id', $roleId)
                ->pluck('m.legacy_id')->all());
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        return $ids;
    }

    /** The reference rows of ONE organisation, each with the level HR set when the row was promoted (the same role and competency in the requirement map). */
    private static function base(int|string $tenant)
    {
        return DB::table(self::TABLE . ' as r')
            ->leftJoin('jobrole_competency_map as m', function ($join) {
                $join->on('m.competency_id', '=', 'r.competency_id')->on('m.jobrole_id', '=', 'r.jobrole_id')->on('m.sub_institute_id', '=', 'r.sub_institute_id');
            })
            ->where('r.sub_institute_id', $tenant);
    }

    /** A promoted row shows the level of the requirement HR holds; any other row, its own. */
    private static function levelOf(object $row): int
    {
        if ($row->competency_id !== null && $row->required_proficiency !== null) {
            return (int) $row->required_proficiency;
        }

        return (int) $row->required_level;
    }
}
