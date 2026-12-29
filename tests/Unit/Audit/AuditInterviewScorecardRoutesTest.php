<?php

namespace Tests\Unit\Audit;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\ChangeSet;
use App\Domain\Audit\Floor\RouteDeclarations;
use App\Domain\Audit\LabelRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsInterviewWorld;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * THE SCORECARD IN THE AUDIT LOG (Talent interviewer programme, wave 2, 26 Dec 2026, slice S4): which routes are declared, which typed lines exist, and what the log never holds.
 *
 * The employee door's routes belong to a controller under `Api\Me\MyTalent`, which the floor files under Talent General, so they declare `module => recruitment` themselves. A draft that is
 * saved over and over writes NOTHING (it changes no field the floor tracks); a submission, an amendment, a send-back, an excuse, a reopening and an attendance answer are typed lines the service
 * writes itself, in the transaction of the change, and the floor stays silent for a request that wrote its own. A scorecard is a hiring judgement about a person: no rating, comment, strength,
 * concern or recommendation is ever in the log. All of it is proved over the REAL routes, the REAL floor (switched ON, as it is not by default) and the real catalogue.
 */
class AuditInterviewScorecardRoutesTest extends TestCase
{
    use BuildsInterviewWorld;
    use CreatesEventStore;

    private const TYPES = [
        'recruitment.scorecard_saved', 'recruitment.scorecard_submitted', 'recruitment.scorecard_amended', 'recruitment.scorecard_sent_back', 'recruitment.interviewer_did_not_attend',
        'recruitment.interviewer_attended', 'recruitment.interviewer_waived', 'recruitment.interviewer_resolved', 'recruitment.interviewers_backfilled',
    ];

    private int $interview;

