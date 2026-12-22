<?php

namespace App\Services\Competency;

use Illuminate\Support\Facades\DB;

/**
 * STEP M4 OF THE LEGACY SKILL MIGRATION: the one-item competency (the "wrapper") of every skill that carries a legacy rating (L1, track L1-B; 7 Dec 2026). The rules for making a wrapper are in
 * LegacySkillWrappers (shared with the promote action); this class decides WHICH skills, and records where each went.
 *
 * ONLY for a skill that carries a legacy rating that could still be written (LegacySkillRatings::candidateSkills): 85 skills at first, not the 4,464. A skill HR promotes into a role requirement gets its
 * wrapper from the promote action instead.
 *
 * Per skill, the plan says one of: CREATE (no `SKILL-<id>` yet), REUSE (it exists, is alive and holds the skill's own item: it is mapped, its competency row is never touched, its detail is filled only
 * where empty), or HOLD (`wrapper_archived` - never brought back; `wrapper_shape` - a SKILL-<id> competency that does not hold the skill's own item, never repaired).
 *
 * The map (`skill_competency`): (organisation, s_users_skills, skill id) -> the competency. A reused wrapper's row says `wrapper_reused`, so the rollback knows it did not make it. The detail is copied the
 * FIRST time a skill is mapped, never again: a person may have emptied a field on purpose.
 *
 * ROLLBACK removes the wrappers the run MADE and nobody has built on (a requirement, a rating, a plan, a level somebody wrote, an edit), with their item and detail row; puts a detail row it filled back as it
 * was; removes the map rows. A wrapper somebody has built on stays, with its map row.
 */
final class LegacySkillWrapperStep
{
    /**
     * @param  array<string, mixed>  $context  (unused; the step is the first of the chain)
     * @return array<string, mixed>
     */
    public static function plan(int $tenant, array $context = []): array
    {
        if ($tenant <= 0) {
            return LegacySkillMigrator::notApplicable('M4', $tenant, 'wrappers belong to an organisation');
        }
        if (! LegacySkillRatings::available()) {
            return LegacySkillMigrator::notApplicable('M4', $tenant, LegacySkillRatings::notAvailableReason());
        }

        $skillIds = LegacySkillRatings::candidateSkills($tenant);
        $state = LegacySkillWrappers::resolve($tenant, $skillIds);
        $existing = LegacySkillMap::existing($tenant, LegacySkillMap::ENTITY_SKILL_COMPETENCY, 's_users_skills');
        $skills = [];
        foreach (array_chunk($skillIds, 400) as $chunk) {
            foreach (DB::table('s_users_skills')->where('sub_institute_id', $tenant)->whereIn('id', $chunk)->get() as $skill) {
                $skills[(int) $skill->id] = $skill;
            }
        }
        $provenance = LegacySkillMap::existing($tenant, LegacySkillMap::ENTITY_SKILL_ITEM, 's_users_skills');

        $counts = ['create' => 0, 'reuse' => 0, 'held' => []];
        $held = [];
        $create = [];
        $mapNew = [];
        $mapUpdate = [];
        $unchanged = 0;
        $detailsNew = 0;
        $detailsFilled = 0;
        $wrapperSkills = [];

        foreach ($skillIds as $id) {
            $s = $state[$id];
            $skill = $skills[$id] ?? null;
            if ($skill === null) {
                continue;   // cannot happen: the candidates were read from the same table; kept for safety
            }
            $reason = null;
            $verdict = null;
            if ($s['state'] === LegacySkillWrappers::STATE_ARCHIVED) {
                $reason = LegacySkillMap::HELD_WRAPPER_ARCHIVED;
            } elseif ($s['state'] === LegacySkillWrappers::STATE_SHAPE) {
                $reason = LegacySkillMap::HELD_WRAPPER_SHAPE;
            } else {
                $verdict = $s['state'] === LegacySkillWrappers::STATE_OK ? 'reuse' : 'create';
            }

            if ($reason !== null) {
                $counts['held'][$reason] = ($counts['held'][$reason] ?? 0) + 1;
                $held[$id] = $reason;
            } else {
                $counts[$verdict]++;
                $wrapperSkills[] = $id;
                if ($verdict === 'create') {
                    $create[$id] = true;
                }
            }

            $from = $provenance[$id] ?? null;
            $row = [
                'new_table' => $reason === null ? 'competency' : null, 'new_id' => $verdict === 'reuse' ? (int) $s['competency_id'] : null,
                'skip_reason' => $reason ?? ($verdict === 'reuse' ? LegacySkillMap::WRAPPER_REUSED : null),
                'source_framework' => $from->source_framework ?? null, 'source_code' => $from->source_code ?? null, 'catalogue_id' => $from->catalogue_id ?? null,
            ];
            $was = $existing[$id] ?? null;
            $op = null;
            if ($was === null) {
                $op = 'new';
            } elseif ($verdict === 'create') {
                $op = 'update';   // the map says migrated but the wrapper is gone, or the row was held and the wrapper can be made now
            } elseif ($was->skip_reason !== null && ($was->skip_reason !== $row['skip_reason'] || (int) $was->new_id !== (int) $row['new_id'])) {
                $op = 'update';
            } else {
                $unchanged++;
            }

            if ($op === 'new') {
                $mapNew[$id] = ['sub_institute_id' => $tenant, 'entity' => LegacySkillMap::ENTITY_SKILL_COMPETENCY, 'legacy_table' => 's_users_skills', 'legacy_id' => $id, 'legacy_level' => null, 'source_sector' => null] + $row;
            } elseif ($op === 'update') {
                $mapUpdate[$id] = ['id' => (int) $was->id, 'before' => (array) $was, 'values' => $row];
            }

            if ($op !== null && $reason === null) {
                $detail = LegacySkillWrappers::detailValues($skill);
                if ($verdict === 'create') {
                    $detailsNew += $detail !== [] ? 1 : 0;
                } else {
                    $detailsFilled += self::wouldFill($tenant, (int) $s['competency_id'], $detail) ? 1 : 0;
                }
            }
        }
        ksort($counts['held']);

        return [
            'step' => 'M4', 'tenant' => $tenant, 'legacy_rows' => count($skillIds), 'counts' => $counts, 'held' => $held,
            'writes' => LegacySkillMigrator::writes([
                'map_new' => count($mapNew), 'map_updated' => count($mapUpdate), 'wrappers_new' => count($create), 'details_new' => $detailsNew, 'details_filled' => $detailsFilled, 'unchanged' => $unchanged,
            ]),
            'work' => ['skills' => $skills, 'map_new' => $mapNew, 'map_update' => $mapUpdate],
            'context' => ['wrapper_skills' => $wrapperSkills, 'wrapper_new' => array_keys($create)],
        ];
    }

