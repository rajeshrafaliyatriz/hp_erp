<?php

namespace App\Services\Competency;

use App\Support\Competency\ProficiencyDescriptions;
use Illuminate\Support\Facades\DB;

/**
 * STEP M7 OF THE LEGACY SKILL MIGRATION: the old LEVEL TEXT becomes the description of a level of the wrapper competency (L1, track L1-B; 7 Dec 2026). Audit part 3, the `s_skill_knowledge_ability` row.
 *
 * WHERE THE TEXT IS. `s_skill_knowledge_ability` holds one statement per skill and level (168,538 rows, 9,053 skill-level groups): the level's own description in `proficiency_description` (repeated
 * on every row of the group) and one statement in `classification_item` (knowledge, ability, attitude or behaviour). `s_proficiency_levels` holds a description per skill and level for 157 skills, and
 * `s_user_skill_application` an application text. All three are read, for the skills the migration has a wrapper for (made or reused by M4), and for those only.
 *
 * WHAT IS WRITTEN: one `competency_proficiency_levels` row per skill and level 1-5 that has EXACTLY ONE description:
 *   - descriptor = that description, at most 500 characters COUNTED AS CHARACTERS (the limit the screens enforce, ProficiencyDescriptions::LIMIT); the levels table is the fallback when the statements
 *     carry none;
 *   - indicators = the statements, one per line with a kind prefix (Knowledge, Ability, Attitude, Behaviour), then the application text: "Application: ...".
 *
 * WHAT IS HELD, WITH ITS REASON, AND WRITES NOTHING (so the rating screens keep showing the organisation's own wording for that level):
 *   descriptor_conflict   several DIFFERENT descriptions for one level (18 % of the real groups: the sector variants of the source framework). Never a choice between two.
 *   descriptor_too_long   over 500 characters. Never cut: a text cut in the middle of a sentence reads as the author's own words.
 *   no_descriptor         statements or an application text but no description at all.
 *   level_out_of_scale    level 6: the scale of the new model has five.
 *   level_text            the words Basic / Intermediate / Advanced, or no level.
 *   level_exists          somebody already wrote that level of the competency: NEVER overwritten.
 *
 * Another organisation's rows are never read (every read carries the organisation). The old tables are only read. The map (`level_text`): (organisation, the table of the group's first row, that
 * row's id) -> the level row, or the reason.
 */
final class LegacySkillLevelText
{
    public const LEGACY_TABLE = 's_skill_knowledge_ability';

    private const KIND_ORDER = ['knowledge' => 'Knowledge', 'ability' => 'Ability', 'attitude' => 'Attitude', 'behaviour' => 'Behaviour'];

    public static function available(): bool
    {
        return CompetencyTaxonomy::hasColumns('competency_proficiency_levels', ['id', 'sub_institute_id', 'competency_id', 'level', 'descriptor', 'indicators', 'created_by', 'updated_by', 'created_at', 'updated_at'])
            && CompetencyTaxonomy::hasColumns(self::LEGACY_TABLE, ['id', 'skill_id', 'proficiency_level', 'proficiency_description', 'classification', 'classification_item', 'sub_institute_id', 'deleted_at'])
            && CompetencyTaxonomy::hasColumns('s_users_skills', ['id', 'title', 'sub_institute_id'])
            && LegacySkillWrappers::available();
    }

