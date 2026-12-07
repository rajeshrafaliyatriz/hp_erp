<?php

namespace App\Services\Competency;

use App\Support\Competency\CompetencyArchive;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * THE ONE-ITEM COMPETENCY that stands for an old skill (a "wrapper"): L1, track L1-B, step M4 and the promote action (7 Dec 2026).
 *
 * WHY IT EXISTS. The engine rates and requires COMPETENCIES (bundles of KASBA items). The old system rated and required SKILLS. A skill that carries a legacy rating, or that HR promotes into a role
 * requirement, therefore needs a competency of its own: code `SKILL-<skill id>`, name = the skill's title, type `migrated`, ONE skill item of weight 1. That is EXACTLY the shape of the 199 rows
 * organisation 1 already has (real, measured on dev, never re-filed): criticality medium, requires_assessment 1, status active, version 1, no framework, no creator.
 *
 * ONE WRITER. Step M4 (LegacySkillWrapperStep) and the promote action (RoleSkillPromoter) both come here, so a wrapper is made one way only, and one `SKILL-<id>` per organisation: the table's unique
 * key (organisation, code) says so, and resolve() looks before create() writes.
 *
 * NEVER REPAIRED, NEVER REVIVED. An existing wrapper is reused as it is. One that is archived (review state Cancelled) or deleted is NOT brought back, and a `SKILL-<id>` competency that does not hold
 * that skill's own item is NOT repaired: both are reported as a state, and the caller holds the work with that reason. Organisation 1's 199 rows are only ever read.
 *
 * THE DETAIL. The ten competency-detail columns of the skill are copied to `competency_detail` ONLY where the target is empty; what a person wrote there is never overwritten.
 *
 * Every query is tenant-scoped; only where / whereIn / insert (valid on the live MariaDB 10.1).
 */
final class LegacySkillWrappers
{
    public const PREFIX = 'SKILL-';

    /** skill column => competency_detail column (the ten of the audit's part 3) */
    public const DETAIL_COLUMNS = [
        'department' => 'department',
        'proficiency_level' => 'proficiency_scale',
        'bussiness_links' => 'business_link',
        'learning_resources' => 'learning_resources',
        'assesment_method' => 'assessment_method',
        'certification_qualifications' => 'certifications',
        'experience_project' => 'experience_projects',
        'sop_practice_link' => 'sop_link',
        'related_skills' => 'related_competencies',
        'custom_tags' => 'tags',
    ];

    public const STATE_OK = 'ok';

    public const STATE_MISSING = 'missing';

    public const STATE_ARCHIVED = 'archived';

    public const STATE_SHAPE = 'shape';

    private const COMPETENCY_COLUMNS = ['id', 'sub_institute_id', 'code', 'name', 'description', 'competency_type', 'criticality', 'requires_assessment', 'status', 'approve_status', 'version', 'created_at', 'updated_at', 'deleted_at'];

    private const ITEM_COLUMNS = ['id', 'sub_institute_id', 'competency_id', 'kasba_type', 'item_id', 'weight'];

    private const DETAIL_TABLE_COLUMNS = ['id', 'sub_institute_id', 'competency_id', 'department', 'proficiency_scale', 'business_link', 'learning_resources', 'assessment_method', 'certifications', 'experience_projects', 'sop_link', 'related_competencies', 'tags', 'created_at', 'updated_at'];

    /** The three tables a wrapper needs, with every column the code writes. */
    public static function available(): bool
    {
        return CompetencyTaxonomy::hasColumns('competency', self::COMPETENCY_COLUMNS)
            && CompetencyTaxonomy::hasColumns('competency_kasba_item', self::ITEM_COLUMNS)
            && CompetencyTaxonomy::hasColumns('competency_detail', self::DETAIL_TABLE_COLUMNS);
    }

    public static function code(int $skillId): string
    {
        return self::PREFIX . $skillId;
    }

