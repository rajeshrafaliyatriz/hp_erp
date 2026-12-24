<?php

namespace Tests\Feature\Performance;

use App\Services\Competency\GraphRagRetriever;
use App\Services\DeepSeekService;
use Illuminate\Support\Facades\DB;

/**
 * What the cold review of 24 Dec 2026 found in the team rule, each finding pinned (CR-1 to CR-9), and the guards of the lead's own mutants that no test caught (the cycle detail's completed
 * count; the appraisal, pay and bonus lines of the feed). Real requests over the real route table, in the world of TeamScopeWorldTestCase.
 *
 *   CR-1  the manager NAMED on a review of somebody outside their reach gets that review, and not the person's other reviews or how many pay revisions and bonuses they have
 *   CR-6  nor the person's goals in the narrative, nor their competency gap (explain)
 *   CR-2  a line manager's feed and audit trail never carry an appraisal, a pay revision or a bonus entry (they carry the AMOUNTS and the outcome), not even through the review that names them
 *   CR-4  a note or a file with no person of its own is changed by those who reach everybody and by a manager who reaches its review
 *   CR-3  an auditor or an executive does not name a review's manager or move its due date (naming a manager is a grant of access since the team rule)
 *   CR-9  a goal is not attached to a review of another organisation
 *   CR-7  the Mobility job list does not ask who the caller is once per job
 *   CR-8  the team of a line manager is walked once for a request, not once for each figure on the screen
 */
