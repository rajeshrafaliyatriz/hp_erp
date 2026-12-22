<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\CapabilityCourseRequestController;
use App\Http\Controllers\Api\Competency\CourseAssessmentAlertController;
use App\Services\Lms\CourseAssessmentGate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsCourseAlertWorld;
use Tests\TestCase;

/**
 * Track EV-B (7 Dec 2026): the Capability Gap Inbox's fourth tab, "Needs an assessment" - its read (the existing course-requests index with `kind=assessment`) and its three actions
 * (dismiss with a reason, reopen, link an existing assessment), through the REAL controllers with REAL Sanctum tokens. Every save is read back. Regression test 8 of the audit:
 * another organisation's ids answer 404, the wrong role answers 403.
 *
 * Which KIND of check this is: a feature test calling the controllers directly. The route middleware `profile:admin,hr` is the lead's to add and to test (REQUESTS in HANDOFF); the
 * role check here is the controller's own second lock.
 */
class CourseAlertEndpointsTest extends TestCase
{
    use BuildsCourseAlertWorld;

    /** @var array<int, string> */
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildAlertWorld();
        // the columns the link action writes
        Schema::table('question_paper', function ($t) {
            $t->unsignedBigInteger('standard_id')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
        });
        foreach ([28, 29, 30, 63, 901] as $id) {
            $this->tokens[$id] = $this->lmsToken($id);
        }
    }

    private function req(int $userId, string $method, string $uri, array $params = []): Request
    {
        $request = Request::create($uri, $method, $params);
        $request->headers->set('Authorization', 'Bearer ' . $this->tokens[$userId]);

        return $request;
    }

    private function alerts(): CourseAssessmentAlertController
    {
        return app(CourseAssessmentAlertController::class);
    }

    private function body($response): array
    {
        return json_decode((string) $response->getContent(), true);
    }

    /** A course with lessons, no assessment and a raised alert. Returns [course id, alert id]. */
    private function alertedCourse(int $id = 10, int $tenant = self::ET): array
    {
        $this->lmsCourse($id, $tenant, 2, ['passing_score' => 60]);
        app(CourseAssessmentGate::class)->sync($tenant, $id);

        return [$id, (int) $this->alertOf($id, $tenant)->id];
    }

    public function test_the_existing_course_requests_list_answers_kind_assessment_for_staff_of_the_callers_organisation_only(): void
    {
        [$course, $alertId] = $this->alertedCourse(10);
        $this->lmsLearner(63, $course);
        app(CourseAssessmentGate::class)->syncLearner(self::ET, 63, $course);
        $this->alertedCourse(11, self::EO);   // another organisation's alert

        $mine = $this->body(app(CapabilityCourseRequestController::class)->index($this->req(28, 'GET', '/competency/course-requests', ['kind' => 'assessment'])));

        $this->assertSame(1, $mine['status']);
        $this->assertSame('assessment', $mine['kind']);
        $this->assertCount(1, $mine['data'], 'only my organisation');
        $row = $mine['data'][0];
        $this->assertSame($alertId, $row['id']);
        $this->assertSame($course, $row['course_id']);
        $this->assertSame('Course 10', $row['course_name']);
        $this->assertSame('no_paper', $row['reason']);
        $this->assertSame('No assessment has been added', $row['reason_label']);
        $this->assertSame(1, $row['learners_waiting']);
        $this->assertSame('open', $row['status']);
        $this->assertSame(0, $row['days_open']);
        $this->assertSame(1, $mine['summary']['open']);
        $this->assertSame(1, $mine['summary']['learners_waiting']);
        $this->assertTrue($mine['ready']);

        $theirs = $this->body(app(CapabilityCourseRequestController::class)->index($this->req(901, 'GET', '/competency/course-requests', ['kind' => 'assessment'])));
        $this->assertCount(1, $theirs['data']);
        $this->assertSame('Course 11', $theirs['data'][0]['course_name']);
    }

    public function test_the_wrong_role_is_refused_and_a_person_with_no_token_is_asked_to_sign_in(): void
    {
        [, $alertId] = $this->alertedCourse(10);

        $this->assertSame(403, app(CapabilityCourseRequestController::class)->index($this->req(63, 'GET', '/competency/course-requests', ['kind' => 'assessment']))->getStatusCode());
        $this->assertSame(403, $this->alerts()->dismiss($this->req(63, 'POST', '/x', ['reason' => 'No']), $alertId)->getStatusCode());
        $this->assertSame(403, $this->alerts()->reopen($this->req(30, 'POST', '/x'), $alertId)->getStatusCode());
        $this->assertSame(403, $this->alerts()->papers($this->req(63, 'GET', '/x'), $alertId)->getStatusCode());
        $this->assertSame(403, $this->alerts()->link($this->req(63, 'POST', '/x', ['paper_id' => 1]), $alertId)->getStatusCode());
        $this->assertSame('open', $this->alertOf(10)->status, 'nothing changed');

        $this->assertSame(401, $this->alerts()->dismiss(Request::create('/x', 'POST', ['reason' => 'No']), $alertId)->getStatusCode());
    }

    public function test_dismissing_needs_a_reason_and_is_read_back_and_another_organisation_cannot_touch_it(): void
    {
        [, $alertId] = $this->alertedCourse(10);

        $this->assertSame(422, $this->alerts()->dismiss($this->req(28, 'POST', '/x', ['reason' => '   ']), $alertId)->getStatusCode());
        $this->assertSame('open', $this->alertOf(10)->status);

        // the other organisation's administrator: 404, and the row is as it was
        $this->assertSame(404, $this->alerts()->dismiss($this->req(901, 'POST', '/x', ['reason' => 'Not theirs']), $alertId)->getStatusCode());
        $this->assertSame('open', $this->alertOf(10)->status);

        $this->assertSame(200, $this->alerts()->dismiss($this->req(28, 'POST', '/x', ['reason' => 'A reading list needs no assessment.']), $alertId)->getStatusCode());

        $read = $this->body(app(CapabilityCourseRequestController::class)->index($this->req(29, 'GET', '/competency/course-requests', ['kind' => 'assessment', 'status' => 'dismissed'])));
        $this->assertCount(1, $read['data']);
        $this->assertSame('dismissed', $read['data'][0]['status']);
        $this->assertSame('A reading list needs no assessment.', $read['data'][0]['dismissed_reason']);
        $this->assertSame(28, (int) $this->alertOf(10)->reviewer_id, 'the reviewer is the caller, never a body field');
        $open = $this->body(app(CapabilityCourseRequestController::class)->index($this->req(29, 'GET', '/competency/course-requests', ['kind' => 'assessment'])));
        $this->assertCount(0, $open['data'], 'it left the open tab');
        $this->assertSame(1, $open['summary']['dismissed']);

        // reopen it, and read that back too; a second reopen finds nothing to do
        $this->assertSame(200, $this->alerts()->reopen($this->req(29, 'POST', '/x'), $alertId)->getStatusCode());
        $this->assertSame('open', $this->alertOf(10)->status);
        $this->assertNull($this->alertOf(10)->dismissed_reason);
        $this->assertSame(404, $this->alerts()->reopen($this->req(29, 'POST', '/x'), $alertId)->getStatusCode());
        $this->assertSame(404, $this->alerts()->reopen($this->req(901, 'POST', '/x'), $alertId)->getStatusCode());
    }

    public function test_the_papers_offered_for_linking_are_the_organisations_own_that_do_no_job_today(): void
    {
        [$course, $alertId] = $this->alertedCourse(10);

        // an orphan of this organisation (its course is gone), one pointing at another organisation's course, one doing a job, another organisation's, and one with no questions
        $orphan = $this->lmsPaper(900, self::ET, 2, ['paper_name' => 'Orphan quiz'])[0];
        $elsewhere = $this->lmsPaper(901, self::ET, 3, ['paper_name' => 'Pointing at their course'])[0];
        $this->lmsCourse(901, self::EO);
        $busy = $this->lmsCourse(50, self::ET, 2, ['passing_score' => 60]);
        $doing = $this->lmsPaper($busy, self::ET, 3, ['paper_name' => 'Busy quiz'])[0];
        $theirs = $this->lmsPaper(902, self::EO, 2, ['paper_name' => 'Their quiz'])[0];
        $empty = $this->lmsPaper(903, self::ET, 0, ['paper_name' => 'Empty quiz'])[0];

        $list = $this->body($this->alerts()->papers($this->req(28, 'GET', '/x'), $alertId));
        $ids = array_column($list['data'], 'id');

        $this->assertContains($orphan, $ids);
        $this->assertContains($elsewhere, $ids, 'a paper on another organisation\'s course does no job here');
        $this->assertNotContains($doing, $ids, 'a paper that is another course\'s assessment is never taken away');
        $this->assertNotContains($theirs, $ids, 'another organisation\'s paper');
        $this->assertNotContains($empty, $ids, 'no questions');
        $named = $this->body($this->alerts()->papers($this->req(28, 'GET', '/x', ['search' => 'orphan']), $alertId));
        $this->assertSame([$orphan], array_column($named['data'], 'id'));
        $this->assertSame(404, $this->alerts()->papers($this->req(901, 'GET', '/x'), $alertId)->getStatusCode());
    }

    public function test_linking_an_assessment_repoints_it_resolves_the_alert_and_tells_the_waiting_learner_and_it_is_read_back(): void
    {
        [$course, $alertId] = $this->alertedCourse(10);
        $this->lmsLearner(63, $course);
        app(CourseAssessmentGate::class)->syncLearner(self::ET, 63, $course);
        $orphan = $this->lmsPaper(900, self::ET, 2, ['paper_name' => 'Orphan quiz'])[0];

        $response = $this->alerts()->link($this->req(28, 'POST', '/x', ['paper_id' => $orphan]), $alertId);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($this->body($response)['data']['valid']);
        $this->assertSame($course, (int) DB::table('question_paper')->where('id', $orphan)->value('subject_id'), 'read back: the paper now belongs to the course');
        $this->assertSame(28, (int) DB::table('question_paper')->where('id', $orphan)->value('updated_by'));
        $alert = $this->alertOf($course);
        $this->assertSame('resolved', $alert->status);
        $this->assertSame($orphan, (int) $alert->paper_id);
        $this->assertCount(1, $this->keysOf('lms.assessment_ready'), 'the learner who was waiting is told once');
        $this->assertSame(1, (int) DB::table('lms_course_enroll')->whereNotNull('assessment_ready_notified_at')->count());

        // nothing is open any more, and a second link finds no open alert
        $this->assertSame(404, $this->alerts()->link($this->req(28, 'POST', '/x', ['paper_id' => $orphan]), $alertId)->getStatusCode());
    }

    public function test_linking_refuses_what_is_not_the_organisations_or_is_already_working_or_would_not_be_served(): void
    {
        [$course, $alertId] = $this->alertedCourse(10);
        $busy = $this->lmsCourse(50, self::ET, 2, ['passing_score' => 60]);
        $doing = $this->lmsPaper($busy)[0];
        $theirs = $this->lmsPaper(902, self::EO, 2)[0];

        $this->assertSame(404, $this->alerts()->link($this->req(28, 'POST', '/x', ['paper_id' => $theirs]), $alertId)->getStatusCode(), 'another organisation\'s paper');
        $this->assertSame(404, $this->alerts()->link($this->req(901, 'POST', '/x', ['paper_id' => $doing]), $alertId)->getStatusCode(), 'another organisation\'s administrator');
        $refused = $this->alerts()->link($this->req(28, 'POST', '/x', ['paper_id' => $doing]), $alertId);
        $this->assertSame(422, $refused->getStatusCode(), 'a paper that is another course\'s assessment');
        $this->assertStringContainsString('Course 50', $this->body($refused)['message']);
        $this->assertSame($busy, (int) DB::table('question_paper')->where('id', $doing)->value('subject_id'), 'untouched');
        $this->assertSame(422, $this->alerts()->link($this->req(28, 'POST', '/x', []), $alertId)->getStatusCode(), 'paper_id is required');

        // a course that already has a NEWER paper serves that one: linking an older orphan would change nothing, so nothing is changed
        $older = $this->lmsPaper(900, self::ET, 2)[0];
        $this->lmsPaper($course, self::ET, 0);   // newer, no questions
        $refused = $this->alerts()->link($this->req(28, 'POST', '/x', ['paper_id' => $older]), $alertId);
        $this->assertSame(422, $refused->getStatusCode());
        $this->assertSame(900, (int) DB::table('question_paper')->where('id', $older)->value('subject_id'), 'rolled back: read back as it was');
        $this->assertSame('open', $this->alertOf($course)->status);
    }

    public function test_linking_a_paper_to_a_course_with_no_pass_mark_links_but_says_what_is_still_missing(): void
    {
        $this->lmsCourse(12, self::ET, 2);   // no settings row: no pass mark
        app(CourseAssessmentGate::class)->sync(self::ET, 12);
        $alertId = (int) $this->alertOf(12)->id;
        $orphan = $this->lmsPaper(900, self::ET, 2)[0];

        $response = $this->alerts()->link($this->req(28, 'POST', '/x', ['paper_id' => $orphan]), $alertId);

        $this->assertSame(200, $response->getStatusCode());
        $body = $this->body($response);
        $this->assertFalse($body['data']['valid']);
        $this->assertSame('no_pass_mark', $body['data']['reason']);
        $this->assertStringContainsString('60 percent', $body['message'], 'the suggested pass mark is in the wording');
        $this->assertSame('no_pass_mark', $this->alertOf(12)->reason, 'the alert now says what is left');
        $this->assertSame('open', $this->alertOf(12)->status);
    }
}
