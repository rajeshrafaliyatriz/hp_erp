<?php

namespace Tests\Unit\Audit;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\ChangeSet;
use App\Domain\Audit\Floor\ChangeFloor;
use App\Domain\Audit\Floor\RouteDeclarations;
use App\Domain\Audit\LabelRegistry;
use App\Models\auth\tbluserModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\BuildsCandidatePackWorld;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * THE SHORTLIST DECISION IN THE AUDIT LOG (Talent interviewer programme, wave 1, 26 Dec 2026): the type, the route that is declared for it, and what the floor does with it.
 *
 * One type, `recruitment.shortlist_decided` ("Shortlist decision recorded"), written by App\Services\Talent\ShortlistVerdict inside the transaction of the change. The route
 * `POST api/talent/applications/{id}/shortlist` is declared as well, so the coverage floor knows the route and reads the same record: it stays silent for a request that wrote its own line, and
 * it WOULD write the same typed line, with the record's before and after, for a request that did not. Both halves are proved against the REAL route table, the REAL floor and the real catalogue.
 *
 * What the log must never hold: the reason, a hiring judgement about a person. It says THAT it changed.
 */
class AuditTalentRoundsRoutesTest extends TestCase
{
    use BuildsCandidatePackWorld;
    use CreatesEventStore;

    private const TYPE = 'recruitment.shortlist_decided';

    private const PATH = 'api/talent/applications/{id}/shortlist';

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
        RouteDeclarations::flush();
        LabelRegistry::flush();
        AuditFacts::clear();
        AuditContext::beginRequest();
        config(['audit.floor.mode' => 'on', 'audit.floor.declarations' => 'on', 'audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);
    }

    protected function tearDown(): void
    {
        $this->tearDownHiringStagesWorld();
        parent::tearDown();
    }

    // ── the catalogue and the declaration ────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_type_is_in_the_catalogue_once_with_its_words(): void
    {
        $everywhere = '';
        foreach (glob(base_path('app/Domain/Audit/Catalogue/*.php')) as $file) {
            $everywhere .= (string) file_get_contents($file);
        }
        $this->assertSame(1, substr_count($everywhere, "'" . self::TYPE . "' =>"), 'defined exactly once');

        $definition = AuditCatalogue::definition(self::TYPE);
        $this->assertNotNull($definition);
        $this->assertSame('recruitment', $definition['module']);
        $this->assertArrayHasKey('recruitment', (array) config('audit.modules'));
        $this->assertSame('Applications', $definition['sub_module']);
        $this->assertSame('job_application', $definition['subject']);
        $this->assertSame('business', $definition['tier']);
        $this->assertSame('Shortlist decision recorded', $definition['label']);
        $this->assertStringContainsString('{actor}', $definition['summary']);
        $this->assertStringContainsString('{subject}', $definition['summary']);
        $this->assertFalse(AuditCatalogue::failsClosed(self::TYPE), 'fails open, like every other Talent event');
        $this->assertSame('recruitment', AuditCatalogue::moduleFor(self::TYPE));
    }

    public function test_only_the_reason_is_hidden_and_the_decision_is_said_in_the_screens_own_words(): void
    {
        $fields = (array) AuditCatalogue::definition(self::TYPE)['fields'];

        $this->assertSame(['shortlist_verdict', 'shortlist_reason'], array_keys($fields));

        foreach ($fields as $key => $meta) {
            $this->assertNotSame('never_store', $meta['class'] ?? ChangeSet::classify((string) $key), $key);
            $this->assertNotSame('', trim((string) ($meta['label'] ?? '')), $key);
        }

        $this->assertSame('changed_only', $fields['shortlist_reason']['class'], 'a reason about a person: THAT it changed, never the words');
        $this->assertSame('status', $fields['shortlist_verdict']['type']);
        $this->assertSame(['advance' => 'Move to interview', 'hold' => 'Hold', 'decline' => 'Do not move forward'], $fields['shortlist_verdict']['map']);
    }

    public function test_the_route_exists_in_the_real_route_table_and_is_declared_with_its_type_and_its_read_is_not(): void
    {
        $route = app('router')->getRoutes()->match(Request::create('/api/talent/applications/5/shortlist', 'POST'));

        $this->assertSame(self::PATH, $route->uri());
        $this->assertContains('POST', $route->methods());

        $declared = RouteDeclarations::find('POST', $route->uri(), $route->getActionName());
        $this->assertNotNull($declared, 'POST ' . self::PATH . ' is declared');
        $this->assertSame(self::TYPE, $declared['type']);
        $this->assertSame('talent_job_applications', $declared['table']);
        $this->assertSame('sub_institute_id', $declared['tenant'], 'the record is read inside the caller\'s organisation');
        $this->assertSame([], RouteDeclarations::problems('POST ' . self::PATH, $declared), 'a well-formed declaration');
        $this->assertArrayHasKey('POST ' . self::PATH, RouteDeclarations::all());

        $read = app('router')->getRoutes()->match(Request::create('/api/talent/applications/5/report', 'GET'));
        $this->assertNull(RouteDeclarations::find('GET', $read->uri(), $read->getActionName()), 'the report only reads: no line');
    }

    // ── the floor and the typed line ─────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * One request through the real floor: it reads the record, the controller runs, the floor writes (or stays silent).
     *
     * @param  callable(Request): Response  $controller
     * @return array{0: Response, 1: ?int} the answer and the id of the event the FLOOR wrote
     */
    private function through(int $application, int $userId, callable $controller, array $body = ['decision' => 'hold', 'reason' => 'REASON-WORDS-MARKER']): array
    {
        AuditContext::beginRequest();

        $request = Request::create('/api/talent/applications/' . $application . '/shortlist', 'POST', $body);
        $request->headers->set('Accept', 'application/json');
        $request->headers->set('Authorization', 'Bearer ' . tbluserModel::findOrFail($userId)->createToken('test')->plainTextToken);

        $route = app('router')->getRoutes()->match($request);
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);
        $this->app->instance('request', $request);

        ChangeFloor::beforeRequest($request);
        $response = $controller($request);

        return [$response, ChangeFloor::afterResponse($request, $response)];
    }

