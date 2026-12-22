<?php

namespace App\Services\Competency;

use Illuminate\Support\Facades\DB;

/**
 * "WHAT DOES LEVEL 3 OF THIS SKILL LOOK LIKE?" - the engine's own text for a skill (L1-C, 7 Dec 2026).
 *
 * A skill (an item of the library, `s_users_skills`) can be wrapped in a one-item competency, code `SKILL-<skill id>` (made by the legacy skill migration, or by hand like organisation 1's 199 rows).
 * That competency's `competency_proficiency_levels` rows hold the words HR sees and edits for each level 1-5: a descriptor and the indicators. The skill drawer shows them in place of the old
 * `s_skill_knowledge_ability` level text, which stays as a labelled fallback.
 *
 * ONLY the skill's OWN wrapper counts: the competency of that code, in that organisation, not deleted, holding that ONE skill item and nothing else. A competency that merely CONTAINS the skill
 * among others describes the bundle, not the skill, so its levels are never used. Nothing here writes.
 */
final class SkillWrapperLevels
{
    /**
     * The engine's level rows of a skill, by level, or [] when the skill has no wrapper (or the wrapper has no text).
     *
     * @return list<array{id: int, level: int, descriptor: string, indicators: string|null}>
     */
    public static function forSkill(int|string|null $tenant, int $skillId): array
    {
        if ($tenant === null || $skillId <= 0
            || !CompetencyTaxonomy::hasColumns('competency_proficiency_levels', ['id', 'sub_institute_id', 'competency_id', 'level', 'descriptor', 'indicators'])
            || !CompetencyTaxonomy::hasColumns('competency', ['id', 'sub_institute_id', 'code', 'deleted_at'])
            || !CompetencyTaxonomy::hasColumns('competency_kasba_item', ['competency_id', 'sub_institute_id', 'kasba_type', 'item_id'])) {
            return [];
        }

        $competencyId = DB::table('competency')
            ->where('sub_institute_id', $tenant)
            ->where('code', 'SKILL-' . $skillId)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->value('id');

        if ($competencyId === null) {
            return [];
        }

        // the wrapper holds this skill and nothing else
        $items = DB::table('competency_kasba_item')->where('sub_institute_id', $tenant)->where('competency_id', $competencyId)->get(['kasba_type', 'item_id']);
        if ($items->count() !== 1 || $items->first()->kasba_type !== 'skill' || (int) $items->first()->item_id !== $skillId) {
            return [];
        }

        return DB::table('competency_proficiency_levels')
            ->where('sub_institute_id', $tenant)
            ->where('competency_id', $competencyId)
            ->whereNotNull('descriptor')
            ->where('descriptor', '<>', '')
            ->orderBy('level')
            ->get(['id', 'level', 'descriptor', 'indicators'])
            ->map(fn ($row) => ['id' => (int) $row->id, 'level' => (int) $row->level, 'descriptor' => (string) $row->descriptor, 'indicators' => $row->indicators])
            ->all();
    }
}