    /**
     * @param  array<string, mixed>  $context  wrapper_skills: the skills M4 will have a wrapper for in this same invocation
     * @return array<string, mixed>
     */
    public static function plan(int $tenant, array $context = []): array
    {
        if ($tenant <= 0) {
            return LegacySkillMigrator::notApplicable('M7', $tenant, 'level text belongs to an organisation');
        }
        if (! self::available()) {
            return LegacySkillMigrator::notApplicable('M7', $tenant, 'it needs competency_proficiency_levels, s_skill_knowledge_ability and the competency tables, and one of them is not on this connection');
        }

        $skillIds = DB::table(LegacySkillMap::MAP)->where('sub_institute_id', $tenant)->where('entity', LegacySkillMap::ENTITY_SKILL_COMPETENCY)->whereNotNull('new_id')->pluck('legacy_id')->map(fn ($v) => (int) $v)->all();
        $skillIds = array_values(array_unique(array_merge($skillIds, array_map('intval', (array) ($context['wrapper_skills'] ?? [])))));
        sort($skillIds);

        $groups = self::groups($tenant, $skillIds);
        $wrappers = LegacySkillWrappers::resolve($tenant, $skillIds);
        $levelsHeld = self::existingLevels($tenant, array_values(array_filter(array_map(fn ($w) => $w['competency_id'], $wrappers))));
        $existing = [];
        foreach ([self::LEGACY_TABLE, 's_proficiency_levels', 's_user_skill_application'] as $table) {
            foreach (LegacySkillMap::existing($tenant, LegacySkillMap::ENTITY_LEVEL_TEXT, $table) as $legacyId => $row) {
                $existing[$table . '|' . $legacyId] = $row;
            }
        }

        $counts = ['levels' => 0, 'before' => 0, 'held' => []];
        $held = [];
        $items = [];
        $unchanged = 0;
        $mapNew = 0;
        $mapUpdated = 0;
        $levelsNew = 0;

        foreach ($groups as $g) {
            $key = $g['table'] . '|' . $g['first_id'];
            $was = $existing[$key] ?? null;
            if ($was !== null && $was->skip_reason === null) {
                $counts['before']++;
                $unchanged++;
                continue;
            }

            $reason = $g['reason'];
            $wrapper = $wrappers[$g['skill']] ?? null;
            if ($reason === null && $g['level'] !== null) {
                if ($wrapper !== null && $wrapper['competency_id'] !== null && isset($levelsHeld[$wrapper['competency_id']][$g['level']])) {
                    $reason = LegacySkillMap::HELD_LEVEL_EXISTS;
                }
            }

            if ($reason !== null) {
                $counts['held'][$reason] = ($counts['held'][$reason] ?? 0) + 1;
                $held[$key] = $reason;
            } else {
                $counts['levels']++;
                $levelsNew++;
            }

            $base = ['sub_institute_id' => $tenant, 'entity' => LegacySkillMap::ENTITY_LEVEL_TEXT, 'legacy_table' => $g['table'], 'legacy_id' => $g['first_id'], 'legacy_level' => $g['legacy_level']];
            $write = $reason === null ? ['skill' => $g['skill'], 'level' => $g['level'], 'descriptor' => $g['descriptor'], 'indicators' => $g['indicators']] : null;
            if ($was === null) {
                $mapNew++;
                $items[] = ['mode' => 'new', 'map' => $base, 'reason' => $reason, 'write' => $write];
            } elseif ($reason === null || $was->skip_reason !== $reason) {
                $mapUpdated++;
                $items[] = ['mode' => 'update', 'map_id' => (int) $was->id, 'before' => (array) $was, 'map' => $base, 'reason' => $reason, 'write' => $write];
            } else {
                $unchanged++;
            }
        }
        ksort($counts['held']);

        return [
            'step' => 'M7', 'tenant' => $tenant, 'legacy_rows' => count($groups), 'counts' => $counts, 'held' => $held,
            'writes' => LegacySkillMigrator::writes(['map_new' => $mapNew, 'map_updated' => $mapUpdated, 'levels_new' => $levelsNew, 'unchanged' => $unchanged]),
            'work' => ['items' => $items],
        ];
    }