class TeamScopeColdReviewTest extends TeamScopeWorldTestCase
{
    private const TEAM_SENTENCE = 'You can only open the records of the people in your team.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        // nothing here may reach a language model or the graph database
        config(['deepseek.api_key' => null]);
        $this->app->instance(DeepSeekService::class, new class extends DeepSeekService {
            public function isConfigured(): bool
            {
                return false;
            }

            public function chat(array $messages, array $options = []): string
            {
                throw new \LogicException('a test must not call a language model');
            }
        });
        $this->app->instance(GraphRagRetriever::class, $this->createStub(GraphRagRetriever::class));
    }

    /** @return array<int, array<string, mixed>> the entries of the feed (or the audit trail) a person is given */
    private function entries(int $caller, string $tab = 'feed'): array
    {
        $response = $this->api($caller, 'GET', '/performance/activity?per_page=200&tab=' . $tab);
        $this->assertSame(200, $response->getStatusCode());

        return $response->json('data');
    }

    /* ------------------------------------------------------------------ CR-1 and CR-6: the manager NAMED on a review */

    public function test_the_manager_named_on_a_review_gets_that_review_and_nothing_else_of_the_person(): void
    {
        // Lena is outside Meera's team; HR named Meera as the manager of ONE review of hers. Lena has an older completed review, a pay revision and a bonus (payRowsForEverybody), and a goal on that review
        $older = $this->cycle('FY25 Lena older');
        $this->review($this->lena, 'completed', ['manager_id' => $this->hema, 'cycle_id' => $older, 'overall_rating' => 4.99, 'overall_rating_label' => 'LENA-OTHER-REVIEW-LABEL']);
        $this->payRowsForEverybody();
        $named = $this->reviewOf[$this->lena];
        DB::table('s_performance_goals')->where('id', $this->goalOf[$this->lena])->update(['review_id' => $named]);

        $response = $this->api($this->meera, 'GET', '/performance/reviews/' . $named);
        $this->assertSame(200, $response->getStatusCode(), 'the review that names her is hers to open');

        $body = (string) $response->getContent();
        $this->assertStringNotContainsString('LENA-OTHER-REVIEW-LABEL', $body, 'the other review of the person, with its label');
        $this->assertStringNotContainsString('4.99', $body, 'the overall rating of the person\'s other review');
        $this->assertCount(1, $response->json('data.review_history'), 'the sidebar lists this review only');
        $this->assertSame($named, $response->json('data.review_history.0.id'));
        $this->assertSame(0, $response->json('data.counts.compensation'), 'how many pay revisions the person has');
        $this->assertSame(0, $response->json('data.counts.bonus'), 'how many bonuses');
        $this->assertSame(0, $response->json('data.counts.goals'), 'how many goals (the goals list does not give them either)');
        $this->assertSame(1, $response->json('data.counts.reviews'));

        // the people who REACH the person read all of it: HR (Lena has two reviews, a pay revision, a bonus and the goal) and Meera on Asha, who is in her team
        $hr = $this->api($this->hema, 'GET', '/performance/reviews/' . $named);
        $this->assertCount(2, $hr->json('data.review_history'));
        $this->assertSame([1, 1, 1, 2], [$hr->json('data.counts.compensation'), $hr->json('data.counts.bonus'), $hr->json('data.counts.goals'), $hr->json('data.counts.reviews')]);

        $team = $this->api($this->meera, 'GET', '/performance/reviews/' . $this->reviewOf[$this->asha]);
        $this->assertSame([1, 1, 1], [$team->json('data.counts.compensation'), $team->json('data.counts.bonus'), $team->json('data.counts.reviews')], 'a person of her team: counted as before');

        // a review that names Meera AND whose person is in her team (Ravi reports to Asha, who reports to Meera): she reaches the person, so the person's other records are hers too
        DB::table('s_performance_reviews')->where('id', $this->reviewOf[$this->ravi])->update(['manager_id' => $this->meera]);
        $both = $this->api($this->meera, 'GET', '/performance/reviews/' . $this->reviewOf[$this->ravi]);
        $this->assertSame([1, 1], [$both->json('data.counts.compensation'), $both->json('data.counts.bonus')], 'named AND reaching the person: counted as before');
    }

    public function test_the_narrative_and_the_explanation_of_a_named_review_do_not_carry_the_persons_goals_or_gap(): void
    {
        DB::table('s_performance_goals')->where('id', $this->goalOf[$this->lena])->update(['review_id' => $this->reviewOf[$this->lena], 'title' => 'LENA-PRIVATE-GOAL-TITLE', 'manager_rating' => 4.4]);
        DB::table('s_performance_goals')->where('id', $this->goalOf[$this->asha])->update(['review_id' => $this->reviewOf[$this->asha], 'title' => 'ASHA-TEAM-GOAL-TITLE']);

        $titles = array_column($this->api($this->meera, 'GET', '/performance/goals?per_page=100')->json('data'), 'title');
        $this->assertNotContains('LENA-PRIVATE-GOAL-TITLE', $titles, 'the goals list does not give the goals of a person outside the team to the manager named on a review');

        $narrative = $this->api($this->meera, 'GET', '/performance/reviews/' . $this->reviewOf[$this->lena] . '/narrative');
        $this->assertSame(200, $narrative->getStatusCode(), 'the narrative of the named review is still hers');
        $this->assertStringNotContainsString('LENA-PRIVATE-GOAL-TITLE', (string) $narrative->getContent());
        $this->assertSame([], $narrative->json('data.goals'));

        $this->assertStringContainsString('ASHA-TEAM-GOAL-TITLE', (string) $this->api($this->meera, 'GET', '/performance/reviews/' . $this->reviewOf[$this->asha] . '/narrative')->getContent(), 'a person of her team: the goals are in it');
        $this->assertStringContainsString('LENA-PRIVATE-GOAL-TITLE', (string) $this->api($this->hema, 'GET', '/performance/reviews/' . $this->reviewOf[$this->lena] . '/narrative')->getContent(), 'HR reads it');

        $explain = $this->api($this->meera, 'GET', '/performance/reviews/' . $this->reviewOf[$this->lena] . '/explain');
        $this->assertSame(403, $explain->getStatusCode(), 'the competency gap is the person\'s record, not the review\'s');
        $this->assertSame(self::TEAM_SENTENCE, $explain->json('message'));
        $this->assertSame(200, $this->api($this->meera, 'GET', '/performance/reviews/' . $this->reviewOf[$this->asha] . '/explain')->getStatusCode(), 'a person of her team');
    }

    /* ------------------------------------------------------------------ CR-2: appraisal, pay and bonus entries of the feed */

    /**
     * One entry of each of the three kinds for Asha (Meera's team, no review on the entry), for Lena (outside the team, the entry carries the review that NAMES Meera) and for Eve (nobody's), each with
     * amounts in `changes`.
     *
     * @return array<int, string> the subject names of the nine entries
     */
    private function payEntries(): array
    {
        $rows = $this->payRowsForEverybody();
        $changes = json_encode([
            ['field' => 'proposed_ctc', 'label' => 'Proposed CTC', 'old' => 110000, 'new' => 123456],
            ['field' => 'final_rating', 'label' => 'Final rating', 'old' => null, 'new' => 4.5],
        ]);
        $names = [];

        foreach ([['appraisal', 's_performance_appraisals'], ['compensation', 's_performance_compensation_revisions'], ['bonus', 's_performance_bonus_awards']] as [$type, $table]) {
            foreach (['asha' => null, 'lena' => $this->reviewOf[$this->lena], 'eve' => null] as $name => $reviewId) {
                $names[] = $subject = $type . ' of ' . $name;
                DB::table('s_performance_activity_log')->insert([
                    'sub_institute_id' => self::ORG, 'user_id' => $this->hema, 'actor_name' => 'Hema Test', 'action' => 'updated_' . $type, 'description' => 'updated the ' . $type . ' of ' . $name,
                    'subject_type' => $type, 'subject_id' => $rows[$table][$this->{$name}], 'subject_name' => $subject, 'review_id' => $reviewId, 'cycle_id' => null,
                    'changes' => $changes, 'created_at' => '2026-12-05 10:00:00', 'updated_at' => '2026-12-05 10:00:00',
                ]);
            }
        }
        sort($names);

        return $names;
    }

    public function test_a_line_managers_feed_and_audit_trail_never_carry_appraisal_pay_or_bonus_entries(): void
    {
        $all = $this->payEntries();

        foreach (['meera', 'dhruv', 'maya', 'nina'] as $manager) {
            foreach (['feed', 'audit'] as $tab) {
                $entries = $this->entries($this->{$manager}, $tab);
                $types = array_unique(array_column($entries, 'subject_type'));
                $this->assertSame([], array_values(array_intersect($types, ['appraisal', 'compensation', 'bonus'])), $manager . ' ' . $tab . ': no appraisal, pay or bonus entry, whatever review it carries');
                $this->assertStringNotContainsString('123456', (string) json_encode($entries), $manager . ' ' . $tab . ': no amount');
            }
        }

        // the people who read the organisation do read all nine, with the amounts
        foreach (['hema', 'adam', 'xavier', 'arun'] as $reader) {
            $names = array_column(array_filter($this->entries($this->{$reader}), fn ($e) => in_array($e['subject_type'], ['appraisal', 'compensation', 'bonus'], true)), 'subject_name');
            sort($names);
            $this->assertSame($all, $names, $reader . ' reads every entry');
            $this->assertStringContainsString('123456', (string) json_encode($this->entries($this->{$reader}, 'audit')), $reader . ' reads the amounts in the audit trail');
        }
    }

    public function test_the_goal_entry_of_a_person_outside_the_team_is_not_in_the_feed_even_when_it_carries_the_review_that_names_the_manager(): void
    {
        $line = fn (string $name, int $goal, ?int $review) => [
            'sub_institute_id' => self::ORG, 'user_id' => $this->hema, 'actor_name' => 'Hema Test', 'action' => 'updated_goal', 'description' => 'updated a goal of ' . $name, 'subject_type' => 'goal',
            'subject_id' => $goal, 'subject_name' => 'goal of ' . $name, 'review_id' => $review, 'cycle_id' => null, 'changes' => null, 'created_at' => '2026-12-05 10:00:00', 'updated_at' => '2026-12-05 10:00:00',
        ];
        DB::table('s_performance_activity_log')->insert($line('asha', $this->goalOf[$this->asha], null));
        DB::table('s_performance_activity_log')->insert($line('lena', $this->goalOf[$this->lena], $this->reviewOf[$this->lena]));

        $names = array_column($this->entries($this->meera), 'subject_name');
        $this->assertContains('goal of asha', $names, 'the goal of a person of her team');
        $this->assertNotContains('goal of lena', $names, 'the goals list does not give her Lena\'s goal, and the feed does not either');
        $this->assertContains('goal of lena', array_column($this->entries($this->hema), 'subject_name'));
    }

    /* ------------------------------------------------------------------ CR-4: rows that name nobody */

    public function test_a_note_or_a_file_with_no_person_of_its_own_is_changed_by_those_who_reach_everybody_and_by_a_manager_who_reaches_its_review(): void
    {
        $make = function (int $review): array {
            $note = DB::table('s_performance_notes')->insertGetId([
                'sub_institute_id' => self::ORG, 'review_id' => $review, 'user_id' => null, 'note_type' => 'comment', 'visibility' => 'all', 'body' => 'an old note, no person',
                'author_id' => $this->hema, 'author_name' => 'Hema Test', 'created_by' => $this->hema, 'created_at' => '2026-12-02 10:00:00', 'updated_at' => '2026-12-02 10:00:00',
            ]);
            $file = DB::table('s_performance_attachments')->insertGetId([
                'sub_institute_id' => self::ORG, 'review_id' => $review, 'user_id' => null, 'title' => 'Letter', 'file_name' => 'letter.pdf', 'file_path' => 'performance_attachments/6/letter.pdf',
                'document_type' => 'other', 'uploaded_by' => $this->hema, 'uploaded_by_name' => 'Hema Test', 'created_by' => $this->hema, 'created_at' => '2026-12-02 10:00:00', 'updated_at' => '2026-12-02 10:00:00',
            ]);

            return [$note, $file];
        };

        // HR-level callers: the review of anybody, even a row about nobody at all (a review with no person is not made here: the note's own column is what is empty)
        foreach (['adam', 'hema'] as $caller) {
            foreach (['asha', 'eve', 'lena'] as $person) {
                [$note, $file] = $make($this->reviewOf[$this->{$person}]);
                $this->assertSame(200, $this->api($this->{$caller}, 'PUT', '/performance/notes/' . $note, ['body' => 'edited'])->getStatusCode(), $caller . ' changes a note with no person on the review of ' . $person);
                $this->assertSame(200, $this->api($this->{$caller}, 'DELETE', '/performance/attachments/' . $file)->getStatusCode(), $caller . ' removes a file with no person on the review of ' . $person);
            }
        }

        // a line manager: the review's person decides (Asha: her team; Lena: the review names her; Eve: nobody's)
        foreach (['asha' => 200, 'lena' => 200, 'eve' => 403] as $person => $expected) {
            [$note, $file] = $make($this->reviewOf[$this->{$person}]);
            $put = $this->api($this->meera, 'PUT', '/performance/notes/' . $note, ['body' => 'edited by Meera']);
            $del = $this->api($this->meera, 'DELETE', '/performance/attachments/' . $file);
            $this->assertSame($expected, $put->getStatusCode(), 'Meera changes a note with no person on the review of ' . $person);
            $this->assertSame($expected, $del->getStatusCode(), 'Meera removes a file with no person on the review of ' . $person);
            if ($expected === 403) {
                $this->assertSame(self::TEAM_SENTENCE, $put->json('message'));
            }
        }
    }

    /* ------------------------------------------------------------------ CR-3: who names a review's manager */

    public function test_an_auditor_and_an_executive_cannot_name_a_reviews_manager_or_move_its_due_date_and_hr_can(): void
    {
        $review = $this->reviewOf[$this->asha];
        $before = DB::table('s_performance_reviews')->where('id', $review)->first(['due_date', 'manager_id']);

        foreach (['arun', 'xavier'] as $caller) {
            $response = $this->api($this->{$caller}, 'PUT', '/performance/reviews/' . $review, ['due_date' => '2027-03-03', 'manager_id' => $this->{$caller}]);
            $this->assertSame(403, $response->getStatusCode(), $caller . ': nothing of what was sent is theirs to write');
            $this->assertEquals($before, DB::table('s_performance_reviews')->where('id', $review)->first(['due_date', 'manager_id']), $caller . ' changed nothing');
        }

        // a line manager never could
        $this->assertSame(200, $this->api($this->meera, 'PUT', '/performance/reviews/' . $review, ['due_date' => '2027-03-03', 'manager_id' => $this->meera, 'manager_comments' => 'kept'])->getStatusCode());
        $row = DB::table('s_performance_reviews')->where('id', $review)->first(['due_date', 'manager_id']);
        $this->assertEquals($before, $row, 'her comment was written, the two fields she sent beside it were dropped');

        foreach (['hema', 'adam'] as $caller) {
            $this->assertSame(200, $this->api($this->{$caller}, 'PUT', '/performance/reviews/' . $review, ['due_date' => '2027-04-04', 'manager_id' => $this->{$caller}])->getStatusCode());
            $this->assertSame($this->{$caller}, (int) DB::table('s_performance_reviews')->where('id', $review)->value('manager_id'), $caller . ' names the manager');
        }
    }

    public function test_an_auditor_and_an_executive_cannot_write_a_persons_self_review_and_the_people_who_keep_the_record_can(): void
    {
        $review = $this->reviewOf[$this->asha];

        foreach (['arun', 'xavier'] as $caller) {
            $response = $this->api($this->{$caller}, 'PUT', '/performance/reviews/' . $review, ['self_rating' => 1.5, 'self_comments' => 'typed by ' . $caller]);
            $this->assertSame(403, $response->getStatusCode(), $caller . ' reads the organisation and changes nothing');
            $this->assertNotSame('typed by ' . $caller, DB::table('s_performance_reviews')->where('id', $review)->value('self_comments'), $caller . ' wrote nothing');
            $this->assertSame(200, $this->api($this->{$caller}, 'GET', '/performance/reviews/' . $review)->getStatusCode(), $caller . ' still reads the review');
        }

        foreach (['hema', 'adam'] as $caller) {
            $this->assertSame(200, $this->api($this->{$caller}, 'PUT', '/performance/reviews/' . $review, ['self_comments' => 'keyed by ' . $caller])->getStatusCode(), $caller . ' keys the paper form');
            $this->assertSame('keyed by ' . $caller, DB::table('s_performance_reviews')->where('id', $review)->value('self_comments'));
        }
    }

    public function test_a_department_head_advances_the_reviews_of_their_team_and_no_others(): void
    {
        // Dhruv heads Development: Dev is in it; Asha is Meera's (the decision of 24 Dec 2026: `advance` is on the tier of the reminder, so a department head moves their team's reviews on)
        $this->assertSame(200, $this->api($this->dhruv, 'POST', '/performance/reviews/' . $this->reviewOf[$this->dev1] . '/advance')->getStatusCode());

        $outside = $this->api($this->dhruv, 'POST', '/performance/reviews/' . $this->reviewOf[$this->asha] . '/advance');
        $this->assertSame(403, $outside->getStatusCode());
        $this->assertSame(self::TEAM_SENTENCE, $outside->json('message'));

        // an executive and an auditor never move a review on: the gate refuses them before the controller
        foreach (['xavier', 'arun'] as $caller) {
            $this->assertSame(403, $this->api($this->{$caller}, 'POST', '/performance/reviews/' . $this->reviewOf[$this->asha] . '/advance')->getStatusCode(), $caller);
        }
    }

    /* ------------------------------------------------------------------ CR-9: a goal and a review of another organisation */

    public function test_a_goal_is_not_attached_to_a_review_of_another_organisation(): void
    {
        $before = DB::table('s_performance_goals')->count();

        foreach (['meera', 'hema'] as $caller) {
            $response = $this->api($this->{$caller}, 'POST', '/performance/goals', ['title' => 'Into a foreign review', 'user_id_target' => $this->asha, 'review_id' => $this->reviewOf[$this->olga]]);
            $this->assertSame(404, $response->getStatusCode(), $caller . ': another organisation\'s review is not found');
        }
        $this->assertSame($before, DB::table('s_performance_goals')->count(), 'nothing was stored');

        $own = $this->api($this->meera, 'POST', '/performance/goals', ['title' => 'Into her team\'s review', 'user_id_target' => $this->asha, 'review_id' => $this->reviewOf[$this->asha]]);
        $this->assertSame(201, $own->getStatusCode(), 'the review of a person of her team works as before');
    }

    /* ------------------------------------------------------------------ the cycle detail's completed count */

    public function test_one_cycle_counts_the_completed_reviews_of_the_callers_people_only(): void
    {
        $devsReview = $this->reviewOf[$this->dev1];
        DB::table('s_performance_reviews')->where('id', $devsReview)->update(['stage' => 'completed', 'status' => 'completed']);
        $cycle = (int) DB::table('s_performance_reviews')->where('id', $devsReview)->value('cycle_id');

        foreach (['hema' => [1, 1], 'adam' => [1, 1], 'dhruv' => [1, 1], 'meera' => [0, 0], 'maya' => [0, 0], 'nina' => [0, 0]] as $caller => [$total, $completed]) {
            $detail = $this->api($this->{$caller}, 'GET', '/performance/cycles/' . $cycle)->json('data');
            $this->assertSame([$total, $completed], [$detail['total_reviews'], $detail['completed_reviews']], $caller);
        }
    }

    /* ------------------------------------------------------------------ CR-7 and CR-8: what a request costs */

    /** @return array{0: int, 1: int} the HTTP status and how many statements read tbluser */
    private function userReads(int $caller, string $path): array
    {
        $this->api($caller, 'GET', $path);                 // the token and the role cache are warm
        DB::flushQueryLog();
        DB::enableQueryLog();
        $status = $this->api($caller, 'GET', $path)->getStatusCode();
        DB::disableQueryLog();

        return [$status, count(array_filter(DB::getQueryLog(), fn ($q) => str_contains(strtolower($q['query']), 'from "tbluser"')))];
    }

    private function jobs(int $count, string $tag): void
    {
        for ($i = 0; $i < $count; $i++) {
            DB::table('s_mobility_jobs')->insert([
                'sub_institute_id' => self::ORG, 'job_id' => 'INT-' . $tag . $i, 'title' => 'Job ' . $tag . $i, 'department' => 'Development', 'location' => 'Ahmedabad', 'grade' => 'G5', 'job_type' => 'Permanent',
                'posted_on' => '2026-12-18', 'vacancies' => 1, 'relocation_required' => 'No', 'status' => 'Open', 'current_incumbent' => 'Incumbent ' . $i, 'hiring_manager_id' => $this->hema,
                'created_at' => '2026-12-18 10:00:00', 'updated_at' => '2026-12-18 10:00:00',
            ]);
        }
    }

    public function test_the_job_list_does_not_ask_who_the_caller_is_once_per_job(): void
    {
        $this->jobs(5, 'a');
        $few = ['meera' => $this->userReads($this->meera, '/mobility/jobs?per_page=200'), 'hema' => $this->userReads($this->hema, '/mobility/jobs?per_page=200')];
        $this->jobs(35, 'b');
        $many = ['meera' => $this->userReads($this->meera, '/mobility/jobs?per_page=200'), 'hema' => $this->userReads($this->hema, '/mobility/jobs?per_page=200')];

        foreach (['meera', 'hema'] as $caller) {
            $this->assertSame(200, $many[$caller][0]);
            $this->assertSame($few[$caller][1], $many[$caller][1], $caller . ': the statements that read tbluser do not grow with the number of jobs');
        }
    }

    public function test_the_team_of_a_line_manager_is_walked_once_for_a_request(): void
    {
        $this->api($this->meera, 'GET', '/performance/reviews/board');   // the token and the role cache are warm
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame(200, $this->api($this->meera, 'GET', '/performance/reviews/board')->getStatusCode());
        DB::disableQueryLog();

        // the board asks for the totals and for each of its stages; Meera's line is three levels deep (Asha, Ravi, Nila): one walk is four statements, the fourth finds nobody
        $walks = count(array_filter(DB::getQueryLog(), fn ($q) => str_contains($q['query'], 'reporting_manager_id')));
        $this->assertSame(4, $walks, 'the reporting line is walked once for the whole request');
    }
}
