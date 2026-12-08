<?php

namespace App\Services\Competency;

use App\Http\Controllers\Api\Competency\RoleCompetencyMapController;
use App\Support\Competency\CompetencyArchive;
use Illuminate\Support\Facades\DB;

/**
 * PROMOTE: a legacy role-skill REFERENCE becomes a real role REQUIREMENT (L1, track L1-B; 7 Dec 2026; owner decision 1 of the legacy skill migration).
 *
 * The old role-skill rows were migrated as `role_skill_reference`: a de-duplicated "this role used to list this skill at this level" that the engine does NOT read. HR chooses which of them are real.
 * Promoting one does four things, all in ONE transaction, all or nothing:
 *   1. the skill's WRAPPER competency (`SKILL-<skill id>`, one skill item) is made, or the existing one reused (LegacySkillWrappers: the same code M4 uses, so a wrapper is made one way only);
 *   2. the role's requirement is added through RoleCompetencyMapController::appendMissing, the module's one writer of `jobrole_competency_map`: required level = the reference level, NOT mandatory, the
 *      approval gate honoured, the graph told the role's complete list. A requirement the role ALREADY holds for that competency is never rewritten: the reference is only linked to it;
 *   3. the reference records the competency id (`competency_id`): from then on it is promoted, and a second call changes nothing;
 *   4. the map says which competency stands for the skill, and one audit row says who promoted what.
 *
 * REFUSED, with NOTHING written (not even the wrapper), when any reference named: is not in the caller's organisation (404: another organisation's id is "not found"); points at a retired role, a deleted or
 * archived skill; has an archived wrapper or a `SKILL-<id>` competency that holds another skill's item (a migration never revives or repairs); or, with the approval gate on, would add a competency that is
 * not approved (422 with the gate's own sentence).
 */
final class RoleSkillPromoter
{
    public const ACTION = 'promoted_role_skills';

