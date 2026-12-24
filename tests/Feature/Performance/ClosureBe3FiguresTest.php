<?php

namespace Tests\Feature\Performance;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Figures that were the whole organisation's, for people who should not read them (T-B, found in the cold review of 23 Dec 2026, closed 24 Dec 2026).
 *
 *   GET /api/performance/overview   `totals.comp_pending` and `totals.bonus_pending` (and the "Reward Decisions Pending" card, which is their sum): how many pay revisions and bonuses wait for a
 *                                   decision. The route has no gate (every signed-in person reaches it), so an ordinary Employee was told the organisation's count.
 *   GET /api/performance/bonus      `payout_months`: the months in which the organisation pays bonuses, for anybody who opened the Bonus tab.
 *
 * Who reaches what, by hand (the world of TeamScopeWorldTestCase):
 *   the administrator, HR, an executive and an auditor   the organisation's figures, as before
 *   a reporting manager or a department head              the figures of their TEAM (the overview, since 23 Dec 2026). The Bonus tab of a line manager lists their own decided rows only
 *                                                          (TeamScopeListsTest), so its months are the months of those rows: the months the TEAM is paid in would say when the team's bonuses
 *                                                          come, which is what the list does not give them
 *   an ordinary Employee                                   the overview: 0 and 0 (the keys stay, the card reads "0"); the Bonus tab: the months of their own decided rows (none while theirs
 *                                                          are still being decided, which is also what their list shows)
 *
 * Real requests over the real route table.
 */
