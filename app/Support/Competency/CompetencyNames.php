<?php

namespace App\Support\Competency;

use App\Services\Competency\CompetencyTaxonomy;
use Illuminate\Support\Facades\DB;

/**
 * THE NAME OF A SAVED "COMPETENCY ID" - looked up in the right table, inside the right organisation.
 *
 * Plan actions, development plans, framework items, certifications, profile evidence and learning assignments all store a `competency_id`. Six screens print the name
 * behind it, and all six used to read the OLD skills table (`s_users_skills.title`) by that number alone - no organisation check. Measured on 4 Dec 2026 (SELECT-only, dev and
 * live identical; Docs/capability-intelligence/_evidence/2026-12-04/qf3-competency-id-probe.md): the saved numbers are TWO KINDS OF ID THAT SHARE NUMBERS, so neither
 * "always the skills table" nor "always the competency table" is right.
 *
 *   - Tenant 1 (972 rows) is SKILL-ERA data, saved Jan-Sep 2026, every row older than the competency that happens to share its number. Its ids are skill ids. The skills table is
 *     the RIGHT place for them, and a blanket swap to `competency` would have turned "Business Continuity Management" into "Financial Planning" on all 972 rows.
 *   - Tenant 6 (15 live rows) holds real competency ids. The skills table is the wrong place: every one printed an unrelated skill of ANOTHER organisation (plan 2247,
 *     competency 443 showed tenant 1's "Automated Operation Monitoring").
 *   - No row was ambiguous (0 rows where both tables match in the same organisation and the row is newer than the competency).
 *
 * THE RULE (all lookups are inside the caller's own organisation; another organisation's rows never count):
 *   1. a competency of this organisation has that number and no skill of this organisation does   -> the competency's name
 *   2. a skill of this organisation has that number and no competency of this organisation does   -> the skill's title
 *   3. both exist -> a row cannot point at something that did not exist yet: if it was saved BEFORE the competency was created it holds a skill id, otherwise (on or after,
 *      or the time is unknown) it holds a competency id - the new writers all save competency ids
 *   4. neither exists -> "Unknown competency (id n)" - never another organisation's word, never a blank
 *
 * THE THIRD LOOKUP (L1 step M8, 7 Dec 2026): when the number resolves to a SKILL, `wrapper_competency_id` also says which one-item competency the legacy skill migration made (or reused) for that
 * skill - read from the migration's map, inside this organisation, and only when that competency is alive and this organisation's. NOTHING ELSE CHANGES: the name, the source ('skill') and the
 * category columns are what they were, because the plan engines read `source` to decide that a plan holding a skill-era id has no engine verdict, and a wrapper must not turn it into one by a
 * side door. No saved number is rewritten. Without the map tables the answer is null and the lookup is exactly the one it always was.
 *
 * Soft-deleted rows are deliberately NOT excluded: the saved number still points at them, and a historical row should keep its name.
 * Raw SQL is limited to whereIn / where (valid on the live MariaDB 10.1).
 */
final class CompetencyNames
{
    public const FROM_COMPETENCY = 'competency';

    public const FROM_SKILL = 'skill';

