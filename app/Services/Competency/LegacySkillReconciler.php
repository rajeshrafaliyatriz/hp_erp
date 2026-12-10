<?php

namespace App\Services\Competency;

use Illuminate\Support\Facades\DB;

/**
 * THE RECONCILIATION R1-R9 of the legacy skill migration (L1; audit part 5; 7 Dec 2026) and the numbers the M0 report keeps. SELECT statements only, written for MariaDB 10.1 (no CTE, no window function, no
 * JSON). statements() returns the exact text of every one, so the lead can run them by hand through `q.php`; they are the SAME statements the command runs.
 *
 *   R1  every ALIVE skill has a `skill_item` map row (step M3)                                   R6  the old matrix rows that carry a person and a level = the map's rating rows (step M6: L1-B)
 *   R2  EVERY old role-skill row has a `role_skill` map row, migrated or held (step M5): no loss  R7  every `SKILL-%` competency holds exactly ONE skill item
 *   R3  no reference points at a role or a skill of ANOTHER organisation, or at one that is gone   R8  the legacy tables are exactly what they were: row count and checksum, before and after
 *   R4  per organisation, map rows = old rows, and the migrated / held split                      R9  no map row points at a row of another organisation (the new row, or the old row it came from)
 *   R5  the engine's own requirements (`jobrole_competency_map`) are untouched in stage 1
 *
 * A check that has nothing to look at yet says "not started", "not run" or "n/a"; it is never reported as a pass it did not earn.
 */
final class LegacySkillReconciler
{
    // L1-B (steps M4, M6, M7): R6 and R7 are live, R9 also looks at the rating, level and matrix pointers, and R8 also covers the legacy level-text tables the migration reads.
    /** What the audit measured on dev and live on 7 Dec 2026 (R5, R6, R8). */
    public const BASELINE_ENGINE = [1 => 7, 6 => 22, 7 => 2251, 15 => 26];

    public const BASELINE_MATRIX = 116;

    public const BASELINE_ROLE_SKILL = ['rows' => 87804, 'checksum' => '188221014560398'];

    /**
     * R8: each legacy table the commands READ, the columns its checksum needs and the checksum expression. For `s_user_skill_jobrole` the expression is the audit's, so its baseline above is comparable.
     *
     * @var array<string, array{columns: list<string>, expr: string}>
     */
    public const CHECKSUMS = [
        's_user_skill_jobrole' => ['columns' => ['id', 'skill', 'jobrole', 'proficiency_level', 'jobrole_id'], 'expr' => "id,skill,jobrole,proficiency_level,IFNULL(jobrole_id,0)"],
        's_users_skills' => ['columns' => ['id', 'title', 'skill_code', 'sub_institute_id', 'deleted_at', 'catalogue_skill_id'], 'expr' => "id,title,IFNULL(skill_code,''),IFNULL(sub_institute_id,0),IFNULL(deleted_at,''),IFNULL(catalogue_skill_id,0)"],
        's_user_jobrole' => ['columns' => ['id', 'jobrole', 'sub_institute_id', 'deleted_at'], 'expr' => "id,IFNULL(jobrole,''),IFNULL(sub_institute_id,0),IFNULL(deleted_at,'')"],
        'master_skills' => ['columns' => ['id', 'title', 'skill_code', 'skill_type'], 'expr' => "id,IFNULL(title,''),IFNULL(skill_code,''),IFNULL(skill_type,'')"],
        's_jobrole' => ['columns' => ['id', 'jobrole', 'code', 'type', 'sector'], 'expr' => "id,IFNULL(jobrole,''),IFNULL(code,''),IFNULL(type,''),IFNULL(sector,'')"],
        's_skill_matrix' => ['columns' => ['id', 'user_id', 'skill_id', 'skill_level', 'sub_institute_id'], 'expr' => "id,IFNULL(user_id,0),IFNULL(skill_id,0),IFNULL(skill_level,''),IFNULL(sub_institute_id,0)"],
        's_skill_knowledge_ability' => ['columns' => ['id', 'skill_id', 'proficiency_level', 'proficiency_description', 'classification', 'classification_item', 'sub_institute_id', 'deleted_at'],
            'expr' => "id,IFNULL(skill_id,0),IFNULL(proficiency_level,''),IFNULL(proficiency_description,''),IFNULL(classification,''),IFNULL(classification_item,''),IFNULL(sub_institute_id,0),IFNULL(deleted_at,'')"],
        's_proficiency_levels' => ['columns' => ['id', 'skill_id', 'proficiency_level', 'description', 'sub_institute_id', 'deleted_at'],
            'expr' => "id,IFNULL(skill_id,0),IFNULL(proficiency_level,''),IFNULL(description,''),IFNULL(sub_institute_id,0),IFNULL(deleted_at,'')"],
        's_user_skill_application' => ['columns' => ['id', 'skill', 'skill_id', 'proficiency_level', 'application', 'sub_institute_id', 'deleted_at'],
            'expr' => "id,IFNULL(skill,''),IFNULL(skill_id,0),IFNULL(proficiency_level,''),IFNULL(application,''),IFNULL(sub_institute_id,0),IFNULL(deleted_at,'')"],
    ];

