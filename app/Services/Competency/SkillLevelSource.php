<?php

namespace App\Services\Competency;

use App\Support\Competency\UsableRatings;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * "WHAT LEVEL IS THIS PERSON AT THIS SKILL?" - the one place the AI assistant's skill reports ask it (L1-C, 7 Dec 2026).
 *
 * THE OLD WAY. Six reports read the old matrix `s_skill_matrix` (one row per person and skill, 169 rows, written by a screen that no menu row opens any more). The engine's own ratings
 * (`competency_kasba_rating`, one row per person and ITEM, written only by RatingWriter) never reached them.
 *
 * THE NEW WAY. A skill is an item of the library (`s_users_skills`), and a rating of it is a rating row whose item row (`competency_kasba_item`, kind skill) names the skill, or a rating row
 * that names the skill itself. This class turns those rows into the SAME three columns the reports already read from the old matrix - `user_id`, `skill_id`, `skill_level` - plus
 * `sub_institute_id` and `level_source` ('engine' or 'legacy_matrix'), so a report swaps its table for this source and its response SHAPE does not change.
 *
 * RULES (each is a test in SkillLevelSourceTest):
 *   - the engine wins: an old matrix row is shown ONLY for a person and skill the engine has no usable rating for (a rating marked as test data is not usable, so the old row comes back);
 *   - one row per person and skill: when several rating rows name the same skill (the skill sits in two competencies) the HIGHEST level is shown (the writer never lowers a derived rating, so
 *     the highest is the current one in practice);
 *   - never across organisations: ratings, skills and old rows are all matched on the organisation, and a skill that belongs to ANOTHER organisation is never shown;
 *   - the old rows that are not a skill level are left out: a knowledge / ability / attitude / behaviour row, a deleted row, a row with no person and a row with no level (unmeasured is
 *     not zero);
 *   - the rule of every reader of the rating table: a rating marked as test data does not count (UsableRatings).
 *
 * Nothing here writes. The levels are the rating scale as stored (the engine 1-5, the old matrix 1-6 as it was).
 */
final class SkillLevelSource
{
    public const ENGINE = 'engine';

    public const LEGACY = 'legacy_matrix';

    /**
     * The source as SQL for a query that is written by hand: a derived table and the bindings it needs, in order.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public static function sql(int|string|null $tenant, bool $withMatrix = true): array
    {
        $skillOfRating = "CASE WHEN r.kasba_type = 'skill' AND r.item_id IS NOT NULL THEN r.item_id ELSE i.item_id END";

        $sql = "SELECT g.sub_institute_id AS sub_institute_id, g.user_id AS user_id, g.skill_id AS skill_id, g.skill_level AS skill_level, '" . self::ENGINE . "' AS level_source
            FROM (
                SELECT r.sub_institute_id AS sub_institute_id, r.user_id AS user_id, {$skillOfRating} AS skill_id, MAX(r.rating) AS skill_level
                FROM competency_kasba_rating r
                LEFT JOIN competency_kasba_item i ON i.id = r.kasba_item_id AND i.sub_institute_id = r.sub_institute_id AND i.kasba_type = 'skill'
                WHERE r.sub_institute_id = ?
                  AND ((r.kasba_type = 'skill' AND r.item_id IS NOT NULL) OR i.item_id IS NOT NULL)" . UsableRatings::andSql('r') . "
                GROUP BY r.sub_institute_id, r.user_id, {$skillOfRating}
            ) g
            JOIN s_users_skills sk ON sk.id = g.skill_id AND sk.sub_institute_id = g.sub_institute_id";
        $bindings = [$tenant];

        if ($withMatrix) {
            $sql .= "
            UNION ALL
            SELECT m.sub_institute_id AS sub_institute_id, m.user_id AS user_id, m.skill_id AS skill_id, CAST(m.skill_level AS SIGNED) AS skill_level, '" . self::LEGACY . "' AS level_source
            FROM s_skill_matrix m
            JOIN s_users_skills sk2 ON sk2.id = m.skill_id AND sk2.sub_institute_id = m.sub_institute_id
            WHERE m.sub_institute_id = ?
              AND m.deleted_at IS NULL
              AND (m.type = 'skill' OR m.type IS NULL)
              AND m.user_id IS NOT NULL
              AND m.skill_level IS NOT NULL AND m.skill_level <> ''
              AND NOT EXISTS (
                  SELECT 1 FROM competency_kasba_rating r2
                  LEFT JOIN competency_kasba_item i2 ON i2.id = r2.kasba_item_id AND i2.sub_institute_id = r2.sub_institute_id AND i2.kasba_type = 'skill'
                  WHERE r2.sub_institute_id = m.sub_institute_id AND r2.user_id = m.user_id
                    AND ((r2.kasba_type = 'skill' AND r2.item_id = m.skill_id) OR i2.item_id = m.skill_id)" . UsableRatings::andSql('r2') . '
              )';
            $bindings[] = $tenant;
        }

        return [$sql, $bindings];
    }

    /**
     * The source as a query builder under an alias, to be joined and aggregated exactly like the old `s_skill_matrix as sm`.
     */
    public static function table(string $alias, int|string|null $tenant, bool $withMatrix = true): Builder
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias)) {
            throw new \InvalidArgumentException('The alias of the skill level source must be a plain name.');
        }

        [$sql, $bindings] = self::sql($tenant, $withMatrix);

        return DB::query()->fromRaw('(' . $sql . ') as ' . $alias, $bindings);
    }

    /**
     * The levels as a map for a report that works in PHP: person id => [skill id => level]. A level that is not a number from 1 up is left out.
     *
     * @param  list<int|string>  $userIds
     * @return array<int, array<int, int>>
     */
    public static function levelsByUser(int|string|null $tenant, array $userIds, bool $withMatrix = true): array
    {
        $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if ($userIds === []) {
            return [];
        }

        $out = [];
        foreach (array_chunk($userIds, 500) as $chunk) {
            foreach (self::table('sm', $tenant, $withMatrix)->whereIn('sm.user_id', $chunk)->orderBy('sm.user_id')->orderBy('sm.skill_id')->get(['sm.user_id', 'sm.skill_id', 'sm.skill_level']) as $row) {
                $level = (int) $row->skill_level;
                if ($level >= 1) {
                    $out[(int) $row->user_id][(int) $row->skill_id] = $level;
                }
            }
        }

        return $out;
    }
}
