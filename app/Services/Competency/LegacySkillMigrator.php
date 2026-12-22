<?php

namespace App\Services\Competency;

use Illuminate\Support\Facades\DB;

/**
 * THE STEPS OF THE LEGACY SKILL MIGRATION that L1-A builds (L1; audit part 5; 7 Dec 2026). The rules; the command `legacy-skills:migrate` is only its mouth.
 *
 *   M2  the shared platform CATALOGUE (`master_skills`, `s_jobrole`) -> one map row each under organisation 0, with the framework letter (S Singapore Skills Framework, O O*NET, E ESCO), the code and the sector.
 *       Nothing new is made from the catalogue: it stays the platform reference and adoption stays the only path into an organisation (consent rule).
 *   M3  the PROVENANCE STAMP of every alive skill of an organisation (`s_users_skills`): a map row saying which catalogue skill it came from. The skill row IS the item: it stays where it is, no copy.
 *       The origin is the catalogue id the adoption recorded (`catalogue_skill_id`), else the exact code; ESCO has no code and a code of the organisation's own is not provenance.
 *   M5  the OLD ROLE-SKILL ROWS (`s_user_skill_jobrole`) -> `role_skill_reference`, a NON-ENFORCING reference (owner decision 1: the engine does not read it; HR promotes a row per role later). One reference per
 *       (role, skill) at the highest level any old row gave; EVERY old row gets its own map row, so nothing is lost; a row that cannot be placed is HELD with its reason (LegacySkillResolver), never guessed.
 *
 * IDEMPOTENT: the map's unique key is the idempotency key. A key that is there is left alone, EXCEPT a HELD row, which is looked at again (its cause may have been fixed: the skill was adopted); it is updated
 * only when its outcome changed. A migrated row is never changed by a later run. NOTHING LEGACY IS WRITTEN: only SELECT statements are sent to the old tables.
 *
 * TENANT ISOLATION: every read carries the organisation, the resolver is built from that organisation's skills and roles alone, and every row written carries it.
 *
 * plan() sends SELECT statements only and works while the two new tables are not there yet (then nothing is recorded). apply() writes ONE organisation and step in ONE transaction; rollback() takes exactly one
 * run back and leaves what a person has built on since (a promoted reference, a reference a later run attached rows to).
 */
final class LegacySkillMigrator
{
    public const FORMAT = 'legacy-skills-migrate/1';

    public const STEPS = ['M2', 'M3', 'M4', 'M5', 'M6', 'M7'];

    private const ROLE_SKILL_TABLE = 's_user_skill_jobrole';

    private const SKILL_TABLE = 's_users_skills';

    /** step => the map entity it writes */
    private const ENTITY = ['M2' => LegacySkillMap::ENTITY_CATALOGUE_REF, 'M3' => LegacySkillMap::ENTITY_SKILL_ITEM, 'M5' => LegacySkillMap::ENTITY_ROLE_SKILL];

    /** The steps of track L1-B: each is its own class (the rules of a wrapper, a rating and a level text are not the rules of a reference). */
    private const L1B_STEPS = ['M4', 'M6', 'M7'];

    // ------------------------------------------------------------------ what there is to look at

    /** The organisations that have old role-skill rows or alive skills, for the dry run of every organisation. @return list<int> */
    public static function tenantsWithLegacyRows(): array
    {
        $ids = DB::table(self::ROLE_SKILL_TABLE)->whereNotNull('sub_institute_id')->distinct()->pluck('sub_institute_id')
            ->merge(DB::table(self::SKILL_TABLE)->whereNull('deleted_at')->whereNotNull('sub_institute_id')->distinct()->pluck('sub_institute_id'));

        return $ids->map(fn ($v) => (int) $v)->filter(fn ($v) => $v > 0)->unique()->sort()->values()->all();
    }

    /**
     * What one step would do for one organisation. SELECT only. The shape every step shares: step, tenant, legacy_rows, counts (what each old row is), writes (what a run would write: map_new, map_updated,
     * refs_new, refs_raised, unchanged), held (legacy id => reason, M5) and work (what apply() needs).
     *
     * @return array<string, mixed>
     */
    public static function plan(string $step, int $tenant, array $context = []): array
    {
        return match ($step) {
            'M2' => self::planCatalogue(),
            'M3' => self::planSkillItems($tenant),
            'M4' => LegacySkillWrapperStep::plan($tenant, $context),
            'M5' => self::planRoleSkills($tenant),
            'M6' => LegacySkillRatings::plan($tenant, $context),
            'M7' => LegacySkillLevelText::plan($tenant, $context),
            default => throw new \InvalidArgumentException("Unknown step {$step}."),
        };
    }

