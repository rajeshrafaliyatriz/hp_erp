<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\CandidateRanking;
use App\Services\Talent\CandidatePack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsTalentRankingWorld;
use Tests\TestCase;

/**
 * THE RANKING OF A POSTING AND THE COMPARISON OF TWO TO FIVE CANDIDATES (Talent interviewer programme, wave 4, 26 Dec 2026, slice S7a), through the real routes, the real gate and real tokens.
 *
 * The world, every number worked out by hand. The Accountant's plan has two tests: Aptitude (weight 1, pass mark 60) and Reasoning (weight 2, pass mark 60). One posting, these candidates:
 *
 *   Anna    80 and 100   (80 x 1 + 100 x 2) / 3 = 93.33    complete
 *   Bella   100 and 90   (100 x 1 + 90 x 2) / 3 = 93.33    complete: ties with Anna
 *   Chitra  100 and 80   (100 x 1 + 80 x 2) / 3 = 86.67    complete
 *   Farid   40 and 30    (40 x 1 + 30 x 2) / 3 = 33.33     complete (both failed: failing is a decision, the candidate is ranked, last)
 *   Dev     95 and Reasoning sent but not finished         incomplete (a partial 95, never ranked)
 *   Esha    Aptitude started, Reasoning not sent           incomplete (no figure)
 *   Gus     Aptitude handed in, an answer waits for a mark incomplete
 *   Hema    a sitting from before test numbers, 16 of 20   incomplete (Reasoning not sent)
 *
 * So the order is Anna 1, Bella 1 (tied), Chitra 3, Farid 4, then Dev, Esha, Gus, Hema in alphabetical order with no rank.
 */
class CandidateRankingTest extends TestCase
{
    use BuildsTalentRankingWorld;

    private int $admin;

    private int $hr;

    private int $recruiter;

    private int $employee;

    private int $otherOrgHr;

    private int $t1;

    private int $t2;

    private int $posting;

    /** @var array<string, int> first name => application id */
    private array $apps = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRoundsWorld();

