<?php

namespace Tests\Feature\Talent;

use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsTalentRoundsWorld;
use Tests\TestCase;

/**
 * THE PLAN OF TESTS OF A JOB ROLE (Talent interviewer programme, wave 2, 26 Dec 2026, slice S3): Test 1 of N, Test 2 of N, each with its own pass mark in percent, weight, switch and days.
 *
 * Through the real routes and their middleware, with real tokens: the template list in test order, saving a test (the number, the kind, the percent and the marks the old screen shows), a removed
 * test brought back per test, a test candidates were sent paused instead of removed, an edit logged as an edit, a kind that cannot change once sat, the order locked once anybody was sent a test,
 * pause and resume, the role picker that says how many tests a role has, copying a plan to another role (its papers copied, never shared), the results list's new fields, and who may do any of it.
 */
class TalentRoundsPlanTest extends TestCase
{
    use BuildsTalentRoundsWorld;

    private int $recruiter;

    private int $employee;

    private int $otherRecruiter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildRoundsWorld();

        $this->recruiter = $this->hsPerson('Rita', 22);
        $this->employee = $this->hsPerson('Eli', 17);
        $this->otherRecruiter = $this->hsPerson('Olga', 22, self::HS_T2);
    }

    protected function tearDown(): void
    {
        $this->tearDownHiringStagesWorld();
        parent::tearDown();
    }

    /** @return array<string, mixed> a valid test for the Accountant */
    private function body(array $over = []): array
    {
        return $over + [
            'jobrole_id' => self::R_ACCOUNTANT, 'title' => 'Aptitude', 'kind' => 'simple', 'test_types' => ['aptitude'], 'question_count' => 4, 'total_marks' => 20,
            'pass_percent' => 60, 'time_limit_minutes' => 30, 'weight' => 1, 'auto_advance' => true, 'valid_days' => 7,
        ];
    }

    private function save(array $body, ?int $as = null): array
    {
        return $this->asStaff($as ?? $this->recruiter, 'POST', '/api/talent/assessment/blueprints', $body);
    }

    private function row(int $id): object
    {
        return DB::table('talent_assessment_blueprints')->where('id', $id)->first();
    }

    // ── saving and listing ──────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_role_gets_a_plan_of_tests_listed_in_order_with_the_percent_and_the_marks_the_old_screen_shows(): void
    {
        [$status, $first] = $this->save($this->body());
        $this->assertSame(200, $status, json_encode($first));
        $this->assertSame(1, $first['data']['round_no'], 'the first test of the role is Test 1');

        [, $second] = $this->save($this->body(['title' => 'Competency check', 'kind' => 'competency', 'pass_percent' => 72.5, 'total_marks' => 40, 'question_count' => 8, 'weight' => 2, 'auto_advance' => false, 'valid_days' => 3]));
        $this->assertSame(2, $second['data']['round_no'], 'the next free number');

        $one = $this->row($first['data']['id']);
        $this->assertSame('simple', $one->kind);
        $this->assertEquals(60, $one->pass_percent);
        $this->assertSame(12, (int) $one->qualification_marks, '60 percent of 20 marks, worked out for the old screen');
        $two = $this->row($second['data']['id']);
        $this->assertSame('competency', $two->kind);
        $this->assertSame(29, (int) $two->qualification_marks, '72.5 percent of 40 is 29: the smallest whole number of marks that is at least the percent');
        $this->assertEquals(2, $two->weight);
        $this->assertSame(0, (int) $two->auto_advance);
        $this->assertSame(3, (int) $two->valid_days);

        [, $list] = $this->asStaff($this->recruiter, 'GET', '/api/talent/assessment/blueprints');
        $this->assertTrue($list['rounds_ready']);
        $this->assertSame([1, 2], array_column($list['data'], 'round_no'), 'the plan reads in test order');
        $this->assertSame([2, 2], array_column($list['data'], 'tests_in_plan'));
        $this->assertSame(['simple', 'competency'], array_column($list['data'], 'kind'));
        $this->assertEquals([60, 72.5], array_column($list['data'], 'pass_percent'));
        $this->assertSame([true, false], array_column($list['data'], 'auto_advance'));
        $this->assertSame([0, 0], array_column($list['data'], 'sittings'));
        $this->assertNull($list['data'][0]['paper']);
    }

    public function test_the_number_must_be_free_the_pass_mark_is_needed_and_an_old_client_that_sends_only_marks_is_still_understood(): void
    {
        $this->assertSame(200, $this->save($this->body())[0]);

        [$status, $clash] = $this->save($this->body(['round_no' => 1, 'title' => 'Again']));
        $this->assertSame(422, $status);
        $this->assertSame('duplicate_round', $clash['reason']);
        $this->assertSame('This job role already has Test 1 ("Aptitude"). Edit that one, or choose another number.', $clash['message']);

        [$status, $none] = $this->save(array_diff_key($this->body(['round_no' => 2]), ['pass_percent' => 1]));
        $this->assertSame(422, $status);
        $this->assertSame('Set the pass mark for this test.', $none['message']);

        [$status] = $this->save($this->body(['round_no' => 2, 'pass_percent' => 0]));
        $this->assertSame(422, $status, 'a pass mark of 0 percent is no pass mark');
        [$status] = $this->save($this->body(['round_no' => 2, 'kind' => 'oral']));
        $this->assertSame(422, $status);
        [$status] = $this->save($this->body(['round_no' => 9]));
        $this->assertSame(422, $status, 'a plan is at most 8 tests');

        // the old screen sends the marks only
        [$status, $old] = $this->save(array_diff_key($this->body(['round_no' => 2]), ['pass_percent' => 1]) + ['qualification_marks' => 15]);
        $this->assertSame(200, $status, json_encode($old));
        $this->assertEquals(75, $this->row($old['data']['id'])->pass_percent, '15 of 20');

        // a simple test needs none of the generator's settings
        [$status, $bare] = $this->save(['jobrole_id' => self::R_ACCOUNTANT, 'kind' => 'simple', 'title' => 'Bare', 'total_marks' => 10, 'pass_percent' => 50, 'round_no' => 3]);
        $this->assertSame(200, $status, json_encode($bare));
        $this->assertSame(10, (int) $this->row($bare['data']['id'])->question_count);
        $this->assertSame('aptitude', $this->row($bare['data']['id'])->test_types);
    }

    public function test_a_removed_test_is_brought_back_per_test_with_no_paper_and_a_role_of_another_organisation_is_refused(): void
    {
        [, $one] = $this->save($this->body());
        [, $two] = $this->save($this->body(['title' => 'Second']));
        $paper = $this->roundPaper($two['data']['id']);

        $this->assertSame(200, $this->asStaff($this->recruiter, 'DELETE', '/api/talent/assessment/blueprints/' . $two['data']['id'])[0]);
        $this->assertSame([$one['data']['id']], array_column($this->asStaff($this->recruiter, 'GET', '/api/talent/assessment/blueprints')[1]['data'], 'id'), 'a removed test is not listed');

        [$status, $again] = $this->save($this->body(['round_no' => 2, 'title' => 'Second try', 'pass_percent' => 80]));

        $this->assertSame(200, $status, json_encode($again));
        $this->assertSame($two['data']['id'], $again['data']['id'], 'the same row: Test 2 of the role is one slot');
        $this->assertTrue($again['data']['revived']);
        $row = $this->row($again['data']['id']);
        $this->assertNull($row->deleted_at);
        $this->assertSame('Second try', $row->title);
        $this->assertEquals(80, $row->pass_percent);
        $this->assertNull($row->paper_test_id, 'the revived test starts with no paper');
        $this->assertSame(1, DB::table('competency_assessment_test')->where('id', $paper['test'])->count(), 'the old paper is left in the tables, unreferenced');

        [$status, $foreign] = $this->save($this->body(['jobrole_id' => self::R_OTHER]));
        $this->assertSame(422, $status);
        $this->assertStringContainsString('not in your organisation', $foreign['message']);
    }

    // ── removing and pausing ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_test_candidates_were_sent_is_paused_instead_of_removed_and_the_log_says_paused(): void
    {
        [, $saved] = $this->save($this->body());
        $id = $saved['data']['id'];
        DB::table('talent_candidate_assessments')->insert(['sub_institute_id' => self::HS_T, 'application_id' => 1, 'blueprint_id' => $id, 'status' => 'invited', 'token_hash' => hash('sha256', 'q'), 'round_no' => 1, 'attempt_no' => 1]);

        [$status, $answer] = $this->asStaff($this->recruiter, 'DELETE', '/api/talent/assessment/blueprints/' . $id);

        $this->assertSame(200, $status);
        $this->assertSame('Candidates have already been sent this test, so it cannot be removed. It is paused instead: nobody new will be sent it.', $answer['message']);
        $this->assertTrue($answer['data']['paused']);
        $this->assertFalse($answer['data']['removed']);
        $row = $this->row($id);
        $this->assertNull($row->deleted_at, 'the test and its sittings stay');
        $this->assertSame(0, (int) $row->is_active);
        $this->assertSame(1, DB::table('g2g_event')->where('type', 'talent.test_paused')->count());
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'recruitment.blueprint_deleted')->count(), 'the log does not say "deleted" for a pause');
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'http.change')->count());

        // a test nobody was sent is removed as ever
        [, $other] = $this->save($this->body(['round_no' => 2]));
        $this->assertSame('Blueprint removed.', $this->asStaff($this->recruiter, 'DELETE', '/api/talent/assessment/blueprints/' . $other['data']['id'])[1]['message']);
        $this->assertNotNull($this->row($other['data']['id'])->deleted_at);
    }

    public function test_pause_and_resume_work_and_a_paused_test_is_not_sent(): void
    {
        [, $saved] = $this->save($this->body());
        $id = $saved['data']['id'];
        $this->roundPaper($id);
        $application = $this->roundApplication();

        [$status, $paused] = $this->asStaff($this->recruiter, 'POST', '/api/talent/assessment/blueprints/' . $id . '/pause', ['paused' => true]);
        $this->assertSame(200, $status);
        $this->assertSame('Paused. Nobody new will be sent this test.', $paused['message']);
        $this->assertSame(0, (int) $this->row($id)->is_active);

        [$status, $refused] = $this->asStaff($this->recruiter, 'POST', '/api/talent/applications/' . $application . '/assessment/invite', ['blueprint_id' => $id]);
        $this->assertSame(422, $status, 'a paused test is not sent');
        $this->assertSame('no_blueprint', $refused['reason']);

        $this->assertSame('Resumed. This test can be sent again.', $this->asStaff($this->recruiter, 'POST', '/api/talent/assessment/blueprints/' . $id . '/pause', ['paused' => false])[1]['message']);
        $this->assertSame(1, (int) $this->row($id)->is_active);
        $this->assertSame(200, $this->asStaff($this->recruiter, 'POST', '/api/talent/applications/' . $application . '/assessment/invite', ['blueprint_id' => $id])[0]);
    }

    // ── editing ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_edit_is_logged_as_an_edit_once_and_saving_the_same_values_logs_nothing(): void
    {
        [, $saved] = $this->save($this->body());
        $id = $saved['data']['id'];
        $created = DB::table('g2g_event')->where('type', 'recruitment.blueprint_created')->count();
        $this->assertSame(1, $created, 'making the test is "created", by the floor, as it always was');

        [$status] = $this->save($this->body(['id' => $id, 'pass_percent' => 70, 'weight' => 3]));
        $this->assertSame(200, $status);
        $this->assertEquals(70, $this->row($id)->pass_percent);

        $events = DB::table('g2g_event')->where('type', 'talent.test_changed')->get();
        $this->assertCount(1, $events, 'one typed line for the edit');
        $this->assertSame($id, (int) $events[0]->entity_id);
        $this->assertSame($created, DB::table('g2g_event')->where('type', 'recruitment.blueprint_created')->count(), 'an edit is never logged as "created"');
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'http.change')->count());

        $this->save($this->body(['id' => $id, 'pass_percent' => 70, 'weight' => 3]));
        $this->assertSame(1, DB::table('g2g_event')->where('type', 'talent.test_changed')->count(), 'the same values again: no new line');
    }

    public function test_the_kind_of_a_test_candidates_were_sent_and_the_total_of_a_published_paper_cannot_change(): void
    {
        [, $saved] = $this->save($this->body());
        $id = $saved['data']['id'];
        $this->roundPaper($id);

        [$status, $refused] = $this->save($this->body(['id' => $id, 'total_marks' => 30]));
        $this->assertSame(422, $status);
        $this->assertSame('paper_total', $refused['reason']);
        $this->assertStringContainsString('adds up to 20 marks', $refused['message']);

        DB::table('talent_candidate_assessments')->insert(['sub_institute_id' => self::HS_T, 'application_id' => 1, 'blueprint_id' => $id, 'status' => 'graded', 'token_hash' => hash('sha256', 'k'), 'round_no' => 1, 'attempt_no' => 1]);
        [$status, $refused] = $this->save($this->body(['id' => $id, 'kind' => 'competency']));
        $this->assertSame(422, $status);
        $this->assertSame('kind_locked', $refused['reason']);

        // what only shapes the NEXT sitting can still change
        $this->assertSame(200, $this->save($this->body(['id' => $id, 'pass_percent' => 65, 'auto_advance' => false]))[0]);
    }

    // ── the order ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_tests_can_be_put_in_a_new_order_until_anybody_was_sent_one(): void
    {
        $ids = [];
        foreach ([1, 2, 3] as $n) {
            $ids[$n] = $this->save($this->body(['title' => 'Test ' . $n . ' title']))[1]['data']['id'];
        }
        // a removed test of the role still holds its number in the key: it must not collide
        $this->assertSame(200, $this->asStaff($this->recruiter, 'DELETE', '/api/talent/assessment/blueprints/' . $ids[3])[0]);
        $ids[3] = $this->save($this->body(['round_no' => 3, 'title' => 'Third']))[1]['data']['id'];

        [$status, $answer] = $this->asStaff($this->recruiter, 'POST', '/api/talent/assessment/blueprints/reorder', ['jobrole_id' => self::R_ACCOUNTANT, 'order' => [$ids[3], $ids[1], $ids[2]]]);

        $this->assertSame(200, $status, json_encode($answer));
        $this->assertSame([1, 2, 3], [(int) $this->row($ids[3])->round_no, (int) $this->row($ids[1])->round_no, (int) $this->row($ids[2])->round_no]);
        $this->assertSame([$ids[3], $ids[1], $ids[2]], array_column($this->asStaff($this->recruiter, 'GET', '/api/talent/assessment/blueprints')[1]['data'], 'id'));

        // it must name every test once
        [$status, $bad] = $this->asStaff($this->recruiter, 'POST', '/api/talent/assessment/blueprints/reorder', ['jobrole_id' => self::R_ACCOUNTANT, 'order' => [$ids[1], $ids[2]]]);
        $this->assertSame(422, $status);
        $this->assertSame('order_mismatch', $bad['reason']);

        // locked once a candidate was sent any test of the plan
        DB::table('talent_candidate_assessments')->insert(['sub_institute_id' => self::HS_T, 'application_id' => 1, 'blueprint_id' => $ids[2], 'status' => 'invited', 'token_hash' => hash('sha256', 'o'), 'round_no' => 3, 'attempt_no' => 1]);
        [$status, $locked] = $this->asStaff($this->recruiter, 'POST', '/api/talent/assessment/blueprints/reorder', ['jobrole_id' => self::R_ACCOUNTANT, 'order' => [$ids[1], $ids[2], $ids[3]]]);
        $this->assertSame(422, $status);
        $this->assertSame('locked', $locked['reason']);
        $this->assertSame([1, 2, 3], [(int) $this->row($ids[3])->round_no, (int) $this->row($ids[1])->round_no, (int) $this->row($ids[2])->round_no], 'nothing moved');
    }

    // ── the role picker ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_role_picker_says_how_many_tests_a_role_has_and_still_lets_it_be_chosen(): void
    {
        $this->save($this->body());
        $this->save($this->body(['title' => 'Second']));
        $this->assessmentTemplate(self::R_CLERK, ['round_no' => 1, 'is_active' => 0]);

        [, $roles] = $this->asStaff($this->recruiter, 'GET', '/api/talent/assessment/jobroles');
        $byId = collect($roles['data'])->keyBy('id');

        $this->assertSame(2, $byId[self::R_ACCOUNTANT]['tests']);
        $this->assertTrue($byId[self::R_ACCOUNTANT]['has_template']);
        $this->assertSame(1, $byId[self::R_CLERK]['tests'], 'a paused test is still a test the role has set up');
        $this->assertFalse($byId[self::R_CLERK]['has_template'], 'but not an active one');
        $this->assertSame(0, $byId[self::R_GHOST]['tests']);

        // and a role that has tests takes another one
        [$status] = $this->save($this->body(['title' => 'Third']));
        $this->assertSame(200, $status);
    }

    // ── copying a plan ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_plan_is_copied_to_another_role_with_its_papers_and_never_shares_one(): void
    {
        [, $one] = $this->save($this->body());
        [, $two] = $this->save($this->body(['title' => 'Competency', 'kind' => 'competency', 'pass_percent' => 70]));
        $paper = $this->roundPaper($one['data']['id']);
        DB::table('competency_assessment_test')->where('id', $paper['test'])->update(['title' => 'The aptitude paper']);
        $this->generatedPaper($two['data']['id']);

        [$status, $copied] = $this->asStaff($this->recruiter, 'POST', '/api/talent/assessment/blueprints/' . $one['data']['id'] . '/copy-plan', ['to_jobrole_id' => self::R_CLERK]);

        $this->assertSame(200, $status, json_encode($copied));
        $this->assertSame('Copied 2 tests to "Clerk", with 1 paper. 1 paper will be written from that role\'s competencies when the first candidate is invited.', $copied['message']);
        $tests = DB::table('talent_assessment_blueprints')->where('jobrole_id', self::R_CLERK)->orderBy('round_no')->get();
        $this->assertSame([1, 2], $tests->pluck('round_no')->map(fn ($n) => (int) $n)->all());
        $this->assertSame(['simple', 'competency'], $tests->pluck('kind')->all());
        $this->assertEquals([60, 70], $tests->pluck('pass_percent')->all());

        // the simple paper was COPIED: its own test row, the same questions, a different id
        $this->assertNotSame($paper['test'], (int) $tests[0]->paper_test_id);
        $this->assertSame('human', $tests[0]->paper_strategy);
        $copy = DB::table('competency_assessment_question')->where('test_id', $tests[0]->paper_test_id)->orderBy('sort_order')->get();
        $original = DB::table('competency_assessment_question')->where('test_id', $paper['test'])->orderBy('sort_order')->get();
        $this->assertSame($original->pluck('question_text')->all(), $copy->pluck('question_text')->all());
        $this->assertSame($original->pluck('correct_option')->all(), $copy->pluck('correct_option')->all());
        $this->assertEmpty(array_intersect($original->pluck('id')->all(), $copy->pluck('id')->all()), 'not one question row is shared');
        $this->assertSame(self::R_CLERK, (int) DB::table('competency_assessment_test')->where('id', $tests[0]->paper_test_id)->value('jobrole_id'));
        $this->assertSame('published', DB::table('competency_assessment_test')->where('id', $tests[0]->paper_test_id)->value('status'));
        // the competency paper cites the first role's items: it is NOT copied
        $this->assertNull($tests[1]->paper_test_id);

        // the original is untouched
        $this->assertSame($paper['test'], (int) $this->row($one['data']['id'])->paper_test_id);

        // another copy to the same role is refused (a plan is copied whole, never merged), and so are the same role and a role of another organisation
        [$status, $again] = $this->asStaff($this->recruiter, 'POST', '/api/talent/assessment/blueprints/' . $one['data']['id'] . '/copy-plan', ['to_jobrole_id' => self::R_CLERK]);
        $this->assertSame(422, $status);
        $this->assertSame('target_has_tests', $again['reason']);
        $this->assertSame('same_role', $this->asStaff($this->recruiter, 'POST', '/api/talent/assessment/blueprints/' . $one['data']['id'] . '/copy-plan', ['to_jobrole_id' => self::R_ACCOUNTANT])[1]['reason']);
        $this->assertSame('role_not_found', $this->asStaff($this->recruiter, 'POST', '/api/talent/assessment/blueprints/' . $one['data']['id'] . '/copy-plan', ['to_jobrole_id' => self::R_OTHER])[1]['reason']);
    }

    /** A competency test's generated paper, as the generator stores it. */
    private function generatedPaper(int $blueprint): void
    {
        $test = (int) DB::table('competency_assessment_test')->insertGetId(['sub_institute_id' => self::HS_T, 'jobrole_id' => self::R_ACCOUNTANT, 'scope_type' => 'recruitment', 'title' => 'Generated', 'status' => 'published', 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW]);
        DB::table('talent_assessment_blueprints')->where('id', $blueprint)->update(['paper_test_id' => $test, 'paper_strategy' => 'competency']);
    }

    // ── who may, and whose ──────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_another_organisations_tests_are_never_reached_and_an_employee_is_refused_everywhere(): void
    {
        [, $saved] = $this->save($this->body());
        $id = $saved['data']['id'];

        foreach ([
            ['GET', '/api/talent/assessment/blueprints/' . $id . '/paper', []],
            ['POST', '/api/talent/assessment/blueprints/' . $id . '/paper', ['questions' => [['question_text' => 'Q', 'options' => ['A', 'B'], 'correct_option' => 'A']]]],
            ['POST', '/api/talent/assessment/blueprints/' . $id . '/paper/publish', []],
            ['POST', '/api/talent/assessment/blueprints/' . $id . '/copy-plan', ['to_jobrole_id' => self::R_CLERK]],
            ['POST', '/api/talent/assessment/blueprints/' . $id . '/pause', ['paused' => true]],
            ['DELETE', '/api/talent/assessment/blueprints/' . $id, []],
        ] as [$method, $uri, $body]) {
            $this->assertSame(404, $this->asStaff($this->otherRecruiter, $method, $uri, $body)[0], 'another organisation: ' . $method . ' ' . $uri);
            $this->assertSame(403, $this->asStaff($this->employee, $method, $uri, $body)[0], 'an employee: ' . $method . ' ' . $uri);
        }

        // an id of another organisation updates nothing: with that organisation's own role it is "not found", with this one's role the role is refused first
        $this->assertSame(404, $this->save($this->body(['id' => $id, 'jobrole_id' => self::R_OTHER, 'title' => 'Stolen']), $this->otherRecruiter)[0]);
        $this->assertSame(422, $this->save($this->body(['id' => $id, 'title' => 'Stolen']), $this->otherRecruiter)[0]);
        $this->assertSame('Aptitude', $this->row($id)->title);
        $this->assertSame(1, (int) $this->row($id)->is_active);
    }

    // ── the lists ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_results_list_says_which_test_and_attempt_each_row_is_pages_by_fifty_at_most_and_filters_by_test_and_decision(): void
    {
        $one = $this->roundTest(1);
        $two = $this->roundTest(2);
        $paper = $this->roundPaper($one);
        $this->roundPaper($two);
        $first = $this->roundApplication();
        $token = $this->tokenOf($this->asStaff($this->recruiter, 'POST', '/api/talent/applications/' . $first . '/assessment/invite', ['blueprint_id' => $one])[1]);
        $this->sit($token, $paper['questions'], [true, true, true, true]);   // clear pass: the rule sends test 2

        [, $list] = $this->asStaff($this->recruiter, 'GET', '/api/talent/assessment/candidates');
        $this->assertTrue($list['rounds_ready']);
        $this->assertCount(2, $list['data'], 'one row per sitting');
        $rows = collect($list['data'])->sortBy('round_no')->values();
        $this->assertSame([1, 2], $rows->pluck('round_no')->all());
        $this->assertSame([1, 1], $rows->pluck('attempt_no')->all());
        $this->assertSame([2, 2], $rows->pluck('rounds_total')->all());
        $this->assertEquals([60, 60], $rows->pluck('pass_percent')->all());
        $this->assertSame(['simple', 'simple'], $rows->pluck('kind')->all());
        $this->assertSame(['value' => null, 'label' => 'No decision yet'], $rows[0]['decision']);
        $this->assertSame(['resend' => false, 'retake' => true, 'next' => null], $rows[0]['actions'], 'test 1 is done and test 2 is already sent: nothing to offer but a retake');
        $this->assertSame(['resend' => true, 'retake' => false, 'next' => null], $rows[1]['actions'], 'test 2 is open: a resend');

        // the test filter
        [, $onlyTwo] = $this->asStaff($this->recruiter, 'GET', '/api/talent/assessment/candidates', ['round_no' => 2]);
        $this->assertSame([2], array_column($onlyTwo['data'], 'round_no'));
        $this->assertSame(1, $onlyTwo['summary']['total']);

        // the decision filter
        $this->assertSame(200, $this->asStaff($this->recruiter, 'POST', '/api/talent/applications/' . $first . '/shortlist', ['decision' => 'hold'])[0]);
        $this->assertCount(2, $this->asStaff($this->recruiter, 'GET', '/api/talent/assessment/candidates', ['decision' => 'hold'])[1]['data']);
        $this->assertCount(0, $this->asStaff($this->recruiter, 'GET', '/api/talent/assessment/candidates', ['decision' => 'none'])[1]['data']);
        $this->assertCount(0, $this->asStaff($this->recruiter, 'GET', '/api/talent/assessment/candidates', ['decision' => 'advance'])[1]['data']);

        // per_page is at most 50, and the order is stable across pages
        for ($i = 0; $i < 55; $i++) {
            DB::table('talent_candidate_assessments')->insert([
                'sub_institute_id' => self::HS_T, 'application_id' => $this->roundApplication(), 'status' => 'invited', 'token_hash' => hash('sha256', 'bulk' . $i), 'round_no' => 1, 'attempt_no' => 1,
                'invited_at' => sprintf('2026-12-%02d 10:00:00', 1 + $i % 20), 'created_at' => self::HS_NOW, 'updated_at' => self::HS_NOW,
            ]);
        }
        [, $big] = $this->asStaff($this->recruiter, 'GET', '/api/talent/assessment/candidates', ['per_page' => 500]);
        $this->assertSame(50, $big['pagination']['per_page']);
        $this->assertCount(50, $big['data']);
        $this->assertSame(57, $big['pagination']['total']);
        [, $second] = $this->asStaff($this->recruiter, 'GET', '/api/talent/assessment/candidates', ['per_page' => 50, 'page' => 2]);
        $this->assertCount(7, $second['data']);
        $this->assertSame([], array_intersect(array_column($big['data'], 'id'), array_column($second['data'], 'id')), 'no row on both pages');
    }

    public function test_the_application_picker_has_one_row_per_application_with_its_tests_and_the_next_one(): void
    {
        $one = $this->roundTest(1);
        $two = $this->roundTest(2, ['auto_advance' => 0]);
        $oneAgain = $this->roundTest(3);
        $paper = $this->roundPaper($one);
        $fresh = $this->roundApplication();
        $sat = $this->roundApplication();
        $token = $this->tokenOf($this->asStaff($this->recruiter, 'POST', '/api/talent/applications/' . $sat . '/assessment/invite', ['blueprint_id' => $one])[1]);
        $this->roundTest(1, [], self::R_CLERK);   // another role's test never appears on this role's candidates

        // test 1 passed by a person's own marking (no automatic chain: the first test passes but the switch is for ITS OWN next)
        DB::table('talent_candidate_assessments')->where('application_id', $sat)->update(['status' => 'graded', 'qualified' => 1]);

        [, $list] = $this->asStaff($this->recruiter, 'GET', '/api/talent/assessment/applications');
        $byId = collect($list['data'])->keyBy('id');

        $this->assertCount(count(array_unique(array_column($list['data'], 'id'))), $list['data'], 'one row per application, however many tests the role has');
        $this->assertSame(3, $byId[$fresh]['rounds_total']);
        $this->assertSame($one, $byId[$fresh]['blueprint_id'], 'a candidate with nothing is offered test 1');
        $this->assertFalse($byId[$fresh]['has_assessment']);
        $this->assertSame($two, $byId[$sat]['blueprint_id'], 'after test 1 passed: test 2');
        $this->assertTrue($byId[$sat]['has_assessment']);
        $this->assertSame([[1, 'graded', true], [2, null, null], [3, null, null]], array_map(fn ($t) => [$t['round_no'], $t['status'], $t['qualified']], $byId[$sat]['tests']));
        $this->assertCount(3, $byId[$sat]['tests'], 'all three tests of the plan are listed (the third is ' . $oneAgain . ')');

        [, $without] = $this->asStaff($this->recruiter, 'GET', '/api/talent/assessment/applications', ['without_assessment' => 1]);
        $this->assertContains($fresh, array_column($without['data'], 'id'));
        $this->assertNotContains($sat, array_column($without['data'], 'id'));
        unset($token, $paper);
    }
}
