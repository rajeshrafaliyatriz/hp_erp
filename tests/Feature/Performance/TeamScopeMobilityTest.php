<?php

namespace Tests\Feature\Performance;

use Illuminate\Support\Facades\DB;

/**
 * The people lists and the records about ONE person in Internal Mobility, for a reporting manager or a department head (23 Dec 2026, the owner's "team nu"): their team and no others.
 *
 *   the employee picker of Record Transfer / Promotion   the people of their team (HR, an executive, an auditor and the administrator are offered everybody, an Employee nobody)
 *   the promotion readiness of one person                  a person of their team, or 403 in plain words; HR-level callers read everybody's
 *   who holds a job now, and how many others applied       only on the jobs that name them as the hiring manager (HR-level callers: every job; an Employee: none)
 *   the lists of applications, transfers and promotions    NOT widened: a line manager has been given their own rows only (S10), and still is
 *
 * Real requests over the real route table, in the world of TeamScopeWorldTestCase.
 */
class TeamScopeMobilityTest extends TeamScopeWorldTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        // the employee picker builds a display name with CONCAT(), which sqlite does not have; MariaDB's behaviour is what the endpoint is written for
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', array_map('strval', $parts)));
    }

    private function promotion(int $userId, int $tenant = self::ORG): int
    {
        return (int) DB::table('s_mobility_promotions')->insertGetId([
            'sub_institute_id' => $tenant, 'user_id' => $userId, 'current_designation' => 'Developer', 'proposed_designation' => 'Principal Engineer - not a catalogue role', 'proposed_grade' => 'G7',
            'effective_date' => '2027-01-01', 'status' => 'Pending', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        ]);
    }

    private function job(string $title, ?int $hiringManager): int
    {
        return (int) DB::table('s_mobility_jobs')->insertGetId([
            'sub_institute_id' => self::ORG, 'job_id' => 'INT-' . $title, 'title' => $title, 'department' => 'Development', 'location' => 'Ahmedabad', 'grade' => 'G5', 'job_type' => 'Permanent',
            'posted_on' => '2026-12-18', 'vacancies' => 1, 'relocation_required' => 'No', 'status' => 'Open', 'current_incumbent' => 'Incumbent of ' . $title, 'hiring_manager_id' => $hiringManager,
            'created_at' => '2026-12-18 10:00:00', 'updated_at' => '2026-12-18 10:00:00',
        ]);
    }

    /* ------------------------------------------------------------------ the employee picker */

    public function test_the_employee_picker_offers_a_line_manager_their_team_and_not_the_organisation(): void
    {
        $expected = [
            'adam' => $this->everybodyOfTheOrganisation(), 'hema' => $this->everybodyOfTheOrganisation(), 'xavier' => $this->everybodyOfTheOrganisation(), 'arun' => $this->everybodyOfTheOrganisation(),
            'meera' => $this->idsOf(['meera', 'asha', 'ravi', 'nila']),
            'dhruv' => $this->idsOf(['dhruv', 'dev1', 'plat1', 'qa1']),
            'maya' => $this->idsOf(['maya', 'omar']),
            'nina' => $this->idsOf(['nina']),
            'eve' => [],
        ];

        foreach ($expected as $caller => $ids) {
            $response = $this->json('GET', '/api/mobility/filters', [], ['Authorization' => 'Bearer ' . $this->tokenOf($this->{$caller})]);
            $this->assertSame(200, $response->getStatusCode(), $caller);

            $given = array_map('intval', array_column($response->json('data.employees'), 'value'));
            sort($given);
            $this->assertSame($ids, $given, $caller . ': ' . $this->namesOf($given));
        }
    }

    private function tokenOf(int $userId): string
    {
        return \App\Models\auth\tbluserModel::findOrFail($userId)->createToken('mobility')->plainTextToken;
    }

    private function mobility(int $caller, string $path): \Illuminate\Testing\TestResponse
    {
        return $this->json('GET', '/api/mobility' . $path, [], ['Authorization' => 'Bearer ' . $this->tokenOf($caller)]);
    }

    /* ------------------------------------------------------------------ the readiness of one person's promotion */

    public function test_the_readiness_of_a_promotion_is_read_inside_the_callers_reach_and_nowhere_else(): void
    {
        $promotions = [];
        foreach (['asha', 'nila', 'meera', 'dev1', 'qa1', 'omar', 'lena', 'eve', 'hema'] as $name) {
            $promotions[$name] = $this->promotion($this->{$name});
        }
        $promotions['olga'] = $this->promotion($this->olga, self::OTHER_ORG);

        $team = ['meera' => ['meera', 'asha', 'ravi', 'nila'], 'dhruv' => ['dhruv', 'dev1', 'plat1', 'qa1'], 'maya' => ['maya', 'omar'], 'nina' => ['nina']];
        $failures = [];

        foreach (['adam', 'hema', 'xavier', 'arun', 'meera', 'dhruv', 'maya', 'nina', 'eve'] as $caller) {
            foreach ($promotions as $name => $promotionId) {
                $response = $this->mobility($this->{$caller}, '/promotions/' . $promotionId . '/readiness');

                if ($name === 'olga') {
                    $expected = 404;
                } elseif (in_array($caller, ['adam', 'hema', 'xavier', 'arun'], true)) {
                    $expected = 200;
                } elseif ($caller === 'eve') {
                    $expected = $name === 'eve' ? 200 : 403;
                } else {
                    $expected = in_array($name, $team[$caller], true) ? 200 : 403;
                }

                if ($response->getStatusCode() !== $expected) {
                    $failures[] = sprintf('%-6s on the promotion of %-6s: answered %d, expected %d', $caller, $name, $response->getStatusCode(), $expected);
                }
                if ($expected === 403 && $caller !== 'eve') {
                    $this->assertSame('You can only open the records of the people in your team.', $response->json('message'), $caller . ' on ' . $name);
                    $this->assertArrayNotHasKey('data', $response->json(), 'nothing about the promotion is said to a line manager outside the team');
                }
            }
        }

        $this->assertSame([], $failures, implode("\n", $failures));
    }

    /* ------------------------------------------------------------------ who holds a job, and how many applied */

    public function test_the_hiring_side_of_a_job_is_told_only_to_its_hiring_manager_and_to_hr_level_callers(): void
    {
        $meerasJob = $this->job('MeerasJob', $this->meera);
        $dhruvsJob = $this->job('DhruvsJob', $this->dhruv);
        $nobodysJob = $this->job('NobodysJob', null);
        DB::table('s_mobility_applications')->insert(['sub_institute_id' => self::ORG, 'job_posting_id' => $meerasJob, 'user_id' => $this->asha, 'applied_on' => '2026-12-19', 'status' => 'Applied', 'created_at' => '2026-12-19 10:00:00', 'updated_at' => '2026-12-19 10:00:00']);

        $sees = ['adam' => [$meerasJob, $dhruvsJob, $nobodysJob], 'hema' => [$meerasJob, $dhruvsJob, $nobodysJob], 'xavier' => [$meerasJob, $dhruvsJob, $nobodysJob], 'arun' => [$meerasJob, $dhruvsJob, $nobodysJob],
            'meera' => [$meerasJob], 'dhruv' => [$dhruvsJob], 'maya' => [], 'nina' => [], 'eve' => []];

        foreach ($sees as $caller => $jobsWithTheHiringSide) {
            $list = collect($this->mobility($this->{$caller}, '/jobs?status=Open')->json('data'))->keyBy('id');
            $this->assertCount(3, $list, $caller . ' browses every open job');

            foreach ([$meerasJob, $dhruvsJob, $nobodysJob] as $job) {
                $told = in_array($job, $jobsWithTheHiringSide, true);
                $this->assertSame($told, array_key_exists('current_incumbent', $list[$job]), $caller . ' job ' . $job . ': who holds it');
                $this->assertSame($told, array_key_exists('applications_count', $list[$job]), $caller . ' job ' . $job . ': how many applied');

                $one = $this->mobility($this->{$caller}, '/jobs/' . $job)->json('data');
                $this->assertSame($told, array_key_exists('current_incumbent', $one), $caller . ' the job on its own');
                $this->assertSame($told, array_key_exists('applications_count', $one));
                $this->assertNotEmpty($one['title'], 'the job itself is open to everybody');
            }
        }

        $this->assertSame(1, collect($this->mobility($this->meera, '/jobs?status=Open')->json('data'))->firstWhere('id', $meerasJob)['applications_count']);
    }

    /* ------------------------------------------------------------------ the lists that are not widened */

    public function test_the_lists_of_applications_transfers_and_promotions_stay_their_own_for_a_line_manager(): void
    {
        $job = $this->job('AnyJob', $this->meera);
        foreach ([$this->meera, $this->asha, $this->dev1] as $person) {
            $this->promotion($person);
            DB::table('s_mobility_applications')->insert(['sub_institute_id' => self::ORG, 'job_posting_id' => $job, 'user_id' => $person, 'applied_on' => '2026-12-19', 'status' => 'Applied', 'created_at' => '2026-12-19 10:00:00', 'updated_at' => '2026-12-19 10:00:00']);
            DB::table('s_mobility_transfers')->insert([
                'sub_institute_id' => self::ORG, 'user_id' => $person, 'from_department' => 'A', 'to_department' => 'B', 'effective_date' => '2027-01-01', 'status' => 'Completed',   // a pending transfer would also look up its approval chain, whose tables this world does not have
                'created_at' => '2026-12-19 10:00:00', 'updated_at' => '2026-12-19 10:00:00',
            ]);
        }

        foreach (['/promotions' => 'user_id', '/applications' => 'user_id', '/transfers' => 'user_id'] as $path => $column) {
            $own = array_column($this->mobility($this->meera, $path)->json('data'), $column);
            $this->assertSame([$this->meera], array_values(array_unique($own)), 'Meera is given her own ' . $path . ' and not her team\'s');

            $all = array_unique(array_column($this->mobility($this->hema, $path)->json('data'), $column));
            sort($all);
            $this->assertSame($this->idsOf(['meera', 'asha', 'dev1']), $all, 'HR reads them all');
        }
    }
}