    /**
     * What there is for each skill of ONE organisation. SELECT only.
     *
     * @param  list<int>  $skillIds
     * @return array<int, array{state: string, competency_id: ?int, item_id: ?int}>
     */
    public static function resolve(int $tenant, array $skillIds): array
    {
        $out = [];
        $byCode = [];
        foreach (array_values(array_unique(array_map('intval', $skillIds))) as $id) {
            $out[$id] = ['state' => self::STATE_MISSING, 'competency_id' => null, 'item_id' => null];
            $byCode[self::code($id)] = $id;
        }
        if ($byCode === []) {
            return $out;
        }

        $found = [];
        foreach (array_chunk(array_keys($byCode), 400) as $codes) {
            foreach (DB::table('competency')->where('sub_institute_id', $tenant)->whereIn('code', $codes)->get(['id', 'code', 'approve_status', 'deleted_at']) as $row) {
                $found[(int) $row->id] = $row;
            }
        }

        $items = [];
        foreach (array_chunk(array_keys($found), 400) as $ids) {
            foreach (DB::table('competency_kasba_item')->where('sub_institute_id', $tenant)->where('kasba_type', 'skill')->whereIn('competency_id', $ids)->get(['id', 'competency_id', 'item_id']) as $item) {
                $items[(int) $item->competency_id][(int) $item->item_id] = (int) $item->id;
            }
        }

        foreach ($found as $competencyId => $row) {
            $skillId = $byCode[$row->code] ?? null;
            if ($skillId === null) {
                continue;
            }
            if ($row->deleted_at !== null || CompetencyArchive::isArchived($row->approve_status === null ? null : (string) $row->approve_status)) {
                $out[$skillId] = ['state' => self::STATE_ARCHIVED, 'competency_id' => $competencyId, 'item_id' => null];
            } elseif (isset($items[$competencyId][$skillId])) {
                $out[$skillId] = ['state' => self::STATE_OK, 'competency_id' => $competencyId, 'item_id' => $items[$competencyId][$skillId]];
            } else {
                $out[$skillId] = ['state' => self::STATE_SHAPE, 'competency_id' => $competencyId, 'item_id' => null];
            }
        }

        return $out;
    }

    /**
     * The values of the ten detail columns the skill has, under their competency-detail names (empty ones left out).
     *
     * @return array<string, string>
     */
    public static function detailValues(object $skill): array
    {
        $out = [];
        foreach (self::DETAIL_COLUMNS as $from => $to) {
            $value = trim((string) ($skill->{$from} ?? ''));
            if ($value !== '') {
                $out[$to] = $value;
            }
        }

        return $out;
    }

