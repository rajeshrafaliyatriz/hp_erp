<?php

namespace Tests\Feature\Performance;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A reporting manager or a department head is given the people, rows and figures of their own TEAM and no others (23 Dec 2026, the owner's "team nu"), on every list, board, filter list,
 * overview figure, comparison, timeline and activity feed of the Performance centre. Real requests over the real route table; the exact people each caller is given are written below by hand.
 *
 * HR, the administrator, an executive and an auditor are given everybody of the organisation (and nobody of the other one), as before; an ordinary Employee is given their own rows, as before.
 * A line manager's lists of REVIEWS and GOALS used to give them only their own rows (since 21 Dec 2026); they now give the team's (the reviews also the ones that name them as the manager). The
 * lists of appraisals, pay revisions and bonuses are NOT widened: a line manager has never read those for anybody but themself.
 */
class TeamScopeListsTest extends TeamScopeWorldTestCase
{
    /** everybody who has a review in organisation 6 */
    private const ALL = ['asha', 'ravi', 'nila', 'meera', 'dhruv', 'dev1', 'plat1', 'qa1', 'ghost', 'omar', 'maya', 'nina', 'eve', 'hema', 'arun', 'lena'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    /**
     * Each caller and the people whose REVIEWS they are given (their team, and the reviews that name them as the manager).
     *
     * @return array<string, array{0: string, 1: array<int, string>}>
     */
    public static function reviewLists(): array
    {
        return [
            'the administrator' => ['adam', self::ALL],
            'HR'                => ['hema', self::ALL],
            'an executive'      => ['xavier', self::ALL],
            'an auditor'        => ['arun', self::ALL],
            'a reporting manager (a line three levels deep, and a review that names her)' => ['meera', ['meera', 'asha', 'ravi', 'nila', 'lena']],
            'a department head (a department, a sub-department, a sub-sub-department)'    => ['dhruv', ['dhruv', 'dev1', 'plat1', 'qa1']],
            'another reporting manager'  => ['maya', ['maya', 'omar']],
            'a manager with no team'     => ['nina', ['nina']],
            'an Employee'                => ['eve', ['eve']],
        ];
    }

    /** @return array<int, int> the ids a response lists at `$key` of each item of its data, ascending */
    private function idsFrom(TestResponse $response, callable $pick): array
    {
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $ids = array_map($pick, $response->json('data'));
        sort($ids);

        return $ids;
    }

    /** @param array<int, string> $names */
    private function assertPeople(array $names, array $ids, string $what): void
    {
        $this->assertSame($this->idsOf($names), array_values($ids), $what . ': expected ' . $this->namesOf($this->idsOf($names)) . ', got ' . $this->namesOf($ids));
    }

    /* ------------------------------------------------------------------ the lists of reviews and goals */

    #[DataProvider('reviewLists')]
    public function test_the_list_of_reviews_gives_each_caller_their_people(string $caller, array $names): void
    {
        $response = $this->api($this->{$caller}, 'GET', '/performance/reviews?per_page=100');

        $this->assertPeople($names, $this->idsFrom($response, fn (array $row) => $row['employee']['id']), 'the Employee List');
        $this->assertSame(count($names), $response->json('pagination.total'), 'the total counts the same rows');
    }

    #[DataProvider('reviewLists')]
    public function test_the_review_board_gives_each_caller_the_same_people_and_counts_the_same(string $caller, array $names): void
    {
        $columns = $this->api($this->{$caller}, 'GET', '/performance/reviews/board?column_limit=200')->json('data');

        $cards = [];
        $counted = 0;
        foreach ($columns as $column) {
            $counted += $column['column_total'];
            foreach ($column['cards'] as $card) {
                $cards[] = $card['employee']['id'];
            }
        }
        sort($cards);

        $this->assertPeople($names, $cards, 'the Review Board cards');
        $this->assertSame(count($names), $counted, 'the column totals are counted over the same rows as the cards');
    }

    public function test_a_line_manager_cannot_widen_the_review_list_by_naming_somebody_outside_their_team(): void
    {
        $response = $this->api($this->meera, 'GET', '/performance/reviews?user_id_filter=' . $this->dev1);

        $this->assertSame([], $response->json('data'), 'the filter narrows the team, it does not widen it');
        $this->assertSame([$this->asha], $this->idsFrom($this->api($this->meera, 'GET', '/performance/reviews?user_id_filter=' . $this->asha), fn (array $row) => $row['employee']['id']));
    }

    /** @return array<string, array{0: string, 1: array<int, string>}> goals are reached by the TEAM only: the review that names a manager gives them nothing here */
    public static function goalLists(): array
    {
        return [
            'the administrator' => ['adam', self::ALL],
            'HR'                => ['hema', self::ALL],
            'an executive'      => ['xavier', self::ALL],
            'an auditor'        => ['arun', self::ALL],
            'a reporting manager (not Lena: only her review names her)' => ['meera', ['meera', 'asha', 'ravi', 'nila']],
            'a department head'          => ['dhruv', ['dhruv', 'dev1', 'plat1', 'qa1']],
            'another reporting manager'  => ['maya', ['maya', 'omar']],
            'a manager with no team'     => ['nina', ['nina']],
            'an Employee'                => ['eve', ['eve']],
        ];
    }

    #[DataProvider('goalLists')]
    public function test_the_list_of_goals_and_its_totals_give_each_caller_their_people(string $caller, array $names): void
    {
        $response = $this->api($this->{$caller}, 'GET', '/performance/goals?per_page=100');

        $this->assertPeople($names, $this->idsFrom($response, fn (array $row) => $row['user_id']), 'the Goals tab');
        $this->assertSame(count($names), $response->json('summary.total'), 'the totals above the list are counted from the same rows');
    }

    /** @return array<string, array{0: string}> */
    public static function payLists(): array
    {
        return ['appraisals' => ['/performance/appraisals?per_page=100'], 'pay revisions' => ['/performance/compensation?per_page=100'], 'bonuses' => ['/performance/bonus?per_page=100']];
    }

    #[DataProvider('payLists')]
    public function test_the_lists_of_appraisals_pay_revisions_and_bonuses_stay_their_own_for_a_line_manager(string $path): void
    {
        $this->payRowsForEverybody();

        foreach (['meera' => ['meera'], 'dhruv' => ['dhruv'], 'maya' => ['maya'], 'nina' => ['nina'], 'eve' => ['eve']] as $caller => $names) {
            $response = $this->api($this->{$caller}, 'GET', $path);
            $this->assertPeople($names, $this->idsFrom($response, fn (array $row) => $row['user_id']), $caller . ' reads their own rows only: what a team is paid is not given to a line manager');
            $this->assertSame(1, $response->json('summary.total'));
        }

        foreach (['adam', 'hema', 'xavier', 'arun'] as $caller) {
            $this->assertPeople(self::ALL, $this->idsFrom($this->api($this->{$caller}, 'GET', $path), fn (array $row) => $row['user_id']), $caller . ' reads the whole organisation, and not the other one');
        }
    }

    /* ------------------------------------------------------------------ the pick lists and the options */

    public function test_the_filter_lists_name_the_callers_team_and_not_the_organisation(): void
    {
        $expected = [
            'adam' => [$this->everybodyOfTheOrganisation(), ['hema', 'meera']],
            'hema' => [$this->everybodyOfTheOrganisation(), ['hema', 'meera']],
            'xavier' => [$this->everybodyOfTheOrganisation(), ['hema', 'meera']],
            'arun' => [$this->everybodyOfTheOrganisation(), ['hema', 'meera']],
            'meera' => [$this->idsOf(['meera', 'asha', 'ravi', 'nila']), ['hema', 'meera']],     // her team's reviews name HR, and Lena's review names her
            'dhruv' => [$this->idsOf(['dhruv', 'dev1', 'plat1', 'qa1']), ['hema']],
            'maya' => [$this->idsOf(['maya', 'omar']), ['hema']],
            'nina' => [$this->idsOf(['nina']), ['hema']],
            'eve' => [[], []],                                                                    // an Employee is offered no directory (as before)
        ];

        foreach ($expected as $caller => [$employees, $managers]) {
            $response = $this->api($this->{$caller}, 'GET', '/performance/filters');
            $this->assertSame(200, $response->getStatusCode());

            $given = array_map('intval', array_column($response->json('data.employees'), 'value'));
            sort($given);
            $this->assertSame($employees, $given, $caller . ': the employee picker (' . $this->namesOf($given) . ')');

            $givenManagers = array_map('intval', array_column($response->json('data.managers'), 'value'));
            sort($givenManagers);
            $this->assertSame($this->idsOf($managers), $givenManagers, $caller . ': the managers named on reviews');
        }
    }

    public function test_the_department_and_job_role_options_come_from_the_reviews_the_caller_reaches(): void
    {
        // Eve's review is in a department nobody else's is, and carries a job role: only the people who reach Eve are offered them
        DB::table('hrms_departments')->insert(['id' => 40, 'department' => 'Only Eve', 'sub_institute_id' => self::ORG, 'parent_id' => null, 'head_user_id' => null, 'deleted_at' => null]);
        DB::table('s_performance_reviews')->where('id', $this->reviewOf[$this->eve])->update(['department_id' => 40, 'jobrole' => 'Secret Role']);

        $labels = fn (int $caller) => array_column($this->api($caller, 'GET', '/performance/filters')->json('data.departments'), 'label');
        $roles = fn (int $caller) => array_column($this->api($caller, 'GET', '/performance/filters')->json('data.jobroles'), 'value');

        $this->assertContains('Only Eve', $labels($this->hema));
        $this->assertContains('Secret Role', $roles($this->hema));
        foreach ([$this->meera, $this->dhruv, $this->maya, $this->nina] as $manager) {
            $this->assertNotContains('Only Eve', $labels($manager), 'a department that only an outsider\'s review is in');
            $this->assertNotContains('Secret Role', $roles($manager));
            $this->assertContains('Development', $labels($manager), 'the departments of the reviews they do reach');
        }
    }

    /* ------------------------------------------------------------------ the figures */

    /** @return array<string, array{0: string, 1: int, 2: int, 3: int}> caller, the reviews counted, the people in the organisation counted, the pay decisions waiting */
    public static function figures(): array
    {
        return [
            'HR'                          => ['hema', 16, -1, 6],
            'the administrator'           => ['adam', 16, -1, 6],
            'an executive'                => ['xavier', 16, -1, 6],
            'an auditor'                  => ['arun', 16, -1, 6],
            'a reporting manager'         => ['meera', 5, 5, 3],   // her team of four and Lena, whose review names her
            'a department head'           => ['dhruv', 4, 4, 1],
            'another reporting manager'   => ['maya', 2, 2, 1],
            'a manager with no team'      => ['nina', 1, 1, 0],
        ];
    }

    private function waitingPayDecisions(): void
    {
        $common = ['sub_institute_id' => self::ORG, 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00'];
        // pay revisions waiting for a decision: Asha (Meera's), Dev (Dhruv's), Omar (Maya's), Eve (nobody's)
        foreach ([$this->asha, $this->dev1, $this->omar, $this->eve] as $person) {
            DB::table('s_performance_compensation_revisions')->insert($common + ['user_id' => $person, 'status' => 'draft', 'current_ctc' => 100000, 'proposed_ctc' => 110000, 'increment_amount' => 10000, 'increment_pct' => 10]);
        }
        // bonuses waiting: Asha and Ravi, both Meera's
        foreach ([$this->asha, $this->ravi] as $person) {
            DB::table('s_performance_bonus_awards')->insert($common + ['user_id' => $person, 'status' => 'pending_approval', 'amount' => 5000]);
        }
    }

    #[DataProvider('figures')]
    public function test_the_overview_counts_the_callers_people_and_not_the_organisation(string $caller, int $reviews, int $people, int $payDecisions): void
    {
        $this->waitingPayDecisions();
        $response = $this->api($this->{$caller}, 'GET', '/performance/overview');
        $this->assertSame(200, $response->getStatusCode());

        $kpi = fn (string $id) => collect($response->json('data.kpis'))->firstWhere('id', $id)['value'];
        $isLineManager = $people !== -1;
        $people = $people === -1 ? count($this->everybodyOfTheOrganisation()) : $people;

        $this->assertSame($reviews, $response->json('data.totals.total_reviews'), 'reviews counted');
        $this->assertSame((string) $reviews, $kpi('employees_in_cycle'), 'people in the cycle: one review each');
        $this->assertSame((string) $reviews, $kpi('manager_reviews_pending'), 'every review is at the manager\'s stage');
        $this->assertSame($people, $response->json('data.totals.total_employees'), 'people the coverage is measured against');
        if ($isLineManager) {
            $this->assertSame('100% of total employees', collect($response->json('data.kpis'))->firstWhere('id', 'employees_in_cycle')['subtitle'], 'every person the figures are about has a review: never above 100%');
        }
        $this->assertSame($payDecisions, $response->json('data.totals.comp_pending') + $response->json('data.totals.bonus_pending'), 'pay decisions waiting, of the callers people');
    }

    #[DataProvider('figures')]
    public function test_the_timeline_and_the_cycles_count_the_callers_reviews(string $caller, int $reviews): void
    {
        $timeline = $this->api($this->{$caller}, 'GET', '/performance/timeline')->json('data');
        $cycles = $this->api($this->{$caller}, 'GET', '/performance/cycles')->json('data');

        $this->assertSame($reviews, array_sum(array_column($timeline, 'total_reviews')), 'the timeline');
        $this->assertSame($reviews, array_sum(array_column($cycles, 'total_reviews')), 'the cycle list');
        $this->assertSame(0, array_sum(array_column($cycles, 'completed_reviews')));
    }

    public function test_one_cycle_counts_only_the_callers_people(): void
    {
        $devsCycle = (int) DB::table('s_performance_reviews')->where('id', $this->reviewOf[$this->dev1])->value('cycle_id');

        foreach (['hema' => 1, 'adam' => 1, 'dhruv' => 1, 'meera' => 0, 'maya' => 0, 'nina' => 0] as $caller => $expected) {
            $this->assertSame($expected, $this->api($this->{$caller}, 'GET', '/performance/cycles/' . $devsCycle)->json('data.total_reviews'), $caller);
        }
    }

    public function test_the_team_comparison_compares_the_callers_people_in_that_department(): void
    {
        // every review of the world is in department 11 with the same rating: HR compares all 16, a line manager their own people, and a group of fewer than three is told nothing but its size
        $compare = fn (string $caller) => $this->api($this->{$caller}, 'GET', '/performance/team-comparison?department_id=11')->json('data');

        $this->assertSame(16, $compare('hema')['rated_count']);
        $this->assertEquals(4.37, $compare('hema')['average_rating']);
        $this->assertSame(5, $compare('meera')['rated_count']);
        $this->assertEquals(4.37, $compare('meera')['average_rating'], 'five people: an average may be shown');
        $this->assertSame(4, $compare('dhruv')['rated_count']);
        $this->assertSame(2, $compare('maya')['rated_count']);
        $this->assertNull($compare('maya')['average_rating'], 'two people: no average (the small-group rule, over the people she is given)');
        $this->assertSame(1, $compare('nina')['rated_count']);
        $this->assertNull($compare('nina')['average_rating']);
    }

    /* ------------------------------------------------------------------ the activity feed and the audit trail */

    /** One line of the feed about each person's review and goal, a cycle line and a bulk line (about nobody), and a line Meera wrote about a review that is no longer hers to reach. */
    private function feedWorld(): void
    {
        $line = fn (array $over) => $over + ['sub_institute_id' => self::ORG, 'created_at' => '2026-12-05 10:00:00', 'updated_at' => '2026-12-05 10:00:00', 'changes' => null];

        foreach (self::ALL as $name) {
            $person = $this->{$name};
            DB::table('s_performance_activity_log')->insert($line([
                'user_id' => $this->hema, 'actor_name' => 'Hema Test', 'action' => 'updated_review', 'description' => 'updated the review for ' . ucfirst($name),
                'subject_type' => 'review', 'subject_id' => $this->reviewOf[$person], 'subject_name' => 'review ' . $name, 'review_id' => $this->reviewOf[$person], 'cycle_id' => null,
            ]));
            DB::table('s_performance_activity_log')->insert($line([
                'user_id' => $this->hema, 'actor_name' => 'Hema Test', 'action' => 'updated_goal', 'description' => 'updated a goal of ' . ucfirst($name),
                'subject_type' => 'goal', 'subject_id' => $this->goalOf[$person], 'subject_name' => 'goal ' . $name, 'review_id' => null, 'cycle_id' => null,
            ]));
        }
        DB::table('s_performance_activity_log')->insert($line(['user_id' => $this->adam, 'actor_name' => 'Adam Test', 'action' => 'launched_cycle', 'description' => 'launched review cycle FY26', 'subject_type' => 'cycle', 'subject_id' => 1, 'subject_name' => 'cycle']));
        DB::table('s_performance_activity_log')->insert($line(['user_id' => $this->adam, 'actor_name' => 'Adam Test', 'action' => 'bulk_advance', 'description' => 'advanced 3 review(s)', 'subject_type' => 'review', 'subject_id' => null, 'subject_name' => 'bulk']));
        DB::table('s_performance_activity_log')->insert($line([
            'user_id' => $this->meera, 'actor_name' => 'Meera Test', 'action' => 'updated_review', 'description' => 'updated the review for Dev', 'subject_type' => 'review',
            'subject_id' => $this->reviewOf[$this->dev1], 'subject_name' => 'meera on dev1', 'review_id' => $this->reviewOf[$this->dev1],
        ]));
    }

    /** @return array<int, string> the subject names of the feed lines, sorted */
    private function feedOf(string $caller, string $tab = 'feed'): array
    {
        $response = $this->api($this->{$caller}, 'GET', '/performance/activity?per_page=200&tab=' . $tab);
        $this->assertSame(200, $response->getStatusCode());
        $names = array_column($response->json('data'), 'subject_name');
        sort($names);

        return $names;
    }

    /** @param array<int, string> $people */
    private function linesAbout(array $people, array $extra = []): array
    {
        $names = $extra;
        foreach ($people as $name) {
            $names[] = 'review ' . $name;
            $names[] = 'goal ' . $name;
        }
        sort($names);

        return $names;
    }

    public function test_the_feed_gives_a_line_manager_what_happened_to_their_team_and_what_they_did_themselves(): void
    {
        $this->feedWorld();

        // Meera: her team's review and goal lines, the review that names her (Lena's: a review line only), and the line she wrote herself about a review that is not hers now
        $this->assertSame(
            $this->linesAbout(['meera', 'asha', 'ravi', 'nila'], ['review lena', 'meera on dev1']),
            $this->feedOf('meera')
        );
        $this->assertSame($this->linesAbout(['dhruv', 'dev1', 'plat1', 'qa1'], ['meera on dev1']), $this->feedOf('dhruv'), 'and the line Meera wrote about the review of Dev, who is in his team');
        $this->assertSame($this->linesAbout(['maya', 'omar']), $this->feedOf('maya'));
        $this->assertSame($this->linesAbout(['nina']), $this->feedOf('nina'));
    }

    public function test_the_feed_of_everybody_who_reads_the_organisation_is_the_whole_of_it(): void
    {
        $this->feedWorld();
        $whole = $this->linesAbout(self::ALL, ['cycle', 'bulk', 'meera on dev1']);

        foreach (['adam', 'hema', 'xavier', 'arun'] as $caller) {
            $this->assertSame($whole, $this->feedOf($caller), $caller);
        }
    }

    public function test_an_ordinary_employee_still_gets_only_their_own_review_in_the_feed(): void
    {
        $this->feedWorld();

        $this->assertSame(['review eve'], $this->feedOf('eve'), 'unchanged: what they did and what happened on their own review');
    }

    public function test_the_audit_trail_tab_is_narrowed_the_same_way(): void
    {
        $this->feedWorld();
        DB::table('s_performance_activity_log')->whereIn('subject_name', ['review asha', 'review dev1', 'review eve'])->update(['changes' => json_encode([['field' => 'stage', 'label' => 'Stage', 'old' => 'a', 'new' => 'b']])]);

        $this->assertSame(['review asha'], $this->feedOf('meera', 'audit'));
        $this->assertSame(['review dev1'], $this->feedOf('dhruv', 'audit'));
        $this->assertSame([], $this->feedOf('maya', 'audit'));
        $this->assertSame(['review asha', 'review dev1', 'review eve'], $this->feedOf('hema', 'audit'));
    }

    public function test_the_feed_filters_offer_only_the_actors_and_the_modules_of_the_feed_the_caller_is_given(): void
    {
        $this->feedWorld();

        $options = function (string $caller) {
            $data = $this->api($this->{$caller}, 'GET', '/performance/activity/filters')->json('data');
            $actors = array_column($data['actors'], 'label');
            $modules = array_column($data['modules'], 'value');
            sort($actors);
            sort($modules);

            return [$actors, $modules];
        };

        $this->assertSame([['Adam Test', 'Hema Test', 'Meera Test'], ['cycle', 'goal', 'review']], $options('hema'));
        $this->assertSame([['Hema Test', 'Meera Test'], ['goal', 'review']], $options('meera'), 'no cycle, and no Adam');
        $this->assertSame([['Hema Test'], ['goal', 'review']], $options('nina'));
    }

    public function test_a_line_manager_cannot_search_their_way_to_the_feed_of_somebody_outside_their_team(): void
    {
        $this->feedWorld();

        $response = $this->api($this->meera, 'GET', '/performance/activity?per_page=200&search=Dev');
        $this->assertSame(['meera on dev1'], array_column($response->json('data'), 'subject_name'), 'only the line she wrote herself');

        $byReview = $this->api($this->meera, 'GET', '/performance/activity?per_page=200&review_id=' . $this->reviewOf[$this->dev1]);
        $this->assertSame(['meera on dev1'], array_column($byReview->json('data'), 'subject_name'), 'asking for the review of an outsider gives her own line and nothing of what HR did to it');
    }
}
