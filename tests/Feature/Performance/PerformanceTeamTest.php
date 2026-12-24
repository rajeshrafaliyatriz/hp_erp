<?php

namespace Tests\Feature\Performance;

use App\Support\Performance\PerformanceTeam;
use Illuminate\Support\Facades\DB;

/**
 * Whom a person reaches (23 Dec 2026, the owner's "team nu"): the unit tests of App\Support\Performance\PerformanceTeam.
 *
 * The answer is `null` for everybody of the organisation (administrator, HR, executive, auditor), a list of user ids for a reporting manager or a department head (the reporting line
 * below them, the departments they head with their sub-departments, themself), and themself only for anybody else. These pin the lists exactly, the loops that must end, the depth cap, the
 * organisation boundary, and that the walks stay breadth-first with one query per level (the live host is MariaDB 10.1: no recursive query, no window function, no JSON).
 */
class PerformanceTeamTest extends TeamScopeWorldTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    /** Sorted copy of ids, so a list is compared as a set. @param array<int, int> $ids @return array<int, int> */
    private function sorted(array $ids): array
    {
        sort($ids);

        return array_values($ids);
    }

    private function reach(int $callerId, int $tenant = self::ORG): ?array
    {
        return PerformanceTeam::reach($callerId, $tenant);
    }

    /* ------------------------------------------------------------------ the answer for each person of the world */

    public function test_a_reporting_manager_reaches_the_reporting_line_below_them_and_themself(): void
    {
        $this->assertSame($this->sorted([$this->meera, $this->asha, $this->ravi, $this->nila]), $this->reach($this->meera), 'direct report, their report, and one more level');
        $this->assertSame($this->sorted([$this->maya, $this->omar]), $this->reach($this->maya));
    }

    public function test_a_department_head_reaches_the_people_of_the_departments_they_head_and_the_ones_below_them(): void
    {
        $this->assertSame(
            $this->sorted([$this->dhruv, $this->dev1, $this->plat1, $this->qa1]),
            $this->reach($this->dhruv),
            'Development, Platform (below it) and Platform QA (below that), and Dhruv'
        );
    }

    public function test_a_line_manager_with_no_reports_and_no_department_reaches_only_themself(): void
    {
        $this->assertSame([$this->nina], $this->reach($this->nina), 'no fallback to the department of the manager, to their peers or to the organisation');
    }

    public function test_everybody_who_reads_the_organisation_reaches_everybody_and_the_answer_is_null(): void
    {
        foreach (['administrator' => $this->adam, 'HR manager' => $this->hema, 'executive' => $this->xavier, 'auditor' => $this->arun] as $who => $caller) {
            $this->assertNull($this->reach($caller), $who);
        }
    }

    public function test_an_ordinary_employee_and_roles_that_are_not_line_management_reach_themself_only(): void
    {
        DB::table('tbluserprofilemaster')->insert([
            ['id' => 26, 'name' => 'Recruiter', 'role_key' => 'recruiter'],
            ['id' => 27, 'name' => 'Something Nobody Defined', 'role_key' => null],
        ]);
        $recruiter = $this->person('Rita', 26, self::ORG, self::LEGAL);
        $unresolved = $this->person('Uma', 27, self::ORG, self::LEGAL);
        $this->reportsTo($this->eve, $recruiter);      // a person who has a report is not made a manager by it: the role decides

        foreach (['an Employee' => $this->eve, 'a recruiter' => $recruiter, 'a profile that resolves to no role' => $unresolved, 'an Employee with a line below them' => $this->asha] as $who => $caller) {
            $this->assertSame([$caller], $this->reach($caller), $who);
        }
    }

    public function test_a_department_is_headed_by_the_role_and_not_by_the_name_in_the_department_row(): void
    {
        // an Employee who is named head of Legal in the department table is not a department head by role: they reach themself only (the role decides, as everywhere)
        DB::table('hrms_departments')->where('id', self::LEGAL)->update(['head_user_id' => $this->eve]);

        $this->assertSame([$this->eve], $this->reach($this->eve));
    }

    public function test_a_caller_who_cannot_be_named_reaches_nobody(): void
    {
        $this->assertSame([], $this->reach(0));
        $this->assertSame([], $this->reach(-5));
        $this->assertSame([], $this->reach(99999), 'a person who does not exist');
        $this->assertFalse(PerformanceTeam::includes(0, self::ORG, $this->asha));
        $this->assertFalse(PerformanceTeam::includes($this->meera, self::ORG, 0), 'nobody reaches "person 0"');
    }

    /* ------------------------------------------------------------------ the reporting line */

    public function test_the_line_is_followed_down_twelve_levels_and_no_further(): void
    {
        $top = $this->person('Top', 21, self::ORG, self::LEGAL);
        $previous = $top;
        $chain = [];
        for ($level = 1; $level <= 13; $level++) {
            $chain[$level] = $this->person('Level' . $level, 17, self::ORG, self::LEGAL);
            $this->reportsTo($chain[$level], $previous);
            $previous = $chain[$level];
        }

        $team = $this->reach($top);

        $this->assertContains($chain[12], $team, 'the twelfth level below is in the team');
        $this->assertNotContains($chain[13], $team, 'the thirteenth is not');
        $this->assertCount(13, $team, 'Top and twelve levels');
    }

    public function test_a_line_that_loops_ends_and_counts_everybody_once(): void
    {
        $boss = $this->person('Loopboss', 21, self::ORG, self::LEGAL);
        $a = $this->person('LoopA', 17, self::ORG, self::LEGAL);
        $b = $this->person('LoopB', 17, self::ORG, self::LEGAL);
        $this->reportsTo($a, $boss);
        $this->reportsTo($b, $a);
        $this->reportsTo($boss, $b);            // the boss reports to their own report's report: a loop of three

        $this->assertSame($this->sorted([$boss, $a, $b]), $this->reach($boss));
        $this->assertSame($this->sorted([$boss, $a, $b]), PerformanceTeam::teamOf($boss, self::ORG), 'teamOf() answers the same');
    }

    public function test_a_loop_is_walked_once_and_not_again_until_the_depth_cap(): void
    {
        // the visited set is what stops a loop: without it the result is the same (the cap ends the walk and a person is counted once) but twelve levels are asked for instead of three
        $boss = $this->person('Loopboss2', 21, self::ORG, self::LEGAL);
        $a = $this->person('LoopC', 17, self::ORG, self::LEGAL);
        $b = $this->person('LoopD', 17, self::ORG, self::LEGAL);
        $this->reportsTo($a, $boss);
        $this->reportsTo($b, $a);
        $this->reportsTo($boss, $b);

        $this->reach($boss);   // the first call also reads the role's profile
        $line = array_filter($this->statementsOf(fn () => $this->reach($boss)), fn (string $sql) => str_contains($sql, 'reporting_manager_id'));
        $this->assertLessThanOrEqual(4, count($line), 'a line of three that loops back is exhausted in three levels (and one more that finds nobody new)');

        // the same for departments: Own parent (200) and Child (201) name each other as parent
        $head = $this->person('Loophead2', 22, self::ORG, self::LEGAL);
        DB::table('hrms_departments')->insert(['id' => 210, 'department' => 'Loop one', 'sub_institute_id' => self::ORG, 'parent_id' => 211, 'head_user_id' => $head, 'deleted_at' => null]);
        DB::table('hrms_departments')->insert(['id' => 211, 'department' => 'Loop two', 'sub_institute_id' => self::ORG, 'parent_id' => 210, 'head_user_id' => null, 'deleted_at' => null]);
        $this->reach($head);
        $tree = array_filter($this->statementsOf(fn () => $this->reach($head)), fn (string $sql) => str_contains($sql, 'parent_id'));
        $this->assertLessThanOrEqual(4, count($tree), 'two departments that name each other as parent are exhausted in two levels (and one more that finds nobody new)');
    }

    public function test_a_person_who_names_themself_is_not_their_own_report_twice_and_does_not_loop(): void
    {
        $this->reportsTo($this->eve, $this->eve);
        $this->reportsTo($this->nina, $this->nina);

        $this->assertSame([$this->nina], $this->reach($this->nina), 'a manager who names themself has no team because of it');
        $this->assertNotContains($this->eve, $this->reach($this->meera));
    }

    public function test_zero_and_null_reporting_managers_never_match_anybody(): void
    {
        DB::table('tbluser')->whereIn('id', [$this->eve, $this->lena])->update(['reporting_manager_id' => 0]);
        DB::table('tbluser')->where('id', $this->ghost)->update(['reporting_manager_id' => null]);

        foreach ([$this->meera, $this->dhruv, $this->maya, $this->nina] as $manager) {
            $team = $this->reach($manager);
            foreach ([$this->eve, $this->lena] as $unmanaged) {
                $this->assertNotContains($unmanaged, $team, 'a reporting manager of 0 is "none", not a manager called 0');
            }
        }
        $this->assertSame([$this->nina], $this->reach($this->nina));
    }

    public function test_people_of_any_status_are_in_the_team(): void
    {
        $leaver = $this->person('Leaver', 17, self::ORG, self::LEGAL);
        DB::table('tbluser')->where('id', $leaver)->update(['status' => 0, 'deleted_at' => '2026-10-01 10:00:00']);
        $this->reportsTo($leaver, $this->meera);

        $this->assertContains($leaver, $this->reach($this->meera), 'a leaver\'s old review stays with their old manager');
    }

    public function test_the_reporting_line_and_the_departments_are_added_together(): void
    {
        $this->reportsTo($this->lena, $this->dhruv);
        $this->reportsTo($this->eve, $this->lena);

        $this->assertSame($this->sorted([$this->dhruv, $this->dev1, $this->plat1, $this->qa1, $this->lena, $this->eve]), $this->reach($this->dhruv));
    }

    /* ------------------------------------------------------------------ the department tree */

    public function test_a_deleted_department_gives_nothing_and_neither_does_a_deleted_one_below_a_headed_one(): void
    {
        // Retired (16) is deleted and headed by Dhruv: Ghost is not his. A deleted sub-department cuts off everything under it.
        $this->assertNotContains($this->ghost, $this->reach($this->dhruv));

        DB::table('hrms_departments')->insert(['id' => 30, 'department' => 'Cut', 'sub_institute_id' => self::ORG, 'parent_id' => self::DEVELOPMENT, 'head_user_id' => null, 'deleted_at' => '2026-10-01 10:00:00']);
        DB::table('hrms_departments')->insert(['id' => 31, 'department' => 'Under the cut', 'sub_institute_id' => self::ORG, 'parent_id' => 30, 'head_user_id' => null, 'deleted_at' => null]);
        $underTheCut = $this->person('Undercut', 17, self::ORG, 31);

        $this->assertNotContains($underTheCut, $this->reach($this->dhruv), 'the walk cannot pass through a deleted department');
    }

    public function test_the_department_tree_is_followed_down_twelve_levels_and_no_further(): void
    {
        $head = $this->person('Deepboss', 22, self::ORG, self::LEGAL);
        DB::table('hrms_departments')->insert(['id' => 100, 'department' => 'Root', 'sub_institute_id' => self::ORG, 'parent_id' => null, 'head_user_id' => $head, 'deleted_at' => null]);
        $inLevel = [0 => $this->person('Level0', 17, self::ORG, 100)];
        for ($level = 1; $level <= 13; $level++) {
            DB::table('hrms_departments')->insert(['id' => 100 + $level, 'department' => 'Level ' . $level, 'sub_institute_id' => self::ORG, 'parent_id' => 99 + $level, 'head_user_id' => null, 'deleted_at' => null]);
            $inLevel[$level] = $this->person('Level' . $level, 17, self::ORG, 100 + $level);
        }

        $team = $this->reach($head);

        $this->assertContains($inLevel[12], $team, 'the twelfth sub-department below the one that is headed is in');
        $this->assertNotContains($inLevel[13], $team, 'the thirteenth is not');
        $this->assertContains($inLevel[0], $team);
    }

    public function test_a_department_that_is_its_own_parent_or_loops_back_ends(): void
    {
        $head = $this->person('Loophead', 22, self::ORG, self::LEGAL);
        DB::table('hrms_departments')->insert(['id' => 200, 'department' => 'Own parent', 'sub_institute_id' => self::ORG, 'parent_id' => 200, 'head_user_id' => $head, 'deleted_at' => null]);
        DB::table('hrms_departments')->insert(['id' => 201, 'department' => 'Child', 'sub_institute_id' => self::ORG, 'parent_id' => 200, 'head_user_id' => null, 'deleted_at' => null]);
        DB::table('hrms_departments')->where('id', 200)->update(['parent_id' => 201]);   // 200 -> 201 -> 200
        $member = $this->person('Looper', 17, self::ORG, 201);

        $this->assertSame($this->sorted([$head, $member]), $this->reach($head));
    }

    public function test_a_department_with_no_parent_value_or_zero_never_joins_a_headed_tree(): void
    {
        // parent_id 0 (this table's own "none" in places) and NULL must not make a department a child of "department 0" or of anything
        DB::table('hrms_departments')->insert(['id' => 300, 'department' => 'Zero parent', 'sub_institute_id' => self::ORG, 'parent_id' => 0, 'head_user_id' => null, 'deleted_at' => null]);
        $inZero = $this->person('Inzero', 17, self::ORG, 300);

        $this->assertNotContains($inZero, $this->reach($this->dhruv));
    }

    public function test_a_department_of_another_organisation_named_by_a_head_of_this_one_gives_nothing(): void
    {
        // Dhruv is named head of Operations (21) of organisation 7, and Olga of organisation 7 has department_id 11 (Development's id): neither makes them his
        $team = $this->reach($this->dhruv);

        $this->assertNotContains($this->pia, $team);
        $this->assertNotContains($this->olga, $team);
    }

    /* ------------------------------------------------------------------ the organisation boundary */

    public function test_a_person_of_another_organisation_who_names_a_manager_here_is_not_in_their_team_and_the_manager_reaches_nobody_there(): void
    {
        $this->assertNotContains($this->pia, $this->reach($this->meera), 'Pia is of organisation 7 and names Meera as her manager');
        $this->assertSame([], $this->reach($this->meera, self::OTHER_ORG), 'Meera is of organisation 6: she reaches nobody in 7, Pia included');
        $this->assertSame([], PerformanceTeam::teamOf($this->dhruv, self::OTHER_ORG), 'Operations of organisation 7 names Dhruv, who is of 6');
        $this->assertSame($this->sorted([$this->oscar, $this->olga]), $this->reach($this->oscar, self::OTHER_ORG), 'organisation 7\'s own manager reaches their own report');
    }

    public function test_everybody_who_reads_the_organisation_gets_null_only_for_their_own_organisation(): void
    {
        $this->assertNull($this->reach($this->hema, self::ORG));
        $this->assertSame([], $this->reach($this->hema, self::OTHER_ORG), 'HR of organisation 6 reaches nobody of organisation 7');
    }

    /* ------------------------------------------------------------------ includes() and isLineManager() */

    public function test_includes_answers_for_one_person(): void
    {
        $this->assertTrue(PerformanceTeam::includes($this->meera, self::ORG, $this->nila));
        $this->assertTrue(PerformanceTeam::includes($this->meera, self::ORG, $this->meera), 'a person is always in their own reach');
        $this->assertFalse(PerformanceTeam::includes($this->meera, self::ORG, $this->maya), 'a peer');
        $this->assertFalse(PerformanceTeam::includes($this->asha, self::ORG, $this->meera), 'a person does not reach their own manager');
        $this->assertFalse(PerformanceTeam::includes($this->dhruv, self::ORG, $this->lena));
        $this->assertTrue(PerformanceTeam::includes($this->hema, self::ORG, $this->lena));
        $this->assertTrue(PerformanceTeam::includes($this->eve, self::ORG, $this->eve));
        $this->assertFalse(PerformanceTeam::includes($this->eve, self::ORG, $this->asha));
    }

    public function test_is_line_manager_is_true_for_the_two_line_roles_only(): void
    {
        foreach (['Meera' => $this->meera, 'Dhruv' => $this->dhruv, 'Maya' => $this->maya, 'Nina' => $this->nina] as $who => $caller) {
            $this->assertTrue(PerformanceTeam::isLineManager($caller), $who);
        }
        foreach (['HR' => $this->hema, 'auditor' => $this->arun, 'administrator' => $this->adam, 'executive' => $this->xavier, 'an Employee' => $this->asha, 'nobody' => 0] as $who => $caller) {
            $this->assertFalse(PerformanceTeam::isLineManager($caller), $who);
        }
    }

    /* ------------------------------------------------------------------ the cost: MariaDB 10.1 safe, and bounded */

    /** @return array<int, string> the statements a call sent */
    private function statementsOf(callable $call): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $call();
        DB::disableQueryLog();

        return array_map(fn (array $entry) => strtolower((string) $entry['query']), DB::getQueryLog());
    }

    public function test_the_walks_use_no_recursive_query_no_window_function_and_no_json(): void
    {
        $statements = array_merge(
            $this->statementsOf(fn () => $this->reach($this->meera)),
            $this->statementsOf(fn () => $this->reach($this->dhruv)),
            $this->statementsOf(fn () => PerformanceTeam::includes($this->meera, self::ORG, $this->nila))
        );

        $this->assertNotEmpty($statements);
        foreach ($statements as $sql) {
            $this->assertDoesNotMatchRegularExpression('/\bwith\s+(recursive\s+)?\w+\s+as\s*\(|\brecursive\b/', $sql, 'no common table expression (MariaDB 10.1 has none)');
            $this->assertDoesNotMatchRegularExpression('/\bover\s*\(|\brow_number\b|\bdense_rank\b/', $sql, 'no window function');
            $this->assertDoesNotMatchRegularExpression('/\bjson_|->>|->\'/', $sql, 'no JSON function');
        }
    }

    public function test_the_number_of_queries_follows_the_depth_and_never_the_number_of_people(): void
    {
        $this->reach($this->meera);   // the first call also reads the role's profile, which RoleKey then remembers: measure the second
        $this->reach($this->dhruv);
        $meeraSmall = count($this->statementsOf(fn () => $this->reach($this->meera)));
        $dhruvSmall = count($this->statementsOf(fn () => $this->reach($this->dhruv)));

        // forty more direct reports of Meera, and forty more people in Platform for Dhruv: the same depth, many more people
        for ($i = 0; $i < 40; $i++) {
            $this->reportsTo($this->person('Extra' . $i, 17, self::ORG, self::LEGAL), $this->meera);
        }
        for ($i = 0; $i < 40; $i++) {
            $this->person('Dept' . $i, 17, self::ORG, self::PLATFORM);
        }

        $this->assertSame($meeraSmall, count($this->statementsOf(fn () => $this->reach($this->meera))), 'Meera: the same queries for 44 people as for 4');
        $this->assertSame($dhruvSmall, count($this->statementsOf(fn () => $this->reach($this->dhruv))), 'Dhruv: the same queries for 44 people as for 4');
        $this->assertLessThanOrEqual(30, $dhruvSmall, 'a handful per call, at most one per level of the line and of the tree');
        $this->assertCount(44, $this->reach($this->meera));
        $this->assertCount(44, $this->reach($this->dhruv));
    }

    public function test_a_row_that_names_nobody_is_reached_by_those_who_reach_everybody_and_by_nobody_else(): void
    {
        // an old note or file whose person column is empty (the column is nullable): "person 0" is part of everybody's records for those who reach everybody (cold review 24 Dec 2026, CR-4)
        foreach (['hema', 'adam', 'xavier', 'arun'] as $reader) {
            $this->assertTrue(PerformanceTeam::includes($this->{$reader}, self::ORG, 0), $reader . ' reaches the rows that name nobody');
        }

        // never a line manager's team, never an ordinary employee, and never HR of ANOTHER organisation: a 0 or a NULL is not a person
        foreach (['meera', 'dhruv', 'maya', 'nina', 'eve', 'asha'] as $other) {
            $this->assertFalse(PerformanceTeam::includes($this->{$other}, self::ORG, 0), $other . ' does not');
        }
        $this->assertFalse(PerformanceTeam::includes($this->hema, self::OTHER_ORG, 0), 'HR of organisation 6 reaches nobody in organisation 7');
        $this->assertFalse(PerformanceTeam::includes(0, self::ORG, 0), 'nobody asks');
    }

    public function test_a_wide_level_is_asked_for_in_chunks_the_engine_accepts(): void
    {
        // 1,200 direct reports: the second level asks for 1,200 ids, which is sent in chunks of 500 so no statement carries more than the engine's variable limit
        $rows = [];
        for ($i = 0; $i < 1200; $i++) {
            $rows[] = [
                'user_name' => 'wide' . $i, 'first_name' => 'Wide' . $i, 'last_name' => 'Test', 'sub_institute_id' => self::ORG, 'user_profile_id' => 17,
                'department_id' => self::LEGAL, 'reporting_manager_id' => $this->nina, 'status' => 1,
            ];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('tbluser')->insert($chunk);
        }

        $team = $this->reach($this->nina);

        $this->assertCount(1201, $team, 'Nina and all 1,200');
        $perStatement = array_map(fn (string $sql) => substr_count($sql, '?'), $this->statementsOf(fn () => $this->reach($this->nina)));
        $this->assertLessThanOrEqual(520, max($perStatement), 'no statement carries more than a chunk of ids');
    }
}