    /**
     * The plan of a step that cannot run on this connection (a table it reads is not there): it says why, writes nothing and counts nothing.
     *
     * @return array<string, mixed>
     */
    public static function notApplicable(string $step, int $tenant, string $why): array
    {
        return [
            'step' => $step, 'tenant' => $tenant, 'legacy_rows' => 0, 'counts' => [], 'held' => [], 'na' => $why, 'writes' => self::writes([]),
            'work' => ['map_new' => [], 'map_update' => [], 'refs_new' => [], 'refs_raise' => [], 'refs_existing' => [], 'items' => [], 'skills' => []],
        ];
    }

    /**
     * What a plan writes, with every kind of write present (0 when the step does not write that kind). The first five are the keys of M2, M3 and M5; the others belong to M4, M6 and M7.
     *
     * @param  array<string, int>  $values
     * @return array<string, int>
     */
    public static function writes(array $values): array
    {
        return array_merge([
            'map_new' => 0, 'map_updated' => 0, 'refs_new' => 0, 'refs_raised' => 0, 'wrappers_new' => 0, 'details_new' => 0, 'details_filled' => 0, 'ratings_new' => 0, 'levels_new' => 0, 'unchanged' => 0,
        ], $values);
    }

    // ------------------------------------------------------------------ M2

    /** @return array<string, mixed> */
    private static function planCatalogue(): array
    {
        $new = [];
        $counts = [];
        $total = 0;
        $unchanged = 0;
        foreach ([['master_skills', 'skill_type', 'skill_code', null], ['s_jobrole', 'type', 'code', 'sector']] as [$table, $typeColumn, $codeColumn, $sectorColumn]) {
            $existing = LegacySkillMap::existing(0, LegacySkillMap::ENTITY_CATALOGUE_REF, $table);
            $counts[$table] = ['rows' => 0, 'S' => 0, 'O' => 0, 'E' => 0, 'other' => 0];
            $columns = array_values(array_filter(['id', $typeColumn, $codeColumn, $sectorColumn]));
            foreach (DB::table($table)->orderBy('id')->get($columns) as $row) {
                $total++;
                $counts[$table]['rows']++;
                $framework = self::framework($row->{$typeColumn} ?? null);
                $counts[$table][$framework ?? 'other']++;
                if (isset($existing[(int) $row->id])) {
                    $unchanged++;
                    continue;
                }
                $new[] = ['row' => [
                    'sub_institute_id' => 0, 'entity' => LegacySkillMap::ENTITY_CATALOGUE_REF, 'legacy_table' => $table, 'legacy_id' => (int) $row->id,
                    'source_framework' => $framework, 'source_code' => self::code($row->{$codeColumn} ?? null),
                    'source_sector' => $sectorColumn !== null ? self::text($row->{$sectorColumn} ?? null, 191) : null, 'catalogue_id' => (int) $row->id,
                ], 'key' => null];
            }
        }

        return [
            'step' => 'M2', 'tenant' => 0, 'legacy_rows' => $total, 'counts' => $counts, 'held' => [],
            'writes' => ['map_new' => count($new), 'map_updated' => 0, 'refs_new' => 0, 'refs_raised' => 0, 'unchanged' => $unchanged],
            'work' => ['map_new' => $new, 'map_update' => [], 'refs_new' => [], 'refs_raise' => [], 'refs_existing' => []],
        ];
    }

    // ------------------------------------------------------------------ M3

