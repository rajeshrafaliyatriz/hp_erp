<?php

namespace Tests\Feature;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Gtm\Agents\GtmAgentService;
use App\Domain\Gtm\GtmEvents;
use App\Domain\Gtm\Workflows\WorkflowCatalog;
use App\Models\auth\tbluserModel;
use App\Services\Events\EventCatalogue;
use App\Support\RoleKey;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsOutreachWorld;
use Tests\TestCase;

/**
 * Customer Success is gone from the GTM backend (25 Dec 2026): an organization is the customer.
 *
 * Proved here, with GTM_USE_MENU_RIGHTS on (the stricter reading: the middleware names the menu rows):
 *   - no route, and no middleware string on any route, names /gtm/customers, CustomerController or RenewalController; `route:list --json` works and says the same
 *   - every route the removal took away is really gone (the customer list, alerts and detail, and every renewal route)
 *   - what stays stays: the account list and detail (Deals, Outreach, Campaigns and Agents pick from them), the deals, agents, reports and workflow routes
 *   - a person whose ONLY right is Customers can no longer read the account list
 *   - the agent registry holds the four agents, the removed one is unknown, and the workflow, event and report catalogues name nothing of renewals; the audit wording of the removed events stays
 */
class GtmCustomerSuccessRemovedRoutesTest extends TestCase
{
    use BuildsOutreachWorld;

    private const REMOVED = [
        'GET api/gtm/customers', 'GET api/gtm/customers/alerts', 'GET api/gtm/customers/{accountId}',
        'GET api/gtm/renewals', 'POST api/gtm/renewals', 'PATCH api/gtm/renewals/{id}', 'POST api/gtm/renewals/{id}/status', 'DELETE api/gtm/renewals/{id}',
        // GTM Monitoring went the same day: `scheduler:preflight` (step 7, sending readiness) reports what it did
        'GET api/gtm/monitoring',
    ];

    private const KEPT = [
        'GET api/gtm/accounts', 'GET api/gtm/accounts/{id}', 'GET api/gtm/deals', 'GET api/gtm/overview', 'GET api/gtm/agents', 'POST api/gtm/agents/{slug}/run',
        'GET api/gtm/reports', 'GET api/gtm/workflows', 'GET api/gtm/campaigns', 'GET api/gtm/suppressions',
    ];

    private const EVENTS = ['gtm.renewal.created', 'gtm.renewal.updated', 'gtm.renewal.status_changed', 'gtm.renewal.due_soon', 'gtm.customer.at_risk'];

    protected function setUp(): void
    {
        // The routes read the flag when they are registered, so it is on BEFORE the application boots.
        putenv('GTM_USE_MENU_RIGHTS=true');
        $_ENV['GTM_USE_MENU_RIGHTS'] = $_SERVER['GTM_USE_MENU_RIGHTS'] = 'true';
        parent::setUp();
        RoleKey::flushCache();
        $this->buildOutreachWorld();
        foreach (['g2g_company_opportunities' => fn ($t) => [$t->id(), $t->unsignedBigInteger('sub_institute_id'), $t->unsignedBigInteger('company_id')->nullable(), $t->string('review_status')->nullable(),
            $t->string('product_key')->nullable(), $t->string('customer_model')->nullable(), $t->dateTime('first_discovered_at')->nullable()],
            'gtm_analyses' => fn ($t) => [$t->id(), $t->unsignedBigInteger('sub_institute_id'), $t->string('subject_type')->nullable(), $t->unsignedBigInteger('subject_id')->nullable(), $t->string('kind')->nullable(),
                $t->string('status')->nullable(), $t->boolean('is_estimate')->default(false), $t->string('provider')->nullable(), $t->string('model')->nullable(), $t->string('error_code')->nullable(), $t->timestamp('created_at')->nullable()],
        ] as $table => $columns) {
            if (! Schema::hasTable($table)) {
                Schema::create($table, $columns);
            }
        }
        if (! Schema::hasColumn('gtm_accounts', 'product_key')) {
            (require base_path('database/migrations/2026_12_13_100000_add_product_scope_to_gtm_accounts.php'))->up();
        }
        foreach ([['/gtm/deals', 530], ['/gtm/campaigns', 531], ['/gtm/customers', 532], ['/gtm/agents', 533], ['/gtm/playbooks', 534]] as [$link, $id]) {
            DB::table('tblmenumaster_g2g')->insert(['id' => $id, 'menu_name' => $link, 'access_link' => $link]);
        }
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        putenv('GTM_USE_MENU_RIGHTS');
        unset($_ENV['GTM_USE_MENU_RIGHTS'], $_SERVER['GTM_USE_MENU_RIGHTS']);
    }