        $this->admin = $this->hsPerson('Ada', 20);
        $this->hr = $this->hsPerson('Hari', 19);
        $this->recruiter = $this->hsPerson('Rita', 22);
        $this->employee = $this->hsPerson('Emma', 17);
        $this->otherOrgHr = $this->hsPerson('Olga', 19, self::HS_T2);
    }

    protected function tearDown(): void
    {
        $this->tearDownHiringStagesWorld();
        parent::tearDown();
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function read(string $uri, ?int $as = null): array
    {
        $this->flushHeaders();
        $headers = $as === null ? [] : ['Authorization' => 'Bearer ' . $this->hsToken($as)];
        $response = $this->withHeaders($headers)->json('GET', $uri);

        return [$response->getStatusCode(), (array) $response->json()];
    }

    /**
     * Two values are the same JSON. A whole-number float travels as `80` (json_encode drops the `.0`), so a figure read back from a response is an int where the service had a float; comparing the
     * encoded text is strict where it matters (null is not 0, "80" is not 80, the keys are in the same order) and blind only to that.
     */
    private function same(mixed $expected, mixed $actual, string $message = ''): void
    {
        $this->assertSame(json_encode($expected), json_encode($actual), $message);
    }

    /** The plan and the eight candidates of the header comment. */
    private function world(): void
    {
        $this->t1 = $this->rankTest(1, 'Aptitude', 1.0, 60.0);
        $this->t2 = $this->rankTest(2, 'Reasoning', 2.0, 60.0);
        $this->posting = $this->rankPosting('Accountant');

        foreach (['Anna' => 'Aardvark', 'Bella' => 'Bishop', 'Chitra' => 'Chopra', 'Dev' => 'Dutta', 'Esha' => 'Edwards', 'Farid' => 'Fakir', 'Gus' => 'Garner', 'Hema' => 'Hegde'] as $first => $last) {
            $this->apps[$first] = $this->rankApplication($this->posting, $first, $last);
        }

        foreach ([['Anna', 80, 100], ['Bella', 100, 90], ['Chitra', 100, 80], ['Farid', 40, 30]] as [$who, $one, $two]) {
            $this->rankSitting($this->apps[$who], $this->t1, (float) $one);
            $this->rankSitting($this->apps[$who], $this->t2, (float) $two);
        }

        $this->rankSitting($this->apps['Dev'], $this->t1, 95.0);
        $this->rankSitting($this->apps['Dev'], $this->t2, null);                                      // sent, not started
        $this->rankSitting($this->apps['Esha'], $this->t1, null, ['status' => 'started']);            // in progress

        $gus = $this->rankSitting($this->apps['Gus'], $this->t1, 55.0, ['status' => 'submitted', 'qualified' => null, 'graded_at' => null]);
        $this->rankWaitingAnswer($gus);

        // a sitting made before test numbers existed: no test number, no frozen weight, no frozen pass mark; the template's marks decide (12 of 20 = 60 percent), and it is Test 1
        $this->rankSitting($this->apps['Hema'], $this->t1, 80.0, ['round_no' => null, 'attempt_no' => 1, 'weight' => null, 'pass_percent' => null]);
    }

    // ── the order, the ranks and the rows ─────────────────────────────────────────────────────────────────────────────────────────

    public function test_candidates_are_ranked_with_ties_sharing_a_rank_and_the_incomplete_ones_come_after_with_no_rank(): void
    {
        $this->world();

        [$status, $answer] = $this->read('/api/talent/assessment/ranking?job_id=' . $this->posting, $this->recruiter);

        $this->assertSame(200, $status, json_encode($answer));
        $this->assertSame(1, $answer['status']);
        $rows = $answer['data']['rows'];

        $this->assertSame(['Anna Aardvark', 'Bella Bishop', 'Chitra Chopra', 'Farid Fakir', 'Dev Dutta', 'Esha Edwards', 'Gus Garner', 'Hema Hegde'], array_column($rows, 'candidate'));
        $this->assertSame([1, 1, 3, 4, null, null, null, null], array_column($rows, 'rank'), 'competition ranking: 1, 1, 3');
        $this->assertSame([true, true, false, false, false, false, false, false], array_column($rows, 'tied'));
        $this->same([93.33, 93.33, 86.67, 33.33, 95.0, null, null, 80.0], array_column(array_column($rows, 'composite'), 'percent'), 'a partial figure is shown for what it is; a paper that still waits for a mark (Gus) has none');
        $this->assertSame([true, true, true, true, false, false, false, false], array_column(array_column($rows, 'composite'), 'complete'));
        $this->assertSame(['candidates' => 8, 'ranked' => 4, 'not_ranked' => 4], $answer['data']['summary']);
        $this->assertSame(8, $answer['data']['total']);
        $this->assertFalse($answer['data']['truncated']);
        $this->assertSame(500, $answer['data']['limit']);
    }

    public function test_the_tests_are_the_columns_in_test_order_with_what_the_screen_needs_to_label_them(): void
    {
        $this->world();

        $data = $this->read('/api/talent/assessment/ranking?job_id=' . $this->posting, $this->recruiter)[1]['data'];

        $this->same([
            ['round_no' => 1, 'name' => 'Aptitude', 'weight' => 1.0, 'pass_percent' => 60.0, 'in_plan' => true],
            ['round_no' => 2, 'name' => 'Reasoning', 'weight' => 2.0, 'pass_percent' => 60.0, 'in_plan' => true],
        ], $data['tests']);
        $this->assertSame(['id' => $this->posting, 'title' => 'Accountant', 'jobrole_id' => self::R_ACCOUNTANT], $data['job']);
    }

    public function test_one_row_is_exactly_this_json(): void
    {
        $this->world();

        $rows = $this->read('/api/talent/assessment/ranking?job_id=' . $this->posting, $this->recruiter)[1]['data']['rows'];

        $this->same([
            'application_id' => $this->apps['Anna'],
            'candidate' => 'Anna Aardvark',
            'status' => 'Assessment',
            'stage' => 'Assessment',
            'rank' => 1,
            'tied' => true,
            'composite' => [
                'percent' => 93.33,
                'complete' => true,
                'parts' => [
                    ['round_no' => 1, 'name' => 'Aptitude', 'percent' => 80.0, 'weight' => 1.0],
                    ['round_no' => 2, 'name' => 'Reasoning', 'percent' => 100.0, 'weight' => 2.0],
                ],
                'missing' => [],
                'formula' => '(Aptitude 80% x 1 + Reasoning 100% x 2) / 3 = 93.3%',
            ],
            'rounds' => [
                ['round_no' => 1, 'name' => 'Aptitude', 'state' => 'graded', 'band' => 'strong', 'qualified' => true, 'percent' => 80.0, 'pass_percent' => 60.0, 'weight' => 1.0, 'attempt_no' => 1],
                ['round_no' => 2, 'name' => 'Reasoning', 'state' => 'graded', 'band' => 'strong', 'qualified' => true, 'percent' => 100.0, 'pass_percent' => 60.0, 'weight' => 2.0, 'attempt_no' => 1],
            ],
            'verdict' => ['value' => null, 'label' => 'No decision yet'],
        ], $rows[0]);
    }

    public function test_an_incomplete_candidate_says_what_it_waits_for_and_why(): void
    {
        $this->world();

        $rows = [];
        foreach ($this->read('/api/talent/assessment/ranking?job_id=' . $this->posting, $this->recruiter)[1]['data']['rows'] as $row) {
            $rows[$row['candidate']] = $row;
        }

        $this->assertSame([['round_no' => 2, 'name' => 'Reasoning', 'reason' => 'in_progress']], $rows['Dev Dutta']['composite']['missing'], 'sent, not finished');
        $this->assertSame('(Aptitude 95% x 1) / 1 = 95%', $rows['Dev Dutta']['composite']['formula']);
        $this->assertSame([
            ['round_no' => 1, 'name' => 'Aptitude', 'reason' => 'in_progress'],
            ['round_no' => 2, 'name' => 'Reasoning', 'reason' => 'not_sent'],
        ], $rows['Esha Edwards']['composite']['missing']);
        $this->assertNull($rows['Esha Edwards']['composite']['percent'], 'nothing decided is null, never 0');
        $this->assertSame('pending', $rows['Esha Edwards']['rounds'][0]['band']);
        $this->assertSame([
            ['round_no' => 1, 'name' => 'Aptitude', 'reason' => 'awaiting_marks'],
            ['round_no' => 2, 'name' => 'Reasoning', 'reason' => 'not_sent'],
        ], $rows['Gus Garner']['composite']['missing'], 'an answer waits for a person to mark it');
        $this->assertNull($rows['Gus Garner']['rounds'][0]['qualified']);
        $this->assertSame([['round_no' => 2, 'name' => 'Reasoning', 'reason' => 'not_sent']], $rows['Hema Hegde']['composite']['missing']);

        // the failed candidate is complete: both tests were decided
        $this->assertSame(['below', 'below'], array_column($rows['Farid Fakir']['rounds'], 'band'));
        $this->assertSame([false, false], array_column($rows['Farid Fakir']['rounds'], 'qualified'));
    }

    public function test_a_sitting_from_before_test_numbers_is_test_one_judged_on_the_templates_marks(): void
    {
        $this->world();

        $rows = [];
        foreach ($this->read('/api/talent/assessment/ranking?job_id=' . $this->posting, $this->recruiter)[1]['data']['rows'] as $row) {
            $rows[$row['candidate']] = $row;
        }

        $hema = $rows['Hema Hegde']['rounds'][0];
        $this->assertSame(1, $hema['round_no']);
        $this->same(60.0, $hema['pass_percent'], '12 marks of 20');
        $this->assertSame('strong', $hema['band'], '80 is 20 over the bar');
        $this->same(1.0, $hema['weight'], 'no frozen weight: the template\'s');
    }

    public function test_it_agrees_with_the_candidate_pack_for_every_candidate_and_every_round(): void
    {
        $this->world();
        // a retake of Anna's Aptitude: the 20 percent attempt is replaced and must be ignored by both readers
        $old = (int) DB::table('talent_candidate_assessments')->where('application_id', $this->apps['Anna'])->where('round_no', 1)->value('id');
        DB::table('talent_candidate_assessments')->where('id', $old)->update(['superseded_at' => self::HS_NOW, 'percent' => 20, 'score' => 4, 'qualified' => 0]);
        $this->rankSitting($this->apps['Anna'], $this->t1, 80.0, ['attempt_no' => 2]);

        $rows = [];
        foreach ($this->read('/api/talent/assessment/ranking?job_id=' . $this->posting, $this->recruiter)[1]['data']['rows'] as $row) {
            $rows[$row['application_id']] = $row;
        }
        $this->assertCount(8, $rows);

        foreach ($rows as $id => $row) {
            $pack = app(CandidatePack::class)->for($id, self::HS_T, CandidatePack::HR);
            $name = $row['candidate'];

            $this->same($pack['assessment']['composite'], $row['composite'], $name . ': the composite is the pack\'s');
            $this->assertSame($pack['verdict']['value'], $row['verdict']['value'], $name);
            $this->assertSame($pack['application']['name'], $row['candidate']);
            $this->assertSame($pack['application']['stage'], $row['stage'], $name);

            $this->assertCount(count($pack['assessment']['rounds']), $row['rounds'], $name);
            foreach ($pack['assessment']['rounds'] as $i => $round) {
                $mine = $row['rounds'][$i];
                foreach (['round_no', 'name', 'state', 'band', 'qualified', 'percent', 'pass_percent', 'weight', 'attempt_no'] as $key) {
                    $this->same($round[$key], $mine[$key], $name . ' test ' . $round['round_no'] . ' ' . $key);
                }
            }
        }
    }

    public function test_a_retaken_test_counts_once_with_its_new_attempt(): void
    {
        $this->world();
        $old = (int) DB::table('talent_candidate_assessments')->where('application_id', $this->apps['Farid'])->where('round_no', 1)->value('id');
        DB::table('talent_candidate_assessments')->where('id', $old)->update(['superseded_at' => self::HS_NOW]);
        $this->rankSitting($this->apps['Farid'], $this->t1, 100.0, ['attempt_no' => 2]);

        $row = collect($this->read('/api/talent/assessment/ranking?job_id=' . $this->posting, $this->recruiter)[1]['data']['rows'])->firstWhere('application_id', $this->apps['Farid']);

        $this->same(53.33, $row['composite']['percent'], '(100 x 1 + 30 x 2) / 3 with the new attempt, not the 40 percent one');
        $this->same([100.0, 30.0], array_column($row['rounds'], 'percent'));
        $this->assertSame([2, 1], array_column($row['rounds'], 'attempt_no'));
        $this->assertSame(4, $row['rank'], 'still last of the four who finished both tests');
    }

    // ── one posting, one organisation, nobody deleted ─────────────────────────────────────────────────────────────────────────────

    public function test_only_the_chosen_posting_is_ranked_and_a_deleted_candidate_is_not_there(): void
    {
        $this->world();
        $second = $this->rankPosting('Accountant (second opening)');
        $other = $this->rankApplication($second, 'Zed', 'Zimmer');
        $this->rankSitting($other, $this->t1, 99.0);
        $this->rankSitting($other, $this->t2, 99.0);
        $gone = $this->rankApplication($this->posting, 'Yara', 'Yadav');
        $this->rankSitting($gone, $this->t1, 99.0);
        $this->rankSitting($gone, $this->t2, 99.0);
        DB::table('talent_job_applications')->where('id', $gone)->update(['deleted_at' => self::HS_NOW]);
        $nothing = $this->rankApplication($this->posting, 'Xavier', 'Xander');   // applied, never sat a test

        $first = $this->read('/api/talent/assessment/ranking?job_id=' . $this->posting, $this->recruiter)[1]['data'];
        $this->assertNotContains('Zed Zimmer', array_column($first['rows'], 'candidate'), 'the other posting\'s candidate is not in this ranking');
        $this->assertNotContains('Yara Yadav', array_column($first['rows'], 'candidate'));
        $this->assertNotContains('Xavier Xander', array_column($first['rows'], 'candidate'), 'a candidate with no sitting is not listed');
        $this->assertSame(8, $first['total']);

        $this->assertSame(['Zed Zimmer'], array_column($this->read('/api/talent/assessment/ranking?job_id=' . $second, $this->recruiter)[1]['data']['rows'], 'candidate'));
        $this->assertGreaterThan(0, $nothing);
    }

    public function test_a_posting_of_another_organisation_a_missing_one_and_a_deleted_one_are_the_same_404(): void
    {
        $this->world();
        $theirs = $this->rankPosting('Their posting', self::HS_T2);
        $gone = $this->rankPosting('Gone');
        DB::table('talent_job_postings')->where('id', $gone)->update(['deleted_at' => self::HS_NOW]);

        foreach ([$theirs, 987654, $gone] as $id) {
            [$status, $answer] = $this->read('/api/talent/assessment/ranking?job_id=' . $id, $this->hr);
            $this->assertSame(404, $status);
            $this->assertSame(['status' => 0, 'message' => 'Job posting not found.', 'data' => null], $answer);
        }

        // and the other organisation's own HR reads theirs, and not mine
        $this->assertSame(200, $this->read('/api/talent/assessment/ranking?job_id=' . $theirs, $this->otherOrgHr)[0]);
        $this->assertSame(404, $this->read('/api/talent/assessment/ranking?job_id=' . $this->posting, $this->otherOrgHr)[0]);
        // the organisation is the token's: a value in the request cannot change it
        $this->assertSame(404, $this->read('/api/talent/assessment/ranking?job_id=' . $theirs . '&sub_institute_id=' . self::HS_T2, $this->hr)[0]);
    }

    public function test_a_posting_nobody_sat_a_test_for_answers_an_empty_list_and_its_plan_not_an_error(): void
    {
        $this->world();
        $empty = $this->rankPosting('Quiet posting');

        [$status, $answer] = $this->read('/api/talent/assessment/ranking?job_id=' . $empty, $this->recruiter);

        $this->assertSame(200, $status);
        $this->assertSame([], $answer['data']['rows']);
        $this->assertSame(['candidates' => 0, 'ranked' => 0, 'not_ranked' => 0], $answer['data']['summary']);
        $this->assertSame(['Aptitude', 'Reasoning'], array_column($answer['data']['tests'], 'name'), 'the plan is there');
        $this->assertFalse($answer['data']['truncated']);

        // a role with no test at all: nothing to rank by, and still no error
        $ghost = $this->rankPosting('Ghost posting', self::HS_T, self::R_GHOST);
        $none = $this->read('/api/talent/assessment/ranking?job_id=' . $ghost, $this->recruiter)[1]['data'];
        $this->assertSame([], $none['rows']);
        $this->assertSame([], $none['tests']);
    }

    public function test_a_missing_or_strange_posting_number_is_a_plain_422(): void
    {
        foreach (['', '?job_id=', '?job_id=abc', '?job_id=0', '?job_id=-4', '?job_id=1.5', '?job_id[]=3', '?job_id=1;drop'] as $query) {
            [$status, $answer] = $this->read('/api/talent/assessment/ranking' . $query, $this->recruiter);

            $this->assertSame(422, $status, $query);
            $this->assertSame(['status' => 0, 'message' => 'Choose a job posting.', 'data' => null], $answer, $query);
        }
    }

    public function test_the_list_is_cut_at_500_rows_but_the_numbers_are_over_everyone(): void
    {
        $t1 = $this->rankTest(1, 'Aptitude', 1.0, 60.0);
        $posting = $this->rankPosting('Big posting');
        $applications = [];
        $sittings = [];

        for ($i = 1; $i <= 501; $i++) {
            $id = 50000 + $i;
            $applications[] = ['id' => $id, 'job_id' => $posting, 'first_name' => sprintf('Cand%04d', $i), 'last_name' => 'Many', 'status' => 'Assessment', 'sub_institute_id' => self::HS_T, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW];
            $sittings[] = [
                'sub_institute_id' => self::HS_T, 'application_id' => $id, 'blueprint_id' => $t1, 'round_no' => 1, 'attempt_no' => 1, 'pass_percent' => 60, 'weight' => 1, 'status' => 'graded',
                'score' => 16, 'max_score' => 20, 'percent' => 80, 'qualified' => 1, 'token_hash' => hash('sha256', 'many-' . $i), 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
            ];
        }
        DB::table('talent_job_applications')->insert($applications);
        DB::table('talent_candidate_assessments')->insert($sittings);

        $data = $this->read('/api/talent/assessment/ranking?job_id=' . $posting, $this->recruiter)[1]['data'];

        $this->assertCount(500, $data['rows']);
        $this->assertTrue($data['truncated']);
        $this->assertSame(501, $data['total']);
        // the plan here is the one test, so every candidate is complete and they all read 80: one big tie. The numbers are over all 501 although the list shows 500.
        $this->assertSame(['candidates' => 501, 'ranked' => 501, 'not_ranked' => 0], $data['summary']);
        $this->assertSame([1], array_values(array_unique(array_column($data['rows'], 'rank'))));
        $this->assertSame('Cand0001 Many', $data['rows'][0]['candidate']);
        $this->assertSame('Cand0500 Many', $data['rows'][499]['candidate'], 'inside a tie the names are in order, and the last one is the one cut');
    }

    // ── the gate ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_two_routes_are_registered_behind_the_recruiter_gate_and_not_in_the_shared_route_file(): void
    {
        foreach ([['GET', 'api/talent/assessment/ranking'], ['GET', 'api/talent/assessment/compare']] as [$method, $path]) {
            $route = Route::getRoutes()->match(\Illuminate\Http\Request::create('/' . $path, $method));

            $this->assertContains('profile:admin,hr,recruiter', $route->gatherMiddleware(), $path . ' names its own gate');
            $this->assertContains('api', $route->gatherMiddleware());
        }

        $shared = (string) file_get_contents(base_path('routes/api.php'));
        $this->assertStringNotContainsString('assessment/ranking', $shared, 'nothing was added to routes/api.php');
        $this->assertStringNotContainsString('assessment/compare', $shared);
        $this->assertStringContainsString('assessment/ranking', (string) file_get_contents(base_path('routes/talent_assessment.php')));
    }

    public function test_nobody_without_a_token_and_no_employee_gets_in_and_an_administrator_hr_and_a_recruiter_do(): void
    {
        $this->world();
        $uris = [
            '/api/talent/assessment/ranking?job_id=' . $this->posting,
            '/api/talent/assessment/compare?ids=' . $this->apps['Anna'] . ',' . $this->apps['Bella'],
        ];

        foreach ($uris as $uri) {
            [$status] = $this->read($uri, null);
            $this->assertSame(401, $status, $uri . ': no token');

            [$status, $answer] = $this->read($uri, $this->employee);
            $this->assertSame(403, $status, $uri . ': an employee is refused');
            $this->assertSame(0, $answer['status']);

            foreach (['administrator' => $this->admin, 'HR' => $this->hr, 'recruiter' => $this->recruiter] as $who => $person) {
                [$status, $answer] = $this->read($uri, $person);
                $this->assertSame(200, $status, $uri . ': ' . $who);
                $this->assertSame(1, $answer['status']);
            }
        }
    }

    public function test_reading_writes_nothing_and_leaks_no_contact_detail_or_salary(): void
    {
        $this->world();
        DB::table('talent_job_applications')->where('id', $this->apps['Anna'])->update([
            'email' => 'zz-rank-mail@candidates.invalid', 'mobile' => '9990001234', 'expected_salary' => 7654321, 'resume_path' => 'https://files.invalid/resume_zz_rank.pdf',
        ]);
        $before = [DB::table('talent_job_applications')->get()->toArray(), DB::table('talent_candidate_assessments')->get()->toArray()];

        $ranking = $this->read('/api/talent/assessment/ranking?job_id=' . $this->posting, $this->recruiter)[1];
        $compare = $this->read('/api/talent/assessment/compare?ids=' . $this->apps['Anna'] . ',' . $this->apps['Bella'], $this->recruiter)[1];

        $this->assertEquals($before, [DB::table('talent_job_applications')->get()->toArray(), DB::table('talent_candidate_assessments')->get()->toArray()]);
        $this->assertSame(0, DB::table('g2g_event')->count(), 'a read is not an audited change');

        $json = (string) json_encode([$ranking, $compare]);
        foreach (['zz-rank-mail', '9990001234', '7654321', 'resume_zz_rank', 'token_hash', '@candidates.invalid', 'expected_salary', '"email"', '"mobile"'] as $never) {
            $this->assertStringNotContainsString($never, $json, 'nothing of ' . $never . ' reaches the ranking');
        }
        $this->assertStringContainsString('Anna Aardvark', $json, 'the scan is not empty');
    }

    // ── the interviewer never gets any of it ──────────────────────────────────────────────────────────────────────────────────────

    public function test_the_interviewers_pack_has_no_composite_and_no_rank_for_a_candidate_who_has_both(): void
    {
        $this->world();

        $rank = $this->read('/api/talent/assessment/ranking?job_id=' . $this->posting, $this->recruiter)[1]['data']['rows'][0];
        $this->assertSame(1, $rank['rank'], 'the candidate has a composite and a rank for HR');

        $pack = app(CandidatePack::class)->for($this->apps['Anna'], self::HS_T, CandidatePack::INTERVIEWER);
        $json = (string) json_encode($pack);

        $this->assertSame(['rounds_total', 'complete', 'rounds'], array_keys($pack['assessment']));
        foreach (['composite', 'formula', 'rank', 'tied', '"parts"', '"missing"', '"percent"', '"weight"', '93.3', '(Aptitude'] as $never) {
            $this->assertStringNotContainsString($never, $json, 'an interviewer never sees ' . $never);
        }
        $this->assertStringContainsString('"band":"strong"', $json, 'the scan is not empty');
    }

    // ── how many queries ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_number_of_queries_does_not_grow_with_the_number_of_candidates(): void
    {
        $this->rankTest(1, 'Aptitude', 1.0, 60.0);
        $this->rankTest(2, 'Reasoning', 2.0, 60.0);
        $t1 = (int) DB::table('talent_assessment_blueprints')->where('round_no', 1)->value('id');
        $t2 = (int) DB::table('talent_assessment_blueprints')->where('round_no', 2)->value('id');

        $small = $this->rankPosting('Small');
        $big = $this->rankPosting('Big');
        foreach ([[$small, 3], [$big, 30]] as [$posting, $count]) {
            for ($i = 1; $i <= $count; $i++) {
                $id = $this->rankApplication($posting, 'Cand' . $i, 'Q');
                $this->rankSitting($id, $t1, (float) (50 + $i));
                // some finish both tests, some are still sitting, some wait for a mark: every branch of the reader is in the 30
                if ($i % 3 === 0) {
                    $this->rankSitting($id, $t2, (float) (40 + $i));
                } elseif ($i % 3 === 1) {
                    $this->rankSitting($id, $t2, null, ['status' => 'started']);
                } else {
                    $waiting = $this->rankSitting($id, $t2, 50.0, ['status' => 'submitted', 'qualified' => null]);
                    $this->rankWaitingAnswer($waiting);
                }
            }
        }

        // one warm-up of each kind, so what is counted below is the work of the reader and not a once-per-process cache being filled
        app(CandidateRanking::class)->ranking($small, self::HS_T);
        $this->read('/api/talent/assessment/ranking?job_id=' . $small, $this->recruiter);

        $counts = [];
        foreach ([$small, $big] as $posting) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $answer = app(CandidateRanking::class)->ranking($posting, self::HS_T);
            $counts[$posting] = count(DB::getQueryLog());
            DB::disableQueryLog();
            $this->assertNotNull($answer);
        }

        $this->assertSame($counts[$small], $counts[$big], 'the same number of queries for 3 candidates and for 30: ' . json_encode($counts));
        $this->assertLessThanOrEqual(120, $counts[$big], 'a small constant, whatever it is made of: ' . $counts[$big]);

        // and through the real route, with its middleware: the same again
        $http = [];
        foreach ([$small, $big] as $posting) {
            $this->flushHeaders();
            $token = $this->hsToken($this->recruiter);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $status = $this->withHeaders(['Authorization' => 'Bearer ' . $token])->json('GET', '/api/talent/assessment/ranking?job_id=' . $posting)->getStatusCode();
            $http[$posting] = count(DB::getQueryLog());
            DB::disableQueryLog();
            $this->assertSame(200, $status);
        }
        $this->assertSame($http[$small], $http[$big], 'through the route too: ' . json_encode($http));
    }

    // ── a host that has not run the rounds migration ──────────────────────────────────────────────────────────────────────────────

    public function test_a_host_without_the_round_columns_ranks_by_its_one_test_and_does_not_fail(): void
    {
        (require base_path('database/migrations/2027_02_04_100000_add_rounds_to_talent_assessments.php'))->down();
        $this->assertFalse(Schema::hasColumn('talent_candidate_assessments', 'round_no'));

        $template = $this->assessmentTemplate(self::R_ACCOUNTANT, ['title' => 'The exam', 'total_marks' => 20, 'qualification_marks' => 10]);
        $posting = $this->rankPosting('Old host posting');
        $anna = $this->rankApplication($posting, 'Anna', 'Old');
        $bela = $this->rankApplication($posting, 'Bela', 'Old');
        $carl = $this->rankApplication($posting, 'Carl', 'Old');

        foreach ([[$anna, 90.0], [$bela, 60.0], [$carl, null]] as $i => [$application, $percent]) {
            DB::table('talent_candidate_assessments')->insert([
                'sub_institute_id' => self::HS_T, 'application_id' => $application, 'blueprint_id' => $template, 'token_hash' => hash('sha256', 'old-' . $i), 'invited_at' => self::HS_NOW,
                'status' => $percent === null ? 'invited' : 'graded', 'score' => $percent === null ? null : $percent / 5, 'max_score' => $percent === null ? null : 20,
                'percent' => $percent, 'qualified' => $percent === null ? null : ($percent >= 50 ? 1 : 0), 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
            ]);
        }

        [$status, $answer] = $this->read('/api/talent/assessment/ranking?job_id=' . $posting, $this->recruiter);

        $this->assertSame(200, $status, json_encode($answer));
        $rows = $answer['data']['rows'];
        $this->assertSame(['Anna Old', 'Bela Old', 'Carl Old'], array_column($rows, 'candidate'));
        $this->assertSame([1, 2, null], array_column($rows, 'rank'));
        $this->same([90.0, 60.0, null], array_column(array_column($rows, 'composite'), 'percent'));
        $this->same([['round_no' => 1, 'name' => 'The exam', 'weight' => 1.0, 'pass_percent' => 50.0, 'in_plan' => true]], $answer['data']['tests']);
        $this->assertSame('(The exam 90% x 1) / 1 = 90%', $rows[0]['composite']['formula']);

        // the pack of the same candidate says the same
        $this->same($rows[0]['composite'], app(CandidatePack::class)->for($anna, self::HS_T, CandidatePack::HR)['assessment']['composite']);
    }

    public function test_a_host_without_the_decision_columns_says_null_for_the_verdict(): void
    {
        $this->world();
        (require base_path('database/migrations/2027_02_04_090000_add_shortlist_verdict_to_talent_job_applications.php'))->down();

        [$status, $answer] = $this->read('/api/talent/assessment/ranking?job_id=' . $this->posting, $this->recruiter);

        $this->assertSame(200, $status, json_encode($answer));
        $this->assertSame([null], array_unique(array_column($answer['data']['rows'], 'verdict'), SORT_REGULAR));
        $this->assertSame(1, $answer['data']['rows'][0]['rank'], 'everything else is the same');
    }

    public function test_the_decision_of_each_candidate_is_the_applications_own(): void
    {
        $this->world();
        DB::table('talent_job_applications')->where('id', $this->apps['Anna'])->update(['shortlist_verdict' => 'hold', 'shortlist_source' => 'person']);
        DB::table('talent_job_applications')->where('id', $this->apps['Bella'])->update(['shortlist_verdict' => 'advance', 'shortlist_source' => 'person']);
        DB::table('talent_job_applications')->where('id', $this->apps['Chitra'])->update(['shortlist_verdict' => 'decline', 'shortlist_source' => 'person']);

        $rows = $this->read('/api/talent/assessment/ranking?job_id=' . $this->posting, $this->recruiter)[1]['data']['rows'];

        $this->assertSame([
            ['value' => 'hold', 'label' => 'Hold'],
            ['value' => 'advance', 'label' => 'Move to interview'],
            ['value' => 'decline', 'label' => 'Do not move forward'],
            ['value' => null, 'label' => 'No decision yet'],
        ], array_column(array_slice($rows, 0, 4), 'verdict'));
    }

    // ── the comparison ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function compare(array $names, ?int $as = null): array
    {
        return $this->read('/api/talent/assessment/compare?ids=' . implode(',', array_map(fn (string $name): int => $this->apps[$name], $names)), $as ?? $this->recruiter);
    }

    private function sittingOf(string $who, int $roundNo): int
    {
        return (int) DB::table('talent_candidate_assessments')->where('application_id', $this->apps[$who])->where('round_no', $roundNo)->value('id');
    }

    public function test_candidates_are_side_by_side_in_the_order_of_the_ranking_with_the_rank_the_ranking_gave_them(): void
    {
        $this->world();

        // asked in an order of nobody's: Farid, Anna, Chitra
        [$status, $answer] = $this->compare(['Farid', 'Anna', 'Chitra']);

        $this->assertSame(200, $status, json_encode($answer));
        $data = $answer['data'];
        $this->assertSame(['Anna Aardvark', 'Chitra Chopra', 'Farid Fakir'], array_column($data['candidates'], 'candidate'));
        $this->assertSame([1, 3, 4], array_column($data['candidates'], 'rank'), 'the rank among everybody of the posting, not among the three chosen: Chitra is third');
        $this->assertSame([true, false, false], array_column($data['candidates'], 'tied'));
        $this->assertSame(4, $data['ranked']);
        $this->assertSame(['id' => $this->posting, 'title' => 'Accountant', 'jobrole_id' => self::R_ACCOUNTANT], $data['job']);
        $this->assertSame(['Aptitude', 'Reasoning'], array_column($data['tests'], 'name'));

        $anna = $data['candidates'][0];
        $this->same(['application_id', 'candidate', 'status', 'stage', 'rank', 'tied', 'composite', 'rounds', 'verdict', 'competencies', 'interviews'], array_keys($anna));
        $this->assertSame('(Aptitude 80% x 1 + Reasoning 100% x 2) / 3 = 93.3%', $anna['composite']['formula']);
        $this->same([80.0, 100.0], array_column($anna['rounds'], 'percent'));
        $this->assertSame(['strong', 'strong'], array_column($anna['rounds'], 'band'));
        $this->same([60.0, 60.0], array_column($anna['rounds'], 'pass_percent'));
        $this->assertSame([true, true], array_column($anna['rounds'], 'qualified'));
        $this->assertSame(['value' => null, 'label' => 'No decision yet'], $anna['verdict']);

        // the same candidates give the same answer however they were named
        $this->assertSame($answer['data'], $this->compare(['Chitra', 'Farid', 'Anna'])[1]['data']);
    }

    public function test_an_incomplete_candidate_can_be_compared_and_has_no_rank(): void
    {
        $this->world();

        $answer = $this->compare(['Dev', 'Bella'])[1]['data'];

        $this->assertSame(['Bella Bishop', 'Dev Dutta'], array_column($answer['candidates'], 'candidate'));
        $this->assertSame([1, null], array_column($answer['candidates'], 'rank'));
        $this->assertSame([['round_no' => 2, 'name' => 'Reasoning', 'reason' => 'in_progress']], $answer['candidates'][1]['composite']['missing']);
    }

    public function test_a_candidate_who_never_sat_a_test_can_be_compared_too(): void
    {
        $this->world();
        $nothing = $this->rankApplication($this->posting, 'Ivan', 'Ito');

        [$status, $answer] = $this->read('/api/talent/assessment/compare?ids=' . $this->apps['Anna'] . ',' . $nothing, $this->recruiter);

        $this->assertSame(200, $status, json_encode($answer));
        $ivan = $answer['data']['candidates'][1];
        $this->assertSame('Ivan Ito', $ivan['candidate']);
        $this->assertNull($ivan['rank']);
        $this->assertNull($ivan['composite']['percent']);
        $this->assertSame([], $ivan['rounds']);
        $this->assertSame(['not_sent', 'not_sent'], array_column($ivan['composite']['missing'], 'reason'));
        $this->assertSame(['count' => 0, 'scorecards_in' => 0, 'recommendations' => ['strong_yes' => 0, 'yes' => 0, 'no' => 0, 'strong_no' => 0]], $ivan['interviews']);

        // and he is still not in the ranking
        $this->assertNotContains('Ivan Ito', array_column($this->read('/api/talent/assessment/ranking?job_id=' . $this->posting, $this->recruiter)[1]['data']['rows'], 'candidate'));
    }

    private function competencyRow(int $sitting, int $competency, string $name, ?int $required, ?int $level, bool $mandatory, int $items): void
    {
        DB::table('talent_candidate_competency_scores')->insert([
            'sub_institute_id' => self::HS_T, 'application_id' => (int) DB::table('talent_candidate_assessments')->where('id', $sitting)->value('application_id'),
            'candidate_assessment_id' => $sitting, 'competency_id' => $competency, 'competency_name' => $name, 'required_level' => $required,
            'is_mandatory' => $mandatory ? 1 : 0, 'score_percent' => $level === null ? null : $level * 20, 'level' => $level, 'measured_items' => $items, 'created_at' => self::HS_NOW,
        ]);
    }

    public function test_the_competencies_are_one_union_list_the_same_for_every_candidate_with_a_level_or_null(): void
    {
        $this->world();
        $this->competencyRow($this->sittingOf('Anna', 1), self::C_LEDGER, 'General Ledger', 4, 4, true, 2);
        $this->competencyRow($this->sittingOf('Anna', 1), self::C_REPORTS, 'Financial Reporting', 3, 3, false, 1);
        // Anna was measured on the ledger by the second test too, on more items: that one counts
        $this->competencyRow($this->sittingOf('Anna', 2), self::C_LEDGER, 'General Ledger', 4, 5, true, 3);
        $this->competencyRow($this->sittingOf('Bella', 1), self::C_LEDGER, 'General Ledger', 4, 3, true, 2);
        $this->competencyRow($this->sittingOf('Chitra', 1), self::C_REPORTS, 'Financial Reporting', 3, 5, false, 1);

        $candidates = $this->compare(['Chitra', 'Bella', 'Anna'])[1]['data']['candidates'];
        $this->assertSame(['Anna Aardvark', 'Bella Bishop', 'Chitra Chopra'], array_column($candidates, 'candidate'));

        foreach ($candidates as $candidate) {
            $this->assertSame([self::C_LEDGER, self::C_REPORTS], array_column($candidate['competencies'], 'competency_id'), $candidate['candidate'] . ': one union list, the mandatory one first');
            $this->assertSame(['General Ledger', 'Financial Reporting'], array_column($candidate['competencies'], 'name'));
            $this->assertSame([4, 3], array_column($candidate['competencies'], 'required_level'));
            $this->assertSame([true, false], array_column($candidate['competencies'], 'mandatory'));
        }

        $this->assertSame([5, 3], array_column($candidates[0]['competencies'], 'level'), 'Anna: the test that measured the ledger on more items');
        $this->assertSame([0, 0], array_column($candidates[0]['competencies'], 'gap'));
        $this->assertSame([3, null], array_column($candidates[1]['competencies'], 'level'), 'Bella was not measured on reporting: null, never 0');
        $this->assertSame([1, null], array_column($candidates[1]['competencies'], 'gap'));
        $this->assertSame([null, 5], array_column($candidates[2]['competencies'], 'level'), 'Chitra was not measured on the ledger');
        $this->assertSame([null, 0], array_column($candidates[2]['competencies'], 'gap'));
    }

    public function test_the_interview_side_is_counts_only_on_a_host_that_keeps_every_feedback_row(): void
    {
        $this->world();
        $schedule = fn (string $who, string $status, array $over = []) => DB::table('talent_interview_schedules')->insert($over + [
            'sub_institute_id' => self::HS_T, 'applicant_id' => $this->apps[$who], 'job_id' => $this->posting, 'round_no' => '1', 'status' => $status, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);
        $schedule('Anna', 'Scheduled');
        $schedule('Anna', 'Completed');
        $schedule('Anna', 'Cancelled');
        $schedule('Anna', 'Scheduled', ['deleted_at' => self::HS_NOW]);
        $schedule('Anna', 'Scheduled', ['sub_institute_id' => self::HS_T2]);

        $card = fn (string $who, string $recommendation, array $over = []) => DB::table('talent_evaluation_form')->insert($over + [
            'candidate_id' => $this->apps[$who], 'sub_institute_id' => self::HS_T, 'recommendation' => $recommendation, 'additional_comments' => 'SCORECARD-TEXT-MARKER', 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);
        foreach (['strong_yes', 'yes', 'yes', 'no', 'hire'] as $word) {
            $card('Anna', $word);
        }
        $card('Anna', 'strong_no', ['deleted_at' => self::HS_NOW]);
        $card('Anna', 'strong_no', ['sub_institute_id' => self::HS_T2]);
        $card('Bella', 'strong_no');

        $candidates = $this->compare(['Anna', 'Bella'])[1]['data']['candidates'];

        $this->assertSame(['count' => 2, 'scorecards_in' => 5, 'recommendations' => ['strong_yes' => 1, 'yes' => 2, 'no' => 1, 'strong_no' => 0]], $candidates[0]['interviews'], 'a cancelled, a deleted and another organisation\'s interview are not counted; "hire" is an older word and is in the total only');
        $this->assertSame(['count' => 0, 'scorecards_in' => 1, 'recommendations' => ['strong_yes' => 0, 'yes' => 0, 'no' => 0, 'strong_no' => 1]], $candidates[1]['interviews']);
        $this->assertStringNotContainsString('SCORECARD-TEXT-MARKER', (string) json_encode($candidates), 'counts only: not a word of a scorecard');
    }

    public function test_on_a_host_that_knows_who_wrote_a_scorecard_only_the_ones_that_are_in_are_counted_and_it_agrees_with_the_pack(): void
    {
        $this->world();
        Schema::table('talent_evaluation_form', function ($t) {
            $t->unsignedBigInteger('participant_id')->nullable();
            $t->unsignedBigInteger('interview_id')->nullable();
            $t->dateTime('submitted_at')->nullable();
        });
        Schema::create('talent_interview_interviewers', function ($t) {
            $t->id();
        });

        $card = fn (string $recommendation, ?int $participant, ?string $submitted, array $over = []) => DB::table('talent_evaluation_form')->insert($over + [
            'candidate_id' => $this->apps['Anna'], 'sub_institute_id' => self::HS_T, 'recommendation' => $recommendation, 'participant_id' => $participant, 'submitted_at' => $submitted,
            'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
        ]);
        $card('yes', 11, self::HS_NOW);
        $card('strong_yes', 12, self::HS_NOW);
        $card('no', 13, null);                                                    // a draft
        $card('strong_no', null, self::HS_NOW);                                   // an old row with no author
        $card('no', 14, self::HS_NOW, ['deleted_at' => self::HS_NOW]);            // deleted
        $card('decision:hired', null, self::HS_NOW);                              // a hiring decision, not a scorecard

        $anna = $this->compare(['Anna', 'Bella'])[1]['data']['candidates'][0]['interviews'];

        $this->assertSame(['count' => 0, 'scorecards_in' => 2, 'recommendations' => ['strong_yes' => 1, 'yes' => 1, 'no' => 0, 'strong_no' => 0]], $anna);
        $this->assertSame(app(CandidatePack::class)->for($this->apps['Anna'], self::HS_T, CandidatePack::HR)['scorecards']['count'], $anna['scorecards_in'], 'the same number the report shows');
    }

    public function test_the_interview_count_agrees_with_the_interviews_the_pack_lists_less_the_cancelled(): void
    {
        $this->world();
        foreach (['Scheduled', 'Completed', 'Cancelled'] as $status) {
            DB::table('talent_interview_schedules')->insert([
                'sub_institute_id' => self::HS_T, 'applicant_id' => $this->apps['Bella'], 'job_id' => $this->posting, 'round_no' => '1', 'status' => $status, 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
            ]);
        }

        $listed = app(CandidatePack::class)->for($this->apps['Bella'], self::HS_T, CandidatePack::HR)['interviews'];
        $notCancelled = count(array_filter($listed, fn (array $interview): bool => $interview['status'] !== 'Cancelled'));

        $this->assertCount(3, $listed);
        $this->assertSame($notCancelled, $this->compare(['Anna', 'Bella'])[1]['data']['candidates'][1]['interviews']['count']);
    }

    // ── what a comparison refuses ─────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_fewer_than_two_or_more_than_five_candidates_and_strange_ids_are_refused_with_one_plain_sentence(): void
    {
        $this->world();
        $every = array_values($this->apps);
        $sentence = ['status' => 0, 'message' => 'Choose two to five candidates to compare.', 'data' => null];

        foreach ([
            'one id' => (string) $every[0],
            'the same id twice' => $every[0] . ',' . $every[0],
            'six ids' => implode(',', array_slice($every, 0, 6)),
            'eight ids' => implode(',', $every),
            'a word' => $every[0] . ',abc',
            'a decimal' => $every[0] . ',1.5',
            'a zero' => $every[0] . ',0',
            'a negative' => $every[0] . ',-3',
            'an empty entry' => $every[0] . ',,' . $every[1],
            'nothing' => '',
        ] as $what => $ids) {
            [$status, $answer] = $this->read('/api/talent/assessment/compare?ids=' . $ids, $this->recruiter);

            $this->assertSame(422, $status, $what);
            $this->assertSame($sentence, $answer, $what);
        }

        [$status, $answer] = $this->read('/api/talent/assessment/compare', $this->recruiter);
        $this->assertSame([422, $sentence], [$status, $answer], 'no ids at all');
    }

    public function test_two_five_and_a_list_written_the_other_way_are_accepted(): void
    {
        $this->world();
        $every = array_values($this->apps);

        $this->assertSame(200, $this->read('/api/talent/assessment/compare?ids=' . $every[0] . ',' . $every[1], $this->recruiter)[0]);
        [$status, $answer] = $this->read('/api/talent/assessment/compare?ids=' . implode(',', array_slice($every, 0, 5)), $this->recruiter);
        $this->assertSame(200, $status);
        $this->assertCount(5, $answer['data']['candidates']);
        $this->assertSame(200, $this->read('/api/talent/assessment/compare?ids[]=' . $every[0] . '&ids[]=' . $every[1], $this->recruiter)[0]);
        $this->assertSame(200, $this->read('/api/talent/assessment/compare?ids=' . $every[0] . ',' . $every[1] . ',' . $every[1], $this->recruiter)[0], 'a repeated id is the same candidate once');
    }

    public function test_candidates_of_two_postings_are_refused_with_a_plain_sentence(): void
    {
        $this->world();
        $second = $this->rankPosting('Accountant (second opening)');
        $other = $this->rankApplication($second, 'Zed', 'Zimmer');
        $this->rankSitting($other, $this->t1, 70.0);

        [$status, $answer] = $this->read('/api/talent/assessment/compare?ids=' . $this->apps['Anna'] . ',' . $other, $this->recruiter);

        $this->assertSame(422, $status);
        $this->assertSame(['status' => 0, 'message' => 'Only candidates who applied for the same job posting can be compared.', 'data' => null], $answer);

        // an application with no posting at all cannot be compared either
        $loose = $this->hsApplication('Assessment', self::HS_T, ['job_id' => null, 'first_name' => 'Loose', 'last_name' => 'End']);
        $this->assertSame(422, $this->read('/api/talent/assessment/compare?ids=' . $loose . ',' . $this->apps['Anna'], $this->recruiter)[0]);
    }

    public function test_a_missing_deleted_or_other_organisations_candidate_is_one_and_the_same_404(): void
    {
        $this->world();
        $theirs = $this->rankApplication($this->rankPosting('Their posting', self::HS_T2), 'Theirs', 'Elsewhere', 'Assessment', self::HS_T2);
        $gone = $this->rankApplication($this->posting, 'Yara', 'Yadav');
        DB::table('talent_job_applications')->where('id', $gone)->update(['deleted_at' => self::HS_NOW]);
        $expected = ['status' => 0, 'message' => 'Application not found.', 'data' => null];

        foreach (['another organisation\'s' => $theirs, 'missing' => 987654, 'deleted' => $gone] as $what => $id) {
            [$status, $answer] = $this->read('/api/talent/assessment/compare?ids=' . $this->apps['Anna'] . ',' . $id, $this->hr);

            $this->assertSame(404, $status, $what);
            $this->assertSame($expected, $answer, 'the same body for ' . $what);
        }

        // the check for "exists" comes before "the same posting": a foreign id among candidates of other postings is still just "not found"
        $second = $this->rankApplication($this->rankPosting('Accountant (second opening)'), 'Zed', 'Zimmer');
        $this->assertSame(404, $this->read('/api/talent/assessment/compare?ids=' . $this->apps['Anna'] . ',' . $second . ',' . $theirs, $this->hr)[0]);

        // the other organisation's own HR compares theirs, and only theirs
        $mine = $this->apps['Anna'];
        $this->assertSame(404, $this->read('/api/talent/assessment/compare?ids=' . $mine . ',' . $theirs, $this->otherOrgHr)[0]);
        $this->assertSame(404, $this->read('/api/talent/assessment/compare?ids=' . $theirs . ',' . $mine . '&sub_institute_id=' . self::HS_T2, $this->otherOrgHr)[0], 'the organisation is the token\'s');
    }
}
