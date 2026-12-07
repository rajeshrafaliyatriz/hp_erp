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