    private const TITLES = [
        'R1' => 'every alive skill has a map row',
        'R2' => 'every old role-skill row has a map row (nothing lost)',
        'R3' => 'no reference points at another organisation or at something that is gone',
        'R4' => 'per organisation, map rows = old rows (migrated + held)',
        'R5' => 'the engine\'s own requirements are untouched',
        'R6' => 'old matrix ratings = map rating rows',
        'R7' => 'every SKILL-% competency holds exactly one skill item',
        'R8' => 'the legacy tables are exactly as they were',
        'R9' => 'no map row points at a row of another organisation',
    ];

    // ------------------------------------------------------------------ the statements (the exact text)

    /**
     * Every SELECT of the reconciliation, by check, for the organisations named (all of them when $tenants is empty). Read-only; MariaDB 10.1 syntax.
     *
     * @param  list<int>  $tenants
     * @return array<string, list<string>>
     */
    public static function statements(array $tenants = []): array
    {
        $in = fn (string $column) => $tenants === [] ? '' : " AND {$column} IN (" . implode(', ', array_map('intval', $tenants)) . ')';
        $join = fn (string $table, string $alias, string $entity) => "FROM {$table} {$alias} LEFT JOIN legacy_skill_map m ON m.sub_institute_id = {$alias}.sub_institute_id AND m.entity = '{$entity}' AND m.legacy_table = '{$table}' AND m.legacy_id = {$alias}.id";
        $badRef = 'FROM role_skill_reference r LEFT JOIN s_user_jobrole j ON j.id = r.jobrole_id LEFT JOIN s_users_skills s ON s.id = r.skill_item_id'
            . ' WHERE (j.id IS NULL OR s.id IS NULL OR j.sub_institute_id <> r.sub_institute_id OR s.sub_institute_id <> r.sub_institute_id)';

        $out = [
            'R1' => [
                'SELECT s.sub_institute_id AS tenant, COUNT(*) AS n ' . $join('s_users_skills', 's', 'skill_item') . ' WHERE s.sub_institute_id IS NOT NULL AND s.deleted_at IS NULL AND m.id IS NULL' . $in('s.sub_institute_id') . ' GROUP BY s.sub_institute_id ORDER BY s.sub_institute_id',
                'SELECT s.sub_institute_id AS tenant, s.id AS id ' . $join('s_users_skills', 's', 'skill_item') . ' WHERE s.sub_institute_id IS NOT NULL AND s.deleted_at IS NULL AND m.id IS NULL' . $in('s.sub_institute_id') . ' ORDER BY s.sub_institute_id, s.id',
            ],
            'R2' => [
                'SELECT j.sub_institute_id AS tenant, COUNT(*) AS n ' . $join('s_user_skill_jobrole', 'j', 'role_skill') . ' WHERE j.sub_institute_id IS NOT NULL AND m.id IS NULL' . $in('j.sub_institute_id') . ' GROUP BY j.sub_institute_id ORDER BY j.sub_institute_id',
                'SELECT j.sub_institute_id AS tenant, j.id AS id ' . $join('s_user_skill_jobrole', 'j', 'role_skill') . ' WHERE j.sub_institute_id IS NOT NULL AND m.id IS NULL' . $in('j.sub_institute_id') . ' ORDER BY j.sub_institute_id, j.id',
            ],
            'R3' => [
                'SELECT r.sub_institute_id AS tenant, COUNT(*) AS n ' . $badRef . $in('r.sub_institute_id') . ' GROUP BY r.sub_institute_id ORDER BY r.sub_institute_id',
                'SELECT r.sub_institute_id AS tenant, r.id AS id ' . $badRef . $in('r.sub_institute_id') . ' ORDER BY r.sub_institute_id, r.id',
            ],
            'R4' => [
                "SELECT m.sub_institute_id AS tenant, SUM(CASE WHEN m.new_id IS NOT NULL THEN 1 ELSE 0 END) AS migrated, SUM(CASE WHEN m.new_id IS NULL THEN 1 ELSE 0 END) AS held, COUNT(*) AS total FROM legacy_skill_map m WHERE m.entity = 'role_skill'" . $in('m.sub_institute_id') . ' GROUP BY m.sub_institute_id ORDER BY m.sub_institute_id',
                'SELECT j.sub_institute_id AS tenant, COUNT(*) AS n FROM s_user_skill_jobrole j WHERE j.sub_institute_id IS NOT NULL' . $in('j.sub_institute_id') . ' GROUP BY j.sub_institute_id ORDER BY j.sub_institute_id',
            ],
            'R5' => ['SELECT sub_institute_id AS tenant, COUNT(*) AS n FROM jobrole_competency_map GROUP BY sub_institute_id ORDER BY sub_institute_id'],
            'R6' => [
                'SELECT COUNT(*) AS n FROM s_skill_matrix WHERE deleted_at IS NULL AND sub_institute_id IS NOT NULL AND user_id IS NOT NULL AND skill_level IS NOT NULL' . $in('sub_institute_id'),
                "SELECT COUNT(*) AS n FROM legacy_skill_map WHERE entity = 'rating' AND sub_institute_id > 0 AND (skip_reason IS NULL OR skip_reason NOT IN ('" . implode("', '", LegacySkillMap::ADMINISTRATIVE_HOLDS) . "'))" . $in('sub_institute_id'),
                'SELECT IFNULL(m.sub_institute_id, 0) AS tenant, COUNT(*) AS n FROM s_skill_matrix m LEFT JOIN legacy_skill_map x ON x.sub_institute_id = IFNULL(m.sub_institute_id, 0) AND x.entity = \'rating\' AND x.legacy_table = \'s_skill_matrix\' AND x.legacy_id = m.id'
                    . ' WHERE x.id IS NULL' . $in('m.sub_institute_id') . ' GROUP BY IFNULL(m.sub_institute_id, 0) ORDER BY IFNULL(m.sub_institute_id, 0)',
                'SELECT IFNULL(m.sub_institute_id, 0) AS tenant, m.id AS id FROM s_skill_matrix m LEFT JOIN legacy_skill_map x ON x.sub_institute_id = IFNULL(m.sub_institute_id, 0) AND x.entity = \'rating\' AND x.legacy_table = \'s_skill_matrix\' AND x.legacy_id = m.id'
                    . ' WHERE x.id IS NULL' . $in('m.sub_institute_id') . ' ORDER BY m.id LIMIT 200',
            ],
            'R7' => [
                "SELECT c.id FROM competency c LEFT JOIN competency_kasba_item i ON i.competency_id = c.id AND i.kasba_type = 'skill' WHERE c.code LIKE 'SKILL-%'" . $in('c.sub_institute_id') . ' GROUP BY c.id HAVING COUNT(i.id) <> 1 ORDER BY c.id LIMIT 20',
                "SELECT COUNT(*) AS n FROM competency c WHERE c.code LIKE 'SKILL-%'" . $in('c.sub_institute_id'),
            ],
            'R8' => [],
            'R9' => [
                "SELECT m.id, m.sub_institute_id AS tenant FROM legacy_skill_map m JOIN competency c ON m.new_table = 'competency' AND c.id = m.new_id WHERE c.sub_institute_id <> m.sub_institute_id" . $in('m.sub_institute_id') . ' ORDER BY m.id LIMIT 20',
                "SELECT m.id, m.sub_institute_id AS tenant FROM legacy_skill_map m JOIN role_skill_reference r ON m.new_table = 'role_skill_reference' AND r.id = m.new_id WHERE r.sub_institute_id <> m.sub_institute_id" . $in('m.sub_institute_id') . ' ORDER BY m.id LIMIT 20',
                "SELECT m.id, m.sub_institute_id AS tenant FROM legacy_skill_map m JOIN s_user_skill_jobrole j ON m.entity = 'role_skill' AND j.id = m.legacy_id WHERE j.sub_institute_id <> m.sub_institute_id" . $in('m.sub_institute_id') . ' ORDER BY m.id LIMIT 20',
                "SELECT m.id, m.sub_institute_id AS tenant FROM legacy_skill_map m JOIN s_users_skills s ON m.entity = 'skill_item' AND s.id = m.legacy_id WHERE s.sub_institute_id <> m.sub_institute_id" . $in('m.sub_institute_id') . ' ORDER BY m.id LIMIT 20',
                "SELECT m.id, m.sub_institute_id AS tenant FROM legacy_skill_map m JOIN competency_kasba_rating r ON m.new_table = 'competency_kasba_rating' AND r.id = m.new_id WHERE r.sub_institute_id <> m.sub_institute_id" . $in('m.sub_institute_id') . ' ORDER BY m.id LIMIT 20',
                "SELECT m.id, m.sub_institute_id AS tenant FROM legacy_skill_map m JOIN competency_proficiency_levels l ON m.new_table = 'competency_proficiency_levels' AND l.id = m.new_id WHERE l.sub_institute_id <> m.sub_institute_id" . $in('m.sub_institute_id') . ' ORDER BY m.id LIMIT 20',
                "SELECT m.id, m.sub_institute_id AS tenant FROM legacy_skill_map m JOIN s_skill_matrix x ON m.entity = 'rating' AND x.id = m.legacy_id WHERE m.sub_institute_id > 0 AND IFNULL(x.sub_institute_id, 0) <> m.sub_institute_id" . $in('m.sub_institute_id') . ' ORDER BY m.id LIMIT 20',
            ],
        ];
        foreach (self::CHECKSUMS as $table => $def) {
            $out['R8'][] = "SELECT COUNT(*) AS n, SUM(CRC32(CONCAT_WS('|'," . $def['expr'] . "))) AS c FROM {$table}";
        }

        return $out;
    }

