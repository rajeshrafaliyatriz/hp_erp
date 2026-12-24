<?php

namespace Tests\Feature\OrganizationProjects;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\Floor\RouteDeclarations;
use App\Domain\Audit\LabelRegistry;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Connecting and disconnecting leave a trace in the Audit Log, in a sentence a person can read ("Edie Editor connected the project Roll-out plan (PRJ-ROLL-1) to the organization Acme School").
 *
 * Proved through the REAL routes (the coverage floor runs after the answer, from the declarations of app/Domain/Audit/Routes/Crm.php and the entries of Catalogue/Crm.php), so the test also
 * proves that the declared keys are the routes and that the controller hands the floor the project's name. One event per action that did something; none for a call that did nothing
 * (a repeat, a refusal, a 404, a 403).
 */
class ProjectLinkAuditTest extends TestCase
{
    use OrganizationProjectsWorld;

    private int $acme;

    private int $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOrganizationProjectsWorld();

        // The event store of the base world is the plain one: give it the audit columns, the way the audit tests do.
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

        $this->acme = $this->org(null, 'Acme School');
        $this->project = $this->project(['name' => 'Roll-out plan', 'code' => 'PRJ-ROLL-1']);
    }

    protected function tearDown(): void
    {
        DB::statement('DROP TABLE IF EXISTS g2g_audit_change');
        DB::statement('DROP TABLE IF EXISTS g2g_audit_seal');
        AuditSchema::flush();
        $this->tearDownSpliceWorld();
        parent::tearDown();
    }

    /** @return list<object> the events of the two types, oldest first */
    private function events(): array
    {
        return DB::table('g2g_event')->whereIn('type', ['crm.organization.project_linked', 'crm.organization.project_unlinked'])->orderBy('id')->get()->all();
    }

    public function test_connecting_writes_one_event_that_names_the_project_and_the_organization(): void
    {
        $this->linkProject($this->acme, $this->project, $this->edie)->assertOk();

        $events = $this->events();
        $this->assertCount(1, $events);
        $e = $events[0];
        $this->assertSame('crm.organization.project_linked', $e->type);
        $this->assertSame('Edie Editor connected the project Roll-out plan (PRJ-ROLL-1) to the organization Acme School', $e->summary);
        $this->assertSame('crm', $e->module);
        $this->assertSame('Organizations', $e->sub_module);
        $this->assertSame('business', $e->tier);
        $this->assertSame($this->edie, (int) $e->actor_id);
        $this->assertSame($this->T, (int) $e->sub_institute_id);
        $this->assertSame($this->acme, (int) $e->entity_id, 'the event is about the organization');
        $this->assertSame('Acme School', $e->subject_label);
        $this->assertSame('Edie Editor', $e->actor_label);
        $this->assertSame('success', $e->outcome);
        $this->assertSame('full', $e->data_quality);
        $this->assertSame('Roll-out plan (PRJ-ROLL-1)', json_decode((string) $e->payload, true)['with']['project'], 'the project\'s name is a fact of the event');
        $this->assertSame(0, DB::table('g2g_audit_change')->where('event_id', $e->id)->count(), 'a connection has no field list');
    }

    public function test_disconnecting_writes_one_event_that_names_the_project_and_the_organization(): void
    {
        $this->linkProject($this->acme, $this->project, $this->edie)->assertOk();
        $this->unlinkProject($this->acme, $this->project, $this->edie)->assertOk();

        $events = $this->events();
        $this->assertSame(['crm.organization.project_linked', 'crm.organization.project_unlinked'], array_map(fn ($event) => $event->type, $events));
        $this->assertSame('Edie Editor disconnected the project Roll-out plan (PRJ-ROLL-1) from the organization Acme School', $events[1]->summary);
        $this->assertSame($this->acme, (int) $events[1]->entity_id);
        $this->assertSame('Acme School', $events[1]->subject_label);
    }

    public function test_a_call_that_did_nothing_leaves_no_event(): void
    {
        $beta = $this->org(null, 'Beta College');
        $held = $this->project(['name' => 'Held plan', 'code' => 'PRJ-HELD-1', 'crm_organization_id' => $beta]);
        $archived = $this->project(['name' => 'Old plan', 'code' => 'PRJ-OLD-1', 'archived_at' => '2026-12-01 10:00:00', 'status' => 'ARCHIVED']);
        $theirs = $this->project(['name' => 'Their plan', 'code' => 'PRJ-THEIRS-1', 'sub_institute_id' => $this->OTHER_T, 'created_by' => $this->olive]);

        $this->linkProject($this->acme, $this->project, $this->edie)->assertOk();
        $this->assertCount(1, $this->events());

        // A repeat (200, replayed), a conflict (422), an archived project (422), a bad body (422), another tenant's project (404), a missing organization (404), no right (403).
        $this->linkProject($this->acme, $this->project, $this->edie)->assertOk()->assertJsonPath('replayed', true);
        $this->linkProject($this->acme, $held, $this->edie)->assertStatus(422);
        $this->linkProject($this->acme, $archived, $this->edie)->assertStatus(422);
        $this->linkProject($this->acme, 'nonsense', $this->edie)->assertStatus(422);
        $this->linkProject($this->acme, $theirs, $this->edie)->assertStatus(404);
        $this->linkProject(987654, $this->project, $this->edie)->assertStatus(404);
        $this->linkProject($this->acme, $held, $this->rita)->assertStatus(403);
        $this->unlinkProject($this->acme, $held, $this->edie)->assertStatus(404);
        $this->unlinkProject($this->acme, $this->project, $this->rita)->assertStatus(403);

        $this->assertCount(1, $this->events(), 'still only the one real connection');
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'http.change')->count(), 'and no generic "made a change" line for any of them');
    }

    public function test_a_second_disconnect_leaves_no_second_event(): void
    {
        $this->linkProject($this->acme, $this->project, $this->edie)->assertOk();
        $this->unlinkProject($this->acme, $this->project, $this->edie)->assertOk();
        $this->unlinkProject($this->acme, $this->project, $this->edie)->assertStatus(404);

        $this->assertCount(2, $this->events());
    }

    public function test_the_two_routes_are_declared_and_their_types_are_in_the_catalogue(): void
    {
        $link = RouteDeclarations::find('POST', 'api/crm/organizations/{id}/projects', 'App\\Http\\Controllers\\Api\\Crm\\CrmOrganizationController@linkProject');
        $unlink = RouteDeclarations::find('DELETE', 'api/crm/organizations/{id}/projects/{projectId}', 'App\\Http\\Controllers\\Api\\Crm\\CrmOrganizationController@unlinkProject');

        $this->assertSame('crm.organization.project_linked', $link['type'] ?? null);
        $this->assertSame('crm.organization.project_unlinked', $unlink['type'] ?? null);
        $this->assertSame([], RouteDeclarations::problems('POST api/crm/organizations/{id}/projects', $link));
        $this->assertSame([], RouteDeclarations::problems('DELETE api/crm/organizations/{id}/projects/{projectId}', $unlink));
        $this->assertSame(42, RouteDeclarations::idOf($unlink, ['id' => '42', 'projectId' => '7']), 'the organization, not the project, is the record of the event');
        $this->assertSame('crm', AuditCatalogue::definition('crm.organization.project_linked')['module']);
        $this->assertSame('crm', AuditCatalogue::definition('crm.organization.project_unlinked')['module']);
    }
}
