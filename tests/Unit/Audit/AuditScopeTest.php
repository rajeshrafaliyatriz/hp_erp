<?php

namespace Tests\Unit\Audit;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditQuery;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\AuditScopes;
use App\Domain\Audit\AuditViewer;
use App\Domain\Audit\Floor\ChangeFloor;
use App\Domain\Audit\LabelRegistry;
use App\Http\Controllers\Api\Audit\AuditController;
use App\Services\Events\EventRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * THE MODULE VIEWS (the Audit Log opened from inside a module).
 *
 * A module view is the central list asked a NARROWER question: `scope=talent` means "the audit modules of Talent Management". These tests pin the three things that could go
 * wrong: the map between the module a person is in and the audit modules is wrong or incomplete (a record filed under the wrong module shows in the wrong view); a scope shows
 * something the central list would not show the same person (it must never); a scope leaks across organisations.
 */
class AuditScopeTest extends TestCase
{
    use CreatesEventStore;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createEventStoreTable();

        Schema::create('tbluser', function ($t) {
            $t->bigIncrements('id');
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('user_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('group_home_user_id')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->bigIncrements('id');
            $t->string('name');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });

        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }

        DB::table('tbluser')->insert([
            ['id' => 145, 'first_name' => 'Milan', 'last_name' => 'Baldaniya', 'user_name' => 'milan', 'sub_institute_id' => 1],
            ['id' => 77, 'first_name' => 'Asha', 'last_name' => 'Patel', 'user_name' => 'asha', 'sub_institute_id' => 1],
            ['id' => 88, 'first_name' => 'Esha', 'last_name' => 'Shah', 'user_name' => 'esha', 'sub_institute_id' => 1],
            ['id' => 99, 'first_name' => 'Other', 'last_name' => 'Tenant', 'user_name' => 'other', 'sub_institute_id' => 2],
        ]);