    // ------------------------------------------------------------------ the numbers (R5, R6, R8) and the M0 snapshot

    /**
     * R8's numbers: per legacy table the row count and the checksum, or null where the table (or a column) is not on this connection.
     *
     * @return array<string, array{rows: int, checksum: string}|null>
     */
    public static function legacyChecksums(): array
    {
        self::sqliteFunctions();

        $out = [];
        $sql = array_combine(array_keys(self::CHECKSUMS), self::statements()['R8']);
        foreach (self::CHECKSUMS as $table => $def) {
            if (! CompetencyTaxonomy::hasColumns($table, $def['columns'])) {
                $out[$table] = null;
                continue;
            }
            $row = DB::selectOne($sql[$table]);
            $out[$table] = ['rows' => (int) $row->n, 'checksum' => (string) (int) ($row->c ?? 0)];
        }

        return $out;
    }

    /**
     * The M0 snapshot: what R5, R6 and R8 are compared with later. SELECT only.
     *
     * @return array<string, mixed>
     */
    public static function snapshot(string $connection): array
    {
        $count = function (string $sql, array $columns, string $table): array {
            if (! CompetencyTaxonomy::hasColumns($table, $columns)) {
                return [];
            }
            $out = [];
            foreach (DB::select($sql) as $row) {
                $out[(int) $row->tenant] = (int) $row->n;
            }
            ksort($out);

            return $out;
        };

        return [
            'format' => 'legacy-skills-m0/1',
            'taken_at' => now()->toIso8601String(),
            'connection' => $connection,
            'legacy' => self::legacyChecksums(),
            'engine' => $count(self::statements()['R5'][0], ['sub_institute_id'], 'jobrole_competency_map'),
            'role_skill' => $count('SELECT sub_institute_id AS tenant, COUNT(*) AS n FROM s_user_skill_jobrole WHERE sub_institute_id IS NOT NULL GROUP BY sub_institute_id', ['sub_institute_id'], 's_user_skill_jobrole'),
            'alive_skills' => $count('SELECT sub_institute_id AS tenant, COUNT(*) AS n FROM s_users_skills WHERE deleted_at IS NULL AND sub_institute_id IS NOT NULL GROUP BY sub_institute_id', ['sub_institute_id', 'deleted_at'], 's_users_skills'),
            'matrix_real' => self::matrixReal(),
        ];
    }