    /**
     * @param  array<int|string, array{id: mixed, saved_at?: mixed}>  $refs  what each saved row holds: its `competency_id` and when the ROW was saved (`created_at`)
     * @return array<int|string, array{name: string|null, source: string|null, category: string|null, sub_category: string|null, competency_type: string|null, wrapper_competency_id: int|null}>
     *         same keys as $refs; name null only for a null id; source null when nothing matched.
     *         category / sub_category / competency_type come from the SAME row the name came from: a skill's own three columns, or - for a competency, which has no
     *         category tree - its competency_type as the category (the Competency Library calls competency_type "Category") and no sub-category.
     */
    public static function lookupMany(int $tenant, array $refs): array
    {
        $ids = [];
        foreach ($refs as $ref) {
            $id = (int) ($ref['id'] ?? 0);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        $competencies = [];
        $skills = [];
        foreach (array_chunk(array_values($ids), 500) as $chunk) {
            foreach (DB::table('competency')->where('sub_institute_id', $tenant)->whereIn('id', $chunk)->get(['id', 'name', 'competency_type', 'created_at']) as $row) {
                $competencies[(int) $row->id] = $row;
            }
            foreach (DB::table('s_users_skills')->where('sub_institute_id', $tenant)->whereIn('id', $chunk)->get(['id', 'title', 'category', 'sub_category', 'competency_type']) as $row) {
                $skills[(int) $row->id] = $row;
            }
        }

        $wrappers = self::wrappersOf($tenant, array_keys($skills));

        $none = ['name' => null, 'source' => null, 'category' => null, 'sub_category' => null, 'competency_type' => null, 'wrapper_competency_id' => null];
        $fromCompetency = fn ($c) => [
            'name' => (string) $c->name, 'source' => self::FROM_COMPETENCY,
            'category' => $c->competency_type, 'sub_category' => null, 'competency_type' => $c->competency_type, 'wrapper_competency_id' => null,
        ];
        $fromSkill = fn ($s) => [
            'name' => (string) $s->title, 'source' => self::FROM_SKILL,
            'category' => $s->category, 'sub_category' => $s->sub_category, 'competency_type' => $s->competency_type, 'wrapper_competency_id' => $wrappers[(int) $s->id] ?? null,
        ];

        $out = [];
        foreach ($refs as $key => $ref) {
            $id = (int) ($ref['id'] ?? 0);
            if ($id <= 0) {
                $out[$key] = $none;

                continue;
            }

            $competency = $competencies[$id] ?? null;
            $skill = $skills[$id] ?? null;

            if ($competency && ! $skill) {
                $out[$key] = $fromCompetency($competency);
            } elseif ($skill && ! $competency) {
                $out[$key] = $fromSkill($skill);
            } elseif ($competency && $skill) {
                $older = self::savedBefore($ref['saved_at'] ?? null, $competency->created_at ?? null);
                $out[$key] = $older ? $fromSkill($skill) : $fromCompetency($competency);
            } else {
                $out[$key] = ['name' => self::unknownLabel($id)] + $none;
            }
        }

        return $out;
    }

    /**
     * The one-item competency the legacy skill migration made for each of these skills of ONE organisation: skill id => competency id. Only a live competency of this organisation counts; a held
     * map row (no new id), another organisation's map row and a missing or deleted competency answer nothing. Empty when the map tables are not installed.
     *
     * @param  list<int>  $skillIds
     * @return array<int, int>
     */
    private static function wrappersOf(int $tenant, array $skillIds): array
    {
        if ($skillIds === [] || ! CompetencyTaxonomy::hasColumns('legacy_skill_map', ['sub_institute_id', 'entity', 'legacy_table', 'legacy_id', 'new_table', 'new_id'])) {
            return [];
        }

        $mapped = [];
        foreach (array_chunk($skillIds, 500) as $chunk) {
            foreach (DB::table('legacy_skill_map')->where('sub_institute_id', $tenant)->where('entity', 'skill_competency')->where('legacy_table', 's_users_skills')
                ->where('new_table', 'competency')->whereNotNull('new_id')->whereIn('legacy_id', $chunk)->get(['legacy_id', 'new_id']) as $row) {
                $mapped[(int) $row->legacy_id] = (int) $row->new_id;
            }
        }
        if ($mapped === []) {
            return [];
        }

        $alive = [];
        foreach (array_chunk(array_values($mapped), 500) as $chunk) {
            foreach (DB::table('competency')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->whereIn('id', $chunk)->pluck('id') as $id) {
                $alive[(int) $id] = true;
            }
        }

        return array_filter($mapped, fn (int $competencyId) => isset($alive[$competencyId]));
    }

    /**
     * Display names, same keys as $refs. A null id gives null; an id nothing matches gives "Unknown competency (id n)".
     *
     * @param  array<int|string, array{id: mixed, saved_at?: mixed}>  $refs
     * @return array<int|string, string|null>
     */
    public static function resolveMany(int $tenant, array $refs): array
    {
        return array_map(fn (array $r) => $r['name'], self::lookupMany($tenant, $refs));
    }

    /** One id. $savedAt = when the row holding the id was saved (its created_at); pass null when unknown. */
    public static function resolve(int $tenant, mixed $competencyId, mixed $savedAt = null): ?string
    {
        return self::resolveMany($tenant, [0 => ['id' => $competencyId, 'saved_at' => $savedAt]])[0];
    }

    public static function unknownLabel(int $id): string
    {
        return 'Unknown competency (id ' . $id . ')';
    }

    /** True only when both times are known and the row was saved strictly before the competency existed. Unknown time = not older (the new writers save competency ids). */
    private static function savedBefore(mixed $savedAt, mixed $competencyCreatedAt): bool
    {
        $saved = $savedAt ? strtotime((string) $savedAt) : false;
        $made = $competencyCreatedAt ? strtotime((string) $competencyCreatedAt) : false;

        return $saved !== false && $made !== false && $saved < $made;
    }
}