    public function test_a_request_that_wrote_its_own_line_gets_that_one_line_and_the_floor_stays_silent(): void
    {
        $hr = $this->hsPerson('Hari', 19);
        $application = $this->packApplication(['first_name' => 'Meera', 'last_name' => 'Shah'], 'Shortlisted');

        [$response, $floorEvent] = $this->through($application, $hr, function (Request $request) use ($application, $hr): Response {
            app(\App\Services\Talent\ShortlistVerdict::class)->decide($application, self::HS_T, (string) $request->input('decision'), (string) $request->input('reason'), $hr);

            return new JsonResponse(['status' => 1]);
        });

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull($floorEvent, 'the floor wrote nothing: the service had already written the line');
        $this->assertSame([self::TYPE], DB::table('g2g_event')->pluck('type')->all(), 'exactly one line, of the typed kind');
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'http.change')->count(), 'and no generic line beside it');
    }

    public function test_the_floor_would_write_the_same_typed_line_from_the_record_for_a_request_that_wrote_none(): void
    {
        $hr = $this->hsPerson('Hari', 19);
        $application = $this->packApplication(['first_name' => 'Meera', 'last_name' => 'Shah'], 'Shortlisted');

        // a controller that changes the record and says nothing to the audit log
        [, $floorEvent] = $this->through($application, $hr, function (Request $request) use ($application): Response {
            DB::table('talent_job_applications')->where('id', $application)->update(['shortlist_verdict' => 'hold', 'shortlist_source' => 'person', 'shortlist_reason' => (string) $request->input('reason')]);

            return new JsonResponse(['status' => 1]);
        });

        $this->assertNotNull($floorEvent, 'the declared route is read by the floor');
        $this->assertSame([self::TYPE], DB::table('g2g_event')->pluck('type')->all());
        $event = DB::table('g2g_event')->where('id', $floorEvent)->first();
        $this->assertSame('recruitment', $event->module);
        $this->assertSame('job_application', $event->entity_type);
        $this->assertSame($application, (int) $event->entity_id);
        $this->assertSame($hr, (int) $event->actor_id);
        $this->assertSame('Hari Tester recorded the shortlist decision for Meera Shah', $event->summary);

        $changes = DB::table('g2g_audit_change')->where('event_id', $floorEvent)->orderBy('position')->get()->keyBy('field_key');
        $this->assertSame(['shortlist_verdict', 'shortlist_reason'], $changes->keys()->all());
        $this->assertNull($changes['shortlist_verdict']->old_display);
        $this->assertSame('Hold', $changes['shortlist_verdict']->new_display);
        $this->assertSame('added', $changes['shortlist_reason']->change_kind);
        $this->assertNull($changes['shortlist_reason']->new_raw, 'the reason itself is never stored');
        $this->assertStringNotContainsString('REASON-WORDS-MARKER', (string) json_encode([DB::table('g2g_event')->get(), DB::table('g2g_audit_change')->get()]));
    }

    public function test_a_refused_decision_and_another_organisations_application_leave_no_line(): void
    {
        $hr = $this->hsPerson('Hari', 19);
        $mine = $this->packApplication([], 'Shortlisted');
        $theirs = $this->packApplication([], 'Shortlisted', self::HS_T2);
        $controller = app(\App\Http\Controllers\Api\Talent\CandidateReportController::class);

        // the real controller: a word that is not a decision answers 422 and the floor reads only a successful change
        [$response, $floorEvent] = $this->through($mine, $hr, fn (Request $request): Response => $controller->shortlist($request, $mine), ['decision' => 'maybe']);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertNull($floorEvent);

        // an application of another organisation answers 404 and nothing is written for it, by the service or by the floor
        [$response, $floorEvent] = $this->through($theirs, $hr, fn (Request $request): Response => $controller->shortlist($request, $theirs));
        $this->assertSame(404, $response->getStatusCode());
        $this->assertNull($floorEvent);

        $this->assertSame(0, DB::table('g2g_event')->count());
        $this->assertSame(0, DB::table('g2g_audit_change')->count());
        $this->assertNull(DB::table('talent_job_applications')->where('id', $theirs)->value('shortlist_verdict'));
    }
}