    /** @return array<string, mixed> */
    private static function planSkillItems(int $tenant): array
    {
        [$byId, $byCode] = self::catalogue();
        $skills = DB::table(self::SKILL_TABLE)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->orderBy('id')->get(['id', 'skill_code', 'catalogue_skill_id']);
        $existing = LegacySkillMap::existing($tenant, LegacySkillMap::ENTITY_SKILL_ITEM, self::SKILL_TABLE);

        $counts = ['stamped' => 0, 'S' => 0, 'O' => 0, 'E' => 0, 'other' => 0, LegacySkillMap::NO_CODE => 0, LegacySkillMap::CODE_NOT_IN_CATALOGUE => 0];
        $new = [];
        $update = [];
        $unchanged = 0;
        foreach ($skills as $skill) {
            $id = (int) $skill->id;
            $hit = null;
            if ((int) $skill->catalogue_skill_id > 0 && isset($byId[(int) $skill->catalogue_skill_id])) {
                $hit = $byId[(int) $skill->catalogue_skill_id];
            } elseif (($fold = LegacySkillResolver::fold($skill->skill_code)) !== '' && isset($byCode[$fold])) {
                $hit = $byCode[$fold];
            }
            $reason = $hit !== null ? null : (LegacySkillResolver::fold($skill->skill_code) === '' ? LegacySkillMap::NO_CODE : LegacySkillMap::CODE_NOT_IN_CATALOGUE);
            if ($hit !== null) {
                $counts['stamped']++;
                $counts[$hit['framework'] ?? 'other']++;
            } else {
                $counts[$reason]++;
            }

            $planned = [
                'skip_reason' => $reason, 'source_framework' => $hit['framework'] ?? null, 'source_code' => $hit['code'] ?? null, 'catalogue_id' => $hit['id'] ?? null,
            ];
            $row = [
                'sub_institute_id' => $tenant, 'entity' => LegacySkillMap::ENTITY_SKILL_ITEM, 'legacy_table' => self::SKILL_TABLE, 'legacy_id' => $id,
                'new_table' => self::SKILL_TABLE, 'new_id' => $id,
            ] + $planned + ['source_sector' => null, 'legacy_level' => null];

            $was = $existing[$id] ?? null;
            if ($was === null) {
                $new[] = ['row' => $row, 'key' => null];
            } elseif ($was->skip_reason !== null && self::differs($planned, $was)) {
                $update[] = ['id' => (int) $was->id, 'before' => (array) $was, 'values' => $planned, 'key' => null];
            } else {
                $unchanged++;
            }
        }

        return [
            'step' => 'M3', 'tenant' => $tenant, 'legacy_rows' => $skills->count(), 'counts' => $counts, 'held' => [],
            'writes' => ['map_new' => count($new), 'map_updated' => count($update), 'refs_new' => 0, 'refs_raised' => 0, 'unchanged' => $unchanged],
            'work' => ['map_new' => $new, 'map_update' => $update, 'refs_new' => [], 'refs_raise' => [], 'refs_existing' => []],
        ];
    }

    /**
     * The catalogue's skills: by id, and by folded code (only the ones that have a code).
     *
     * @return array{0: array<int, array{id: int, framework: ?string, code: ?string}>, 1: array<string, array{id: int, framework: ?string, code: ?string}>}
     */
    private static function catalogue(): array
    {
        $byId = [];
        $byCode = [];
        foreach (DB::table('master_skills')->orderBy('id')->get(['id', 'skill_code', 'skill_type']) as $row) {
            $entry = ['id' => (int) $row->id, 'framework' => self::framework($row->skill_type), 'code' => self::code($row->skill_code)];
            $byId[$entry['id']] = $entry;
            $fold = LegacySkillResolver::fold($row->skill_code);
            if ($fold !== '' && ! isset($byCode[$fold])) {
                $byCode[$fold] = $entry;
            }
        }

        return [$byId, $byCode];
    }

    // ------------------------------------------------------------------ M5