    /** R6's number: old matrix rows that have an organisation, a person and a level (null when the table is not here). */
    public static function matrixReal(): ?int
    {
        if (! CompetencyTaxonomy::hasColumns('s_skill_matrix', ['sub_institute_id', 'user_id', 'skill_level', 'deleted_at'])) {
            return null;
        }

        return (int) DB::selectOne(self::statements()['R6'][0])->n;
    }

    // ------------------------------------------------------------------ R1-R9

    /**
     * Run the checks for the organisations named (every organisation when $tenants is empty).
     *
     * @param  list<int>  $tenants
     * @param  array<string, mixed>|null  $baseline  an M0 snapshot, or null to use the audit's numbers
     * @return list<array{id: string, title: string, status: string, lines: list<string>}>
     */
    public static function run(array $tenants, ?array $baseline = null): array
    {
        $sql = self::statements($tenants);
        $ready = CompetencyTaxonomy::hasColumns(LegacySkillMap::MAP, LegacySkillMap::MAP_COLUMNS) && CompetencyTaxonomy::hasColumns(LegacySkillMap::REFERENCE, LegacySkillMap::REFERENCE_COLUMNS);

        $results = [];
        if (! $ready) {
            foreach (['R1', 'R2', 'R3', 'R4', 'R9'] as $id) {
                $results[] = self::result($id, 'not_run', ['the two new tables are not on this connection yet (migration ' . LegacySkillMap::MIGRATION . ')']);
            }
        } else {
            $results[] = self::coverage('R1', $sql['R1'], 'skill_item', $tenants, 'alive skills have no map row');
            $results[] = self::coverage('R2', $sql['R2'], 'role_skill', $tenants, 'old role-skill rows have no map row');
            $results[] = self::references($sql['R3']);
            $results[] = self::split($sql['R4']);
            $results[] = self::tenantPointers($sql['R9']);
        }
        $results[] = self::engine($sql['R5'][0], $tenants, $baseline);
        $results[] = self::matrix($sql['R6'], $ready);
        $results[] = self::competencyShape($sql['R7']);
        $results[] = self::legacyUnchanged($baseline);

        usort($results, fn ($a, $b) => strcmp($a['id'], $b['id']));

        return $results;
    }