    /**
     * The level rows that exist for these competencies: competency id => [level => true].
     *
     * @param  list<int>  $competencyIds
     * @return array<int, array<int, bool>>
     */
    private static function existingLevels(int $tenant, array $competencyIds): array
    {
        $out = [];
        foreach (array_chunk($competencyIds, 400) as $chunk) {
            foreach (DB::table('competency_proficiency_levels')->whereIn('competency_id', $chunk)->get(['competency_id', 'level']) as $row) {
                $out[(int) $row->competency_id][(int) $row->level] = true;
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ the groups (SELECT only)

    /**
     * One entry per (skill, level) with old text, in the order skill, level, with the verdict that needs nothing but the text itself.
     *
     * @param  list<int>  $skillIds
     * @return list<array{skill: int, level: ?int, table: string, first_id: int, legacy_level: ?string, reason: ?string, descriptor: ?string, indicators: ?string}>
     */
    private static function groups(int $tenant, array $skillIds): array
    {
        if ($skillIds === []) {
            return [];
        }

        $titles = [];
        foreach (array_chunk($skillIds, 400) as $chunk) {
            foreach (DB::table('s_users_skills')->where('sub_institute_id', $tenant)->whereIn('id', $chunk)->get(['id', 'title']) as $skill) {
                $titles[LegacySkillResolver::fold($skill->title)][] = (int) $skill->id;
            }
        }

        /** @var array<string, array{skill: int, key: string, ka: list<object>, pl: list<object>, app: list<object>}> $by */
        $by = [];
        $touch = function (int $skill, mixed $level) use (&$by): string {
            $key = self::levelKey($level);
            $id = $skill . '|' . $key;
            $by[$id] ??= ['skill' => $skill, 'key' => $key, 'ka' => [], 'pl' => [], 'app' => []];

            return $id;
        };

        foreach (array_chunk($skillIds, 400) as $chunk) {
            foreach (DB::table(self::LEGACY_TABLE)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->whereIn('skill_id', $chunk)->orderBy('id')
                ->get(['id', 'skill_id', 'proficiency_level', 'proficiency_description', 'classification', 'classification_item']) as $row) {
                $by[$touch((int) $row->skill_id, $row->proficiency_level)]['ka'][] = $row;
            }
            if (CompetencyTaxonomy::hasColumns('s_proficiency_levels', ['id', 'skill_id', 'proficiency_level', 'description', 'sub_institute_id', 'deleted_at'])) {
                foreach (DB::table('s_proficiency_levels')->whereNull('deleted_at')->whereIn('skill_id', $chunk)->where(function ($q) use ($tenant) {
                    $q->whereNull('sub_institute_id')->orWhere('sub_institute_id', $tenant);
                })->orderBy('id')->get(['id', 'skill_id', 'proficiency_level', 'description']) as $row) {
                    $by[$touch((int) $row->skill_id, $row->proficiency_level)]['pl'][] = $row;
                }
            }
        }
        if (CompetencyTaxonomy::hasColumns('s_user_skill_application', ['id', 'skill', 'skill_id', 'proficiency_level', 'application', 'sub_institute_id', 'deleted_at'])) {
            $wanted = array_flip($skillIds);
            foreach (DB::table('s_user_skill_application')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->orderBy('id')->get(['id', 'skill', 'skill_id', 'proficiency_level', 'application']) as $row) {
                $ids = (int) $row->skill_id > 0 ? [(int) $row->skill_id] : ($titles[LegacySkillResolver::fold($row->skill)] ?? []);
                foreach ($ids as $skillId) {
                    if (isset($wanted[$skillId])) {
                        $by[$touch($skillId, $row->proficiency_level)]['app'][] = $row;
                    }
                }
            }
        }

        uasort($by, fn ($a, $b) => [$a['skill'], $a['key']] <=> [$b['skill'], $b['key']]);

        $out = [];
        foreach ($by as $g) {
            $out[] = self::judge($g);
        }

        return $out;
    }

    /** "1".."5" as they are, "6", "null" for no level, else the word in lower case. */
    private static function levelKey(mixed $level): string
    {
        $text = trim((string) $level);
        if ($text === '') {
            return 'null';
        }

        return preg_match('/^[1-6]$/', $text) === 1 ? $text : mb_strtolower($text);
    }

    /**
     * The verdict that needs nothing but the text.
     *
     * @param  array{skill: int, key: string, ka: list<object>, pl: list<object>, app: list<object>}  $g
     * @return array{skill: int, level: ?int, table: string, first_id: int, legacy_level: ?string, reason: ?string, descriptor: ?string, indicators: ?string}
     */
    private static function judge(array $g): array
    {
        [$table, $firstId] = $g['ka'] !== [] ? [self::LEGACY_TABLE, (int) $g['ka'][0]->id] : ($g['pl'] !== [] ? ['s_proficiency_levels', (int) $g['pl'][0]->id] : ['s_user_skill_application', (int) $g['app'][0]->id]);
        $out = ['skill' => $g['skill'], 'level' => null, 'table' => $table, 'first_id' => $firstId, 'legacy_level' => null, 'reason' => null, 'descriptor' => null, 'indicators' => null];

        if (preg_match('/^[1-5]$/', $g['key']) !== 1) {
            $out['legacy_level'] = $g['key'] === 'null' ? null : mb_substr($g['key'], 0, 20);
            $out['reason'] = $g['key'] === '6' ? LegacySkillMap::HELD_LEVEL_OUT_OF_SCALE : LegacySkillMap::HELD_LEVEL_TEXT;

            return $out;
        }
        $out['level'] = (int) $g['key'];

        $descriptions = [];
        foreach ($g['ka'] as $row) {
            $text = self::tidy($row->proficiency_description);
            if ($text !== '') {
                $descriptions[$text] = true;
            }
        }
        if ($descriptions === []) {
            foreach ($g['pl'] as $row) {
                $text = self::tidy($row->description);
                if ($text !== '') {
                    $descriptions[$text] = true;
                }
            }
        }

        $lines = [];
        foreach (self::KIND_ORDER as $kind => $label) {
            foreach ($g['ka'] as $row) {
                $item = self::tidy($row->classification_item);
                if ($item !== '' && mb_strtolower(trim((string) $row->classification)) === $kind) {
                    $lines[$label . ': ' . $item] = true;
                }
            }
        }
        foreach ($g['app'] as $row) {
            $text = trim((string) $row->application);
            if ($text !== '') {
                $lines['Application: ' . $text] = true;
            }
        }

        if (count($descriptions) > 1) {
            $out['reason'] = LegacySkillMap::HELD_DESCRIPTOR_CONFLICT;
        } elseif (count($descriptions) === 0) {
            $out['reason'] = LegacySkillMap::HELD_NO_DESCRIPTOR;
        } else {
            $descriptor = (string) array_key_first($descriptions);
            if (mb_strlen($descriptor) > ProficiencyDescriptions::LIMIT) {
                $out['reason'] = LegacySkillMap::HELD_DESCRIPTOR_TOO_LONG;
            } else {
                $out['descriptor'] = $descriptor;
                $out['indicators'] = $lines === [] ? null : implode("\n", array_keys($lines));
            }
        }

        return $out;
    }

    /** Outer spaces off, every run of spaces, tabs and line breaks one space: what a one-line description is compared and stored as. */
    private static function tidy(mixed $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $text));
    }

    // ------------------------------------------------------------------ the apply

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    public static function apply(array $plan, string $runId): array
    {
        $tenant = (int) $plan['tenant'];

        return DB::transaction(function () use ($plan, $runId, $tenant) {
            $skills = [];
            foreach ($plan['work']['items'] as $item) {
                if ($item['write'] !== null) {
                    $skills[$item['write']['skill']] = true;
                }
            }
            $wrappers = LegacySkillWrappers::resolve($tenant, array_keys($skills));
            $held = self::existingLevels($tenant, array_values(array_filter(array_map(fn ($w) => $w['competency_id'], $wrappers))));

            $now = now();
            $inserts = [];
            $verdicts = [];
            foreach ($plan['work']['items'] as $i => $item) {
                $reason = $item['reason'];
                if ($item['write'] !== null) {
                    $w = $wrappers[$item['write']['skill']];
                    if ($w['state'] !== LegacySkillWrappers::STATE_OK) {
                        $reason = LegacySkillMap::HELD_WRAPPER_MISSING;
                    } elseif (isset($held[(int) $w['competency_id']][(int) $item['write']['level']])) {
                        $reason = LegacySkillMap::HELD_LEVEL_EXISTS;
                    } else {
                        $held[(int) $w['competency_id']][(int) $item['write']['level']] = true;
                        $inserts[] = ['sub_institute_id' => $tenant, 'competency_id' => (int) $w['competency_id'], 'level' => (int) $item['write']['level'], 'descriptor' => $item['write']['descriptor'],
                            'indicators' => $item['write']['indicators'], 'created_by' => null, 'updated_by' => null, 'created_at' => $now, 'updated_at' => $now];
                        $verdicts[$i] = [(int) $w['competency_id'], (int) $item['write']['level']];
                    }
                }
                $verdicts[$i] ??= $reason;
            }

            foreach (array_chunk($inserts, 500) as $chunk) {
                DB::table('competency_proficiency_levels')->insert($chunk);
            }
            $ids = [];
            foreach (array_chunk(array_values(array_unique(array_column($inserts, 'competency_id'))), 400) as $chunk) {
                foreach (DB::table('competency_proficiency_levels')->whereIn('competency_id', $chunk)->get(['id', 'competency_id', 'level']) as $row) {
                    $ids[(int) $row->competency_id . '|' . (int) $row->level] = (int) $row->id;
                }
            }

            $newRows = [];
            $updated = [];
            $written = 0;
            foreach ($plan['work']['items'] as $i => $item) {
                $v = $verdicts[$i];
                if (is_array($v)) {
                    $values = ['new_table' => 'competency_proficiency_levels', 'new_id' => $ids[$v[0] . '|' . $v[1]], 'skip_reason' => null];
                    $written++;
                } else {
                    $values = ['new_table' => null, 'new_id' => null, 'skip_reason' => $v];
                }
                $values += ['source_framework' => null, 'source_code' => null, 'catalogue_id' => null];
                if ($item['mode'] === 'new') {
                    $newRows[] = $values + $item['map'] + ['run_id' => $runId];
                } else {
                    $updated[] = ['id' => $item['map_id'], 'before' => $item['before'], 'values' => $values + ['legacy_level' => $item['map']['legacy_level']]];
                }
            }

            LegacySkillMap::insertMany($newRows);
            foreach ($updated as $u) {
                LegacySkillMap::refresh($u['id'], $tenant, $u['values'], $runId);
            }

            if ($newRows !== [] || $updated !== []) {
                LegacySkillMigrator::audit(
                    $tenant,
                    'legacy_skills_migrated',
                    'Legacy skill migration M7: ' . $written . ' level descriptions written, ' . count($newRows) . ' groups recorded, ' . count($updated) . ' updated. Run ' . $runId . '. The old tables were not changed.'
                );
            }

            return [
                'step' => 'M7', 'tenant' => $tenant, 'run_id' => $runId, 'map_new' => count($newRows), 'map_updated' => count($updated), 'levels_new' => $written,
                'updated_map' => array_map(fn ($u) => $u['before'], $updated), 'raised_refs' => [],
            ];
        });
    }

    // ------------------------------------------------------------------ rollback

    /**
     * Take ONE run back. A level row the run wrote goes unless a person has edited it since (an editor is recorded in `updated_by`, or its time moved on): that one stays, with its map row.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    public static function rollback(array $entry, bool $execute): array
    {
        $tenant = (int) $entry['tenant'];
        $run = (string) $entry['run_id'];

        $work = function () use ($entry, $tenant, $run, $execute): array {
            $restore = [];
            foreach ((array) ($entry['updated_map'] ?? []) as $before) {
                $restore[(int) $before['id']] = $before;
            }

            $removeMap = [];
            $restoreMap = [];
            $keepMap = 0;
            $removeLevels = [];
            $keptLevels = 0;
            foreach (DB::table(LegacySkillMap::MAP)->where('sub_institute_id', $tenant)->where('entity', LegacySkillMap::ENTITY_LEVEL_TEXT)->where('run_id', $run)->get(['id', 'new_table', 'new_id']) as $row) {
                $id = (int) $row->id;
                if ($row->new_table === 'competency_proficiency_levels' && $row->new_id !== null) {
                    $level = DB::table('competency_proficiency_levels')->where('id', (int) $row->new_id)->where('sub_institute_id', $tenant)->first(['id', 'created_at', 'updated_at', 'updated_by']);
                    if ($level !== null && ($level->updated_by !== null || (string) $level->updated_at !== (string) $level->created_at)) {
                        $keptLevels++;
                        $keepMap++;
                        continue;
                    }
                    if ($level !== null) {
                        $removeLevels[] = (int) $level->id;
                    }
                }
                if (isset($restore[$id])) {
                    $restoreMap[] = $id;
                } else {
                    $removeMap[] = $id;
                }
            }

            if ($execute) {
                foreach (array_chunk($removeLevels, 400) as $chunk) {
                    DB::table('competency_proficiency_levels')->where('sub_institute_id', $tenant)->whereIn('id', $chunk)->delete();
                }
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
                if ($removeMap !== [] || $removeLevels !== [] || $restoreMap !== []) {
                    LegacySkillMigrator::audit(
                        $tenant,
                        'legacy_skills_rolled_back',
                        'Took back legacy skill migration M7 (run ' . $run . '): ' . count($removeLevels) . ' level descriptions removed, ' . count($removeMap) . ' map rows removed, ' . count($restoreMap) . ' held rows put back; '
                            . $keptLevels . ' kept because a person has edited them since. The old tables were not changed.'
                    );
                }
            }

            return ['step' => 'M7', 'tenant' => $tenant, 'run_id' => $run, 'removed_map' => count($removeMap), 'restored_map' => count($restoreMap), 'kept_map' => $keepMap, 'removed_refs' => 0, 'kept_refs' => 0,
                'restored_levels' => 0, 'kept_levels' => 0, 'noun' => 'level descriptions', 'removed_rows' => count($removeLevels), 'kept_rows' => $keptLevels];
        };

        return $execute ? DB::transaction($work) : $work();
    }
}