    /** @return array<string, mixed> */
    private static function planRoleSkills(int $tenant): array
    {
        $legacy = DB::table(self::ROLE_SKILL_TABLE)->where('sub_institute_id', $tenant)->orderBy('id')
            ->get(['id', 'jobrole_id', 'jobrole', 'skill', 'skill_code', 'type', 'proficiency_level', 'deleted_at']);
        $resolver = new LegacySkillResolver(
            DB::table(self::SKILL_TABLE)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->get(['id', 'title', 'skill_code']),
            DB::table('s_user_jobrole')->where('sub_institute_id', $tenant)->get(['id', 'jobrole', 'deleted_at'])
        );
        $existing = LegacySkillMap::existing($tenant, LegacySkillMap::ENTITY_ROLE_SKILL, self::ROLE_SKILL_TABLE);
        $refs = LegacySkillMap::references($tenant);

        $groups = [];
        $rows = [];
        $held = [];
        $via = ['skill_code' => 0, 'skill_family' => 0, 'skill_title' => 0, 'role_id' => 0, 'role_name' => 0];
        foreach ($legacy as $row) {
            $id = (int) $row->id;
            $framework = self::framework($row->type);
            $code = self::code($row->skill_code);
            $base = ['legacy_level' => null, 'source_framework' => $framework, 'source_code' => $code, 'key' => null, 'reason' => null];

            if ($row->deleted_at !== null) {
                $rows[$id] = ['reason' => LegacySkillMap::HELD_LEGACY_DELETED] + $base;
                continue;
            }
            $role = $resolver->role($row->jobrole_id === null ? null : (int) $row->jobrole_id, $row->jobrole);
            if ($role['reason'] !== null) {
                $rows[$id] = ['reason' => $role['reason']] + $base;
                continue;
            }
            $skill = $resolver->skill($row->skill_code, $row->skill);
            if ($skill['reason'] !== null) {
                $rows[$id] = ['reason' => $skill['reason']] + $base;
                continue;
            }
            $level = LegacySkillResolver::level($row->proficiency_level);
            if ($level['reason'] !== null) {
                $rows[$id] = ['reason' => $level['reason'], 'legacy_level' => $level['legacy_level']] + $base;
                continue;
            }

            $via['role_' . $role['via']]++;
            $via['skill_' . ($skill['via'] === 'code' ? 'code' : ($skill['via'] === 'family' ? 'family' : 'title'))]++;
            $key = $role['id'] . '|' . $skill['id'];
            $rows[$id] = ['key' => $key, 'legacy_level' => $level['legacy_level']] + $base;
            if (! isset($groups[$key])) {
                $groups[$key] = ['jobrole_id' => $role['id'], 'skill_item_id' => $skill['id'], 'level' => 0, 'row' => $id, 'framework' => null, 'code' => null];
            }
            if ($level['level'] > $groups[$key]['level']) {   // the first (lowest id) row at the highest level supplies the reference
                $groups[$key]['level'] = $level['level'];
                $groups[$key]['row'] = $id;
                $groups[$key]['framework'] = $framework;
                $groups[$key]['code'] = $code;
            }
        }

        $legacyRows = $legacy->count();
        unset($legacy, $resolver); // organisation 1 has 50,230 old rows: let go of what is no longer needed before the plan is built

        $counts = ['refs' => count($groups), 'collapsed' => 0, 'six' => 0, 'held' => [], 'via' => $via];
        $migrated = 0;
        foreach ($rows as $id => $info) {
            if ($info['reason'] !== null) {
                $counts['held'][$info['reason']] = ($counts['held'][$info['reason']] ?? 0) + 1;
                $held[$id] = $info['reason'];
            } else {
                $migrated++;
                $counts['six'] += $info['legacy_level'] === '6' ? 1 : 0;
            }
        }
        $counts['collapsed'] = $migrated - count($groups);
        ksort($counts['held']);

        // what a run would write, against what is recorded already
        $new = [];
        $update = [];
        $unchanged = 0;
        foreach ($rows as $id => $info) {
            $values = [
                'new_table' => $info['key'] !== null ? LegacySkillMap::REFERENCE : null, 'new_id' => null, 'skip_reason' => $info['reason'], 'source_framework' => $info['source_framework'],
                'source_code' => $info['source_code'], 'legacy_level' => $info['legacy_level'],
            ];
            $was = $existing[$id] ?? null;
            if ($was === null) {
                $new[] = ['row' => ['sub_institute_id' => $tenant, 'entity' => LegacySkillMap::ENTITY_ROLE_SKILL, 'legacy_table' => self::ROLE_SKILL_TABLE, 'legacy_id' => $id,
                    'source_sector' => null, 'catalogue_id' => null] + $values, 'key' => $info['key']];
            } elseif ($was->skip_reason !== null && ($info['key'] !== null || $was->skip_reason !== $info['reason'])) {
                $update[] = ['id' => (int) $was->id, 'before' => (array) $was, 'values' => $values, 'key' => $info['key']];
            } else {
                $unchanged++;
            }
        }

        $newRefs = [];
        $raise = [];
        foreach ($groups as $key => $group) {
            $ref = $refs[$key] ?? null;
            if ($ref === null) {
                $newRefs[$key] = ['jobrole_id' => $group['jobrole_id'], 'skill_item_id' => $group['skill_item_id'], 'required_level' => $group['level'],
                    'source_framework' => $group['framework'], 'source_code' => $group['code'], 'legacy_row_id' => $group['row']];
            } elseif ($ref->competency_id === null && $group['level'] > (int) $ref->required_level) {
                $raise[] = ['id' => (int) $ref->id, 'from' => (int) $ref->required_level, 'to' => $group['level']];
            }
        }

        return [
            'step' => 'M5', 'tenant' => $tenant, 'legacy_rows' => $legacyRows, 'counts' => $counts, 'held' => $held,
            'writes' => ['map_new' => count($new), 'map_updated' => count($update), 'refs_new' => count($newRefs), 'refs_raised' => count($raise), 'unchanged' => $unchanged],
            'work' => ['map_new' => $new, 'map_update' => $update, 'refs_new' => $newRefs, 'refs_raise' => $raise, 'refs_existing' => array_map(fn ($r) => (int) $r->id, $refs)],
        ];
    }