    /**
     * Would this wrapper's detail row take anything from the skill? (SELECT only)
     *
     * @param  array<string, string>  $values
     */
    private static function wouldFill(int $tenant, int $competencyId, array $values): bool
    {
        if ($values === []) {
            return false;
        }
        $row = DB::table('competency_detail')->where('sub_institute_id', $tenant)->where('competency_id', $competencyId)->first();
        if ($row === null) {
            return true;
        }
        foreach ($values as $column => $value) {
            if (trim((string) ($row->{$column} ?? '')) === '') {
                return true;
            }
        }

        return false;
    }

    // ------------------------------------------------------------------ the apply

    /**
     * Make what the plan says for ONE organisation, in ONE transaction. Every skill is looked at AGAIN here: another run may have made its wrapper since the plan.
     *
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    public static function apply(array $plan, string $runId): array
    {
        $tenant = (int) $plan['tenant'];
        $work = $plan['work'];

        return DB::transaction(function () use ($runId, $tenant, $work) {
            $created = 0;
            $detailBefore = [];
            $detailsMade = 0;
            $detailsFilled = 0;
            $newRows = [];
            $updated = [];

            foreach ($work['skills'] as $skillId => $skill) {
                $mapNew = $work['map_new'][$skillId] ?? null;
                $mapUpdate = $work['map_update'][$skillId] ?? null;
                if ($mapNew === null && $mapUpdate === null) {
                    continue;   // already recorded by an earlier run: nothing to do for this skill
                }

                // what is true NOW (another run may have made or changed the wrapper since the plan)
                $now = LegacySkillWrappers::resolve($tenant, [$skillId])[$skillId];
                $competencyId = null;
                if ($now['state'] === LegacySkillWrappers::STATE_MISSING) {
                    $competencyId = LegacySkillWrappers::create($tenant, $skill)['competency_id'];
                    $created++;
                    $values = ['new_table' => 'competency', 'new_id' => $competencyId, 'skip_reason' => null];
                } elseif ($now['state'] === LegacySkillWrappers::STATE_OK) {
                    $competencyId = (int) $now['competency_id'];
                    $values = ['new_table' => 'competency', 'new_id' => $competencyId, 'skip_reason' => LegacySkillMap::WRAPPER_REUSED];
                } else {
                    $values = ['new_table' => null, 'new_id' => null, 'skip_reason' => $now['state'] === LegacySkillWrappers::STATE_ARCHIVED ? LegacySkillMap::HELD_WRAPPER_ARCHIVED : LegacySkillMap::HELD_WRAPPER_SHAPE];
                }

                if ($competencyId !== null) {
                    $filled = LegacySkillWrappers::fillDetail($tenant, $competencyId, LegacySkillWrappers::detailValues($skill));
                    if ($filled['created']) {
                        $detailsMade++;
                    } elseif ($filled['filled'] !== []) {
                        $detailsFilled++;
                        $detailBefore[] = ['competency_id' => $competencyId, 'row' => $filled['before'], 'filled' => $filled['filled']];
                    }
                }

                // the values come FIRST: in PHP `$a + $b` keeps the left operand, and what is true now beats what was planned
                if ($mapNew !== null) {
                    $newRows[] = $values + $mapNew + ['run_id' => $runId];
                } else {
                    $updated[] = ['id' => $mapUpdate['id'], 'before' => $mapUpdate['before'], 'values' => $values + $mapUpdate['values']];
                }
            }

            LegacySkillMap::insertMany($newRows);
            foreach ($updated as $u) {
                LegacySkillMap::refresh($u['id'], $tenant, $u['values'], $runId);
            }

            if ($newRows !== [] || $updated !== [] || $created > 0) {
                LegacySkillMigrator::audit(
                    $tenant,
                    'legacy_skills_migrated',
                    'Legacy skill migration M4: ' . $created . ' one-item competencies (SKILL-<skill id>) made, ' . $detailsMade . ' detail rows made and ' . $detailsFilled . ' filled where empty, '
                        . count($newRows) . ' map rows recorded, ' . count($updated) . ' updated. Run ' . $runId . '. The old tables were not changed.'
                );
            }

            return [
                'step' => 'M4', 'tenant' => $tenant, 'run_id' => $runId, 'map_new' => count($newRows), 'map_updated' => count($updated), 'wrappers_new' => $created, 'details_new' => $detailsMade,
                'details_filled' => $detailsFilled, 'updated_map' => array_map(fn ($u) => $u['before'], $updated), 'raised_refs' => [], 'detail_before' => $detailBefore,
            ];
        });
    }

    // ------------------------------------------------------------------ rollback

    /**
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
            $removeWrappers = [];
            $keptWrappers = 0;
            foreach (DB::table(LegacySkillMap::MAP)->where('sub_institute_id', $tenant)->where('entity', LegacySkillMap::ENTITY_SKILL_COMPETENCY)->where('run_id', $run)->get(['id', 'new_table', 'new_id', 'skip_reason']) as $row) {
                $id = (int) $row->id;
                $madeByThisRun = $row->new_table === 'competency' && $row->new_id !== null && $row->skip_reason === null;
                if ($madeByThisRun) {
                    if (LegacySkillWrappers::isBuiltOn($tenant, (int) $row->new_id)) {
                        $keptWrappers++;
                        $keepMap++;
                        continue;
                    }
                    $removeWrappers[] = (int) $row->new_id;
                }
                if (isset($restore[$id])) {
                    $restoreMap[] = $id;
                } else {
                    $removeMap[] = $id;
                }
            }

            $detailsRestored = 0;
            if ($execute) {
                foreach ($removeWrappers as $competencyId) {
                    LegacySkillWrappers::removeIfUntouched($tenant, $competencyId);
                }
                foreach ((array) ($entry['detail_before'] ?? []) as $d) {
                    $before = (array) $d['row'];
                    $current = DB::table('competency_detail')->where('sub_institute_id', $tenant)->where('competency_id', (int) $d['competency_id'])->first();
                    if ($current === null) {
                        continue;
                    }
                    $put = [];
                    foreach ((array) $d['filled'] as $column) {
                        $put[$column] = $before[$column] ?? null;
                    }
                    $put['updated_at'] = $before['updated_at'] ?? null;
                    DB::table('competency_detail')->where('id', $current->id)->where('sub_institute_id', $tenant)->update($put);
                    $detailsRestored++;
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
                if ($removeMap !== [] || $removeWrappers !== [] || $restoreMap !== []) {
                    LegacySkillMigrator::audit(
                        $tenant,
                        'legacy_skills_rolled_back',
                        'Took back legacy skill migration M4 (run ' . $run . '): ' . count($removeWrappers) . ' one-item competencies removed, ' . $detailsRestored . ' detail rows put back, ' . count($removeMap) . ' map rows removed, '
                            . count($restoreMap) . ' held rows put back; ' . $keptWrappers . ' competencies kept because somebody has built on them. The old tables were not changed.'
                    );
                }
            }

            return ['step' => 'M4', 'tenant' => $tenant, 'run_id' => $run, 'removed_map' => count($removeMap), 'restored_map' => count($restoreMap), 'kept_map' => $keepMap, 'removed_refs' => 0, 'kept_refs' => 0,
                'restored_levels' => 0, 'kept_levels' => 0, 'noun' => 'wrappers', 'removed_rows' => count($removeWrappers), 'kept_rows' => $keptWrappers];
        };

        return $execute ? DB::transaction($work) : $work();
    }
}
