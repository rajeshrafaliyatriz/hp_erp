<?php

namespace Tests\Feature\Talent;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\LabelRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\BuildsCandidatePackWorld;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * THE TWO ROUTES OF THE CANDIDATE REPORT (Talent interviewer programme, wave 1, 26 Dec 2026), through the real router, the real gate and a real token:
 *
 *   GET  api/talent/applications/{id}/report      the whole picture of one candidate (the pack, HR audience)
 *   POST api/talent/applications/{id}/shortlist   decide, or clear with a null decision
 *
 * Who may call: the administrator, HR and a recruiter. An employee is refused (403), nobody with no token is let in (401), and an application of another organisation is the same 404 as one that
 * does not exist. The organisation is the token's: nothing in the request changes it.
 */
class CandidateReportRoutesTest extends TestCase
{
    use BuildsCandidatePackWorld;
    use CreatesEventStore;

    private int $admin;

    private int $hr;

    private int $recruiter;

    private int $employee;

    private int $otherOrgHr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPackWorld();

        $this->createEventStoreTable();
        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }
        AuditSchema::flush();
        AuditCatalogue::flush();
        LabelRegistry::flush();
        AuditFacts::clear();
        AuditContext::beginRequest();
        config(['audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);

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
    private function act(string $method, string $uri, ?int $as, array $body = []): array
    {
        // headers set with withHeaders() stay on the test client: each request starts from none, so "no token" is really none
        $this->flushHeaders();
        $headers = $as === null ? [] : ['Authorization' => 'Bearer ' . $this->hsToken($as)];
        $response = $this->withHeaders($headers)->json($method, $uri, $body);

        return [$response->getStatusCode(), (array) $response->json()];
    }

    // ── the routes and their gate ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_two_routes_are_registered_behind_the_recruiter_gate_and_not_in_the_shared_route_file(): void
    {
        foreach ([['GET', 'api/talent/applications/5/report'], ['POST', 'api/talent/applications/5/shortlist']] as [$method, $path]) {
            $route = Route::getRoutes()->match(\Illuminate\Http\Request::create('/' . $path, $method));

            $this->assertContains('profile:admin,hr,recruiter', $route->gatherMiddleware(), $method . ' ' . $path . ' names its own gate');
            $this->assertContains('api', $route->gatherMiddleware());
        }

        $shared = (string) file_get_contents(base_path('routes/api.php'));
        $this->assertStringNotContainsString('applications/{id}/report', $shared, 'nothing was added to routes/api.php');
        $this->assertStringNotContainsString('applications/{id}/shortlist', $shared);
        $this->assertStringContainsString('applications/{id}/report', (string) file_get_contents(base_path('routes/talent_assessment.php')));
    }

    public function test_nobody_without_a_token_and_no_employee_gets_in_and_an_administrator_hr_and_a_recruiter_do(): void
    {
        $application = $this->packApplication();

        foreach (['GET' => '/report', 'POST' => '/shortlist'] as $method => $tail) {
            $uri = '/api/talent/applications/' . $application . $tail;
            $body = $method === 'POST' ? ['decision' => 'hold'] : [];

            [$status] = $this->act($method, $uri, null, $body);
            $this->assertSame(401, $status, $method . ': no token');

            [$status, $answer] = $this->act($method, $uri, $this->employee, $body);
            $this->assertSame(403, $status, $method . ': an employee is refused');
            $this->assertSame(0, $answer['status']);

            foreach (['administrator' => $this->admin, 'HR' => $this->hr, 'recruiter' => $this->recruiter] as $who => $person) {
                [$status, $answer] = $this->act($method, $uri, $person, $body);
                $this->assertSame(200, $status, $method . ': ' . $who);
                $this->assertSame(1, $answer['status']);
            }
        }
    }

    public function test_an_employee_changed_nothing_by_asking(): void
    {
        $application = $this->packApplication();

        $this->act('POST', '/api/talent/applications/' . $application . '/shortlist', $this->employee, ['decision' => 'advance']);

        $row = DB::table('talent_job_applications')->where('id', $application)->first();
        $this->assertNull($row->shortlist_verdict);
        $this->assertSame('Assessment', $row->status);
        $this->assertSame(0, DB::table('g2g_event')->count());
    }

    // ── the report ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_report_is_the_hr_pack_with_the_whole_picture(): void
    {
        $s = $this->competencySitting([5, 4, 2, 5]);
        DB::table('talent_candidate_assessments')->where('id', $s['sitting'])->update(['blueprint_id' => $this->assessmentTemplate(self::R_ACCOUNTANT)]);
        $this->sittingService()->finaliseAndShortlist(DB::table('talent_candidate_assessments')->where('id', $s['sitting'])->first(), self::HS_T, null);
        DB::table('talent_job_applications')->where('id', $s['application'])->update(['email' => 'meera@candidates.invalid', 'expected_salary' => 450000]);

        [$status, $answer] = $this->act('GET', '/api/talent/applications/' . $s['application'] . '/report', $this->recruiter);

        $this->assertSame(200, $status);
        $report = $answer['data'];
        $this->assertSame('hr', $report['audience']);
        $this->assertSame($s['application'], $report['application']['id']);
        $this->assertSame('meera@candidates.invalid', $report['application']['email']);
        $this->assertSame(450000.0, (float) $report['application']['expected_salary']);
        $this->assertSame('graded', $report['assessment']['rounds'][0]['state']);
        $this->assertSame('strong', $report['assessment']['rounds'][0]['band']);
        $this->assertEquals(80.0, $report['assessment']['rounds'][0]['percent']);
        $this->assertSame(['value' => null, 'label' => 'No decision yet', 'reason' => null], array_intersect_key($report['verdict'], array_flip(['value', 'label', 'reason'])));
        $this->assertFalse($report['verdict']['needs_decision'], 'the rule moved the candidate on');
        $this->assertArrayNotHasKey('answers', $report['assessment']['rounds'][0], 'the answers stay on the screening tab\'s own read');
    }

    public function test_another_organisations_missing_and_deleted_applications_are_one_and_the_same_404(): void
    {
        $mine = $this->packApplication();
        $theirs = $this->packApplication([], 'Assessment', self::HS_T2);
        $gone = $this->packApplication();
        DB::table('talent_job_applications')->where('id', $gone)->update(['deleted_at' => self::HS_NOW]);

        $answers = [];
        foreach ([987654, $theirs, $gone] as $id) {
            $answers[] = $this->act('GET', '/api/talent/applications/' . $id . '/report', $this->hr);
            $answers[] = $this->act('POST', '/api/talent/applications/' . $id . '/shortlist', $this->hr, ['decision' => 'advance']);
        }

        foreach ($answers as [$status, $body]) {
            $this->assertSame(404, $status);
            $this->assertSame(['status' => 0, 'message' => 'Application not found.', 'data' => null], $body, 'the same body for missing, deleted and somebody else\'s');
        }

        // and the other organisation's own HR reads theirs, not mine
        [$status] = $this->act('GET', '/api/talent/applications/' . $theirs . '/report', $this->otherOrgHr);
        $this->assertSame(200, $status);
        [$status] = $this->act('GET', '/api/talent/applications/' . $mine . '/report', $this->otherOrgHr);
        $this->assertSame(404, $status);
        $this->assertNull(DB::table('talent_job_applications')->where('id', $theirs)->value('shortlist_verdict'), 'my HR changed nothing of theirs');
    }

    public function test_the_organisation_is_the_tokens_and_a_value_in_the_request_cannot_change_it(): void
    {
        $theirs = $this->packApplication([], 'Assessment', self::HS_T2);

        [$status] = $this->act('GET', '/api/talent/applications/' . $theirs . '/report?sub_institute_id=' . self::HS_T2, $this->hr, ['sub_institute_id' => self::HS_T2]);
        $this->assertSame(404, $status);

        [$status] = $this->act('POST', '/api/talent/applications/' . $theirs . '/shortlist', $this->hr, ['decision' => 'advance', 'sub_institute_id' => self::HS_T2, 'tenant' => self::HS_T2]);
        $this->assertSame(404, $status);
        $this->assertSame('Assessment', DB::table('talent_job_applications')->where('id', $theirs)->value('status'));
    }

    public function test_reading_the_report_writes_nothing(): void
    {
        $application = $this->packApplication();
        $before = DB::table('talent_job_applications')->where('id', $application)->first();

        $this->act('GET', '/api/talent/applications/' . $application . '/report', $this->hr);

        $this->assertEquals($before, DB::table('talent_job_applications')->where('id', $application)->first());
        $this->assertSame(0, DB::table('g2g_event')->count());
    }

    // ── the decision ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_decision_through_the_route_answers_with_the_decision_and_what_it_did(): void
    {
        $application = $this->packApplication();

        [$status, $answer] = $this->act('POST', '/api/talent/applications/' . $application . '/shortlist', $this->hr, ['decision' => 'advance', 'reason' => 'Passed well']);

        $this->assertSame(200, $status);
        $this->assertSame(1, $answer['status']);
        $this->assertSame('Move to interview was recorded and the candidate moved to Interview Scheduled.', $answer['message']);
        $this->assertTrue($answer['data']['changed']);
        $this->assertTrue($answer['data']['moved']);
        $this->assertSame('Interview Scheduled', $answer['data']['stage']);
        $this->assertSame('advance', $answer['data']['verdict']['value']);
        $this->assertSame('Move to interview', $answer['data']['verdict']['label']);
        $this->assertSame('Passed well', $answer['data']['verdict']['reason']);
        $this->assertSame('Hari Tester', $answer['data']['verdict']['by']);

        // the report reads the same decision back
        [, $report] = $this->act('GET', '/api/talent/applications/' . $application . '/report', $this->hr);
        $this->assertSame('advance', $report['data']['verdict']['value']);
        $this->assertSame('Interview', $report['data']['application']['stage']);
    }

    public function test_a_null_decision_clears_it(): void
    {
        $application = $this->packApplication();
        $this->act('POST', '/api/talent/applications/' . $application . '/shortlist', $this->hr, ['decision' => 'hold', 'reason' => 'Wait']);

        [$status, $answer] = $this->act('POST', '/api/talent/applications/' . $application . '/shortlist', $this->recruiter, ['decision' => null]);

        $this->assertSame(200, $status);
        $this->assertNull($answer['data']['verdict']['value']);
        $this->assertSame('No decision yet', $answer['data']['verdict']['label']);
        $this->assertNull(DB::table('talent_job_applications')->where('id', $application)->value('shortlist_reason'));
    }

    public function test_a_body_without_a_decision_a_strange_one_and_a_long_reason_are_refused_with_a_plain_sentence_and_nothing_is_written(): void
    {
        $application = $this->packApplication();
        $uri = '/api/talent/applications/' . $application . '/shortlist';

        [$status, $answer] = $this->act('POST', $uri, $this->hr, []);
        $this->assertSame(422, $status);
        $this->assertSame('Choose Move to interview, Hold or Do not move forward, or clear the decision.', $answer['message']);

        [$status, $answer] = $this->act('POST', $uri, $this->hr, ['decision' => 'maybe']);
        $this->assertSame(422, $status);
        $this->assertSame('The decision must be one of: Move to interview, Hold, Do not move forward.', $answer['message']);

        [$status, $answer] = $this->act('POST', $uri, $this->hr, ['decision' => 'hold', 'reason' => str_repeat('r', 501)]);
        $this->assertSame(422, $status);
        $this->assertSame('The reason can be at most 500 characters.', $answer['message']);

        [$status] = $this->act('POST', $uri, $this->hr, ['decision' => ['advance']]);
        $this->assertSame(422, $status);

        $this->assertNull(DB::table('talent_job_applications')->where('id', $application)->value('shortlist_verdict'));
        $this->assertSame(0, DB::table('g2g_event')->count());
    }

    public function test_a_decision_is_recorded_once_in_the_audit_ledger_with_the_person_who_pressed_the_button(): void
    {
        $application = $this->packApplication(['first_name' => 'Meera', 'last_name' => 'Shah']);

        $this->act('POST', '/api/talent/applications/' . $application . '/shortlist', $this->recruiter, ['decision' => 'hold', 'reason' => 'REASON-WORDS-MARKER']);

        $events = DB::table('g2g_event')->where('type', 'recruitment.shortlist_decided')->get();
        $this->assertCount(1, $events, 'one line, and the floor stays silent for a request that wrote its own');
        $this->assertSame($this->recruiter, (int) $events[0]->actor_id);
        $this->assertSame('Rita Tester recorded the shortlist decision for Meera Shah', $events[0]->summary);
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'http.change')->count());
        $this->assertStringNotContainsString('REASON-WORDS-MARKER', (string) json_encode([DB::table('g2g_event')->get(), DB::table('g2g_audit_change')->get()]));
    }

    // ── a host that has not run the migration ───────────────────────────────────────────────────────────────────────────────────

    public function test_a_host_without_the_columns_still_serves_the_report_and_refuses_a_decision_with_a_409(): void
    {
        $application = $this->packApplication();
        (require base_path('database/migrations/2027_02_04_090000_add_shortlist_verdict_to_talent_job_applications.php'))->down();

        [$status, $report] = $this->act('GET', '/api/talent/applications/' . $application . '/report', $this->hr);
        $this->assertSame(200, $status);
        $this->assertNull($report['data']['verdict'], 'no decision can exist: the report says null');
        $this->assertSame($application, $report['data']['application']['id']);

        [$status, $answer] = $this->act('POST', '/api/talent/applications/' . $application . '/shortlist', $this->hr, ['decision' => 'advance']);
        $this->assertSame(409, $status);
        $this->assertSame(['status' => 0, 'message' => 'This needs a database update that has not been applied yet.', 'data' => null], $answer);
        $this->assertSame('Assessment', DB::table('talent_job_applications')->where('id', $application)->value('status'), 'nothing moved');
    }
}