    // ------------------------------------------------------------------ the before-image and the apply

    /**
     * What a run would change that already exists: the held map rows it would update and the references it would raise. The command saves this BEFORE it writes.
     *
     * @param  array<string, mixed>  $plan
     * @return array{updated_map: list<array<string, mixed>>, raised_refs: list<array<string, int>>}
     */
    public static function beforeImage(array $plan): array
    {
        if (in_array($plan['step'], self::L1B_STEPS, true)) {
            return ['updated_map' => array_values(array_map(fn ($u) => $u['before'], array_merge(array_values($plan['work']['map_update'] ?? []), array_filter($plan['work']['items'] ?? [], fn ($i) => ($i['mode'] ?? '') === 'update')))), 'raised_refs' => []];
        }

        return [
            'updated_map' => array_map(fn ($u) => $u['before'], $plan['work']['map_update']),
            'raised_refs' => $plan['work']['refs_raise'],
        ];
    }

    /** Does the plan have anything to write? */
    public static function hasWork(array $plan): bool
    {
        $w = $plan['writes'];
        unset($w['unchanged']);

        return array_sum($w) > 0;
    }

    /**
     * Write what the plan says for ONE organisation and step, in ONE transaction. Returns the counts written (and, for the summary, the before-image).
     *
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    public static function apply(array $plan, string $runId): array
    {
        $tenant = (int) $plan['tenant'];
        $work = $plan['work'];

        if ($plan['step'] === 'M4') {
            return LegacySkillWrapperStep::apply($plan, $runId);
        }
        if ($plan['step'] === 'M6') {
            return LegacySkillRatings::apply($plan, $runId);
        }
        if ($plan['step'] === 'M7') {
            return LegacySkillLevelText::apply($plan, $runId);
        }

        return DB::transaction(function () use ($plan, $runId, $tenant, $work) {
            $refIds = $work['refs_existing'];
            if ($work['refs_new'] !== []) {
                $rows = [];
                foreach ($work['refs_new'] as $ref) {
                    $rows[] = $ref + ['sub_institute_id' => $tenant, 'run_id' => $runId];
                }
                LegacySkillMap::insertReferences($rows);
                foreach (DB::table(LegacySkillMap::REFERENCE)->where('sub_institute_id', $tenant)->where('run_id', $runId)->get(['id', 'jobrole_id', 'skill_item_id']) as $ref) {
                    $refIds[(int) $ref->jobrole_id . '|' . (int) $ref->skill_item_id] = (int) $ref->id;
                }
            }
            foreach ($work['refs_raise'] as $raise) {
                DB::table(LegacySkillMap::REFERENCE)->where('id', $raise['id'])->where('sub_institute_id', $tenant)->update(['required_level' => $raise['to'], 'updated_at' => now()]);
            }

            $rows = [];
            foreach ($work['map_new'] as $item) {
                $row = $item['row'];
                if ($item['key'] !== null) {
                    $row['new_id'] = $refIds[$item['key']];
                }
                $rows[] = $row + ['run_id' => $runId];
            }
            LegacySkillMap::insertMany($rows);

            foreach ($work['map_update'] as $update) {
                $values = $update['values'];
                if ($update['key'] !== null) {
                    $values['new_id'] = $refIds[$update['key']];
                }
                DB::table(LegacySkillMap::MAP)->where('id', $update['id'])->where('sub_institute_id', $tenant)->update($values + ['run_id' => $runId, 'updated_at' => now()]);
            }

            $w = $plan['writes'];
            if ($tenant > 0 && self::hasWork($plan)) {
                self::audit(
                    $tenant,
                    'legacy_skills_migrated',
                    'Legacy skill migration ' . $plan['step'] . ': ' . $w['map_new'] . ' recorded, ' . $w['map_updated'] . ' updated' . ($plan['step'] === 'M5' ? ', ' . $w['refs_new'] . ' references created, ' . $w['refs_raised'] . ' raised' : '')
                        . '. Run ' . $runId . '. The old tables were not changed.'
                );
            }

            return ['step' => $plan['step'], 'tenant' => $tenant, 'run_id' => $runId, 'map_new' => $w['map_new'], 'map_updated' => $w['map_updated'], 'refs_new' => $w['refs_new'],
                'refs_raised' => $w['refs_raised']] + self::beforeImage($plan);
        });
    }

    // ------------------------------------------------------------------ rollback

    /**
     * Take ONE run of ONE organisation and step back. Everything the run recorded goes, EXCEPT what a person or a later run has built on: a reference that was promoted to a requirement (and the map rows that
     * explain it), a reference that rows of another run point at, a map row another run has changed since. A held row the run only UPDATED goes back to what it was. $execute false only counts.
     *
     * @param  array<string, mixed>  $entry  one run of the summary: run_id, step, tenant, updated_map, raised_refs
     * @return array<string, mixed>
     */
    public static function rollback(array $entry, bool $execute): array
    {
        $tenant = (int) $entry['tenant'];
        $run = (string) $entry['run_id'];
        $step = (string) $entry['step'];

        if ($step === 'M4') {
            return LegacySkillWrapperStep::rollback($entry, $execute);
        }
        if ($step === 'M6') {
            return LegacySkillRatings::rollback($entry, $execute);
        }
        if ($step === 'M7') {
            return LegacySkillLevelText::rollback($entry, $execute);
        }
        $entity = self::ENTITY[$step];

        $work = function () use ($entry, $tenant, $run, $step, $entity, $execute): array {
            $restore = [];
            foreach ((array) ($entry['updated_map'] ?? []) as $before) {
                $restore[(int) $before['id']] = $before;
            }

            $keepRef = [];
            $removeRef = [];
            if ($step === 'M5') {
                $others = DB::table(LegacySkillMap::MAP)->where('sub_institute_id', $tenant)->where('entity', $entity)->where('new_table', LegacySkillMap::REFERENCE)->where('run_id', '<>', $run)
                    ->pluck('new_id')->map(fn ($v) => (int) $v)->flip()->all();
                foreach (DB::table(LegacySkillMap::REFERENCE)->where('sub_institute_id', $tenant)->where('run_id', $run)->get(['id', 'competency_id']) as $ref) {
                    if ($ref->competency_id !== null || isset($others[(int) $ref->id])) {
                        $keepRef[(int) $ref->id] = true;
                    } else {
                        $removeRef[] = (int) $ref->id;
                    }
                }
            }

            $removeMap = [];
            $restoreMap = [];
            $keptMap = 0;
            foreach (DB::table(LegacySkillMap::MAP)->where('sub_institute_id', $tenant)->where('entity', $entity)->where('run_id', $run)->get(['id', 'new_table', 'new_id']) as $row) {
                $id = (int) $row->id;
                if (isset($restore[$id])) {
                    $restoreMap[] = $id;
                } elseif ($row->new_table === LegacySkillMap::REFERENCE && isset($keepRef[(int) $row->new_id])) {
                    $keptMap++;
                } else {
                    $removeMap[] = $id;
                }
            }

            $restoreLevels = 0;
            $keptLevels = 0;
            $levelWork = [];
            foreach ((array) ($entry['raised_refs'] ?? []) as $raise) {
                $ref = DB::table(LegacySkillMap::REFERENCE)->where('id', (int) $raise['id'])->where('sub_institute_id', $tenant)->first(['id', 'required_level', 'competency_id']);
                if ($ref !== null && $ref->competency_id === null && (int) $ref->required_level === (int) $raise['to']) {
                    $restoreLevels++;
                    $levelWork[] = $raise;
                } else {
                    $keptLevels++;
                }
            }

            if ($execute) {
                foreach ($restoreMap as $id) {
                    $before = $restore[$id];
                    DB::table(LegacySkillMap::MAP)->where('id', $id)->where('sub_institute_id', $tenant)->update([
                        'new_table' => $before['new_table'], 'new_id' => $before['new_id'], 'skip_reason' => $before['skip_reason'], 'source_framework' => $before['source_framework'],
                        'source_code' => $before['source_code'], 'catalogue_id' => $before['catalogue_id'], 'legacy_level' => $before['legacy_level'], 'run_id' => $before['run_id'], 'updated_at' => now(),
                    ]);
                }
                foreach (array_chunk($removeMap, 400) as $chunk) {
                    DB::table(LegacySkillMap::MAP)->where('sub_institute_id', $tenant)->where('run_id', $run)->whereIn('id', $chunk)->delete();
                }
                foreach (array_chunk($removeRef, 400) as $chunk) {
                    DB::table(LegacySkillMap::REFERENCE)->where('sub_institute_id', $tenant)->where('run_id', $run)->whereNull('competency_id')->whereIn('id', $chunk)->delete();
                }
                foreach ($levelWork as $raise) {
                    DB::table(LegacySkillMap::REFERENCE)->where('id', (int) $raise['id'])->where('sub_institute_id', $tenant)->update(['required_level' => (int) $raise['from'], 'updated_at' => now()]);
                }
                if ($tenant > 0 && ($removeMap !== [] || $removeRef !== [] || $restoreMap !== [] || $levelWork !== [])) {
                    self::audit(
                        $tenant,
                        'legacy_skills_rolled_back',
                        'Took back legacy skill migration ' . $step . ' (run ' . $run . '): ' . count($removeMap) . ' map rows and ' . count($removeRef) . ' references removed, ' . count($restoreMap) . ' held rows put back, '
                            . count($levelWork) . ' levels restored; ' . ($keptMap + count($keepRef) + $keptLevels) . ' kept because a person or a later run has built on them. The old tables were not changed.'
                    );
                }
            }

            return ['step' => $step, 'tenant' => $tenant, 'run_id' => $run, 'removed_map' => count($removeMap), 'restored_map' => count($restoreMap), 'kept_map' => $keptMap,
                'removed_refs' => count($removeRef), 'kept_refs' => count($keepRef), 'restored_levels' => $restoreLevels, 'kept_levels' => $keptLevels];
        };

        return $execute ? DB::transaction($work) : $work();
    }