    /**
     * @param  list<int>  $referenceIds
     * @return array{http: int, body: array<string, mixed>}
     */
    public static function promote(int $tenant, array $referenceIds, ?int $actor): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $referenceIds), fn (int $id) => $id > 0)));
        sort($ids);

        $refs = [];
        foreach (array_chunk($ids, 400) as $chunk) {
            foreach (DB::table(LegacySkillMap::REFERENCE)->where('sub_institute_id', $tenant)->whereIn('id', $chunk)->get() as $row) {
                $refs[(int) $row->id] = $row;
            }
        }
        $unknown = array_values(array_diff($ids, array_keys($refs)));
        if ($unknown !== []) {
            return self::answer(404, 'These references were not found in your organisation: ' . implode(', ', $unknown) . '. Nothing was promoted.', ['not_found' => $unknown]);
        }
        ksort($refs);

        // the checks that need nothing but a look: all of them before anything is written
        $pending = array_filter($refs, fn ($r) => $r->competency_id === null);
        $roles = DB::table('s_user_jobrole')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->whereIn('id', array_values(array_unique(array_map(fn ($r) => (int) $r->jobrole_id, $pending))))->pluck('id')->map(fn ($v) => (int) $v)->flip()->all();
        $skills = [];
        foreach (DB::table('s_users_skills')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->whereIn('id', array_values(array_unique(array_map(fn ($r) => (int) $r->skill_item_id, $pending))))->get() as $skill) {
            $skills[(int) $skill->id] = $skill;
        }
        $wrappers = LegacySkillWrappers::resolve($tenant, array_keys($skills));

        $refused = [];
        foreach ($pending as $id => $ref) {
            $skill = $skills[(int) $ref->skill_item_id] ?? null;
            $reason = null;
            if (! isset($roles[(int) $ref->jobrole_id])) {
                $reason = ['role_not_found', 'The job role is retired or gone.'];
            } elseif ($skill === null) {
                $reason = ['skill_not_found', 'The skill is deleted or gone.'];
            } elseif (CompetencyArchive::isArchived($skill->approve_status === null ? null : (string) $skill->approve_status)) {
                $reason = ['skill_archived', 'The skill is archived. Restore it first.'];
            } elseif ($wrappers[(int) $skill->id]['state'] === LegacySkillWrappers::STATE_ARCHIVED) {
                $reason = ['wrapper_archived', 'The competency ' . LegacySkillWrappers::code((int) $skill->id) . ' is archived. Restore it first; a migration never brings one back.'];
            } elseif ($wrappers[(int) $skill->id]['state'] === LegacySkillWrappers::STATE_SHAPE) {
                $reason = ['wrapper_shape', 'The competency ' . LegacySkillWrappers::code((int) $skill->id) . ' exists but does not hold this skill.'];
            }
            if ($reason !== null) {
                $refused[] = ['reference_id' => (int) $id, 'reason' => $reason[0], 'message' => $reason[1]];
            }
        }
        if ($refused !== []) {
            return self::answer(422, 'Not promoted: ' . count($refused) . ' of the references cannot be promoted (' . implode('; ', array_map(fn ($r) => '#' . $r['reference_id'] . ' ' . $r['message'], $refused)) . ') Nothing was written.', ['refused' => $refused]);
        }

        if ($pending === []) {
            return self::answer(200, 'Everything named is promoted already. Nothing was changed.', self::payload($refs, [], []));
        }

        try {
            $results = DB::transaction(function () use ($tenant, $pending, $skills, $actor) {
                $runId = LegacySkillMap::newRunId(false);
                $competencyOf = [];   // reference id => competency id
                $items = [];          // role id => [[competency_id, required_proficiency], ...]
                $order = [];
                foreach ($pending as $id => $ref) {
                    $competencyId = self::wrapperFor($tenant, $skills[(int) $ref->skill_item_id], $runId);
                    $competencyOf[(int) $id] = $competencyId;
                    $items[(int) $ref->jobrole_id][] = ['competency_id' => $competencyId, 'required_proficiency' => (int) $ref->required_level];
                    $order[(int) $ref->jobrole_id] = true;
                }

                $writer = app(RoleCompetencyMapController::class);
                $added = [];     // "role|competency" => requirement id
                $skipped = [];   // "role|competency" => true
                foreach (array_keys($order) as $roleId) {
                    $done = $writer->appendMissing($tenant, (int) $roleId, $actor, $items[$roleId]);
                    if ($done['refusal'] !== null) {
                        throw new PromoteRefusal($done['refusal']['status'], $done['refusal']['body']);
                    }
                    foreach ($done['added'] as $row) {
                        $added[$roleId . '|' . $row['competency_id']] = (int) $row['id'];
                    }
                    foreach ($done['skipped'] as $competencyId) {
                        $skipped[$roleId . '|' . (int) $competencyId] = true;
                    }
                }

                $now = now();
                $outcomes = [];
                foreach ($pending as $id => $ref) {
                    $key = (int) $ref->jobrole_id . '|' . $competencyOf[(int) $id];
                    $outcomes[(int) $id] = ['outcome' => isset($added[$key]) ? 'promoted' : 'linked_existing', 'requirement_id' => $added[$key] ?? null, 'competency_id' => $competencyOf[(int) $id]];
                    DB::table(LegacySkillMap::REFERENCE)->where('id', (int) $id)->where('sub_institute_id', $tenant)->whereNull('competency_id')->update(['competency_id' => $competencyOf[(int) $id], 'updated_at' => $now]);
                }

                self::audit($tenant, $actor, $outcomes, $pending);

                return $outcomes;
            });
        } catch (PromoteRefusal $refusal) {
            return ['http' => $refusal->status, 'body' => $refusal->body];
        }

        $counts = ['promoted' => 0, 'linked_existing' => 0, 'already' => count($refs) - count($pending)];
        foreach ($results as $r) {
            $counts[$r['outcome']]++;
        }
        $message = $counts['promoted'] . ' requirement' . ($counts['promoted'] === 1 ? '' : 's') . ' added'
            . ($counts['linked_existing'] > 0 ? ', ' . $counts['linked_existing'] . ' linked to a requirement the role already had (left as it was)' : '')
            . ($counts['already'] > 0 ? ', ' . $counts['already'] . ' were promoted already' : '') . '.';

        return self::answer(201, $message, self::payload($refs, $results, $counts));
    }

    /**
     * The wrapper competency of one skill, made if needed (the caller holds the transaction and has checked that its state is not archived or wrong-shaped), and recorded in the map.
     */
    private static function wrapperFor(int $tenant, object $skill, string $runId): int
    {
        $skillId = (int) $skill->id;
        $state = LegacySkillWrappers::resolve($tenant, [$skillId])[$skillId];
        $created = false;
        if ($state['state'] === LegacySkillWrappers::STATE_MISSING) {
            $competencyId = LegacySkillWrappers::create($tenant, $skill)['competency_id'];
            LegacySkillWrappers::fillDetail($tenant, $competencyId, LegacySkillWrappers::detailValues($skill));
            $created = true;
        } else {
            $competencyId = (int) $state['competency_id'];
        }

        $values = ['new_table' => 'competency', 'new_id' => $competencyId, 'skip_reason' => $created ? null : LegacySkillMap::WRAPPER_REUSED];
        $row = LegacySkillMap::lookup($tenant, LegacySkillMap::ENTITY_SKILL_COMPETENCY, 's_users_skills', $skillId);
        if ($row === null) {
            LegacySkillMap::insertMany([$values + ['sub_institute_id' => $tenant, 'entity' => LegacySkillMap::ENTITY_SKILL_COMPETENCY, 'legacy_table' => 's_users_skills', 'legacy_id' => $skillId, 'run_id' => $runId]]);
        } elseif ($row->new_id === null || (int) $row->new_id !== $competencyId) {
            LegacySkillMap::refresh((int) $row->id, $tenant, $values, $runId);
        }

        return $competencyId;
    }

    /**
     * @param  array<int, object>  $refs
     * @param  array<int, array{outcome: string, requirement_id: ?int, competency_id: int}>  $done
     * @param  array<string, int>  $counts
     * @return array<string, mixed>
     */
    private static function payload(array $refs, array $done, array $counts): array
    {
        $results = [];
        foreach ($refs as $id => $ref) {
            $r = $done[(int) $id] ?? null;
            $results[] = [
                'reference_id' => (int) $id, 'jobrole_id' => (int) $ref->jobrole_id, 'skill_item_id' => (int) $ref->skill_item_id,
                'competency_id' => $r['competency_id'] ?? ($ref->competency_id === null ? null : (int) $ref->competency_id),
                'outcome' => $r['outcome'] ?? 'already', 'requirement_id' => $r['requirement_id'] ?? null,
            ];
        }

        return ['results' => $results, 'counts' => $counts !== [] ? $counts : ['promoted' => 0, 'linked_existing' => 0, 'already' => count($refs)]];
    }

    /** @param array<int, array{outcome: string, requirement_id: ?int, competency_id: int}> $outcomes @param array<int, object> $pending */
    private static function audit(int $tenant, ?int $actor, array $outcomes, array $pending): void
    {
        if (! CompetencyTaxonomy::hasColumns('s_competency_activity_log', ['sub_institute_id', 'action', 'description', 'subject_type', 'subject_name', 'created_at', 'updated_at'])) {
            return;
        }
        $actorName = null;
        if ($actor) {
            $user = DB::table('tbluser')->where('id', $actor)->first();
            if ($user) {
                $name = trim(trim((string) ($user->first_name ?? '')) . ' ' . trim((string) ($user->last_name ?? '')));
                $actorName = $name !== '' ? $name : ($user->user_name ?? null);
            }
        }
        $promoted = count(array_filter($outcomes, fn ($o) => $o['outcome'] === 'promoted'));
        $roles = array_values(array_unique(array_map(fn ($r) => (int) $r->jobrole_id, $pending)));

        DB::table('s_competency_activity_log')->insert([
            'sub_institute_id' => $tenant,
            'user_id' => $actor,
            'actor_name' => $actorName,
            'action' => self::ACTION,
            'description' => 'Promoted ' . count($outcomes) . ' legacy role-skill references to role requirements (' . $promoted . ' new requirements, ' . (count($outcomes) - $promoted) . ' linked to a requirement the role already had) for job role ids '
                . implode(', ', $roles) . '. Reference ids: ' . implode(', ', array_keys($outcomes)) . '.',
            'subject_type' => 'role_skill_reference',
            'subject_id' => null,
            'subject_name' => 'Role skill references',
            'changes' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{http: int, body: array<string, mixed>}
     */
    private static function answer(int $http, string $message, array $data = []): array
    {
        return ['http' => $http, 'body' => ['status' => $http < 400 ? 1 : 0, 'message' => $message, 'data' => $data]];
    }
}
