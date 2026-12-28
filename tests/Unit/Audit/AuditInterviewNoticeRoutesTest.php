<?php

namespace Tests\Unit\Audit;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\ChangeSet;
use App\Domain\Audit\Floor\RouteDeclarations;
use App\Domain\Audit\LabelRegistry;
use App\Services\Talent\InterviewNotices;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsInterviewNoticeWorld;
use Tests\TestCase;

/**
 * THE NOTICES AND THE REMINDERS IN THE AUDIT LOG (Talent interviewer programme, wave 3, 26 Dec 2026, slice S6).
 *
 *   - `POST api/interview-schedules/{id}/participants/{pid}/remind` is a real, declared, well-formed route; its typed line `recruitment.interviewer_reminded` is written by the code ONLY when a reminder
 *     really went, says who asked and which participant (never a name or an address), and the floor stays silent for that request (no generic `http.change` beside it);
 *   - the two events the dispatcher reads (`talent.interview_panel_notice`, `talent.interview_feedback_due`) are typed lines too, filed under Recruitment > Interviews, with plain sentences;
 *   - THE ORDER: a notice is written AFTER the response and after the floor. An event recorded inside the request would mark it "already audited" and the floor would stay silent, so the typed line of
 *     a cancelled or edited interview would be lost: here the REAL floor (switched on) writes its line for the cancel and for the edit first, and the notices come after it.
 *
 * All of it over the real routes, the real floor and the real catalogue, on in-memory sqlite.
 */
class AuditInterviewNoticeRoutesTest extends TestCase
{
    use BuildsInterviewNoticeWorld;

    private const TYPES = ['recruitment.interviewer_reminded', 'talent.interview_panel_notice', 'talent.interview_feedback_due'];

    private int $application;