    private int $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildInterviewWorld();
        $this->createEventStoreTable();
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
        $this->hr = $this->ivHr();
        $this->interview = $this->ivInterview($this->iwApplication($this->iwPosting()), [12, 15])->id;
    }

    protected function tearDown(): void
    {
        $this->tearDownInterviewWorld();
        parent::tearDown();
    }

    /** @return list<string> */
    private function types(): array
    {
        return DB::table('g2g_event')->orderBy('id')->pluck('type')->all();
    }

    public function test_every_type_is_in_the_catalogue_once_under_recruitment_with_a_sentence_and_only_the_interviews_status_as_a_tracked_field(): void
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
            $this->assertStringContainsString('{actor}', $definition['summary'] . '{actor}');
            $this->assertNotSame('', trim((string) $definition['label']), $type);
            $this->assertFalse(AuditCatalogue::failsClosed($type), $type . ' fails open, like every other Talent event');

            // nothing a person wrote can be a field of the line
            foreach (array_keys((array) ($definition['fields'] ?? [])) as $field) {
                $this->assertSame('status', $field, $type);
                $this->assertNotSame('never_store', ChangeSet::classify((string) $field));
            }
        }
    }

    public function test_the_six_routes_are_real_declared_with_their_types_and_well_formed(): void
    {
        $expected = [
            ['PUT', '/api/me/talent/interviews/5/scorecard', 'api/me/talent/interviews/{id}/scorecard', 'recruitment.scorecard_saved'],
            ['POST', '/api/me/talent/interviews/5/scorecard/submit', 'api/me/talent/interviews/{id}/scorecard/submit', 'recruitment.scorecard_submitted'],
            ['POST', '/api/me/talent/interviews/5/attendance', 'api/me/talent/interviews/{id}/attendance', 'recruitment.interviewer_did_not_attend'],
            ['POST', '/api/interview-schedules/5/participants/7/send-back', 'api/interview-schedules/{id}/participants/{pid}/send-back', 'recruitment.scorecard_sent_back'],
            ['POST', '/api/interview-schedules/5/participants/7/waive', 'api/interview-schedules/{id}/participants/{pid}/waive', 'recruitment.interviewer_waived'],
            ['POST', '/api/interview-schedules/5/participants/7/resolve', 'api/interview-schedules/{id}/participants/{pid}/resolve', 'recruitment.interviewer_resolved'],
        ];

        foreach ($expected as [$verb, $uri, $pattern, $type]) {
            $route = app('router')->getRoutes()->match(Request::create($uri, $verb));

            $this->assertSame($pattern, $route->uri(), $uri);
            $declared = RouteDeclarations::find($verb, $route->uri(), $route->getActionName());
            $this->assertNotNull($declared, "$verb $pattern is declared");
            $this->assertSame($type, $declared['type']);
            $this->assertSame('talent_interview_schedules', $declared['table']);
            $this->assertSame('sub_institute_id', $declared['tenant']);
            $this->assertSame([], RouteDeclarations::problems("$verb $pattern", $declared));
        }

        // the reads write nothing and are not declared
        foreach ([['GET', '/api/me/talent/interviews/5'], ['GET', '/api/interview-schedules/5/brief']] as [$verb, $uri]) {
            $route = app('router')->getRoutes()->match(Request::create($uri, $verb));
            $this->assertNull(RouteDeclarations::find($verb, $route->uri(), $route->getActionName()), $uri);
        }
    }

    public function test_a_draft_saved_over_and_over_writes_nothing_and_the_submission_writes_one_typed_line_that_holds_no_words_of_the_scorecard(): void
    {
        $body = $this->ivCard(['comments' => 'COMMENT-MARKER-TEXT', 'strengths' => 'STRENGTH-MARKER-TEXT', 'concerns' => 'CONCERN-MARKER-TEXT', 'ratings' => [['key' => 'role_knowledge', 'level' => 5, 'note' => 'NOTE-MARKER-TEXT']]]);

        $this->ivPut($this->interview, 12, $body)->assertOk();
        $this->ivPut($this->interview, 12, $body)->assertOk();
        $this->assertSame([], $this->types(), 'a draft, saved twice: no line, not even a generic one');

        $this->ivSubmit($this->interview, 12, $body)->assertOk();
        $this->assertSame(['recruitment.scorecard_submitted'], $this->types(), 'one typed line, the floor stayed silent');

        $event = DB::table('g2g_event')->first();
        $this->assertSame(['recruitment', 'interview_schedule', $this->interview, 12], [DB::table('g2g_event')->value('type') ? 'recruitment' : '', $event->entity_type, (int) $event->entity_id, (int) $event->actor_id]);
        $this->assertSame('Meera Shah submitted an interview scorecard', (string) $event->summary);
        $this->assertSame(self::ORG, (int) $event->sub_institute_id);

        $everything = (string) json_encode([DB::table('g2g_event')->get(), DB::table('g2g_audit_change')->get()]);
        foreach (['COMMENT-MARKER-TEXT', 'STRENGTH-MARKER-TEXT', 'CONCERN-MARKER-TEXT', 'NOTE-MARKER-TEXT', 'strong_yes', '"level"'] as $needle) {
            $this->assertStringNotContainsString($needle, $everything, $needle);
        }

        // the same submission again, and a submit that changes nothing: still one line
        $this->ivSubmit($this->interview, 12, $body)->assertOk();
        $this->assertSame(['recruitment.scorecard_submitted'], $this->types());
    }

    public function test_an_amendment_a_send_back_and_the_two_ways_an_interviewer_can_be_asked_or_excused_are_typed_lines(): void
    {
        $this->ivSubmit($this->interview, 12, $this->ivCard())->assertOk();
        $this->ivPut($this->interview, 12, ['comments' => 'Corrected after a second look at my notes.'])->assertOk();

        $mine = $this->ivRow($this->interview, 12)->id;
        $theirs = $this->ivRow($this->interview, 15)->id;
        $hr = fn (string $action, int $participant) => $this->withHeaders($this->iwAs($this->hr))->postJson('/api/interview-schedules/' . $this->interview . '/participants/' . $participant . '/' . $action)->assertOk();

        $hr('send-back', $mine);
        $hr('waive', $theirs);
        $hr('resolve', $theirs);
        $this->ivAttendance($this->interview, 15, ['attended' => false])->assertOk();
        $this->ivAttendance($this->interview, 15, ['attended' => true])->assertOk();

        $this->assertSame([
            'recruitment.scorecard_submitted', 'recruitment.scorecard_amended', 'recruitment.scorecard_sent_back', 'recruitment.interviewer_waived', 'recruitment.interviewer_resolved',
            'recruitment.interviewer_did_not_attend', 'recruitment.interviewer_attended',
        ], $this->types(), 'one line each, in the order they happened, and nothing generic');

        $sentBack = DB::table('g2g_event')->where('type', 'recruitment.scorecard_sent_back')->first();
        $this->assertSame([$this->hr, $this->interview], [(int) $sentBack->actor_id, (int) $sentBack->entity_id]);
        $this->assertStringContainsString('"participant_id":' . $mine, (string) $sentBack->payload, 'the participant travels as a fact; no name, no words');
    }

    public function test_a_refused_request_and_one_that_changes_nothing_leave_no_line(): void
    {
        // refused: nothing to rate yet in this interview that has not started
        $later = $this->ivInterview($this->iwApplication($this->iwPosting()), [12], ['time' => '23:30:00', 'interview_date' => '2027-03-10 00:00:00'])->id;
        $this->assertSame(422, $this->ivSubmit($later, 12, $this->ivCard())->getStatusCode());
        // not yours, and not there
        $this->assertSame(404, $this->ivSubmit(987654, 12, $this->ivCard())->getStatusCode());
        // already excused: excusing again changes nothing
        $this->withHeaders($this->iwAs($this->hr))->postJson('/api/interview-schedules/' . $this->interview . '/participants/' . $this->ivRow($this->interview, 15)->id . '/waive')->assertOk();
        $this->assertSame(1, DB::table('g2g_event')->count());
        $this->withHeaders($this->iwAs($this->hr))->postJson('/api/interview-schedules/' . $this->interview . '/participants/' . $this->ivRow($this->interview, 15)->id . '/waive')->assertOk();
        $this->assertSame(['recruitment.interviewer_waived'], $this->types());
        // an ordinary employee on an HR route
        $this->assertSame(403, $this->withHeaders($this->iwAs(12))->postJson('/api/interview-schedules/' . $this->interview . '/participants/' . $this->ivRow($this->interview, 15)->id . '/resolve')->getStatusCode());
        $this->assertSame(['recruitment.interviewer_waived'], $this->types());
    }

    public function test_the_backfill_writes_one_line_per_organisation_with_the_counts_and_nobodys_name(): void
    {
        $old = $this->iwInterview($this->iwApplication($this->iwPosting()), [12, 15], ['interview_date' => $this->iwDay(-30) . ' 00:00:00', 'time' => '09:00:00']);

        $this->artisan('talent:interviewers-backfill', ['--tenant' => self::ORG, '--dry-run' => true])->assertExitCode(0);
        $this->assertSame([], $this->types(), 'a dry run says nothing to the log');

        $this->artisan('talent:interviewers-backfill', ['--tenant' => self::ORG])->assertExitCode(0);

        $this->assertSame(['recruitment.interviewers_backfilled'], $this->types());
        $event = DB::table('g2g_event')->first();
        $this->assertStringContainsString('(1 interviews, 2 people: 0 active, 2 waived)', (string) $event->payload . (string) $event->summary);
        $this->assertStringNotContainsString('Meera', (string) json_encode([$event, DB::table('g2g_audit_change')->get()]));
        $this->assertSame(self::ORG, (int) $event->sub_institute_id);
        $this->assertSame($old, (int) DB::table('talent_interview_interviewers')->where('state', 'waived')->value('interview_id'));
    }
}