    /** R1 and R2: the old rows that have no map row. An organisation with no map row of the entity at all has NOT STARTED: it is told apart from a half-done one, which fails. */
    private static function coverage(string $id, array $sql, string $entity, array $tenants, string $what): array
    {
        $missing = DB::select($sql[0]);
        $started = DB::table(LegacySkillMap::MAP)->where('entity', $entity)->when($tenants !== [], fn ($q) => $q->whereIn('sub_institute_id', $tenants))
            ->distinct()->pluck('sub_institute_id')->map(fn ($v) => (int) $v)->flip()->all();

        $lines = [];
        $failed = false;
        $notStarted = 0;
        $ids = null;
        foreach ($missing as $row) {
            $tenant = (int) $row->tenant;
            if (! isset($started[$tenant])) {
                $notStarted++;
                $lines[] = "organisation {$tenant}: not started ({$row->n} rows)";
                continue;
            }
            $failed = true;
            $ids ??= collect(DB::select($sql[1]))->groupBy('tenant');
            $lines[] = "organisation {$tenant}: {$row->n} {$what}; first ids " . $ids->get($tenant, collect())->take(20)->pluck('id')->implode(', ');
        }

        if ($failed) {
            return self::result($id, 'fail', $lines);
        }

        return $notStarted > 0 ? self::result($id, 'not_started', $lines) : self::result($id, 'ok', ['no row without a map row']);
    }

    private static function references(array $sql): array
    {
        $rows = DB::select($sql[0]);
        if ($rows === []) {
            return self::result('R3', 'ok', ['0 references cross an organisation or point at something that is gone']);
        }
        $ids = collect(DB::select($sql[1]))->groupBy('tenant');
        $lines = [];
        foreach ($rows as $row) {
            $lines[] = "organisation {$row->tenant}: {$row->n} references point at a role or skill of another organisation or at one that is gone; first reference ids " . $ids->get((int) $row->tenant, collect())->take(20)->pluck('id')->implode(', ');
        }

        return self::result('R3', 'fail', $lines);
    }