    private int $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildInterviewNoticeWorld();
        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }

        AuditSchema::flush();
        AuditCatalogue::flush();
        RouteDeclarations::flush();
        LabelRegistry::flush();
        AuditFacts::clear();
        AuditContext::beginRequest();
        config(['audit.floor.mode' => 'on', 'audit.floor.declarations' => 'on', 'audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);

        $this->iwUser(['id' => 12, 'first_name' => 'Meera', 'last_name' => 'Shah']);
        $this->iwUser(['id' => 15, 'first_name' => 'Dev', 'last_name' => 'Patel']);
        $this->hr = $this->ivHr(self::ORG, ['first_name' => 'Hira', 'last_name' => 'Mehta']);
        $this->application = $this->iwApplication($this->iwPosting(['title' => 'Mathematics Teacher']), ['first_name' => 'SENTINEL-CANDIDATE', 'email' => 'sentinel.candidate@example.test']);
    }

    protected function tearDown(): void
    {
        $this->tearDownInterviewNoticeWorld();
        parent::tearDown();
    }

    /** @return list<string> */
    private function types(): array
    {
        return DB::table('g2g_event')->orderBy('id')->pluck('type')->all();
    }

    public function test_the_three_types_are_in_the_catalogue_once_under_recruitment_interviews_with_a_sentence_and_nothing_a_person_wrote(): void
    {
        $everywhere = '';
        foreach (glob(base_path('app/Domain/Audit/Catalogue/*.php')) as $file) {
            $everywhere .= (string) file_get_contents($file);
        }

        foreach (self::TYPES as $type) {
            $this->assertSame(1, substr_count($everywhere, "'" . $type . "' =>"), $type . ' is defined exactly once');
            $definition = AuditCatalogue::definition($type);
            $this->assertNotNull($definition, $type);
            $this->assertSame('recruitment', $definition['module'], $type);
            $this->assertSame('Interviews', $definition['sub_module'], $type);
            $this->assertSame('interview_schedule', $definition['subject'], $type);
            $this->assertNotSame('', trim((string) $definition['label']), $type);
            $this->assertNotSame('', trim((string) $definition['summary']), $type);
            $this->assertFalse(AuditCatalogue::failsClosed($type), $type . ' fails open, like every other Talent event');

            foreach (array_keys((array) ($definition['fields'] ?? [])) as $field) {
                $this->assertSame('status', $field, $type);
                $this->assertNotSame('never_store', ChangeSet::classify((string) $field));
            }
        }

        $this->assertSame('activity', AuditCatalogue::definition('talent.interview_panel_notice')['tier'], 'a notice the system sent is an activity, not a business decision');
        $this->assertSame('activity', AuditCatalogue::definition('talent.interview_feedback_due')['tier']);
        $this->assertSame('business', AuditCatalogue::definition('recruitment.interviewer_reminded')['tier'], 'HR pressing a button is');
    }

    public function test_the_remind_route_is_real_declared_against_the_interview_and_well_formed(): void
    {
        $route = app('router')->getRoutes()->match(Request::create('/api/interview-schedules/5/participants/7/remind', 'POST'));

        $this->assertSame('api/interview-schedules/{id}/participants/{pid}/remind', $route->uri());
        $declared = RouteDeclarations::find('POST', $route->uri(), $route->getActionName());
        $this->assertNotNull($declared, 'POST remind is declared');
        $this->assertSame('recruitment.interviewer_reminded', $declared['type']);
        $this->assertSame('talent_interview_schedules', $declared['table']);
        $this->assertSame('sub_institute_id', $declared['tenant']);
        $this->assertSame([], RouteDeclarations::problems('POST api/interview-schedules/{id}/participants/{pid}/remind', $declared));
    }

    public function test_a_reminder_writes_one_typed_line_that_says_who_and_which_participant_and_the_floor_stays_silent(): void
    {
        $interview = $this->ivInterview($this->application, [12])->id;
        InterviewNotices::flush();
        DB::table('g2g_event')->delete();
        $participant = $this->ivRow($interview, 12)->id;

        $this->withHeaders($this->iwAs($this->hr))->postJson('/api/interview-schedules/' . $interview . '/participants/' . $participant . '/remind')->assertOk()->assertJsonPath('data.sent', true);

        $this->assertSame(['talent.interview_feedback_due', 'recruitment.interviewer_reminded'], $this->types(), 'the notice, then the typed line of the click; no generic line from the floor');

        $line = DB::table('g2g_event')->where('type', 'recruitment.interviewer_reminded')->first();
        $this->assertSame('Hira Mehta reminded an interviewer to give their scorecard', (string) $line->summary);
        $this->assertSame([self::ORG, $this->hr, $interview], [(int) $line->sub_institute_id, (int) $line->actor_id, (int) $line->entity_id]);
        $this->assertSame('recruitment', (string) $line->module);
        $this->assertStringContainsString('"participant_id":' . $participant, (string) $line->payload);

        $everything = (string) json_encode([DB::table('g2g_event')->get(), DB::table('g2g_audit_change')->get()]);
        foreach (['SENTINEL', 'sentinel.candidate', 'Meera', 'Shah'] as $never) {
            $this->assertStringNotContainsString($never, $everything, $never);
        }
    }

    public function test_a_refused_reminder_and_one_that_could_not_go_leave_no_line_at_all(): void
    {
        $interview = $this->ivInterview($this->application, [12])->id;
        $participant = $this->ivRow($interview, 12)->id;
        $guest = $this->nwGuest($interview);
        InterviewNotices::flush();
        DB::table('g2g_event')->delete();

        $post = fn (int $id) => $this->withHeaders($this->iwAs($this->hr))->postJson('/api/interview-schedules/' . $interview . '/participants/' . $id . '/remind');

        $post($guest)->assertOk()->assertJsonPath('data.sent', false);   // e-mail is off
        $this->assertSame([], $this->types(), 'nothing happened, so nothing is written, and the floor wrote no generic line either');

        $this->nwSubmit($participant, $interview, $this->application);
        $post($participant)->assertStatus(422);
        $this->assertSame([], $this->types());
    }

    public function test_the_two_events_read_as_plain_sentences_in_the_log(): void
    {
        $interview = $this->ivInterview($this->application, [12], ['job_id' => null])->id;
        InterviewNotices::flush();
        $this->artisan('talent:interview-sweep', ['--tenant' => (string) self::ORG])->assertExitCode(0);

        $notice = DB::table('g2g_event')->where('type', 'talent.interview_panel_notice')->first();
        $due = DB::table('g2g_event')->where('type', 'talent.interview_feedback_due')->first();

        $this->assertSame('An interviewer was told: You have been added to an interview', (string) $notice->summary);
        $this->assertSame('An interviewer was reminded that their scorecard is waiting (3 hours ago)', (string) $due->summary);
        $this->assertSame(['recruitment', 'activity'], [(string) $notice->module, (string) $notice->tier]);
        $this->assertSame(['recruitment', 'activity'], [(string) $due->module, (string) $due->tier]);
        $this->assertSame($interview, (int) $notice->entity_id);
    }

    // ── the order: after the response, after the floor ─────────────────────────────────────────────────────────────────────────────

    public function test_scheduling_an_interview_still_leaves_the_floors_typed_line_and_each_person_but_the_one_who_scheduled_it_is_told_after_it(): void
    {
        // the create route asks whether the candidate already has an offer
        Schema::create('talent_offers', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('application_id')->nullable();
            $t->string('status')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });
        $job = (int) DB::table('talent_job_applications')->where('id', $this->application)->value('job_id');
        $bearer = $this->iwAs($this->hr);

        $response = $this->withHeaders($bearer)->postJson('/api/interview-schedules', [
            'type' => 'API', 'token' => substr($bearer['Authorization'], 7), 'sub_institute_id' => self::ORG, 'user_id' => $this->hr, 'job_id' => $job, 'applicant_id' => (string) $this->application,
            'interview_date' => '2027-03-12', 'time' => '10:30', 'duration' => 45, 'location' => 'Room 2', 'interviewer_id' => [12, 15, $this->hr], 'status' => 'Scheduled',
        ]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $types = $this->types();
        $this->assertContains('recruitment.interview_scheduled', $types, 'the floor wrote its typed line for the create');
        $this->assertNotContains('http.change', $types);

        $notices = $this->nwEvents('talent.interview_panel_notice');
        $this->assertSame(2, $notices->count(), 'the two colleagues are told; the person who scheduled it and put themselves on the panel is not told about their own click');
        $this->assertSame(['assigned', 'assigned'], $notices->map(fn ($e) => $this->nwPayload($e)['change'])->all());
        $this->assertSame([$this->hr, $this->hr], $notices->map(fn ($e) => (int) $e->actor_id)->all());

        $floor = DB::table('g2g_event')->where('type', 'recruitment.interview_scheduled')->orderBy('id')->first();
        $this->assertLessThan((int) $notices->first()->id, (int) $floor->id, 'the line of the click first, then the notices that follow from it');
        $this->assertSame(3, DB::table('talent_interview_interviewers')->count(), 'all three are on the panel; only two were told');
    }

    public function test_cancelling_still_leaves_the_floors_typed_line_and_the_notices_come_after_it(): void
    {
        $interview = $this->ivInterview($this->application, [12, 15], ['job_id' => null], -50.0)->id;
        InterviewNotices::flush();
        DB::table('g2g_event')->delete();

        $this->ivFreezeClock('2027-03-10 12:05:00');
        $this->withHeaders($this->iwAs($this->hr))->postJson('/api/interview-schedules/' . $interview . '/cancel', ['reason' => 'The candidate withdrew'])->assertOk();

        $types = $this->types();
        $this->assertContains('recruitment.interview_cancelled', $types, 'the floor wrote its line for the cancel: the notices did not mark the request as already audited');
        $this->assertSame(2, count(array_keys($types, 'talent.interview_panel_notice', true)));

        $floor = DB::table('g2g_event')->where('type', 'recruitment.interview_cancelled')->orderBy('id')->first();
        $firstNotice = DB::table('g2g_event')->where('type', 'talent.interview_panel_notice')->orderBy('id')->first();
        $this->assertLessThan((int) $firstNotice->id, (int) $floor->id, 'the line of the click first, then the notices that follow from it');
        $this->assertStringContainsString('Hira Mehta', (string) $floor->summary, 'the line names who cancelled it');
        $this->assertNotContains('http.change', $types, 'no generic line: the declared route is typed');
    }

    public function test_editing_an_interview_still_leaves_the_floors_typed_line_and_the_notices_come_after_it(): void
    {
        $job = (int) DB::table('talent_job_applications')->where('id', $this->application)->value('job_id');
        $interview = $this->ivInterview($this->application, [12, 15], ['job_id' => $job, 'interview_date' => '2027-03-12 00:00:00', 'time' => '10:30:00', 'duration' => 45], -50.0)->id;
        InterviewNotices::flush();
        DB::table('g2g_event')->delete();

        $this->ivFreezeClock('2027-03-10 12:05:00');
        $bearer = $this->iwAs($this->hr);
        $response = $this->withHeaders($bearer)->putJson('/api/interview-schedules/' . $interview, [
            'type' => 'API', 'token' => substr($bearer['Authorization'], 7), 'sub_institute_id' => self::ORG, 'user_id' => $this->hr, 'job_id' => $job, 'applicant_id' => (string) $this->application,
            'status' => 'Scheduled', 'interviewer_id' => [12, 15], 'interview_date' => '2027-03-13', 'time' => '16:00', 'location' => 'Room 2',
        ]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $types = $this->types();
        $this->assertContains('recruitment.interview_updated', $types, 'the floor wrote its typed line for the edit');
        $this->assertSame(2, count(array_keys($types, 'talent.interview_panel_notice', true)), 'both people are told the interview moved');
        $this->assertSame(['rescheduled', 'rescheduled'], array_map(fn ($e) => $this->nwPayload($e)['change'], $this->nwEvents('talent.interview_panel_notice')->all()));

        $floor = DB::table('g2g_event')->where('type', 'recruitment.interview_updated')->first();
        $notice = DB::table('g2g_event')->where('type', 'talent.interview_panel_notice')->orderBy('id')->first();
        $this->assertLessThan((int) $notice->id, (int) $floor->id);
        $this->assertNotContains('http.change', $types);
        $this->assertSame($this->hr, (int) $notice->actor_id, 'the edit was made by the owner of the token (updated_by), and the notice says so');
    }
}