class ClosureBe3FiguresTest extends TeamScopeWorldTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    /* ------------------------------------------------------------------ the overview */

    /** Pay revisions waiting: Asha (Meera's), Dev (Dhruv's), Omar (Maya's), Eve (nobody's), Olga (the other organisation). Bonuses waiting: Asha and Ravi (Meera's), Pia (the other organisation). */
    private function waitingPayDecisions(): void
    {
        $common = ['created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00'];
        foreach ([[$this->asha, self::ORG], [$this->dev1, self::ORG], [$this->omar, self::ORG], [$this->eve, self::ORG], [$this->olga, self::OTHER_ORG]] as [$person, $tenant]) {
            DB::table('s_performance_compensation_revisions')->insert($common + ['sub_institute_id' => $tenant, 'user_id' => $person, 'status' => 'draft', 'current_ctc' => 100000, 'proposed_ctc' => 110000, 'increment_amount' => 10000, 'increment_pct' => 10]);
        }
        foreach ([[$this->asha, self::ORG], [$this->ravi, self::ORG], [$this->pia, self::OTHER_ORG]] as [$person, $tenant]) {
            DB::table('s_performance_bonus_awards')->insert($common + ['sub_institute_id' => $tenant, 'user_id' => $person, 'status' => 'pending_approval', 'amount' => 5000]);
        }
    }

    /** @return array{comp: int, bonus: int, card: string} what the overview tells the caller about pay decisions waiting */
    private function payDecisionsSeenBy(int $caller, string $query = ''): array
    {
        $response = $this->api($caller, 'GET', '/performance/overview' . $query);
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());

        $card = collect($response->json('data.kpis'))->firstWhere('id', 'reward_decisions_pending');
        $this->assertNotNull($card, 'the card is still there');

        return ['comp' => $response->json('data.totals.comp_pending'), 'bonus' => $response->json('data.totals.bonus_pending'), 'card' => $card['value']];
    }

    /** @return array<string, array{0: string, 1: int, 2: int}> caller, pay revisions waiting, bonuses waiting */
    public static function payDecisionsEachCallerIsTold(): array
    {
        return [
            'the administrator'                        => ['adam', 4, 2],
            'HR'                                       => ['hema', 4, 2],
            'an executive'                             => ['xavier', 4, 2],
            'an auditor'                               => ['arun', 4, 2],
            'a reporting manager (her team)'           => ['meera', 1, 2],
            'a department head (his team)'             => ['dhruv', 1, 0],
            'another reporting manager'                => ['maya', 1, 0],
            'a manager with nobody in the team'        => ['nina', 0, 0],
            'an Employee with a proposal waiting'      => ['asha', 0, 0],
            'an Employee with a pay revision waiting'  => ['eve', 0, 0],
            'an Employee with nothing waiting'         => ['qa1', 0, 0],
        ];
    }

    #[DataProvider('payDecisionsEachCallerIsTold')]
    public function test_the_overview_tells_each_caller_the_pay_decisions_they_may_know_of(string $caller, int $comp, int $bonus): void
    {
        $this->waitingPayDecisions();

        $seen = $this->payDecisionsSeenBy($this->{$caller});

        $this->assertSame($comp, $seen['comp'], $caller . ': pay revisions waiting for a decision');
        $this->assertSame($bonus, $seen['bonus'], $caller . ': bonuses waiting for a decision');
        $this->assertSame((string) ($comp + $bonus), $seen['card'], $caller . ': the card is their sum');
    }

    public function test_an_employee_keeps_every_key_of_the_overview_and_is_told_zero_not_nothing(): void
    {
        $this->waitingPayDecisions();

        $response = $this->api($this->eve, 'GET', '/performance/overview');

        $this->assertSame(['total_employees', 'total_reviews', 'comp_pending', 'bonus_pending'], array_keys($response->json('data.totals')), 'the shape the screen reads');
        $this->assertSame(0, $response->json('data.totals.comp_pending'));
        $this->assertSame(0, $response->json('data.totals.bonus_pending'));
        $this->assertSame(['active_cycles', 'employees_in_cycle', 'self_reviews_pending', 'manager_reviews_pending', 'calibration_pending', 'final_ratings_completed', 'reward_decisions_pending'], array_column($response->json('data.kpis'), 'id'));
        $this->assertSame('0', collect($response->json('data.kpis'))->firstWhere('id', 'reward_decisions_pending')['value']);
        $this->assertSame('Not yet finalized', collect($response->json('data.kpis'))->firstWhere('id', 'reward_decisions_pending')['subtitle']);
    }

    public function test_the_other_organisations_decisions_are_nobodys_count_here(): void
    {
        $this->waitingPayDecisions();

        // organisation 6 has four pay revisions and two bonuses waiting; organisation 7 has one and one: HR of organisation 6 is told its own, never the sum
        $seen = $this->payDecisionsSeenBy($this->hema);

        $this->assertSame(4, $seen['comp']);
        $this->assertSame(2, $seen['bonus']);
    }

    public function test_a_cycle_still_narrows_what_hr_is_told_and_a_decided_row_is_not_waiting(): void
    {
        $this->waitingPayDecisions();
        $cycle = $this->cycle('FY26 pay');
        DB::table('s_performance_compensation_revisions')->where('user_id', $this->asha)->update(['cycle_id' => $cycle]);
        DB::table('s_performance_bonus_awards')->where('user_id', $this->ravi)->update(['status' => 'approved']);

        $this->assertSame(['comp' => 1, 'bonus' => 0, 'card' => '1'], $this->payDecisionsSeenBy($this->hema, '?cycle_id=' . $cycle), 'one cycle: Asha\'s revision, and no bonus of that cycle');
        $this->assertSame(['comp' => 4, 'bonus' => 1, 'card' => '5'], $this->payDecisionsSeenBy($this->hema), 'all cycles: Ravi\'s approved bonus is decided, so it no longer waits');
    }

    public function test_every_signed_in_person_reaches_the_overview_and_the_bonus_tab_so_the_answer_is_what_protects_them(): void
    {
        // these two routes have no role gate (the controllers decide what each person is told): the question "which roles reach them" is answered by this loop
        foreach (['adam', 'hema', 'xavier', 'arun', 'meera', 'dhruv', 'maya', 'nina', 'eve', 'asha', 'qa1'] as $caller) {
            $this->assertSame(200, $this->api($this->{$caller}, 'GET', '/performance/overview')->getStatusCode(), $caller . ' on the overview');
            $this->assertSame(200, $this->api($this->{$caller}, 'GET', '/performance/bonus')->getStatusCode(), $caller . ' on the Bonus tab');
        }

        foreach (['GET /api/performance/overview', 'GET /api/performance/bonus'] as $line) {
            [$method, $uri] = explode(' ', $line);
            $route = app('router')->getRoutes()->match(\Illuminate\Http\Request::create($uri, $method));
            $this->assertSame([], array_values(array_filter($route->gatherMiddleware(), fn ($m) => is_string($m) && (str_starts_with($m, 'profile:') || str_starts_with($m, 'subject:')))), $line . ' has no role gate');
        }
    }

    /* ------------------------------------------------------------------ the payout months of the Bonus tab */

    /**
     * Seven bonuses of organisation 6: Asha 2026-11, Ravi 2026-12 (paid) and 2026-11 again (the same month twice), Dev 2026-10 and one with no month, Meera 2026-09, and a draft of Eve's for 2027-01;
     * a bonus of Asha's for 2026-08 that was deleted; and a bonus of the other organisation's Olga for 2025-01. All decided but Eve's draft.
     */
    private function bonusesByMonth(): void
    {
        $common = ['created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00', 'amount' => 5000];
        foreach ([
            [$this->asha, '2026-11', 'approved'], [$this->ravi, '2026-12', 'paid'], [$this->ravi, '2026-11', 'approved'], [$this->dev1, '2026-10', 'approved'], [$this->dev1, null, 'approved'],
            [$this->meera, '2026-09', 'approved'], [$this->eve, '2027-01', 'draft'],
        ] as [$person, $month, $status]) {
            DB::table('s_performance_bonus_awards')->insert($common + ['sub_institute_id' => self::ORG, 'user_id' => $person, 'status' => $status, 'payout_month' => $month]);
        }
        DB::table('s_performance_bonus_awards')->insert($common + ['sub_institute_id' => self::ORG, 'user_id' => $this->asha, 'status' => 'approved', 'payout_month' => '2026-08', 'deleted_at' => '2026-12-02 10:00:00']);
        DB::table('s_performance_bonus_awards')->insert($common + ['sub_institute_id' => self::OTHER_ORG, 'user_id' => $this->olga, 'status' => 'approved', 'payout_month' => '2025-01']);
    }

    /** @return array<int, string> the months the Bonus tab offers the caller, in the order it gives them */
    private function monthsOfferedTo(int $caller): array
    {
        $response = $this->api($caller, 'GET', '/performance/bonus');
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $this->assertIsArray($response->json('payout_months'), 'the key is always there');

        foreach ($response->json('payout_months') as $option) {
            $this->assertSame(['value', 'label'], array_keys($option), 'the shape the filter reads');
        }

        return array_column($response->json('payout_months'), 'value');
    }

    /** @return array<string, array{0: string, 1: array<int, string>}> */
    public static function payoutMonthsEachCallerIsOffered(): array
    {
        return [
            'the administrator'                                   => ['adam', ['2027-01', '2026-12', '2026-11', '2026-10', '2026-09']],
            'HR (the draft of 2027-01 is HR\'s to see)'           => ['hema', ['2027-01', '2026-12', '2026-11', '2026-10', '2026-09']],
            'an executive'                                        => ['xavier', ['2027-01', '2026-12', '2026-11', '2026-10', '2026-09']],
            'an auditor'                                          => ['arun', ['2027-01', '2026-12', '2026-11', '2026-10', '2026-09']],
            'a reporting manager: the month of her own bonus only' => ['meera', ['2026-09']],
            'a department head with no bonus of his own'          => ['dhruv', []],
            'an Employee: the month of her own decided bonus'     => ['asha', ['2026-11']],
            'an Employee whose only bonus is still a draft'       => ['eve', []],
            'an Employee with no bonus'                           => ['qa1', []],
        ];
    }

    /** @param array<int, string> $months */
    #[DataProvider('payoutMonthsEachCallerIsOffered')]
    public function test_the_bonus_tab_offers_each_caller_the_months_of_the_rows_they_read(string $caller, array $months): void
    {
        $this->bonusesByMonth();

        $this->assertSame($months, $this->monthsOfferedTo($this->{$caller}), $caller);
    }

    public function test_the_other_organisations_months_are_never_offered(): void
    {
        $this->bonusesByMonth();

        foreach (['adam', 'hema', 'xavier', 'arun', 'meera', 'asha'] as $caller) {
            $this->assertNotContains('2025-01', $this->monthsOfferedTo($this->{$caller}), $caller);
        }
        $this->assertSame(['2025-01'], $this->monthsOfferedTo($this->olga), 'the other organisation sees its own month, and her own bonus is decided');
    }

    public function test_a_month_is_worded_for_a_person_and_the_list_below_it_is_unchanged(): void
    {
        $this->bonusesByMonth();

        $hr = $this->api($this->hema, 'GET', '/performance/bonus');
        $this->assertSame([['value' => '2027-01', 'label' => 'Jan 2027'], ['value' => '2026-12', 'label' => 'Dec 2026'], ['value' => '2026-11', 'label' => 'Nov 2026'], ['value' => '2026-10', 'label' => 'Oct 2026'], ['value' => '2026-09', 'label' => 'Sep 2026']], $hr->json('payout_months'));
        $this->assertSame(7, $hr->json('summary.total'), 'the rows are the organisation\'s, as before (the deleted one and the other organisation\'s are not among them)');

        $asha = $this->api($this->asha, 'GET', '/performance/bonus');
        $this->assertSame([['value' => '2026-11', 'label' => 'Nov 2026']], $asha->json('payout_months'));
        $this->assertSame(1, $asha->json('summary.total'));
        $this->assertSame([$this->asha], array_column($asha->json('data'), 'user_id'));
    }

    public function test_choosing_a_month_does_not_shrink_the_list_of_months_to_choose_from(): void
    {
        $this->bonusesByMonth();

        $response = $this->api($this->hema, 'GET', '/performance/bonus?payout_month=2026-11');

        $this->assertSame(2, $response->json('summary.total'), 'the list is narrowed to the month (Asha\'s and Ravi\'s)');
        $this->assertSame(['2027-01', '2026-12', '2026-11', '2026-10', '2026-09'], array_column($response->json('payout_months'), 'value'), 'the months to choose from are not');
    }
}
