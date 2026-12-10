<?php

namespace Tests\Feature;

use App\Services\Competency\RoleNeeds;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsRoleNeedsWorld;
use Tests\TestCase;

/**
 * "What this role needs" / "What this task needs" by Knowledge, Ability, Skill, Behaviour, Attitude (FO6, 5 Dec 2026; owner point 7, decision DEC2 = A: competencies stay what is rated and
 * the breakdown is DERIVED, never a second table). These pin the rules on the REAL service, over in-memory tables that carry the real dev tenant-6 shape (role 4342, see
 * tests/Support/BuildsRoleNeedsWorld.php): the grouping and its order, the level each competency needs, an item shared by two competencies, a role with no requirements, the awkward rows
 * (no level, no items, a competency of another organisation) and the task twin. Who may ask, and the tenant boundary through the controller, are in RoleNeedsEndpointTest.
 */
class RoleNeedsTest extends TestCase
{
    use BuildsRoleNeedsWorld;

    private const KINDS = ['knowledge', 'ability', 'skill', 'behaviour', 'attitude'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRoleNeedsWorld();
    }

    /** @return list<array<string,mixed>> */
    private function items(array $result, string $kind): array
    {
        foreach ($result['groups'] as $group) {
            if ($group['kind'] === $kind) {
                return $group['items'];
            }
        }

        return [];
    }

    private function allNames(array $result): array
    {
        $names = [];
        foreach (self::KINDS as $kind) {
            foreach ($this->items($result, $kind) as $item) {
                $names[] = $item['name'];
            }
        }

        return $names;
    }

    public function test_role_4342_is_grouped_under_the_five_kinds_in_the_owners_order(): void
    {
        $r = (new RoleNeeds())->forRole(self::T, 4342);

        $this->assertSame('role', $r['scope']);
        $this->assertSame('ready', $r['state']);
        $this->assertSame(['id' => 4342, 'name' => 'Full Stack Developer', 'context' => 'Development'], $r['subject']);
        $this->assertSame(self::KINDS, array_column($r['groups'], 'kind'));
        $this->assertSame(['Knowledge', 'Ability', 'Skill', 'Behaviour', 'Attitude'], array_column($r['groups'], 'label'));
        $this->assertSame(['knowledge' => 3, 'ability' => 3, 'skill' => 4, 'behaviour' => 1, 'attitude' => 1], $r['counts']['by_kind']);
        $this->assertSame(12, $r['counts']['items']);
        $this->assertSame(3, $r['counts']['competencies']);
        $this->assertSame(0, $r['counts']['shared_items']);

        // the requirements are the three the Role Requirements table lists, in name order; the two rows that name no competency here are SAID, not hidden
        $this->assertSame(['Back-End Design and Development', 'Secure Software Engineering', 'Software Configuration Management'], array_column($r['requirements'], 'competency_name'));
        $this->assertSame([3, 3, 3], array_column($r['requirements'], 'required_level'));
        $this->assertSame([4, 4, 4], array_column($r['requirements'], 'item_count'));
        $this->assertSame(2, $r['not_counted']);
        $this->assertTrue($r['levels']);
    }

    public function test_each_item_names_its_competency_and_the_level_the_role_needs_of_it(): void
    {
        $r = (new RoleNeeds())->forRole(self::T, 4342);

        $attitude = $this->items($r, 'attitude');
        $this->assertCount(1, $attitude);
        $this->assertSame('attitude:657', $attitude[0]['key']);
        $this->assertSame(657, $attitude[0]['item_id']);
        $this->assertSame('Treating security as part of the work, not a later gate', $attitude[0]['name']);
        $this->assertSame(
            [['competency_id' => 445, 'competency_name' => 'Secure Software Engineering', 'required_level' => 3, 'is_mandatory' => true]],
            $attitude[0]['competencies']
        );

        // items are listed A-Z inside a kind
        $this->assertSame(
            ['Building scalable server-side systems and APIs', 'Executing build, verification and implementation of software releases', 'Refactoring code without changing its behaviour', 'Reviewing code to identify security vulnerabilities'],
            array_column($this->items($r, 'skill'), 'name')
        );
    }

