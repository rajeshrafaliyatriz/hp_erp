<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\ChangeSet;
use App\Domain\Audit\Floor\ChangeFloor;
use App\Domain\Audit\Floor\RouteDeclarations;
use App\Domain\Audit\LabelRegistry;
use App\Http\Controllers\Api\Crm\CrmSlaPolicyController;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsTicketFinishWorld;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * THE AUDIT LOG KNOWS THE FINISH HOURS (Master Setup B9, owner's answer of 24 Dec 2026).
 *
 * `POST api/crm/sla-policies` is declared to the audit floor (`app/Domain/Audit/Routes/Support.php`): the floor reads the columns the catalogue entry `support.sla_policy_saved` lists, after the
 * request, and writes "who saved the SLA policy for which priority" with the values. The new column is added to that entry as "Finish hours". These tests send a save through the REAL floor, the
 * REAL declaration, the REAL catalogue and the REAL controller (only the token step is replaced), and read what the log holds.
 *
 * A host the migration has not reached has no such column: the floor's read fails inside its own try/catch and the event is still written, only without the values. The request itself never fails.
 */
class SlaPolicyFinishHoursAuditTest extends TestCase
{
    use BuildsTicketFinishWorld;
    use CreatesEventStore;

    private const ACTION = 'App\\Http\\Controllers\\Api\\Crm\\CrmSlaPolicyController@';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildTicketFinishWorld();
        $this->createEventStoreTable();

        // the actor's name comes from the user table: give the world's stub the two columns the audit reads
        Schema::table('tbluser', function ($t) {
            $t->string('user_name')->nullable();
            $t->unsignedBigInteger('group_home_user_id')->nullable();
        });
        DB::table('tbluser')->insert(['id' => 145, 'first_name' => 'Milan', 'last_name' => 'Baldaniya', 'user_name' => 'milan', 'sub_institute_id' => self::FW_T]);
        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }

        AuditSchema::flush();
        AuditCatalogue::flush();
        RouteDeclarations::flush();
        LabelRegistry::flush();
        AuditFacts::clear();
        AuditContext::beginRequest();
        config(['audit.floor.mode' => 'on', 'audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        AuditCatalogue::flush();
        RouteDeclarations::flush();
        parent::tearDown();
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The save of the SLA policy editor, as the router would hand it to the floor. */
    private function request(string $method, string $uri, string $pattern, string $action, array $body = []): Request
    {
        $request = Request::create('/' . $uri, $method, $body);
        $request->headers->set('Authorization', 'Bearer 1|secret');
        $route = new Route($method, $pattern, ['uses' => $action, 'controller' => $action]);
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);
        $this->app->instance('request', $request);

        return $request;
    }

    private function identity(): array
    {
        return ['user_id' => 145, 'sub_institute_id' => self::FW_T];
    }

    private function controller(): CrmSlaPolicyController
    {
        return new class extends CrmSlaPolicyController {
            protected function resolveApiIdentity(Request $request)
            {
                return ['sub_institute_id' => 10, 'user_id' => 145, 'user' => null];
            }
        };
    }

    /** One save through the floor: before the controller, the controller itself, after the response. @return array{0: JsonResponse, 1: ?int} the answer and the event id the floor wrote */
    private function saveThroughTheFloor(array $body): array
    {
        $request = $this->request('POST', 'api/crm/sla-policies', 'api/crm/sla-policies', self::ACTION . 'store', $body);

        ChangeFloor::beforeRequest($request, $this->identity());
        $response = $this->controller()->store($request);
        $eventId = ChangeFloor::afterResponse($request, $response, $this->identity());

        return [$response, $eventId];
    }

    /** @return array<string, object> the change rows of an event keyed by field */
    private function changes(int $eventId): array
    {
        return DB::table('g2g_audit_change')->where('event_id', $eventId)->get()->keyBy('field_key')->all();
    }

    // ── the catalogue ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_catalogue_names_the_finish_hours_in_plain_words_next_to_the_reply_time(): void
    {
        $fields = AuditCatalogue::definition('support.sla_policy_saved')['fields'];

        $this->assertSame(['priority', 'response_hours', 'resolution_hours'], array_keys($fields));
        $this->assertSame('Finish hours', $fields['resolution_hours']['label']);
        $this->assertSame('number', $fields['resolution_hours']['type']);
        $this->assertSame('First response within (hours)', $fields['response_hours']['label'], 'the label of the reply time is the one it always was');
    }

    public function test_every_column_the_catalogue_tracks_for_a_policy_is_a_column_of_the_table(): void
    {
        $columns = Schema::getColumnListing('crm_sla_policies');

        foreach (['support.sla_policy_saved', 'support.sla_policy_escalation_changed'] as $type) {
            foreach (array_keys(AuditCatalogue::definition($type)['fields']) as $field) {
                $this->assertContains($field, $columns, "{$type}: {$field}");
            }
        }
    }

    public function test_the_declaration_of_the_save_route_is_unchanged_and_well_formed(): void
    {
        $declaration = RouteDeclarations::find('POST', 'api/crm/sla-policies', self::ACTION . 'store');

        $this->assertSame('support.sla_policy_saved', $declaration['type']);
        $this->assertSame('crm_sla_policies', $declaration['table']);
        $this->assertSame('sub_institute_id', $declaration['tenant']);
        $this->assertTrue($declaration['create']);
        $this->assertSame([], RouteDeclarations::problems('POST api/crm/sla-policies', $declaration));
    }

    // ── the floor writes the finish hours ──────────────────────────────────────────────────────────────────────────────────────

    public function test_a_save_through_the_floor_records_the_finish_hours_by_name(): void
    {
        [$response, $eventId] = $this->saveThroughTheFloor(['priority' => 'Urgent', 'responseHours' => 4, 'resolutionHours' => 8]);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertNotNull($eventId, 'the save is recorded');

        $event = DB::table('g2g_event')->where('id', $eventId)->first();
        $this->assertSame('support.sla_policy_saved', $event->type);
        $this->assertSame('Urgent', $event->subject_label);
        $this->assertSame('full', $event->data_quality, 'the real values, not the floor\'s "partial" line');
        $this->assertStringContainsString('Milan Baldaniya saved the SLA policy for Urgent priority', $event->summary);

        $changes = $this->changes($eventId);
        $this->assertSame(['priority', 'response_hours', 'resolution_hours'], array_keys($changes));
        $this->assertSame('Finish hours', $changes['resolution_hours']->field_label);
        $this->assertSame('added', $changes['resolution_hours']->change_kind, 'a save is an upsert: the before image of the route is empty');
        $this->assertEquals(8, $changes['resolution_hours']->new_display);
        $this->assertEquals(4, $changes['response_hours']->new_display);
    }

    public function test_a_save_with_no_finish_hours_records_the_reply_time_and_no_finish_row(): void
    {
        [, $eventId] = $this->saveThroughTheFloor(['priority' => 'Normal', 'responseHours' => 24]);

        $this->assertNotNull($eventId);
        $this->assertSame(['priority', 'response_hours'], array_keys($this->changes($eventId)), 'a priority with no finish time has nothing to say about it');
    }

    public function test_the_change_set_of_a_policy_says_finish_hours_changed_cleared_and_added(): void
    {
        $fields = AuditCatalogue::definition('support.sla_policy_saved')['fields'];
        $rowOf = fn (array $rows) => collect($rows)->firstWhere('field_key', 'resolution_hours');

        $changed = $rowOf(ChangeSet::build(['priority' => 'Urgent', 'response_hours' => '4.00', 'resolution_hours' => '8.00'], ['priority' => 'Urgent', 'response_hours' => '4.00', 'resolution_hours' => '12.00'], $fields, self::FW_T));
        $this->assertSame('Finish hours', $changed['field_label']);
        $this->assertEquals([8, 12], [$changed['old_display'], $changed['new_display']]);

        // a change ONLY to the finish hours is a change worth a log line (before this entry knew the column it would have been "nothing tracked changed")
        $onlyFinish = ChangeSet::build(['priority' => 'Urgent', 'response_hours' => '4.00', 'resolution_hours' => '8.00'], ['priority' => 'Urgent', 'response_hours' => '4.00', 'resolution_hours' => '12.00'], $fields, self::FW_T);
        $this->assertSame(['resolution_hours'], array_column($onlyFinish, 'field_key'));

        $cleared = $rowOf(ChangeSet::build(['priority' => 'Urgent', 'response_hours' => '4.00', 'resolution_hours' => '8.00'], ['priority' => 'Urgent', 'response_hours' => '4.00', 'resolution_hours' => null], $fields, self::FW_T));
        $this->assertNotNull($cleared);
        $this->assertEquals(8, $cleared['old_display']);
        $this->assertNull($cleared['new_display']);

        $this->assertSame([], ChangeSet::build(['priority' => 'Urgent', 'response_hours' => '4.00', 'resolution_hours' => '8.00'], ['priority' => 'Urgent', 'response_hours' => '4.00', 'resolution_hours' => '8.00'], $fields, self::FW_T), 'the same values saved again: nothing to record');
    }

    public function test_the_floor_reads_the_finish_hours_of_the_callers_own_organisation_only(): void
    {
        $this->seedFinishStory();
        $declaration = RouteDeclarations::find('POST', 'api/crm/sla-policies', self::ACTION . 'store');

        $own = RouteDeclarations::read($declaration, self::FW_T, 1);
        $this->assertSame('Urgent', $own['priority']);
        $this->assertEquals(8, $own['resolution_hours']);

        $other = RouteDeclarations::read($declaration, self::FW_T, 4);
        $this->assertNull($other, "policy 4 is organisation 11's: not read into organisation 10's log");
    }

    // ── a host the migration has not reached ───────────────────────────────────────────────────────────────────────────────────

    /**
     * NOT SHOWN HERE, and said plainly: on MariaDB the floor's read of a column the table does not have ("Unknown column 'resolution_hours'") throws inside RouteDeclarations::read(), which catches every
     * Throwable and answers null, so the save is recorded as a line WITHOUT values until the migration has run (run it with, or before, the code). The in-memory sqlite of the tests reads an unknown
     * double-quoted name as a text literal and does not throw, so that exact failure cannot be reproduced here; what is checked is what sqlite can show: the editor is not broken, the save is
     * recorded, and the log never invents a "Finish hours" row for a column that is not there.
     */
    public function test_on_a_host_without_the_column_the_save_still_works_and_the_log_has_no_finish_row(): void
    {
        $this->seedFinishStory();
        Schema::table('crm_sla_policies', fn ($t) => $t->dropColumn('resolution_hours'));

        [$response, $eventId] = $this->saveThroughTheFloor(['priority' => 'Urgent', 'responseHours' => 6]);

        $this->assertSame(200, $response->getStatusCode(), 'the policy editor is not broken by it');
        $this->assertSame(6.0, (float) DB::table('crm_sla_policies')->where('id', 1)->value('response_hours'));
        $this->assertNotNull($eventId, 'the save is recorded');
        $this->assertSame('support.sla_policy_saved', DB::table('g2g_event')->where('id', $eventId)->value('type'));
        $this->assertArrayNotHasKey('resolution_hours', $this->changes($eventId));
    }

    public function test_a_read_the_database_refuses_is_caught_and_answers_nothing_instead_of_failing_the_request(): void
    {
        // the property the "unknown column on MariaDB" case relies on, shown with a refusal sqlite does make (a table that is not there)
        $declaration = ['type' => 'support.sla_policy_saved', 'table' => 'crm_no_such_table', 'tenant' => 'sub_institute_id', 'label' => ['priority']];

        $this->assertNull(RouteDeclarations::read($declaration, self::FW_T, 1));
    }
}
