<?php

namespace Tests\Unit;

use App\Support\Competency\TaskRoleList;
use PHPUnit\Framework\TestCase;

/** QF6 - this organisation's roles first on the Task Competencies tab (owner point 16: "Full Stack" was number 999 of 2,761). */
class TaskRoleListTest extends TestCase
{
    private function catalogue(): array
    {
        return [
            ['jobrole' => '2D Artist', 'task_count' => 1],
            ['jobrole' => 'Accountant', 'task_count' => 20],
            ['jobrole' => 'Full Stack Developer', 'task_count' => 35],
            ['jobrole' => 'Product Manager', 'task_count' => 25],
            ['jobrole' => 'Senior Full Stack Developer', 'task_count' => 35],
            ['jobrole' => 'Zoologist', 'task_count' => 9],
        ];
    }

    public function test_the_organisations_own_roles_come_first_then_the_rest_both_a_to_z(): void
    {
        $r = TaskRoleList::order($this->catalogue(), ['Product Manager', 'Full Stack Developer']);

        $this->assertSame(
            ['Full Stack Developer', 'Product Manager', '2D Artist', 'Accountant', 'Senior Full Stack Developer', 'Zoologist'],
            array_column($r, 'jobrole')
        );
        $this->assertSame([true, true, false, false, false, false], array_column($r, 'mine'));
    }

    public function test_matching_ignores_case_and_surrounding_spaces(): void
    {
        $r = TaskRoleList::order($this->catalogue(), ['  full stack DEVELOPER ']);

        $this->assertSame('Full Stack Developer', $r[0]['jobrole']);
        $this->assertTrue($r[0]['mine']);
    }

    public function test_nothing_is_added_or_removed_only_reordered_and_flagged(): void
    {
        $r = TaskRoleList::order($this->catalogue(), ['Product Manager', 'A role the catalogue does not have']);

        $this->assertCount(6, $r);
        $this->assertEqualsCanonicalizing(array_column($this->catalogue(), 'jobrole'), array_column($r, 'jobrole'));
        $this->assertSame(25, $r[0]['task_count'], 'task counts travel with their role');
    }

    public function test_an_organisation_with_no_roles_gets_the_plain_a_to_z_list_with_nothing_marked(): void
    {
        $r = TaskRoleList::order($this->catalogue(), []);

        $this->assertSame(['2D Artist', 'Accountant', 'Full Stack Developer', 'Product Manager', 'Senior Full Stack Developer', 'Zoologist'], array_column($r, 'jobrole'));
        $this->assertSame([], array_filter(array_column($r, 'mine')));
    }

    public function test_blank_names_in_either_list_never_match(): void
    {
        $r = TaskRoleList::order([['jobrole' => '', 'task_count' => 1], ['jobrole' => 'Accountant', 'task_count' => 2]], ['', '   ']);

        $this->assertSame([false, false], array_column($r, 'mine'));
    }

    public function test_an_empty_catalogue_is_an_empty_list(): void
    {
        $this->assertSame([], TaskRoleList::order([], ['Accountant']));
    }
}