    public function test_the_librarys_current_title_wins_over_a_stored_label_and_a_held_item_keeps_its_own_wording(): void
    {
        $r = (new RoleNeeds())->forRole(self::T, 4342);
        $names = $this->allNames($r);
        $this->assertContains('Reviewing code to identify security vulnerabilities', $names, 'the library title');
        $this->assertNotContains('Code security review (old wording)', $names, 'the stale label stored on the item');

        $held = (new RoleNeeds())->forRole(self::T, 5001);
        $this->assertSame(['Calm under pressure'], array_column($this->items($held, 'attitude'), 'name'));
        $this->assertNull($this->items($held, 'attitude')[0]['item_id'], 'a held item has no library id');

        // a library row whose title is blank is no title: the stored wording still names the item
        DB::table('s_user_behaviour')->insert(['id' => 8003, 'sub_institute_id' => self::T, 'title' => '   ']);
        DB::table('competency_kasba_item')->insert(['sub_institute_id' => self::T, 'competency_id' => 512, 'kasba_type' => 'behaviour', 'item_id' => 8003, 'item_label' => 'Stored wording of a blank title', 'weight' => 1]);
        $blank = (new RoleNeeds())->forRole(self::T, 5002);
        $this->assertSame(['Stored wording of a blank title'], array_column($this->items($blank, 'behaviour'), 'name'));
    }

    public function test_an_item_shared_by_two_competencies_appears_once_with_both_names_and_each_ones_level(): void
    {
        $r = (new RoleNeeds())->forRole(self::T, 5001);

        $knowledge = $this->items($r, 'knowledge');
        $this->assertCount(1, $knowledge, 'one item, not two');
        $this->assertSame('Shared knowledge', $knowledge[0]['name']);
        $this->assertSame(
            [
                ['competency_id' => 501, 'competency_name' => 'Shared A', 'required_level' => 4, 'is_mandatory' => true],
                ['competency_id' => 502, 'competency_name' => 'Shared B', 'required_level' => 2, 'is_mandatory' => true],
            ],
            $knowledge[0]['competencies']
        );

        // the same NUMBER in another kind is another item
        $this->assertSame(['A skill that only has the same number', 'Only under B'], array_column($this->items($r, 'skill'), 'name'));

        // the same held wording typed twice (other case, other spaces) is one item
        $behaviour = $this->items($r, 'behaviour');
        $this->assertCount(1, $behaviour);
        $this->assertSame('Records changes as they happen', $behaviour[0]['name']);
        $this->assertSame([501, 502], array_column($behaviour[0]['competencies'], 'competency_id'));

        // 7 rows are stored, 5 items are counted, 2 of them are shared; every competency still counts the items it is part of
        $this->assertSame(5, $r['counts']['items']);
        $this->assertSame(2, $r['counts']['shared_items']);
        $this->assertSame([4, 3], array_column($r['requirements'], 'item_count'));
    }

    public function test_a_role_with_no_requirements_says_so_and_is_never_an_empty_success(): void
    {
        $r = (new RoleNeeds())->forRole(self::T, 7077);

        $this->assertSame('empty', $r['state']);
        $this->assertSame('Pre Sale Education AI Solution Consultant', $r['subject']['name']);
        $this->assertSame([], $r['requirements']);
        $this->assertSame(0, $r['not_counted']);
        $this->assertSame(self::KINDS, array_column($r['groups'], 'kind'), 'the five groups are still there, so a screen can say "None recorded" under each');
        $this->assertSame([[], [], [], [], []], array_column($r['groups'], 'items'));
        $this->assertSame(0, $r['counts']['items']);
        $this->assertSame(0, $r['counts']['competencies']);
    }

    public function test_awkward_rows_are_handled_without_inventing_anything(): void
    {
        $r = (new RoleNeeds())->forRole(self::T, 5002);
        $byId = array_column($r['requirements'], null, 'competency_id');

        $this->assertNull($byId[511]['required_level'], 'a requirement with no level says no level; it is never turned into a number');
        $this->assertFalse($byId[511]['is_mandatory']);
        $this->assertSame(0, $byId[512]['item_count'], 'a competency with no items is listed, with zero');

        $this->assertArrayNotHasKey(900, $byId, "another organisation's competency is not this role's requirement");
        $this->assertSame(1, $r['not_counted']);

        // a retired competency still counts: the requirements table lists it and the gap reads it (FO11 changes all three together)
        $this->assertArrayHasKey(513, $byId);

        $names = $this->allNames($r);
        $this->assertNotContains('Other organisation item', $names);
        $this->assertNotContains('Stray row of another organisation', $names, "an item stamped with another organisation never shows, even under this organisation's competency");

        // the same wording as a Skill and as Knowledge is two items (the kind is part of what an item is)
        $this->assertSame(['Writing a clear brief'], array_column($this->items($r, 'skill'), 'name'));
        $this->assertSame(['Writing a clear brief'], array_column($this->items($r, 'knowledge'), 'name'));
        $this->assertSame([null], array_column($this->items($r, 'skill')[0]['competencies'], 'required_level'));
    }