    // ------------------------------------------------------------------ small helpers

    /** The framework letter of a catalogue or old row: S, O or E, else null. */
    private static function framework(mixed $type): ?string
    {
        $letter = strtoupper(trim((string) $type));

        return in_array($letter, ['S', 'O', 'E'], true) ? $letter : null;
    }

    /** A code to keep as provenance: trimmed, at most 64 characters (the column), null when empty. */
    private static function code(mixed $code): ?string
    {
        return self::text($code, 64);
    }

    private static function text(mixed $text, int $max): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    /** @param array<string, mixed> $planned */
    private static function differs(array $planned, object $was): bool
    {
        foreach (['skip_reason', 'source_framework', 'source_code', 'catalogue_id'] as $column) {
            if (($planned[$column] === null ? null : (string) $planned[$column]) !== ($was->{$column} === null ? null : (string) $was->{$column})) {
                return true;
            }
        }

        return false;
    }

    /** The audit row of a run. No person did it: the actor is empty, which the audit centre shows as System. */
    public static function audit(int $sid, string $action, string $description): void
    {
        if (! CompetencyTaxonomy::hasColumns('s_competency_activity_log', ['sub_institute_id', 'action', 'description', 'subject_type', 'subject_name', 'created_at', 'updated_at'])) {
            return;
        }

        DB::table('s_competency_activity_log')->insert([
            'sub_institute_id' => $sid,
            'user_id'          => null,
            'actor_name'       => null,
            'action'           => $action,
            'description'      => $description,
            'subject_type'     => 'legacy_skill_migration',
            'subject_id'       => null,
            'subject_name'     => 'Legacy skill migration',
            'changes'          => null,
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);
    }
}
