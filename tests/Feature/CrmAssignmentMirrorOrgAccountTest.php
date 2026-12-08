<?php

namespace Tests\Feature;

use App\Http\Middleware\MirrorCrmAssignments;
use App\Models\auth\tbluserModel;
use App\Services\TaskManagement\LinkedTaskService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * The first version of the registry made a SECOND task for a customer: an `org_account` task from the Organization 360 account's owner, beside the `organization` task from the CRM
 * organization's "Assigned to". They are ONE responsibility now (Docs/task-integration/CONTRACT.md C9; Track C2, see CrmAssignmentMirrorOngoingTest), so the old links are folded in:
 * re-pointed to the organization's link when it has none yet (the same task carries on), completed as a duplicate when it has one, completed when there is no CRM organization
 * (not a customer yet). A tested, idempotent step of the mirror, not a migration. And the Organizations screen's own Owner edit (PATCH api/org-accounts/{id}) is one of the
 * writes the immediate path reacts to.
 */
class CrmAssignmentMirrorOrgAccountTest extends TestCase
{
    use CrmAssignmentMirrorFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMirrorWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownMirrorWorld();
        parent::tearDown();
    }

    private function org(array $over = []): int
    {
        return $this->record('crm_organizations', $over + ['name' => 'Northwind School', 'account_type' => 'Customer', 'created_by' => 29]);
    }

    private function account(?int $org, array $over = []): int
    {
        return $this->record('g2g_org_accounts', $over + [
            'name' => 'Northwind School', 'normalized_name' => 'northwind school', 'domain' => 'northwind.test', 'lifecycle' => 'customer', 'crm_organization_id' => $org, 'created_by' => 29, 'owner_user_id' => 28,
        ], 'sub_institute_id', 'owner_user_id');
    }

    /** What the first version left on dev: an open `org_account` task with the assignment day as its date, for the account's owner. */
    private function legacyTask(int $account, int $assignee = 28, string $status = 'PENDING'): int
    {
        $taskId = (int) DB::table('task')->insertGetId([
            'task_title' => 'Look after customer: Northwind School', 'task_description' => "Lifecycle: customer\nDomain: northwind.test", 'task_date' => '2026-12-05', 'task_type' => 'Medium',
            'status' => $status, 'task_allocated' => 29, 'task_allocated_to' => $assignee, 'sub_institute_id' => $this->T, 'SYEAR' => '2025', 'created_by' => 29, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('task_links')->insert(['sub_institute_id' => $this->T, 'task_id' => $taskId, 'source_type' => 'org_account', 'source_id' => $account, 'created_by' => 29, 'created_at' => now(), 'updated_at' => now()]);

        return $taskId;
    }

    private function legacyLink(int $account): ?object
    {
        return $this->linkFor('org_account', $account);
    }

    // ── folding the old links into the one responsibility ───────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_old_org_account_task_is_re_pointed_so_the_same_task_carries_on_and_no_second_one_is_made(): void
    {
        $org = $this->org();
        $account = $this->account($org, ['owner_user_id' => 35]);
        $taskId = $this->legacyTask($account, 35);

        $result = $this->sweep(['organization']);

        $this->assertSame(1, $result['ongoing_repointed']);
        $this->assertSame(0, $result['ongoing_created'], 'a second task is not made');
        $this->assertSame(1, DB::table('task')->count());
        $this->assertNull($this->legacyLink($account), 'no old link is left');
        $link = $this->linkFor('organization', $org);
        $this->assertSame($taskId, (int) $link->task_id, 'the SAME task');
        $task = $this->taskFor('organization', $org);
        $this->assertSame('Look after customer: Northwind School', $task->task_title);
        $this->assertNull($task->task_date, 'the assignment day the first version gave it is taken off');
        $this->assertSame(35, (int) $task->task_allocated_to);
        $this->assertSame('2025', $task->SYEAR);
    }

    public function test_the_re_point_follows_the_owner_the_organization_now_has_not_the_one_the_old_task_had(): void
    {
        $org = $this->org(['assigned_to' => 29]);
        $account = $this->account($org, ['owner_user_id' => null]);   // the 360 owner was cleared since: the CRM "Assigned to" is the answer
        $this->legacyTask($account, 28);

        $this->sweep(['organization']);

        $this->assertSame(29, (int) $this->taskFor('organization', $org)->task_allocated_to);
        $this->assertSame(1, DB::table('task')->count());
    }

    public function test_the_step_is_idempotent(): void
    {
        $org = $this->org();
        $account = $this->account($org);
        $this->legacyTask($account);
        $this->sweep(['organization']);
        $snapshot = [DB::table('task')->get()->all(), DB::table('task_links')->get()->all()];

        $again = $this->sweep(['organization']);

        $this->assertSame(0, $again['ongoing_repointed']);
        $this->assertSame(0, $again['types']['organization']['updated']);
        $this->assertEquals($snapshot, [DB::table('task')->get()->all(), DB::table('task_links')->get()->all()]);
    }

    public function test_when_the_organization_already_has_its_responsibility_the_old_task_is_a_duplicate_and_ends(): void
    {
        $org = $this->org();
        $account = $this->account($org);
        $this->sweep(['organization']);                                // the organization's own responsibility exists
        $kept = $this->taskFor('organization', $org);
        $duplicate = $this->legacyTask($account);

        $dry = $this->sweep(['organization'], apply: false);
        $this->assertSame(1, $dry['ongoing_ended']);
        $this->assertSame('PENDING', DB::table('task')->where('id', $duplicate)->value('status'), 'a dry run wrote nothing');

        $result = $this->sweep(['organization']);

        $this->assertSame(1, $result['ongoing_ended']);
        $this->assertSame(0, $result['ongoing_repointed']);
        $this->assertSame('COMPLETED', DB::table('task')->where('id', $duplicate)->value('status'));
        $this->assertNotNull($this->legacyLink($account)->source_completed_at, 'marked as ended by the mirror');
        $this->assertEquals($kept, $this->taskFor('organization', $org), 'the organization\'s own task is untouched');
        $this->assertSame(0, $this->sweep(['organization'])['ongoing_ended'], 'once');
    }

    public function test_an_old_task_of_an_account_with_no_crm_organization_ends_because_it_is_not_a_customer_yet(): void
    {
        $prospect = $this->account(null, ['lifecycle' => 'discovered']);
        $deletedOrg = $this->org(['deleted_at' => now()]);
        $orphan = $this->account($deletedOrg);
        $this->legacyTask($prospect);
        $this->legacyTask($orphan);

        $result = $this->sweep(['organization']);

        $this->assertSame(2, $result['ongoing_ended']);
        $this->assertSame(0, DB::table('task')->where('status', '<>', 'COMPLETED')->count());
        $this->assertNull($this->linkFor('organization', $deletedOrg), 'a deleted organization gets no responsibility');
    }

    public function test_a_dry_run_says_what_the_apply_does_and_writes_nothing(): void
    {
        $org = $this->org();
        $account = $this->account($org, ['owner_user_id' => 35]);
        $this->legacyTask($account, 28);
        $other = $this->org(['name' => 'Fresh Co']);
        $before = [DB::table('task')->get()->all(), DB::table('task_links')->get()->all()];

        $dry = $this->sweep(['organization'], apply: false);

        $this->assertEquals($before, [DB::table('task')->get()->all(), DB::table('task_links')->get()->all()], 'nothing was written');
        $applied = $this->sweep(['organization']);
        $this->assertSame($dry['types'], $applied['types']);
        $this->assertSame(1, $applied['ongoing_repointed']);
        $this->assertSame(1, $applied['ongoing_moved'], 'the old task moves to the 360 owner');
        $this->assertSame(1, $applied['ongoing_created'], 'Fresh Co');
        $this->assertNotNull($this->taskFor('organization', $other));
    }

    public function test_another_organisations_old_links_are_never_touched(): void
    {
        $org = $this->org(['sub_institute_id' => $this->OTHER, 'assigned_to' => 90, 'created_by' => 90]);
        $account = $this->account($org, ['sub_institute_id' => $this->OTHER, 'owner_user_id' => 90, 'created_by' => 90]);
        DB::table('task')->insert(['id' => 500, 'task_title' => 'x', 'task_date' => '2026-12-05', 'status' => 'PENDING', 'task_allocated' => 90, 'task_allocated_to' => 90, 'sub_institute_id' => $this->OTHER,
            'SYEAR' => '2026', 'created_by' => 90, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('task_links')->insert(['sub_institute_id' => $this->OTHER, 'task_id' => 500, 'source_type' => 'org_account', 'source_id' => $account, 'created_by' => 90, 'created_at' => now(), 'updated_at' => now()]);

        $this->sweep(['organization']);

        $this->assertSame('org_account', DB::table('task_links')->where('task_id', 500)->value('source_type'), 'a run for tenant 6 does not fold tenant 7\'s links');
        $this->assertSame('2026-12-05', DB::table('task')->where('id', 500)->value('task_date'));
    }

    public function test_the_command_finds_an_organisation_whose_only_work_is_an_old_link(): void
    {
        $org = $this->org(['updated_at' => '2026-11-01 09:00:00', 'assigned_to' => 28]);
        $account = $this->account($org, ['updated_at' => '2026-11-01 09:00:00']);
        $this->legacyTask($account);

        $this->artisan('tasks:sync-crm-assignments', ['--apply' => true])->assertExitCode(0);

        $this->assertNotNull($this->linkFor('organization', $org), 'nothing was edited in the last day, yet the old link was folded in');
        $this->assertNull($this->legacyLink($account));
    }

    // ── the Organizations screen's own Owner edit ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_owner_edit_of_the_organizations_screen_reaches_the_task_in_the_same_request_even_though_only_the_account_changed(): void
    {
        Schema::create('personal_access_tokens', function (Blueprint $t) {
            $t->id();
            $t->morphs('tokenable');
            $t->text('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
        $token = tbluserModel::find(28)->createToken('t')->plainTextToken;
        $org = $this->org(['updated_at' => '2026-12-01 09:00:00']);
        $account = $this->account($org, ['owner_user_id' => 28, 'updated_at' => '2026-12-01 09:00:00']);
        $this->sweep(['organization']);
        $this->assertSame(28, (int) $this->taskFor('organization', $org)->task_allocated_to);

        // Exactly what PATCH api/org-accounts/{id} does to the row (the ACCOUNT, not the CRM organization), then the middleware runs after the successful response.
        $request = Request::create('/api/org-accounts/' . $account, 'PATCH');
        $request->headers->set('Authorization', 'Bearer ' . $token);
        $response = (new MirrorCrmAssignments())->handle($request, function () use ($account) {
            DB::table('g2g_org_accounts')->where('id', $account)->update(['owner_user_id' => 35, 'updated_at' => now()]);

            return new Response('', 200);
        });
        (new MirrorCrmAssignments())->terminate($request, $response);

        $this->assertSame(35, (int) $this->taskFor('organization', $org)->task_allocated_to, 'the person picked as Owner already has the responsibility');
        $this->assertSame(1, DB::table('task')->count());
    }

    public function test_the_real_route_of_the_owner_edit_is_under_the_listed_path(): void
    {
        $route = collect(Route::getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === 'api/org-accounts/{id}' && in_array('PATCH', $r->methods(), true));

        $this->assertNotNull($route, 'PATCH api/org-accounts/{id} exists (routes/org_accounts.php)');
        $this->assertContains('api', $route->gatherMiddleware(), 'it runs in the api group, where the mirror middleware is registered');
        $this->assertTrue(Request::create('/api/org-accounts/5', 'PATCH')->is('api/org-accounts/*'));
    }

    public function test_the_task_of_a_customer_opens_the_crm_organization_page(): void
    {
        $org = $this->org();
        $this->sweep(['organization']);
        $task = $this->taskFor('organization', $org);

        $this->assertSame("/module/crm/marketing/organizations/{$org}", app(LinkedTaskService::class)->describe($this->T, (int) $task->id)['url'], 'the page that holds the Organization 360 view');
    }
}