    public function test_an_item_whose_library_row_is_gone_and_has_no_wording_is_shown_as_missing_not_dropped(): void
    {
        DB::table('competency_kasba_item')->insert(['sub_institute_id' => self::T, 'competency_id' => 512, 'kasba_type' => 'ability', 'item_id' => 8999, 'item_label' => null, 'weight' => 1]);

        $r = (new RoleNeeds())->forRole(self::T, 5002);
        $ability = array_values(array_filter($this->items($r, 'ability'), fn ($i) => $i['item_id'] === 8999));

        $this->assertCount(1, $ability);
        $this->assertNull($ability[0]['name']);
        $this->assertTrue($ability[0]['name_missing']);
    }

    public function test_a_task_is_broken_down_the_same_way_and_has_no_level_of_its_own(): void
    {
        $r = (new RoleNeeds())->forTask(self::T, 20294);

        $this->assertSame('task', $r['scope']);
        $this->assertSame('ready', $r['state']);
        $this->assertFalse($r['levels'], 'the level comes from the role, not from the task');
        $this->assertSame(['id' => 20294, 'name' => 'Participate in discussions with stakeholders to understand user requirements', 'context' => 'Full Stack Developer'], $r['subject']);
        $this->assertSame(['Secure Software Engineering'], array_column($r['requirements'], 'competency_name'));
        $this->assertSame([null], array_column($r['requirements'], 'required_level'));
        $this->assertSame(['knowledge' => 1, 'ability' => 1, 'skill' => 1, 'behaviour' => 0, 'attitude' => 1], $r['counts']['by_kind']);
        $this->assertSame(self::KINDS, array_column($r['groups'], 'kind'));
        $this->assertNull($this->items($r, 'attitude')[0]['competencies'][0]['required_level']);
    }

    public function test_a_task_whose_competencies_share_an_item_lists_it_once(): void
    {
        $r = (new RoleNeeds())->forTask(self::T, 20180);

        $knowledge = $this->items($r, 'knowledge');
        $this->assertCount(1, $knowledge);
        $this->assertSame([501, 502], array_column($knowledge[0]['competencies'], 'competency_id'));
        $this->assertSame(2, $r['counts']['shared_items']);
    }

    public function test_a_task_this_organisation_has_not_mapped_says_so_and_a_retired_competency_does_not_count(): void
    {
        // another organisation maps task 20299 (see the world); this one does not, so it has nothing - and must not borrow the other's answer
        $unmapped = (new RoleNeeds())->forTask(self::T, 20299);
        $this->assertSame('empty', $unmapped['state']);
        $this->assertSame([], $unmapped['requirements']);
        $this->assertSame(0, $unmapped['counts']['items']);
        $this->assertSame('Develop scalable server-side systems and APIs', $unmapped['subject']['name']);

        // a task whose only competency is retired has nothing to show (the task readers - forTask and the map list - skip retired competencies too)
        $this->assertSame('empty', (new RoleNeeds())->forTask(self::T, 20301)['state']);

        $this->assertNull((new RoleNeeds())->forTask(self::T, 99999999), 'no such catalogue task');
    }

    public function test_a_role_of_another_organisation_or_a_retired_role_is_not_found(): void
    {
        $this->assertNull((new RoleNeeds())->forRole(self::T, 6001), "another organisation's role");
        $this->assertNull((new RoleNeeds())->forRole(self::OTHER, 4342), 'asked from the other side');
        $this->assertNull((new RoleNeeds())->forRole(self::T, 5003), 'a retired role');
        $this->assertNull((new RoleNeeds())->forRole(self::T, 99999999), 'no such role');
    }
}