    /** @return array<string, Route> "METHOD uri" => route, one entry per method */
    private function routes(): array
    {
        $out = [];
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            foreach ($route->methods() as $method) {
                if ($method !== 'HEAD') {
                    $out[$method . ' ' . $route->uri()] = $route;
                }
            }
        }

        return $out;
    }

    /**
     * @param  array<string, list<string>>  $rights  access_link => actions
     * @return array{id: int, h: array<string, string>}
     */
    private function userWith(array $rights): array
    {
        $profile = DB::table('tbluserprofilemaster')->insertGetId(['name' => 'P' . uniqid(), 'role_key' => 'employee', 'sub_institute_id' => self::T]);
        foreach ($rights as $link => $actions) {
            DB::table('tblgroupwise_rights_g2g')->insert(['sub_institute_id' => self::T, 'menu_id' => (int) DB::table('tblmenumaster_g2g')->where('access_link', $link)->value('id'), 'profile_id' => $profile]
                + array_combine(array_map(fn ($a) => "can_{$a}", $actions), array_fill(0, count($actions), 1)));
        }
        $id = DB::table('tbluser')->insertGetId(['user_name' => 'u' . uniqid(), 'first_name' => 'Asha', 'last_name' => 'Rao', 'sub_institute_id' => self::T, 'user_profile_id' => $profile, 'status' => 1]);

        return ['id' => $id, 'h' => ['Authorization' => 'Bearer ' . tbluserModel::find($id)->createToken('t')->plainTextToken]];
    }

    // ---------------------------------------------------------------- the routes

    public function test_no_route_and_no_middleware_names_customers_or_renewals(): void
    {
        $offenders = [];
        foreach ($this->routes() as $label => $route) {
            $text = $route->uri() . ' ' . json_encode($route->getAction('controller')) . ' ' . implode(' ', array_filter($route->gatherMiddleware(), 'is_string'));
            if (preg_match('#gtm/customers|gtm/renewals|gtm/monitoring|Gtm\\\\+(Customer|Renewal|Monitoring)Controller#', $text) === 1) {
                $offenders[] = $label;
            }
        }

        $this->assertSame([], $offenders);
    }

    public function test_route_list_works_and_says_the_same(): void
    {
        $code = Artisan::call('route:list', ['--json' => true]);
        $json = Artisan::output();

        $this->assertSame(0, $code);
        $list = json_decode($json, true);
        $this->assertIsArray($list);
        $this->assertGreaterThan(500, count($list), 'the whole route list, not an empty one');
        $flat = json_encode($list, JSON_UNESCAPED_SLASHES);   // route:list --json writes every slash as \/, so search the decoded list, not the raw text
        $this->assertStringContainsString('api/gtm/accounts', $flat, 'the search can see a slash at all');
        $this->assertStringNotContainsString('gtm/customers', $flat);
        $this->assertStringNotContainsString('gtm/renewals', $flat);
        $this->assertStringNotContainsString('gtm/monitoring', $flat);
        $offenders = array_values(array_filter($list, fn ($r) => preg_match('#Gtm\\\\+(Customer|Renewal|Monitoring)Controller#', (string) ($r['action'] ?? '')) === 1));
        $this->assertSame([], $offenders, 'no route is served by the removed controllers');
        $this->assertNotEmpty(array_filter($list, fn ($r) => $r['uri'] === 'api/gtm/accounts'));
    }

    public function test_every_route_the_removal_took_away_is_gone(): void
    {
        $present = array_keys($this->routes());

        $this->assertSame([], array_values(array_intersect(self::REMOVED, $present)));
    }

    public function test_what_stays_stays(): void
    {
        $present = array_keys($this->routes());

        $this->assertSame([], array_values(array_diff(self::KEPT, $present)));
        $customerish = array_values(array_filter($present, fn ($l) => preg_match('#^[A-Z]+ api/gtm/(customers|renewals|monitoring)#', $l) === 1));
        $this->assertSame([], $customerish);
    }

    public function test_the_monitoring_code_is_gone_and_the_preflight_command_that_replaced_it_is_there(): void
    {
        $this->assertFileDoesNotExist(app_path('Http/Controllers/Api/Gtm/MonitoringController.php'));
        $this->assertFileDoesNotExist(app_path('Domain/Gtm/Monitoring/MonitoringService.php'));
        $this->assertArrayHasKey('scheduler:preflight', Artisan::all(), 'the read-only report that replaced the screen (its sending-readiness step has its own test, SendingReadinessStepTest)');
    }

    // ---------------------------------------------------------------- the account pickers

    public function test_the_account_list_and_detail_no_longer_carry_the_customers_screen(): void
    {
        $routes = $this->routes();
        $rights = fn (string $label) => array_values(array_filter($routes[$label]->gatherMiddleware(), fn ($m) => is_string($m) && str_starts_with($m, 'platformright:')));

        $this->assertSame(['platformright:/gtm/deals|/gtm/outreach|/gtm/campaigns|/gtm/agents,view'], $rights('GET api/gtm/accounts'));
        $this->assertSame(['platformright:/gtm/deals|/gtm/outreach|/gtm/campaigns|/gtm/agents,view'], $rights('GET api/gtm/accounts/{id}'));
    }

    public function test_a_person_whose_only_right_is_customers_can_no_longer_read_the_account_list(): void
    {
        $account = $this->makeGtmAccount();
        $onlyCustomers = $this->userWith(['/gtm/customers' => ['view', 'add', 'edit', 'delete']]);
        $deals = $this->userWith(['/gtm/deals' => ['view']]);

        $this->getJson('/api/gtm/accounts', $onlyCustomers['h'])->assertForbidden();
        $this->getJson("/api/gtm/accounts/{$account}", $onlyCustomers['h'])->assertForbidden();
        $this->getJson('/api/gtm/accounts', $deals['h'])->assertOk();
        $this->getJson("/api/gtm/accounts/{$account}", $deals['h'])->assertOk();
    }

    // ---------------------------------------------------------------- the agent, the events, the catalogues

    public function test_the_registry_holds_four_gtm_agents_and_the_removed_one_is_unknown(): void
    {
        $slugs = array_map(fn ($class) => $class::slug(), GtmAgentService::AGENTS);

        $this->assertSame(['gtm-prospecting', 'gtm-outreach', 'gtm-deal-coach', 'gtm-revops'], $slugs);
        $this->assertNull((new GtmAgentService())->find('gtm-customer-success'));
        $this->assertFileDoesNotExist(app_path('Domain/Gtm/Agents/CustomerSuccessAgent.php'));
        $this->assertFileDoesNotExist(app_path('Domain/Gtm/Customers/CustomerService.php'));
        $this->assertFileDoesNotExist(app_path('Http/Controllers/Api/Gtm/CustomerController.php'));
        $this->assertFileDoesNotExist(app_path('Http/Controllers/Api/Gtm/RenewalController.php'));

        $runner = $this->userWith(['/gtm/agents' => ['view', 'edit']]);
        $this->postJson('/api/gtm/agents/gtm-customer-success/run', ['input' => ['mode' => 'renewal_risk']], $runner['h'])
            ->assertNotFound()
            ->assertJsonPath('code', 'unknown_agent');
    }

    public function test_no_event_catalogue_trigger_list_or_workflow_catalogue_names_renewals_or_customer_risk(): void
    {
        foreach (self::EVENTS as $event) {
            $this->assertArrayNotHasKey($event, EventCatalogue::SHIPPED, "{$event}: no reactor or projector listens for it any more");
            $this->assertNotContains($event, GtmEvents::all(), "{$event}: it is no GTM event any more");
            $this->assertNotContains($event, GtmEvents::triggerable(), "{$event}: a workflow cannot trigger on it");
            $this->assertFalse(GtmEvents::exists($event), $event);
            $this->assertArrayNotHasKey($event, WorkflowCatalog::TRIGGER_PHRASES, $event);
        }
        $this->assertSame([], EventCatalogue::assertInvariants());
        $this->assertArrayNotHasKey('gtm_renewals', WorkflowCatalog::PROVIDES);
        $this->assertArrayNotHasKey('gtm-customer-success', WorkflowCatalog::AGENT_INPUTS);
    }

    public function test_the_audit_wording_of_the_removed_events_stays_so_the_history_still_reads(): void
    {
        foreach (self::EVENTS as $event) {
            $this->assertTrue(AuditCatalogue::has($event), "{$event}: events already stored keep their words");
        }
    }

    public function test_the_report_catalogues_and_the_report_modules_no_longer_list_renewals(): void
    {
        $keys = array_map(fn ($d) => $d->key, \App\Domain\Reports\Gtm\GtmReportModules::definitions());

        $this->assertSame(['gtm.accounts', 'gtm.deals', 'gtm.campaigns'], $keys);
        $catalogue = app(\App\Domain\Gtm\Reports\ReportService::class)->catalogue(true);
        $this->assertArrayNotHasKey('renewals', $catalogue);
        $this->assertArrayNotHasKey('customer_health', $catalogue);
    }
}