    private static function split(array $sql): array
    {
        $old = [];
        foreach (DB::select($sql[1]) as $row) {
            $old[(int) $row->tenant] = (int) $row->n;
        }

        $lines = [];
        $failed = false;
        $any = false;
        foreach (DB::select($sql[0]) as $row) {
            $any = true;
            $tenant = (int) $row->tenant;
            $legacy = $old[$tenant] ?? 0;
            $ok = (int) $row->total === $legacy && (int) $row->migrated + (int) $row->held === (int) $row->total;
            $failed = $failed || ! $ok;
            $lines[] = "organisation {$tenant}: map {$row->total} = migrated {$row->migrated} + held {$row->held}; old rows {$legacy}" . ($ok ? '' : '   DIFFERENT');
        }

        return $any ? self::result('R4', $failed ? 'fail' : 'ok', $lines) : self::result('R4', 'not_started', ['no role-skill map rows yet']);
    }

    private static function engine(string $sql, array $tenants, ?array $baseline): array
    {
        if (! CompetencyTaxonomy::hasColumns('jobrole_competency_map', ['sub_institute_id'])) {
            return self::result('R5', 'n/a', ['jobrole_competency_map is not on this connection']);
        }
        $now = [];
        foreach (DB::select($sql) as $row) {
            $now[(int) $row->tenant] = (int) $row->n;
        }
        $was = $baseline !== null ? array_map('intval', (array) ($baseline['engine'] ?? [])) : self::BASELINE_ENGINE;

        $lines = [];
        $failed = false;
        foreach ($was as $tenant => $count) {
            if ($tenants !== [] && ! in_array((int) $tenant, $tenants, true)) {
                continue;
            }
            $have = $now[(int) $tenant] ?? 0;
            $failed = $failed || $have !== (int) $count;
            $lines[] = "organisation {$tenant}: {$have} requirements (baseline {$count})" . ($have === (int) $count ? '' : '   DIFFERENT');
        }
        if ($baseline !== null) {
            foreach ($now as $tenant => $count) {
                if (! array_key_exists($tenant, $was) && ($tenants === [] || in_array($tenant, $tenants, true))) {
                    $failed = true;
                    $lines[] = "organisation {$tenant}: {$count} requirements, none in the baseline   DIFFERENT";
                }
            }
        }
        $lines[] = 'compared with ' . ($baseline !== null ? 'the M0 file' : 'the audit of 7 Dec 2026 (organisations 1, 6, 7 and 15 only; pass --baseline=<M0 file> for every organisation)');

        return self::result('R5', $failed ? 'fail' : 'ok', $lines);
    }

    /**
     * R6 (live with step M6): the old matrix rows that carry an organisation, a person and a level equal the map's rating rows that are not an administrative hold, AND every old matrix row has a map row
     * (migrated, or held with its reason): nothing lost. Before step M6 has run it says so; it is never a pass it did not earn.
     */
    private static function matrix(array $sql, bool $ready): array
    {
        if (! CompetencyTaxonomy::hasColumns('s_skill_matrix', ['id', 'sub_institute_id', 'user_id', 'skill_level', 'deleted_at'])) {
            return self::result('R6', 'n/a', ['s_skill_matrix is not on this connection']);
        }
        $real = (int) DB::selectOne($sql[0])->n;
        $started = $ready && DB::table(LegacySkillMap::MAP)->where('entity', LegacySkillMap::ENTITY_RATING)->exists();
        if (! $started) {
            return self::result('R6', 'n/a', ["step M6 (ratings) has not run: {$real} old matrix rows carry an organisation, a person and a level (audit baseline " . self::BASELINE_MATRIX . ' on dev and live)']);
        }

        $mapped = (int) DB::selectOne($sql[1])->n;
        $lines = ["old matrix rows with an organisation, a person and a level: {$real}; map rating rows that are not an administrative hold: {$mapped}" . ($real === $mapped ? '' : '   DIFFERENT')];
        $failed = $real !== $mapped;

        $missing = DB::select($sql[2]);
        if ($missing === []) {
            $lines[] = 'every old matrix row has a map row (migrated, or held with its reason)';
        } else {
            $failed = true;
            $ids = collect(DB::select($sql[3]))->groupBy('tenant');
            foreach ($missing as $row) {
                $lines[] = "organisation {$row->tenant}: {$row->n} old matrix rows have no map row; first ids " . $ids->get((int) $row->tenant, collect())->take(20)->pluck('id')->implode(', ');
            }
        }

        return self::result('R6', $failed ? 'fail' : 'ok', $lines);
    }