        AuditSchema::flush();
        AuditCatalogue::flush();
        LabelRegistry::flush();
        AuditFacts::clear();
        config(['audit.seal.hmac_key' => 'test-key', 'audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);
    }

    /** One event per audit module, in organisation 1 (the actor is Milan), plus one of another organisation. */
    private function seedEvents(): void
    {
        $recorder = app(EventRecorder::class);

        foreach ([
            'recruitment.job_posted', 'onboarding.step_done', 'performance.review_done', 'offboarding.exit_started', 'mobility.transfer_made', 'talent.profile_changed',
            'leave.decided', 'payroll.run_closed', 'employee.updated',
            'task.created', 'competency.framework_changed', 'lms.course_published',
            'support.ticket_closed', 'signals.company_added', 'crm.lead_created',
            'document.uploaded',
        ] as $type) {
            $recorder->record($type, 1, 'user', 77, 145, []);
        }

        $recorder->record('recruitment.job_posted', 2, 'user', 99, 99, []);
    }

    /** @return list<string> the types a viewer sees for these filters, newest first */
    private function typesSeenBy(AuditViewer $viewer, array $filters, string $mode = 'central'): array
    {
        return array_map(fn (array $entry) => (string) $entry['action']['type'], (new AuditQuery($viewer))->page($filters, $mode)['entries']);
    }

    // ---- the map itself ---------------------------------------------------------------------------------------------------------------------------------------------------

    public function test_every_section_is_a_known_audit_module_and_belongs_to_exactly_one_module_view(): void
    {
        $known = array_keys((array) config('audit.modules'));
        $seen = [];

        foreach ((array) config('audit.groups') as $scope => $group) {
            $this->assertNotSame('', trim((string) ($group['label'] ?? '')), "{$scope} has no name");
            $this->assertNotEmpty($group['sections'], "{$scope} has no sections");

            foreach (array_keys($group['sections']) as $section) {
                $this->assertContains($section, $known, "section {$section} of {$scope} is not an audit module key");
                $this->assertArrayNotHasKey($section, $seen, "{$section} is in two module views ({$scope} and another)");
                $seen[$section] = $scope;
            }
        }

        $this->assertSame(
            ['organization', 'hrms', 'talent', 'lms', 'competency', 'task', 'crm'],
            array_keys((array) config('audit.groups')),
            'the keys must be exactly the platform module keys the front end knows (packages/platform-services-core DECENTRALIZED_MODULES)',
        );
    }

    public function test_the_floor_files_a_change_only_under_a_known_audit_module(): void
    {
        $known = array_keys((array) config('audit.modules'));

        foreach (array_merge((array) config('audit.floor.modules'), (array) config('audit.floor.paths')) as $fragment => $module) {
            $this->assertContains($module, $known, "the floor maps {$fragment} to {$module}, which is not an audit module key");
        }
    }

    public function test_the_scope_helpers_agree_with_the_map(): void
    {
        $this->assertSame(['talent', 'recruitment', 'onboarding', 'offboarding', 'performance', 'mobility'], AuditScopes::sectionsOf('talent'));
        $this->assertSame([], AuditScopes::sectionsOf('no-such-module'));
        $this->assertSame('talent', AuditScopes::scopeOf('onboarding'));
        $this->assertSame('crm', AuditScopes::scopeOf('support'));
        $this->assertNull(AuditScopes::scopeOf('documents'), 'documents have no module view: central log only');
        $this->assertNull(AuditScopes::scopeOf('rbac'));

        $described = AuditScopes::describe();
        $this->assertSame(array_keys((array) config('audit.groups')), array_column($described, 'key'));
        $crm = $described[array_search('crm', array_column($described, 'key'), true)];
        $this->assertSame([['key' => 'crm', 'name' => 'Sales and marketing'], ['key' => 'support', 'name' => 'Support'], ['key' => 'signals', 'name' => 'Market signals']], $crm['sections']);
    }

    public function test_every_change_route_of_the_application_lands_in_a_known_audit_module(): void
    {
        $known = array_keys((array) config('audit.modules'));
        $strays = [];
        $seen = 0;

        foreach (Route::getRoutes() as $route) {
            if (array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']) === []) {
                continue;
            }

            $uri = ltrim((string) $route->uri(), '/');
            $action = (string) $route->getActionName();

            if (! str_starts_with($uri, 'api/') || ChangeFloor::skippedPath($uri) || ChangeFloor::readsOnly($action)) {
                continue;
            }

            $seen++;
            $module = ChangeFloor::moduleOf($action, $uri);

            if (! in_array($module, $known, true)) {
                $strays[$module][] = $action;
            }
        }

        $this->assertGreaterThan(500, $seen, 'the route table did not load');
        $this->assertSame([], array_map(fn (array $actions) => array_slice(array_unique($actions), 0, 3), $strays),
            'a change route files its audit events under a module key nobody knows (add its controller to audit.floor.modules, or a path to audit.floor.paths): the module views cannot show it');
    }

    public function test_the_floor_files_shared_and_nested_controllers_where_a_person_looks_for_them(): void
    {
        $c = 'App\\Http\\Controllers\\';

        $this->assertSame('support', ChangeFloor::moduleOf($c . 'Api\\Crm\\CrmTicketController@store', 'api/crm/tickets'));
        $this->assertSame('crm', ChangeFloor::moduleOf($c . 'Api\\Crm\\CrmLeadController@store', 'api/crm/leads'));
        $this->assertSame('task', ChangeFloor::moduleOf($c . 'Api\\TaskManagement\\ProjectController@store', 'api/task-management/projects'));
        $this->assertSame('task', ChangeFloor::moduleOf($c . 'Api\\TaskManagement\\ProjectController@destroy', 'api/task-management/projects/{id}'), 'the permanent delete of a project is Task Management\'s');
        // The Support Projects sub-module is gone: no path and no controller of it is told apart any more (a project is a Task Management record whatever door it came through).
        $this->assertSame('task', ChangeFloor::moduleOf($c . 'Api\\TaskManagement\\ProjectController@store', 'api/support-projects'), 'the old Support path no longer files a project under Support');
        $this->assertArrayNotHasKey('api/support-projects*', (array) config('audit.floor.paths'));
        $this->assertArrayNotHasKey('Api\\TaskManagement\\SupportProjectTicket', (array) config('audit.floor.modules'));
        $this->assertSame('support', ChangeFloor::moduleOf($c . 'Api\\TaskManagement\\SupportQueueController@claim', 'api/task-management/support-queue/{id}/claim'), 'the support queue stays under Support');
        $this->assertSame('signals', ChangeFloor::moduleOf($c . 'Api\\Signals\\DataConnectorController@store', 'api/signals/connectors'));
        $this->assertSame('offboarding', ChangeFloor::moduleOf($c . 'Api\\Offboarding\\OffboardingController@store', 'api/offboarding/cases'));
        $this->assertSame('mobility', ChangeFloor::moduleOf($c . 'Api\\Mobility\\MobilityJobController@store', 'api/mobility/jobs'));
        $this->assertSame('crm', ChangeFloor::moduleOf($c . 'Api\\Portfolio\\ProductController@store', 'api/portfolio/products'), 'the Product Portfolio is Sales and Marketing, not Talent');
        $this->assertSame('recruitment', ChangeFloor::moduleOf($c . 'talent\\talent_jobpostingcontroller@store', 'api/talent/job-postings'), 'the legacy talent namespace is hiring: Recruitment, not Talent General');
        $this->assertSame('recruitment', ChangeFloor::moduleOf($c . 'talent\\TalentAcquisition\\TalentAcquisitionController@store', 'api/talent-acquisition'));
        $this->assertSame('talent', ChangeFloor::moduleOf($c . 'Api\\Talent\\AdminWorkflowController@store', 'api/talent/admin-workflows'), 'what is not one of the named sections stays under General');
    }

    // ---- the question a scope asks ----------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_scope_shows_every_section_of_its_module_and_nothing_else(): void
    {
        $this->seedEvents();
        $admin = new AuditViewer(145, 1, 'administrator');

        $talent = $this->typesSeenBy($admin, ['scope' => 'talent']);
        sort($talent);
        $this->assertSame(
            ['mobility.transfer_made', 'offboarding.exit_started', 'onboarding.step_done', 'performance.review_done', 'recruitment.job_posted', 'talent.profile_changed'],
            $talent,
            'Talent Management = its six sections: not leave, not tasks, not the other organisation',
        );

        $hr = $this->typesSeenBy($admin, ['scope' => 'hrms']);
        sort($hr);
        $this->assertSame(['employee.updated', 'leave.decided', 'payroll.run_closed'], $hr);

        $this->assertSame(['task.created'], $this->typesSeenBy($admin, ['scope' => 'task']));
        $this->assertSame(['competency.framework_changed'], $this->typesSeenBy($admin, ['scope' => 'competency']));

        $crm = $this->typesSeenBy($admin, ['scope' => 'crm']);
        sort($crm);
        $this->assertSame(['crm.lead_created', 'signals.company_added', 'support.ticket_closed'], $crm, 'Support and market signals live inside CRM');
    }

    public function test_a_section_narrows_a_scope_and_a_section_outside_it_matches_nothing(): void
    {
        $this->seedEvents();
        $admin = new AuditViewer(145, 1, 'administrator');

        $this->assertSame(['recruitment.job_posted'], $this->typesSeenBy($admin, ['scope' => 'talent', 'module' => 'recruitment']));
        $this->assertSame(['support.ticket_closed'], $this->typesSeenBy($admin, ['scope' => 'crm', 'module' => 'support']));
        $this->assertSame([], $this->typesSeenBy($admin, ['scope' => 'talent', 'module' => 'leave']), 'leave is not a Talent section: asking for it inside Talent must not widen the view');
        $this->assertSame([], $this->typesSeenBy($admin, ['scope' => 'no-such-module']), 'an unknown scope matches nothing (the API refuses it before it gets here)');
    }

    public function test_an_old_row_without_a_module_is_still_found_by_the_module_it_belongs_to(): void
    {
        // Written before the audit facts existed: no module column, only a type whose first word says it.
        DB::table('g2g_event')->insert([
            'event_uuid' => (string) \Illuminate\Support\Str::uuid(), 'sub_institute_id' => 1, 'type' => 'onboarding.legacy_step', 'entity_type' => 'user', 'entity_id' => 77, 'actor_id' => 145,
            'payload' => '{}', 'occurred_at' => now()->format('Y-m-d H:i:s.v'), 'recorded_at' => now()->format('Y-m-d H:i:s.v'), 'module' => null,
        ]);

        $admin = new AuditViewer(145, 1, 'administrator');

        $this->assertContains('onboarding.legacy_step', $this->typesSeenBy($admin, ['scope' => 'talent']));
        $this->assertNotContains('onboarding.legacy_step', $this->typesSeenBy($admin, ['scope' => 'task']));
    }

    public function test_older_and_stray_module_keys_show_in_the_module_they_belong_to(): void
    {
        // Real rows found on db3 on 21 Dec 2026: stamped with a key no view lists (`learning`, `certification`), or with no module at all and a first word nobody mapped.
        $row = fn (string $type, ?string $module) => DB::table('g2g_event')->insert([
            'event_uuid' => (string) \Illuminate\Support\Str::uuid(), 'sub_institute_id' => 1, 'type' => $type, 'entity_type' => 'user', 'entity_id' => 77, 'actor_id' => 145,
            'payload' => '{}', 'occurred_at' => now()->format('Y-m-d H:i:s.v'), 'recorded_at' => now()->format('Y-m-d H:i:s.v'), 'module' => $module,
        ]);
        $row('learning.assignment_overdue', 'learning');
        $row('certification.expired', 'certification');
        $row('development_plan.created', null);
        $row('account.signed_out', null);
        $row('process.step.attention', 'process');

        $admin = new AuditViewer(145, 1, 'administrator');

        $this->assertSame(['learning.assignment_overdue'], $this->typesSeenBy($admin, ['scope' => 'lms']));
        $competency = $this->typesSeenBy($admin, ['scope' => 'competency']);
        sort($competency);
        $this->assertSame(['certification.expired', 'development_plan.created'], $competency);
        $this->assertSame([], $this->typesSeenBy($admin, ['scope' => 'talent']), 'and in no other module');
        $this->assertSame(['account.signed_out'], $this->typesSeenBy($admin, ['module' => 'auth']), 'the central module filter follows the same aliases');
        $this->assertSame(['process.step.attention'], $this->typesSeenBy($admin, ['module' => 'platform']));

        $keys = array_map(fn (array $e) => $e['module']['key'], (new AuditQuery($admin))->page([])['entries']);
        sort($keys);
        $this->assertSame(['auth', 'competency', 'competency', 'lms', 'platform'], $keys, 'the screen names the listed module, not the stray key');

        $facetKeys = array_column((new AuditQuery($admin))->facets()['modules'], 'key');
        $this->assertNotContains('learning', $facetKeys, 'the filter list does not offer a stray key as a module of its own');
        $this->assertNotContains('certification', $facetKeys);

        // and the Action list files each action under the listed module, so choosing a module narrows the actions to its own
        $actionModules = array_column((new AuditQuery($admin))->facets()['actions'], 'module', 'type');
        $this->assertSame('lms', $actionModules['learning.assignment_overdue']);
        $this->assertSame('competency', $actionModules['certification.expired']);
        $this->assertSame('auth', $actionModules['account.signed_out']);
    }

    public function test_every_module_alias_points_at_a_listed_module_and_is_not_itself_listed(): void
    {
        $known = array_keys((array) config('audit.modules'));

        foreach ((array) config('audit.module_aliases') as $from => $to) {
            $this->assertContains($to, $known, "alias {$from} points at {$to}, which is not an audit module");
            $this->assertNotContains($from, $known, "{$from} is both an audit module and an alias of {$to}");
        }
    }

    // ---- what a scope must never do -----------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_scope_never_shows_a_person_more_than_the_central_list_does(): void
    {
        $this->seedEvents();

        $viewers = [
            'administrator' => new AuditViewer(145, 1, 'administrator'),
            'employee' => new AuditViewer(88, 1, 'employee'),
            'the other organisation' => new AuditViewer(99, 2, 'administrator'),
        ];

        foreach ($viewers as $name => $viewer) {
            foreach (['central', 'mine'] as $mode) {
                $central = $this->idsSeenBy($viewer, [], $mode);

                foreach (array_keys((array) config('audit.groups')) as $scope) {
                    $scoped = $this->idsSeenBy($viewer, ['scope' => $scope], $mode);
                    $this->assertSame([], array_values(array_diff($scoped, $central)), "{$name}/{$mode}/{$scope}: the module view shows an event the central list does not");
                }
            }
        }
    }

    public function test_a_scope_does_not_cross_organisations(): void
    {
        $this->seedEvents();

        $own = (new AuditQuery(new AuditViewer(145, 1, 'administrator')))->page(['scope' => 'talent'])['entries'];
        $foreign = (new AuditQuery(new AuditViewer(99, 2, 'administrator')))->page(['scope' => 'talent'])['entries'];

        $this->assertCount(6, $own);
        $this->assertCount(1, $foreign, 'the other organisation sees only its own recruitment event');
        $this->assertSame('recruitment.job_posted', $foreign[0]['action']['type']);
        $this->assertSame([], array_values(array_intersect(array_column($own, 'id'), array_column($foreign, 'id'))));
    }

    public function test_a_person_with_no_wider_role_sees_in_a_scope_only_what_the_central_list_gives_them(): void
    {
        $this->seedEvents();
        $employee = new AuditViewer(88, 1, 'employee');

        $this->assertSame([], $this->typesSeenBy($employee, ['scope' => 'talent']), 'Esha is not the actor or the subject of any event: a scope gives her nothing');
        $this->assertSame([], $this->typesSeenBy($employee, []), 'and neither does the central list');
    }

    public function test_the_scope_filter_rejects_a_module_view_that_does_not_exist(): void
    {
        $rules = (new \ReflectionMethod(AuditController::class, 'filterRules'))->invoke(new AuditController());

        $this->assertFalse(Validator::make(['scope' => 'talent'], $rules)->fails());
        $this->assertFalse(Validator::make([], $rules)->fails(), 'no scope = the central list');
        $this->assertTrue(Validator::make(['scope' => 'talent-management'], $rules)->fails(), 'the URL slug is not a scope key');
        $this->assertTrue(Validator::make(['scope' => 'nope'], $rules)->fails());
    }

    public function test_the_filters_offer_the_module_views_so_the_screen_needs_no_map_of_its_own(): void
    {
        $this->seedEvents();

        $facets = (new AuditQuery(new AuditViewer(145, 1, 'administrator')))->facets();

        $this->assertSame(AuditScopes::describe(), $facets['scopes']);
        $this->assertContains('support', array_column($facets['modules'], 'key'));
    }

    /** @return list<int> */
    private function idsSeenBy(AuditViewer $viewer, array $filters, string $mode): array
    {
        return array_map('intval', array_column((new AuditQuery($viewer))->page($filters + ['limit' => 100], $mode)['entries'], 'id'));
    }
}
