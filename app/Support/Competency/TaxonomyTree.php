<?php

namespace App\Support\Competency;

/**
 * The category tree the library "taxonomy" drawer shows, built from grouped rows - pure, no database (QF5, 5 Dec 2026).
 *
 * WHY THIS EXISTS. The server grouped skills by category and sub-category only and never read `micro_category` (LibraryController::taxonomy), so the drawer could not
 * show the third level the owner asked for (point 10). Measured on tenant 6 (dev = live): 129 skills, 13 categories, 19 category+sub pairs, 46 category+sub+micro
 * combinations, 7 skills with no third level. The third level behaves like a CROSS-CUTTING TAG, not a hierarchy: the same names ("Development and Implementation",
 * "Governance and Compliance", "Business and Project Management" ...) repeat under many different sub-categories. Tenant 7 copied the sub-category into the third
 * column for all 76 skills.
 *
 * RULES (decided by the owner on 4 Dec, DEC11 = "show all three"):
 *   - category > sub-category > third level, exactly as stored; the same third-level name under two sub-categories is listed under both;
 *   - a third level that only REPEATS its parent (the same words as its sub-category or its category, ignoring case and spacing) is hidden;
 *   - a skill with no third level still counts in its sub-category and category totals, it just has no third-level line;
 *   - a third level with no sub-category above it has nowhere to hang, so it is not listed (its skill still counts in the category total);
 *   - totals are always the number of skills (placeholder rows with no title were already excluded by the query).
 * Other library types (no third level) get exactly the shape they always had.
 */
final class TaxonomyTree
{
    /**
     * @param  iterable<object|array>  $rows  one per category+sub+micro combination: category, [sub_category], [micro_category], total
     * @return list<array{category: string, total: int, sub_categories: list<array{name: string, total: int, micro_categories?: list<array{name: string, total: int}>}>}>
     */
    public static function build(iterable $rows, bool $hasSub, bool $hasMicro): array
    {
        $tree = [];

        foreach ($rows as $row) {
            $row = (array) $row;
            $category = (string) ($row['category'] ?? '');
            $total = (int) ($row['total'] ?? 0);

            if (! isset($tree[$category])) {
                $tree[$category] = ['category' => $category, 'total' => 0, 'subs' => []];
            }
            $tree[$category]['total'] += $total;

            $sub = $hasSub ? trim((string) ($row['sub_category'] ?? '')) : '';
            if ($sub === '') {
                continue;
            }
            if (! isset($tree[$category]['subs'][$sub])) {
                $tree[$category]['subs'][$sub] = ['name' => $sub, 'total' => 0, 'micro' => []];
            }
            $tree[$category]['subs'][$sub]['total'] += $total;

            if (! $hasMicro) {
                continue;
            }
            $micro = trim((string) ($row['micro_category'] ?? ''));
            if ($micro === '' || self::same($micro, $sub) || self::same($micro, $category)) {
                continue;
            }
            $tree[$category]['subs'][$sub]['micro'][$micro] = ($tree[$category]['subs'][$sub]['micro'][$micro] ?? 0) + $total;
        }

        $out = [];
        foreach ($tree as $node) {
            $subs = [];
            foreach ($node['subs'] as $sub) {
                $entry = ['name' => $sub['name'], 'total' => $sub['total']];
                if ($hasMicro) {
                    $micro = $sub['micro'];
                    uksort($micro, fn ($a, $b) => strcasecmp($a, $b));
                    $entry['micro_categories'] = array_map(fn ($name, $n) => ['name' => (string) $name, 'total' => $n], array_keys($micro), array_values($micro));
                }
                $subs[] = $entry;
            }
            $out[] = ['category' => $node['category'], 'total' => $node['total'], 'sub_categories' => $subs];
        }

        return $out;
    }

    private static function same(string $a, string $b): bool
    {
        return mb_strtolower(trim($a)) === mb_strtolower(trim($b));
    }
}