    /** R7 (live with step M4): every `SKILL-%` competency holds exactly ONE skill item. It says how many it looked at, so an OK on an empty set cannot pass for a proof. @param list<string> $sql */
    private static function competencyShape(array $sql): array
    {
        if (! CompetencyTaxonomy::hasColumns('competency', ['id', 'code', 'sub_institute_id']) || ! CompetencyTaxonomy::hasColumns('competency_kasba_item', ['competency_id', 'kasba_type'])) {
            return self::result('R7', 'n/a', ['competency tables are not on this connection']);
        }
        $checked = (int) DB::selectOne($sql[1])->n;
        $rows = DB::select($sql[0]);

        return $rows === []
            ? self::result('R7', 'ok', ["{$checked} SKILL-% competencies checked: each holds exactly one skill item"])
            : self::result('R7', 'fail', ["of {$checked} SKILL-% competencies, these hold no skill item or several - competency ids: " . collect($rows)->pluck('id')->implode(', ')]);
    }

    private static function legacyUnchanged(?array $baseline): array
    {
        $lines = [];
        $failed = false;
        foreach (self::legacyChecksums() as $table => $have) {
            $want = $baseline !== null ? ($baseline['legacy'][$table] ?? null) : ($table === 's_user_skill_jobrole' ? self::BASELINE_ROLE_SKILL : null);
            if ($have === null) {
                $lines[] = "{$table}: not on this connection";
            } elseif ($want === null) {
                $lines[] = "{$table}: {$have['rows']} rows, checksum {$have['checksum']} (no baseline to compare with)";
            } else {
                $same = (int) $want['rows'] === $have['rows'] && (string) $want['checksum'] === $have['checksum'];
                $failed = $failed || ! $same;
                $lines[] = "{$table}: {$have['rows']} rows, checksum {$have['checksum']}" . ($same ? ' = baseline' : "   DIFFERENT (baseline {$want['rows']} rows, checksum {$want['checksum']})");
            }
        }

        return self::result('R8', $failed ? 'fail' : 'ok', $lines);
    }

    private static function tenantPointers(array $sql): array
    {
        $names = ['a competency of another organisation', 'a reference of another organisation', 'an old role-skill row of another organisation', 'a skill of another organisation',
            'a rating of another organisation', 'a level of another organisation', 'an old matrix row of another organisation'];
        $needs = [0 => ['competency', ['id', 'sub_institute_id']], 4 => ['competency_kasba_rating', ['id', 'sub_institute_id']], 5 => ['competency_proficiency_levels', ['id', 'sub_institute_id']],
            6 => ['s_skill_matrix', ['id', 'sub_institute_id']]];
        $lines = [];
        foreach ($sql as $i => $statement) {
            if (isset($needs[$i]) && ! CompetencyTaxonomy::hasColumns($needs[$i][0], $needs[$i][1])) {
                continue;
            }
            $rows = DB::select($statement);
            if ($rows !== []) {
                $lines[] = count($rows) . " map rows point at {$names[$i]}; first map ids " . collect($rows)->pluck('id')->implode(', ');
            }
        }

        return $lines === [] ? self::result('R9', 'ok', ['no map row crosses an organisation']) : self::result('R9', 'fail', $lines);
    }

    /** @param list<string> $lines */
    private static function result(string $id, string $status, array $lines): array
    {
        return ['id' => $id, 'title' => self::TITLES[$id], 'status' => $status, 'lines' => $lines];
    }

    // ------------------------------------------------------------------ sqlite (the PHPUnit database) has no CRC32 and no CONCAT_WS: give it the two, so the very same statement runs there

    private static function sqliteFunctions(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            return;
        }
        $pdo = DB::connection()->getPdo();
        // handed back as TEXT: the sqlite driver returns a PHP integer as a signed 32-bit one, and a CRC32 is up to 4,294,967,295 (SUM() turns the text back into a number)
        $pdo->sqliteCreateFunction('CRC32', fn ($value) => (string) crc32((string) $value), 1);
        $pdo->sqliteCreateFunction('CONCAT_WS', fn ($separator, ...$parts) => implode((string) $separator, array_filter($parts, fn ($p) => $p !== null)), -1);
    }
}