    /**
     * Make the wrapper of one skill: the competency and its ONE skill item. The caller holds the transaction, has called resolve() (state missing) and fills the detail with fillDetail().
     *
     * @return array{competency_id: int, item_id: int}
     */
    public static function create(int $tenant, object $skill): array
    {
        $now = now();
        $skillId = (int) $skill->id;
        $approve = trim((string) ($skill->approve_status ?? ''));

        $competencyId = (int) DB::table('competency')->insertGetId([
            'framework_id' => null,
            'sub_institute_id' => $tenant,
            'code' => self::code($skillId),
            'name' => mb_substr(trim((string) $skill->title), 0, 191),
            'description' => 'Migrated by L1 from s_users_skills #' . $skillId . '. One-item bundle: enrich with knowledge, ability, behaviour and attitude items via the seed-library import.',
            'competency_type' => 'migrated',
            'criticality' => 'medium',
            'requires_assessment' => 1,
            'status' => 'active',
            'approve_status' => $approve === '' ? null : $approve,
            'version' => 1,
            'created_by' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $itemId = (int) DB::table('competency_kasba_item')->insertGetId([
            'sub_institute_id' => $tenant,
            'competency_id' => $competencyId,
            'kasba_type' => 'skill',
            'item_id' => $skillId,
            'item_label' => null,
            'weight' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return ['competency_id' => $competencyId, 'item_id' => $itemId];
    }

    /**
     * Copy the skill's detail values into the competency's detail row, ONLY where the target is empty. Creates the row when there is none and there is something to copy.
     * Returns what happened and, when an existing row was changed, its state BEFORE (for the rollback).
     *
     * @param  array<string, string>  $values  detailValues() of the skill
     * @return array{created: bool, filled: list<string>, before: ?array<string, mixed>}
     */
    public static function fillDetail(int $tenant, int $competencyId, array $values): array
    {
        $none = ['created' => false, 'filled' => [], 'before' => null];
        if ($values === []) {
            return $none;
        }

        $now = now();
        $row = DB::table('competency_detail')->where('sub_institute_id', $tenant)->where('competency_id', $competencyId)->first();
        if ($row === null) {
            DB::table('competency_detail')->insert(['sub_institute_id' => $tenant, 'competency_id' => $competencyId, 'created_at' => $now, 'updated_at' => $now] + $values);

            return ['created' => true, 'filled' => array_keys($values), 'before' => null];
        }

        $fill = [];
        foreach ($values as $column => $value) {
            if (trim((string) ($row->{$column} ?? '')) === '') {
                $fill[$column] = $value;
            }
        }
        if ($fill === []) {
            return $none;
        }

        DB::table('competency_detail')->where('id', $row->id)->where('sub_institute_id', $tenant)->update($fill + ['updated_at' => $now]);

        return ['created' => false, 'filled' => array_keys($fill), 'before' => (array) $row];
    }

    /**
     * Has anything been built on this wrapper that a rollback must not destroy? Any row of any other table that holds the competency id (a requirement, a plan, a course link, a level somebody wrote ...),
     * any rating on its item, or an edit of the competency row itself. The list of tables is read from the database, so a table added later is covered without a change here. A skill-era
     * number that happens to equal this id can only make the answer "yes", which keeps the wrapper: the safe side.
     */
    public static function isBuiltOn(int $tenant, int $competencyId): bool
    {
        $competency = DB::table('competency')->where('id', $competencyId)->where('sub_institute_id', $tenant)->first(['created_at', 'updated_at', 'updated_by']);
        if ($competency === null) {
            return false;
        }
        if ($competency->updated_by !== null || (string) $competency->updated_at !== (string) $competency->created_at) {
            return true;
        }

        $itemIds = DB::table('competency_kasba_item')->where('competency_id', $competencyId)->pluck('id')->all();
        if ($itemIds !== [] && DB::table('competency_kasba_rating')->whereIn('kasba_item_id', $itemIds)->exists()) {
            return true;
        }

        foreach (self::tablesHoldingCompetencyId() as $table) {
            $query = DB::table($table)->where('competency_id', $competencyId);
            if ($table === 'competency_rating_history') {
                // the history is append-only: the lines the migration's own ratings left (the import and its withdrawal) stay after a rollback and do not count as somebody building on the wrapper
                $query->where('source', '<>', LegacySkillRatings::SOURCE);
            }
            if ($query->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Remove a wrapper nobody has built on, with its item and its detail row. Returns false (and removes nothing) when it is built on.
     */
    public static function removeIfUntouched(int $tenant, int $competencyId): bool
    {
        if (self::isBuiltOn($tenant, $competencyId)) {
            return false;
        }

        DB::table('competency_kasba_item')->where('sub_institute_id', $tenant)->where('competency_id', $competencyId)->delete();
        DB::table('competency_detail')->where('sub_institute_id', $tenant)->where('competency_id', $competencyId)->delete();
        DB::table('competency')->where('sub_institute_id', $tenant)->where('id', $competencyId)->delete();

        return true;
    }

    /**
     * The tables (other than the three a wrapper owns and the migration's own map) that have a `competency_id` column.
     *
     * @return list<string>
     */
    private static function tablesHoldingCompetencyId(): array
    {
        $own = ['competency_kasba_item', 'competency_detail', LegacySkillMap::MAP];

        $names = [];
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            foreach (DB::select("SELECT DISTINCT TABLE_NAME AS name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'competency_id'") as $row) {
                $names[] = (string) $row->name;
            }
        } else {
            foreach (Schema::getTables() as $table) {
                if (Schema::hasColumn($table['name'], 'competency_id')) {
                    $names[] = (string) $table['name'];
                }
            }
        }

        return array_values(array_diff($names, $own));
    }
}
