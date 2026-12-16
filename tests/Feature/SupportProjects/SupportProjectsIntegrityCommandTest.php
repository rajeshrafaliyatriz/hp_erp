<?php

namespace Tests\Feature\SupportProjects;

use App\Services\TaskManagement\SupportProjects;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * WP-A9: `php artisan support-projects:integrity`, the read-only list of Support Project pointers that point at nothing (the columns and the ticket link table have no foreign keys on
 * purpose: DB-RULES 5). Each kind of orphan is PLANTED here by writing the broken row directly, and the command must name it; a healthy world must read clean; and it must write nothing.
 */
class SupportProjectsIntegrityCommandTest extends TestCase
{
    use SupportProjectsWorld;

    private int $org;
    private int $main;
    private int $support;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSupportWorld(['projects' => true, 'crm' => true, 'menus' => true, 'schema' => true]);
        $this->org = $this->org();
        $this->main = $this->project(['name' => 'Main']);
        $this->support = $this->project(['name' => 'Rollout', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $this->org, 'parent_project_id' => $this->main]);
    }

    protected function tearDown(): void
    {
        $this->tearDownSupportWorld();
        parent::tearDown();
    }

    /** @return array{code:int, json:array<string,mixed>, text:string} */
    private function check(array $options = []): array
    {
        $code = Artisan::call('support-projects:integrity', $options + ['--json' => true]);
        $json = json_decode(Artisan::output(), true);
        $this->assertIsArray($json, 'the --json output is JSON');
        Artisan::call('support-projects:integrity', array_diff_key($options, ['--json' => 1]));

        return ['code' => $code, 'json' => $json, 'text' => Artisan::output()];
    }

    /** @return array<string,list<int>> code => the ids it names */
    private function named(array $json): array
    {
        $out = [];
        foreach ($json['findings'] as $f) {
            $out[$f['code']][] = $f['id'];
        }
        ksort($out);

        return $out;
    }

    private function link(int $ticket, int $project, ?int $tenant = null): int
    {
        return (int) DB::table('task_management_project_tickets')->insertGetId(['sub_institute_id' => $tenant ?? $this->T, 'project_id' => $project, 'ticket_id' => $ticket, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_a_healthy_world_reads_clean(): void
    {
        $ticket = $this->ticket(['organization_id' => $this->org]);
        $this->link($ticket, $this->support);
        $task = $this->task();
        $this->fileTask($this->support, $task);

        $result = $this->check();

        $this->assertSame(0, $result['code']);
        $this->assertTrue($result['json']['ok']);
        $this->assertSame([], $result['json']['findings']);
        $this->assertStringContainsString('No problems found.', $result['text']);
    }

    public function test_every_kind_of_orphan_is_named_with_the_row_it_is_in(): void
    {
        $orgOther = $this->org($this->OTHER_T);
        // parents
        $missingParent = $this->project(['name' => 'p1', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $this->org, 'parent_project_id' => 987654]);
        $theirsMain = $this->project(['sub_institute_id' => $this->OTHER_T, 'name' => 'Theirs']);
        $otherTenantParent = $this->project(['name' => 'p2', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $this->org, 'parent_project_id' => $theirsMain]);
        $lastYear = $this->project(['syear' => '2024', 'name' => 'Last year']);
        $otherYearParent = $this->project(['name' => 'p3', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $this->org, 'parent_project_id' => $lastYear]);
        $supportParent = $this->project(['name' => 'p4', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $this->org, 'parent_project_id' => $this->support]);
        $middle = $this->project(['name' => 'Middle main', 'parent_project_id' => $this->main, 'project_kind' => 'STANDARD']);   // a main project with a parent
        $grandchild = $this->project(['name' => 'p5', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $this->org, 'parent_project_id' => $middle]);
        // customers
        $noCustomer = $this->project(['name' => 'p6', 'project_kind' => 'SUPPORT', 'crm_organization_id' => null]);
        $goneCustomer = $this->project(['name' => 'p7', 'project_kind' => 'SUPPORT', 'crm_organization_id' => 987654]);
        $foreignCustomer = $this->project(['name' => 'p8', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $orgOther]);
        $deletedOrg = $this->org(null, 'Deleted org');
        DB::table('crm_organizations')->where('id', $deletedOrg)->update(['deleted_at' => now()]);
        $deletedCustomer = $this->project(['name' => 'p9', 'project_kind' => 'SUPPORT', 'crm_organization_id' => $deletedOrg]);
        // ticket links
        $okTicket = $this->ticket(['organization_id' => $this->org]);
        $theirTicket = $this->ticket(['sub_institute_id' => $this->OTHER_T]);
        $deletedTicket = $this->ticket(['organization_id' => $this->org, 'deleted_at' => now()]);
        $otherCustomerTicket = $this->ticket(['organization_id' => $this->org($this->T, 'Another customer')]);
        $lMissingTicket = $this->link(987654, $this->support);
        $lOtherTenantTicket = $this->link($theirTicket, $this->support);
        $lDeletedTicket = $this->link($deletedTicket, $this->support);
        $lMissingProject = $this->link($okTicket, 987654);
        $lOtherTenantProject = $this->link($this->ticket(['organization_id' => $this->org]), $theirsMain);
        $lMainProject = $this->link($this->ticket(['organization_id' => $this->org]), $this->main);
        $lMismatch = $this->link($otherCustomerTicket, $this->support);
        // a task in two homes, and a ticket's task filed in a project
        $twoHomes = $this->task();
        $this->fileTask($this->support, $twoHomes);
        $this->fileTask($this->main, $twoHomes);
        $taskTicket = $this->ticket(['organization_id' => $this->org]);
        $ticketTask = $this->task();
        DB::table('task_links')->insert(['sub_institute_id' => $this->T, 'task_id' => $ticketTask, 'source_type' => 'ticket', 'source_id' => $taskTicket, 'created_at' => now(), 'updated_at' => now()]);
        $this->link($taskTicket, $this->support);
        $this->fileTask($this->main, $ticketTask);

        $result = $this->check();
        $named = $this->named($result['json']);

        $this->assertSame(1, $result['code']);
        $this->assertFalse($result['json']['ok']);
        $this->assertSame([$missingParent], $named['parent_missing']);
        $this->assertSame([$otherTenantParent], $named['parent_other_tenant']);
        $this->assertSame([$otherYearParent], $named['parent_other_year']);
        $this->assertSame([$supportParent], $named['parent_not_standard']);
        $this->assertEqualsCanonicalizing([$supportParent, $grandchild], $named['parent_is_child'], 'a project whose main project is itself under another (the Support Project that is a parent has a main project of its own)');
        $this->assertSame([$middle], $named['child_not_support'], 'a main project that has a parent');
        $this->assertSame([$noCustomer], $named['support_no_customer']);
        $this->assertEqualsCanonicalizing([$goneCustomer, $foreignCustomer, $deletedCustomer], $named['customer_missing']);
        $this->assertSame([$lMissingTicket], $named['ticket_link_ticket_missing']);
        $this->assertSame([$lOtherTenantTicket], $named['ticket_link_ticket_other_tenant']);
        $this->assertSame([$lDeletedTicket], $named['ticket_link_ticket_deleted']);
        $this->assertSame([$lMissingProject], $named['ticket_link_project_missing']);
        $this->assertSame([$lOtherTenantProject], $named['ticket_link_project_other_tenant']);
        $this->assertSame([$lMainProject], $named['ticket_link_project_not_support']);
        $this->assertSame([$lMismatch], $named['ticket_link_customer_mismatch']);
        $this->assertSame([$twoHomes], $named['task_two_homes'], 'the task filed in a Support Project and in a main project');
        $this->assertSame([$ticketTask], $named['ticket_task_filed']);
        $this->assertStringContainsString('parent_missing', $result['text']);
        $this->assertStringContainsString('problem(s) found. Nothing was changed.', $result['text']);
    }

    public function test_it_writes_nothing_and_says_the_same_thing_twice(): void
    {
        $this->project(['name' => 'broken', 'project_kind' => 'SUPPORT', 'crm_organization_id' => null, 'parent_project_id' => 987654]);
        $tables = ['task_management_projects', 'task_management_project_tickets', 'task_management_project_tasks', 'task', 'task_links', 'crm_tickets', 'crm_organizations', 'g2g_event'];
        $before = array_map(fn ($t) => DB::table($t)->count(), $tables);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $first = $this->check();
        $log = DB::getQueryLog();
        DB::disableQueryLog();
        $second = $this->check();

        foreach ($log as $query) {
            $this->assertMatchesRegularExpression('/^\s*(select|pragma|with)\b/i', $query['query'], 'only reads: ' . $query['query']);
        }
        $this->assertSame($before, array_map(fn ($t) => DB::table($t)->count(), $tables));
        $this->assertSame($first['json'], $second['json']);
    }

    public function test_one_organisation_can_be_asked_about_and_the_listing_can_be_capped_without_losing_the_count(): void
    {
        $theirs = $this->project(['sub_institute_id' => $this->OTHER_T, 'project_kind' => 'SUPPORT', 'crm_organization_id' => null]);
        foreach (range(1, 5) as $n) {
            $this->project(['name' => "broken {$n}", 'project_kind' => 'SUPPORT', 'crm_organization_id' => null]);
        }

        $all = $this->check();
        $mine = $this->check(['--tenant' => $this->T, '--limit' => 2]);
        $others = $this->check(['--tenant' => $this->OTHER_T]);

        $this->assertSame(6, $all['json']['counts']['support_no_customer']);
        $this->assertSame(5, $mine['json']['counts']['support_no_customer'], 'the count is exact');
        $this->assertCount(2, $mine['json']['findings'], 'the list is capped');
        $this->assertSame([$theirs], $this->named($others['json'])['support_no_customer']);
    }

    public function test_on_a_host_where_the_migration_has_not_run_there_is_nothing_to_check_and_it_says_so(): void
    {
        Schema::table('task_management_projects', function ($table) {
            $table->dropIndex('tm_projects_tenant_kind_idx');
            $table->dropIndex('tm_projects_parent_idx');
        });
        Schema::table('task_management_projects', fn ($table) => $table->dropColumn(['project_kind', 'parent_project_id']));
        SupportProjects::forget();

        $code = Artisan::call('support-projects:integrity');

        $this->assertSame(0, $code);
        $this->assertStringContainsString('not set up on this database yet', Artisan::output());
    }
}
