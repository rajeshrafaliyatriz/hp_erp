<?php

namespace Tests\Unit;

use App\Support\Competency\TaxonomyTree;
use PHPUnit\Framework\TestCase;

/**
 * QF5 - the category > sub-category > third-level tree (point 10; owner decision DEC11 = "show all three, hide a level that repeats its parent").
 * The row shapes are the ones MEASURED on tenant 6 and tenant 7 (see the class comment).
 */
class TaxonomyTreeTest extends TestCase
{
    private function row(string $category, ?string $sub, ?string $micro, int $total): array
    {
        return ['category' => $category, 'sub_category' => $sub, 'micro_category' => $micro, 'total' => $total];
    }

    public function test_a_library_type_without_a_third_level_keeps_exactly_the_shape_it_always_had(): void
    {
        $tree = TaxonomyTree::build([
            $this->row('Technical', 'Coding', null, 2),
            $this->row('Technical', 'Testing', null, 3),
            $this->row('Leadership', null, null, 1),
        ], true, false);

        $this->assertSame([
            ['category' => 'Technical', 'total' => 5, 'sub_categories' => [['name' => 'Coding', 'total' => 2], ['name' => 'Testing', 'total' => 3]]],
            ['category' => 'Leadership', 'total' => 1, 'sub_categories' => []],
        ], $tree);
    }

    public function test_three_levels_as_stored_and_the_same_third_level_name_appears_under_each_sub_category(): void
    {
        // tenant 6: "Compliance & Regulatory Skills" - 15 skills, 2 sub-categories (a slice of the real rows)
        $tree = TaxonomyTree::build([
            $this->row('Compliance & Regulatory Skills', 'Industry compliance', 'Development and Implementation', 4),
            $this->row('Compliance & Regulatory Skills', 'Industry compliance', 'Governance and Compliance', 2),
            $this->row('Compliance & Regulatory Skills', 'Industry compliance', 'Business and Project Management', 2),
            $this->row('Compliance & Regulatory Skills', 'Legal compliance', 'Governance and Compliance', 2),
        ], true, true);

        $this->assertCount(1, $tree);
        $this->assertSame(10, $tree[0]['total']);
        $industry = $tree[0]['sub_categories'][0];
        $this->assertSame(['Industry compliance', 8], [$industry['name'], $industry['total']]);
        $this->assertSame([
            ['name' => 'Business and Project Management', 'total' => 2],
            ['name' => 'Development and Implementation', 'total' => 4],
            ['name' => 'Governance and Compliance', 'total' => 2],
        ], $industry['micro_categories'], 'alphabetical, counts per third-level name');
        $legal = $tree[0]['sub_categories'][1];
        $this->assertSame([['name' => 'Governance and Compliance', 'total' => 2]], $legal['micro_categories'], 'the same name is listed under the second sub-category too');
    }

    public function test_one_sub_category_spread_over_several_rows_is_one_entry_with_the_summed_total(): void
    {
        $tree = TaxonomyTree::build([
            $this->row('Digital', 'AIML', 'GenAI', 7),
            $this->row('Digital', 'AIML', 'Development and Implementation', 3),
        ], true, true);

        $this->assertCount(1, $tree[0]['sub_categories']);
        $this->assertSame(10, $tree[0]['sub_categories'][0]['total']);
        $this->assertSame(10, $tree[0]['total']);
    }

    public function test_a_third_level_that_only_repeats_its_sub_category_is_hidden_but_still_counted(): void
    {
        // tenant 7: the sub-category was copied into the third column for every skill
        $tree = TaxonomyTree::build([
            $this->row('Sales', 'Negotiation', 'Negotiation', 5),
            $this->row('Sales', 'Prospecting', ' prospecting ', 3),
        ], true, true);

        $this->assertSame([], $tree[0]['sub_categories'][0]['micro_categories']);
        $this->assertSame([], $tree[0]['sub_categories'][1]['micro_categories'], 'case and spacing do not make it a new level');
        $this->assertSame([5, 3, 8], [$tree[0]['sub_categories'][0]['total'], $tree[0]['sub_categories'][1]['total'], $tree[0]['total']]);
    }

    public function test_a_third_level_that_repeats_the_category_is_hidden(): void
    {
        $tree = TaxonomyTree::build([$this->row('Cyber Security', 'Operations', 'cyber security', 2)], true, true);

        $this->assertSame([], $tree[0]['sub_categories'][0]['micro_categories']);
    }

    public function test_skills_with_no_third_level_count_in_the_totals_and_have_no_third_level_line(): void
    {
        // tenant 6: 7 skills have no third level
        $tree = TaxonomyTree::build([
            $this->row('Secure Software Engineering', 'Oversee security provisions in software', null, 1),
            $this->row('Technical Skills', 'Digital-Technology related Skills', '', 4),
            $this->row('Technical Skills', 'Digital-Technology related Skills', 'Content', 6),
        ], true, true);

        $this->assertSame(1, $tree[0]['total']);
        $this->assertSame([], $tree[0]['sub_categories'][0]['micro_categories']);
        $this->assertSame(10, $tree[1]['sub_categories'][0]['total']);
        $this->assertSame([['name' => 'Content', 'total' => 6]], $tree[1]['sub_categories'][0]['micro_categories']);
    }

    public function test_a_third_level_with_no_sub_category_above_it_is_not_listed_but_its_skill_still_counts(): void
    {
        $tree = TaxonomyTree::build([$this->row('Orphans', null, 'Lonely tag', 2)], true, true);

        $this->assertSame(2, $tree[0]['total']);
        $this->assertSame([], $tree[0]['sub_categories']);
    }

    public function test_no_rows_give_an_empty_tree(): void
    {
        $this->assertSame([], TaxonomyTree::build([], true, true));
    }

    public function test_object_rows_from_the_database_work_like_arrays(): void
    {
        $tree = TaxonomyTree::build([(object) ['category' => 'A', 'sub_category' => 'a', 'micro_category' => 'x', 'total' => '3']], true, true);

        $this->assertSame(3, $tree[0]['sub_categories'][0]['micro_categories'][0]['total']);
    }
}
