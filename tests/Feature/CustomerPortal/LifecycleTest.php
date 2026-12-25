<?php

namespace Tests\Feature\CustomerPortal;

use App\Domain\Crm\Sales\OpportunityWon;
use App\Domain\CustomerPortal\CustomerView;
use App\Domain\CustomerPortal\TicketConversation;
use App\Models\auth\tbluserModel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The lifecycle half of the Customer Portal (docs/customer-portal/CONTRACT.md sections 3, 4.1, 4.2 and 6): the purchase rule, starting an implementation,
 * what a customer may see, and replies on a ticket. The base tables are built here (SQLite, only the columns read); the new tables and columns come from the
 * real 2027_02_01 migrations. Organisation (tenant) 1 is under test and tenant 2 must never show through. Every name is invented.
 */
class LifecycleTest extends TestCase
{
    private const T = 1;

    private const OTHER = 2;

    /** Profile ids no other test uses: role readers cache per profile for the life of the process. */
    private const STAFF = 98101;

    private const NO_RIGHTS = 98102;

    private const OTHER_STAFF = 98103;

    private const VIEWER = 98104;

    private int $owner;

    private int $noRights;

    private int $outsider;

    private int $orgA;

    private int $orgB;

    private int $product;

    private int $otherProduct;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-02-01 09:00:00');
        Cache::flush();
        config(['documents.disk' => 'local', 'task_links.enabled' => false]);
        Storage::fake('local');
        $this->buildWorld();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── the purchase rule ────────────────────────────────────────────────────────

    public function test_a_won_deal_records_the_product_once_and_fills_only_empty_organisations(): void
    {
        [$deal, $docs] = $this->wonDeal();

        $this->assertNotNull(OpportunityWon::apply(self::T, $deal, $this->owner));

        $row = DB::table('crm_customer_products')->sole();
        $this->assertSame([$this->orgA, $this->product, $deal, 'not_started', $this->owner, '2027-02-01'], [
            $row->organization_id, $row->product_master_id, $row->opportunity_id, $row->status, $row->owner_id, $row->purchased_on,
        ]);
        $this->assertSame([$this->orgA, $this->orgB], $this->organisationsOf('crm_quotes', [$docs['quote'], $docs['quoteOfB']]));
        $this->assertSame([$this->orgA, $this->orgA], $this->organisationsOf('crm_sales_orders', [$docs['orderByQuote'], $docs['orderByDeal']]));
        $this->assertSame([$this->orgA, $this->orgB], $this->organisationsOf('crm_invoices', [$docs['invoice'], $docs['invoiceOfB']]));
        $this->assertSame([null], $this->organisationsOf('crm_quotes', [$docs['otherTenantQuote']]));

        OpportunityWon::apply(self::T, $deal, $this->owner);
        $this->assertSame(1, DB::table('crm_customer_products')->count(), 'safe to repeat');

        DB::table('crm_customer_products')->update(['deleted_at' => now()]);
        OpportunityWon::apply(self::T, $deal, $this->owner);
        $this->assertSame(1, DB::table('crm_customer_products')->count(), 'a removed one is not made again');
    }

    public function test_a_failure_in_the_purchase_rule_is_undone_as_one_and_never_undoes_the_win(): void
    {
        [$deal, $docs] = $this->wonDeal();
        $person = $this->insert('crm_contacts', ['first_name' => 'Cora', 'sub_institute_id' => self::T]);
        $this->insert('crm_opportunity_contacts', ['opportunity_id' => $deal, 'contact_id' => $person]);
        // The last thing the rule writes fails, after the product row and the quote were written.
        DB::statement("CREATE TRIGGER fail_invoice BEFORE UPDATE ON crm_invoices BEGIN SELECT RAISE(ABORT, 'boom'); END");

        $done = OpportunityWon::apply(self::T, $deal, $this->owner);

        $this->assertNotNull($done, 'the conversion answers as before');
        $this->assertSame($this->orgA, DB::table('crm_contacts')->where('id', $person)->value('organization_id'), 'what the win did before the rule stays');
        $this->assertSame(0, DB::table('crm_customer_products')->count(), 'no half of the purchase is left');
        $this->assertSame([null], $this->organisationsOf('crm_quotes', [$docs['quote']]));
    }

    public function test_a_won_deal_marks_the_organisations_gtm_account_a_customer_once(): void
    {
        DB::statement('CREATE TABLE gtm_accounts (id INTEGER PRIMARY KEY AUTOINCREMENT, sub_institute_id, name, stage, crm_organization_id, deleted_at, created_at, updated_at)');
        DB::statement('CREATE TABLE gtm_activities (id INTEGER PRIMARY KEY AUTOINCREMENT, sub_institute_id, account_id, deal_id, type, subject, occurred_at, user_id, created_at, updated_at)');
        $mine = $this->insert('gtm_accounts', ['sub_institute_id' => self::T, 'stage' => 'prospect', 'crm_organization_id' => $this->orgA]);
        $another = $this->insert('gtm_accounts', ['sub_institute_id' => self::T, 'stage' => 'prospect', 'crm_organization_id' => $this->orgB]);
        $foreign = $this->insert('gtm_accounts', ['sub_institute_id' => self::OTHER, 'stage' => 'prospect', 'crm_organization_id' => $this->orgA]);
        [$deal] = $this->wonDeal();

        OpportunityWon::apply(self::T, $deal, $this->owner);
        OpportunityWon::apply(self::T, $deal, $this->owner);

        $stage = fn (int $id) => DB::table('gtm_accounts')->where('id', $id)->value('stage');
        $this->assertSame(['customer', 'prospect', 'prospect'], [$stage($mine), $stage($another), $stage($foreign)]);
        $this->assertSame(1, DB::table('gtm_activities')->where('account_id', $mine)->count(), 'noted once');
    }

    public function test_the_backfill_writes_nothing_until_apply_and_can_be_repeated(): void
    {
        [$deal] = $this->wonDeal();
        $this->insert('crm_opportunity_stage_history', ['opportunity_id' => $deal, 'to_stage' => 'Closed Won', 'created_at' => '2026-11-20 10:00:00']);

        $this->artisan('portal:backfill', ['--tenant' => self::T])->assertExitCode(0);
        $this->assertSame(0, DB::table('crm_customer_products')->count());

        $this->artisan('portal:backfill', ['--apply' => true])->assertExitCode(0);
        $this->artisan('portal:backfill', ['--apply' => true])->assertExitCode(0);
        $this->assertSame('2026-11-20', DB::table('crm_customer_products')->sole()->purchased_on);
    }

    // ── starting an implementation ───────────────────────────────────────────────

    public function test_starting_an_implementation_makes_one_project_with_its_tasks_and_items(): void
    {
        $record = $this->customerProduct();
        $headers = $this->as($this->owner);
        $body = ['startDate' => '2027-02-01', 'ownerId' => $this->owner];

        $this->postJson("/api/crm/customer-products/{$record}/start", $body, $this->as($this->noRights))->assertStatus(403);
        $this->postJson("/api/crm/customer-products/{$record}/start", $body, $this->as($this->outsider))->assertStatus(404);
        $this->assertSame(0, DB::table('task')->count());

        $started = $this->postJson("/api/crm/customer-products/{$record}/start", $body, $headers)->assertStatus(201)->json('data');

        $project = DB::table('task_management_projects')->sole();
        $this->assertSame(['implementation', 'Attendance Suite - Northwind School', $this->owner, $this->orgA, '2026', '2027-02-21'], [
            $project->category, $project->name, $project->manager_id, $project->crm_organization_id, $project->syear, $project->due_date,
        ]);
        $tasks = DB::table('task')->orderBy('id')->get();
        $this->assertCount(6, $tasks);
        $this->assertSame([$this->owner], $tasks->pluck('task_allocated_to')->unique()->values()->all());
        $this->assertSame(['2026'], $tasks->pluck('SYEAR')->unique()->values()->all());
        $this->assertSame(['2027-02-04', '2027-02-21'], [$tasks->first()->task_date, $tasks->last()->task_date], 'spread evenly, the last on the due date');
        $this->assertSame(['2027-02-01', '2027-02-05', '2027-02-09', '2027-02-12', '2027-02-15', '2027-02-19'], $tasks->pluck('planned_start_date')->all(), 'each step begins after the one before it ends');
        $this->assertSame(6, DB::table('task_management_milestones')->count());
        $this->assertSame(6, DB::table('task_management_project_tasks')->count());
        $this->assertSame(['Data', 'Users'], DB::table('crm_implementation_items')->where('needs_customer', 1)->orderBy('sort_order')->pluck('title')->all());
        $this->assertSame(['in_progress', '2027-02-21', '2027-02-21'], [$started['status'], $started['promisedDate'], $started['targetDate']]);
        $this->assertSame(['done' => 0, 'total' => 6, 'percent' => 0], $started['progress']);
        $this->assertSame('task', $started['items'][0]['stateSource']);

        $this->postJson("/api/crm/customer-products/{$record}/start", $body, $headers)->assertStatus(409);
        $this->assertSame(1, DB::table('task_management_projects')->count());
        $this->assertSame(6, DB::table('task')->count());

        // Finishing the task is finishing the step the customer sees.
        DB::table('task')->where('id', $tasks->first()->id)->update(['status' => 'COMPLETED']);
        $view = $this->getJson("/api/crm/customer-products/{$record}/customer-view", $headers)->assertOk()->json('data');
        $this->assertSame(['done' => 1, 'total' => 6, 'percent' => 17], $view['progress']);
        $this->assertSame(['Configuration', 2], [$view['nextStep']['title'], $view['waitingOnYou']]);
        $this->assertSame(['2027-02-01', '2027-02-05'], [$view['steps'][0]['startDate'], $view['steps'][1]['startDate']], 'the window the customer is drawn');
        // A date the customer is told that is before the task even starts: a date, not a bar.
        $second = DB::table('crm_implementation_items')->orderBy('sort_order')->skip(1)->value('id');
        $this->patchJson("/api/crm/implementation-items/{$second}", ['dueDate' => '2027-02-03'], $headers)->assertOk();
        $told = CustomerView::product(self::T, $this->orgA, $record)['steps'][1];
        $this->assertSame([null, '2027-02-03'], [$told['startDate'], $told['dueDate']]);

        // A later date needs a reason, tells the customer, and leaves the promise as it was.
        $this->patchJson("/api/crm/customer-products/{$record}", ['targetDate' => '2027-03-05'], $headers)->assertStatus(422);
        $this->patchJson("/api/crm/customer-products/{$record}", ['targetDate' => '2027-03-05', 'delayReason' => 'Waiting for the student list'], $headers)
            ->assertOk()->assertJsonPath('data.promisedDate', '2027-02-21')->assertJsonPath('data.updates.0.kind', 'date_change');
        $after = CustomerView::product(self::T, $this->orgA, $record);
        $this->assertSame(['Waiting for the student list', 'date_change'], [$after['delayReason'], $after['updates'][0]['kind']]);

        // The customer of a task: from the plan it cannot be edited; a loose task takes one by hand.
        $this->getJson("/api/crm/task-customer?taskId={$tasks->first()->id}", $headers)->assertOk()
            ->assertJsonPath('data.source', 'implementation')->assertJsonPath('data.editable', false);
        $this->putJson('/api/crm/task-customer', ['taskId' => $tasks->first()->id, 'organizationId' => $this->orgB], $headers)->assertStatus(422);
        $loose = $this->insert('task', ['task_title' => 'Call back', 'status' => 'PENDING', 'sub_institute_id' => self::T]);
        $this->putJson('/api/crm/task-customer', ['taskId' => $loose, 'organizationId' => $this->orgB], $headers)->assertOk()
            ->assertJsonPath('data.source', 'manual')->assertJsonPath('data.organizationName', 'Lakeside College');

        // A product's own projects: the customer's implementation is not one of them.
        $this->postJson('/api/crm/product-projects', ['productId' => $this->product, 'projectId' => $project->id], $headers)->assertStatus(422);
        $build = $this->insert('task_management_projects', ['code' => 'PRJ-B', 'name' => 'Attendance roadmap', 'sub_institute_id' => self::T]);
        $this->postJson('/api/crm/product-projects', ['productId' => $this->product, 'projectId' => $build], $headers)->assertStatus(201);
        $this->postJson('/api/crm/product-projects', ['productId' => $this->product, 'projectId' => $build], $headers)->assertStatus(200);
        $this->getJson("/api/crm/product-projects?productId={$this->product}", $headers)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/crm/product-projects?projectId={$project->id}", $headers)->assertOk()->assertJsonPath('data.implementation.customerProductId', (string) $record);
    }

    public function test_staff_plan_a_product_add_it_by_hand_track_its_items_and_write_updates(): void
    {
        $headers = $this->as($this->owner);

        // The product's own plan replaces the built-in one.
        $steps = "/api/crm/products/{$this->product}/implementation-steps";
        $this->getJson($steps, $headers)->assertOk()->assertJsonPath('data.isDefault', true)->assertJsonCount(6, 'data.steps');
        $this->putJson($steps, ['steps' => [['title' => 'Import records', 'needsCustomer' => true, 'offsetDays' => 2]]], $headers)->assertOk()
            ->assertJsonPath('data.isDefault', false)->assertJsonPath('data.steps.0.title', 'Import records');

        $added = $this->postJson('/api/crm/customer-products', ['organizationId' => $this->orgA, 'productId' => $this->product], $headers)->assertStatus(201)
            ->assertJsonPath('data.status', 'not_started')->assertJsonPath('data.purchasedOn', '2027-02-01')->json('data.id');
        $this->getJson("/api/crm/customer-products?organizationId={$this->orgA}", $headers)->assertOk()->assertJsonPath('data.pagination.total', 1);
        $this->getJson("/api/crm/customer-products/{$added}", $this->as($this->outsider))->assertStatus(404);

        // An item with a new task follows that task; one without keeps its own state.
        $items = "/api/crm/customer-products/{$added}/items";
        $this->postJson($items, ['title' => 'Send the logo', 'createTask' => ['assigneeId' => $this->owner, 'dueDate' => '2027-02-10']], $headers)->assertStatus(201)
            ->assertJsonPath('data.items.0.stateSource', 'task')->assertJsonPath('data.items.0.dueDate', '2027-02-10')->assertJsonPath('data.items.0.customerVisible', false);
        $manual = $this->postJson($items, ['title' => 'Sign the form', 'needsCustomer' => true, 'customerVisible' => true], $headers)->assertStatus(201)
            ->assertJsonPath('data.items.1.kind', 'action')->assertJsonPath('data.waitingOnCustomer', 1)->json('data.items.1.id');
        $withTask = DB::table('crm_implementation_items')->whereNotNull('task_id')->value('id');
        $this->patchJson("/api/crm/implementation-items/{$withTask}", ['state' => 'done'], $headers)->assertStatus(422);
        $this->patchJson("/api/crm/implementation-items/{$manual}", ['state' => 'done'], $headers)->assertOk()->assertJsonPath('data.items.1.doneOn', '2027-02-01');
        $this->deleteJson("/api/crm/implementation-items/{$manual}", [], $headers)->assertOk()->assertJsonCount(1, 'data.items');

        // Starting uses the product's plan and keeps what was added by hand.
        $this->postJson("/api/crm/customer-products/{$added}/start", ['startDate' => '2027-02-01', 'ownerId' => $this->owner, 'durationDays' => 10], $headers)->assertStatus(201)
            ->assertJsonCount(2, 'data.items')->assertJsonPath('data.targetDate', '2027-02-11');
        $project = DB::table('task_management_projects')->value('id');
        $extra = $this->insert('task', ['task_title' => 'Extra work', 'status' => 'PENDING', 'sub_institute_id' => self::T]);
        $this->insert('task_management_project_tasks', ['project_id' => $project, 'task_id' => $extra]);
        $this->getJson("/api/crm/customer-products/{$added}/unlisted-tasks", $headers)->assertOk()->assertJsonPath('data.0.title', 'Extra work')->assertJsonCount(1, 'data');
        $this->postJson($items, ['title' => 'Extra', 'taskId' => $extra], $headers)->assertStatus(201)->assertJsonCount(3, 'data.items');
        $this->postJson($items, ['title' => 'Extra again', 'taskId' => $extra], $headers)->assertStatus(422);

        // A draft is not the customer's until published.
        $updates = "/api/crm/organizations/{$this->orgA}/customer-updates";
        $update = $this->postJson($updates, ['title' => 'Data received', 'body' => 'Thank you.', 'publish' => false, 'customerProductId' => (int) $added], $headers)
            ->assertStatus(201)->assertJsonPath('data.publishedAt', null)->json('data.id');
        $this->assertSame([], CustomerView::updates(self::T, $this->orgA));
        $this->patchJson("/api/crm/customer-updates/{$update}", ['publish' => true], $headers)->assertOk();
        $this->assertSame(['Data received'], array_column(CustomerView::updates(self::T, $this->orgA), 'title'));
        $this->getJson($updates, $headers)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson($updates, $this->as($this->outsider))->assertStatus(404);
        $this->deleteJson("/api/crm/customer-updates/{$update}", [], $headers)->assertOk();
        $this->assertSame([], CustomerView::updates(self::T, $this->orgA));

        $this->patchJson("/api/crm/customer-products/{$added}", ['status' => 'live'], $headers)->assertOk()->assertJsonPath('data.wentLiveOn', '2027-02-01');
        $this->deleteJson("/api/crm/customer-products/{$added}", [], $headers)->assertOk();
        $this->getJson("/api/crm/customer-products/{$added}", $headers)->assertStatus(404);
    }

    // ── what a customer sees ─────────────────────────────────────────────────────

    public function test_a_person_who_may_only_view_organisations_sets_the_customer_on_their_own_tasks_only(): void
    {
        $menu = DB::table('tblmenumaster_g2g')->where('access_link', '/module/crm/support/organizations')->value('id');
        $this->insert('tblgroupwise_rights_g2g', ['menu_id' => $menu, 'profile_id' => self::VIEWER, 'sub_institute_id' => self::T, 'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0]);
        $viewer = $this->insert('tbluser', ['first_name' => 'Vik', 'last_name' => 'Viewer', 'sub_institute_id' => self::T, 'user_profile_id' => self::VIEWER]);
        $headers = $this->as($viewer);
        $own = $this->insert('task', ['task_title' => 'My call', 'status' => 'PENDING', 'task_allocated_to' => $viewer, 'created_by' => $viewer, 'sub_institute_id' => self::T]);
        $theirs = $this->insert('task', ['task_title' => 'Their call', 'status' => 'PENDING', 'task_allocated_to' => $this->owner, 'created_by' => $this->owner, 'sub_institute_id' => self::T]);

        $this->putJson('/api/crm/task-customer', ['taskId' => $own, 'organizationId' => $this->orgA], $headers)->assertOk()->assertJsonPath('data.editable', true);
        $this->putJson('/api/crm/task-customer', ['taskId' => $theirs, 'organizationId' => $this->orgA], $headers)->assertStatus(403);
        $this->getJson("/api/crm/task-customer?taskId={$theirs}", $headers)->assertOk()->assertJsonPath('data.editable', false);
        $this->assertSame([$own], DB::table('crm_task_customers')->pluck('task_id')->all());

        $this->putJson('/api/crm/task-customer', ['taskId' => $theirs, 'organizationId' => $this->orgA], $this->as($this->noRights))->assertStatus(403);
        $this->putJson('/api/crm/task-customer', ['taskId' => $own, 'organizationId' => $this->orgA], $this->as($this->outsider))->assertStatus(404);
    }

    public function test_a_customer_sees_only_what_is_published_to_their_own_organisation(): void
    {
        $mine = $this->customerProduct([
            'status' => 'in_progress', 'owner_id' => $this->owner, 'notes' => 'INTERNAL note', 'promised_date' => '2027-02-20', 'target_date' => '2027-02-20', 'delay_reason' => 'INTERNAL leftover',
        ]);
        $hidden = $this->customerProduct(['portal_visible' => 0]);
        $theirs = $this->customerProduct(['organization_id' => $this->orgB]);
        // Bad data on purpose: another tenant's row that carries this organisation's id.
        $foreign = $this->customerProduct(['sub_institute_id' => self::OTHER, 'product_master_id' => $this->otherProduct]);

        $task = $this->insert('task', ['task_title' => 'INTERNAL task', 'status' => 'IN-PROGRESS', 'task_date' => '2027-02-10', 'planned_start_date' => '2027-02-02', 'task_allocated_to' => $this->owner, 'sub_institute_id' => self::T]);
        $item = ['sub_institute_id' => self::T, 'customer_product_id' => $mine];
        $this->insert('crm_implementation_items', $item + ['title' => 'INTERNAL name', 'customer_label' => 'Your data', 'task_id' => $task, 'customer_visible' => 1, 'needs_customer' => 1, 'sort_order' => 1]);
        $this->insert('crm_implementation_items', $item + ['title' => 'INTERNAL review', 'customer_visible' => 0, 'needs_customer' => 1, 'sort_order' => 2]);

        $this->update('Kick-off done', $mine);
        $this->update('Welcome', null);
        $this->update('INTERNAL draft', $mine, ['published_at' => null]);
        $this->update('INTERNAL removed', $mine, ['deleted_at' => now()]);
        $this->update('INTERNAL about a hidden product', $hidden);
        $this->update('INTERNAL for the other organisation', $theirs, ['organization_id' => $this->orgB]);
        $this->update('INTERNAL other tenant', null, ['sub_institute_id' => self::OTHER]);

        $this->assertSame([(string) $mine], array_column(CustomerView::products(self::T, $this->orgA), 'id'));
        foreach ([[self::T, $this->orgA, $hidden], [self::T, $this->orgA, $theirs], [self::T, $this->orgA, $foreign], [self::T, $this->orgB, $mine], [self::OTHER, $this->orgA, $mine]] as [$tenant, $org, $id]) {
            $this->assertNull(CustomerView::product($tenant, $org, $id));
        }

        $detail = CustomerView::product(self::T, $this->orgA, $mine);
        $this->assertSame([
            'id', 'productName', 'status', 'statusLabel', 'purchasedOn', 'startDate', 'promisedDate', 'targetDate', 'wentLiveOn', 'delayReason', 'progress', 'nextStep', 'waitingOnYou', 'latestUpdate',
            'steps', 'updates',
        ], array_keys($detail));
        $this->assertSame([['id', 'title', 'note', 'state', 'startDate', 'dueDate', 'doneOn', 'needsYou']], array_map('array_keys', $detail['steps']));
        $this->assertSame(['Your data', 'in_progress', '2027-02-02', '2027-02-10', true], [$detail['steps'][0]['title'], $detail['steps'][0]['state'], $detail['steps'][0]['startDate'], $detail['steps'][0]['dueDate'], $detail['steps'][0]['needsYou']]);
        $this->assertNull($detail['delayReason'], 'a reason is only said while the date is later than promised');
        $titles = array_column(CustomerView::updates(self::T, $this->orgA), 'title');
        sort($titles);
        $this->assertSame(['Kick-off done', 'Welcome'], $titles);
        $this->assertSame(['Kick-off done'], array_column($detail['updates'], 'title'));

        $everything = json_encode([$detail, CustomerView::products(self::T, $this->orgA), CustomerView::updates(self::T, $this->orgA)]);
        $this->assertStringNotContainsString('INTERNAL', $everything);
        $this->assertStringNotContainsString('Olivia', $everything, 'neither the owner nor the assignee is named');

        $this->getJson("/api/crm/customer-products/{$hidden}/customer-view", $this->as($this->owner))->assertStatus(404);
    }

    public function test_steps_due_the_same_day_run_together_and_the_next_one_follows_them(): void
    {
        $record = $this->customerProduct();
        $step = fn (string $title, int $day) => ['title' => $title, 'customerVisible' => true, 'needsCustomer' => false, 'offsetDays' => $day];
        $this->postJson("/api/crm/customer-products/{$record}/start", [
            'startDate' => '2027-02-01', 'ownerId' => $this->owner, 'durationDays' => 20, 'steps' => [$step('A', 5), $step('B', 5), $step('C', 12)],
        ], $this->as($this->owner))->assertStatus(201);

        $this->assertSame(['2027-02-01', '2027-02-01', '2027-02-07'], DB::table('task')->orderBy('id')->pluck('planned_start_date')->all());
    }

    // ── ticket replies ───────────────────────────────────────────────────────────

    public function test_ticket_replies_are_internal_unless_said_and_only_a_customer_reply_answers_a_portal_ticket(): void
    {
        $headers = $this->as($this->owner);
        $portal = $this->ticket(['source' => 'portal', 'portal_visible' => 1]);
        $phone = $this->ticket();
        $answered = fn (int $id) => DB::table('crm_tickets')->where('id', $id)->value('first_response_at');

        $this->postJson("/api/crm/tickets/{$portal}/comments", ['comment' => 'Checking the logs'], $headers)->assertStatus(201)
            ->assertJsonPath('data.visibility', 'internal')->assertJsonPath('data.authorType', 'staff')->assertJsonPath('data.authorName', 'Olivia Owner');
        $this->assertNull($answered($portal), 'an internal note answers nobody');
        $this->postJson("/api/crm/tickets/{$portal}/comments", ['comment' => 'We are on it', 'visibility' => 'customer'], $headers)->assertStatus(201);
        $this->assertNotNull($answered($portal));

        $this->postJson("/api/crm/tickets/{$phone}/comments", ['comment' => 'Hello', 'visibility' => 'customer'], $headers)->assertStatus(422);
        $this->assertSame(0, DB::table('crm_ticket_comments')->where('ticket_id', $phone)->count());
        $this->postJson("/api/crm/tickets/{$phone}/comments", ['comment' => 'Called them'], $headers)->assertStatus(201);
        $this->assertNotNull($answered($phone), 'other tickets keep the old rule: any comment');

        // Showing it to the customer: the product has to be that organisation's.
        $mine = $this->customerProduct();
        $theirs = $this->customerProduct(['organization_id' => $this->orgB]);
        $this->patchJson("/api/crm/tickets/{$phone}/portal", ['customerProductId' => $theirs], $headers)->assertStatus(422);
        $this->patchJson("/api/crm/tickets/{$phone}/portal", ['portalVisible' => true, 'customerProductId' => $mine], $headers)->assertOk()
            ->assertJsonPath('data.portalVisible', true)->assertJsonPath('data.customerProductName', 'Attendance Suite');

        $file = fn (string $name) => UploadedFile::fake()->create($name, 12, 'application/pdf');
        $this->post("/api/crm/tickets/{$phone}/comments", ['comment' => 'The steps', 'visibility' => 'customer', 'files' => [$file('steps.pdf')]], $headers)
            ->assertStatus(201)->assertJsonPath('data.files.0.name', 'steps.pdf');
        $this->post("/api/crm/tickets/{$phone}/comments", ['comment' => 'Our notes', 'files' => [$file('notes.pdf')]], $headers)->assertStatus(201);
        $this->post("/api/crm/tickets/{$phone}/comments", ['comment' => 'A program', 'files' => [UploadedFile::fake()->create('run.exe', 4)]], $headers)->assertStatus(422);
        $this->assertSame(0, DB::table('crm_ticket_comments')->where('comment', 'A program')->count(), 'a refused file leaves no half reply');

        $this->getJson("/api/crm/tickets/{$phone}/comments", $headers)->assertOk()->assertJsonCount(3, 'data');
        $this->getJson('/api/crm/tickets?source=portal', $headers)->assertOk()->assertJsonPath('data.pagination.total', 1)->assertJsonPath('data.items.0.id', (string) $portal);

        $internal = DB::table('crm_ticket_files')->where('file_name', 'notes.pdf')->value('id');
        $this->assertSame(['steps.pdf'], array_column(TicketConversation::filesFor(self::T, $phone, true), 'name'));
        $this->assertSame(['steps.pdf', 'notes.pdf'], array_column(TicketConversation::filesFor(self::T, $phone, false), 'name'));
        $this->assertNull(TicketConversation::find(self::T, $phone, $internal, true));

        $download = $this->get("/api/crm/tickets/{$phone}/files/{$internal}", $headers)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('attachment', (string) $download->headers->get('Content-Disposition'));
        $this->get("/api/crm/tickets/{$phone}/files/{$internal}", $this->as($this->outsider))->assertStatus(404);

        // Moved to another organisation, it is hidden again until somebody shows it to that one.
        $this->putJson("/api/crm/tickets/{$phone}", ['organizationId' => $this->orgB], $headers)->assertOk()
            ->assertJsonPath('data.portalVisible', false)->assertJsonPath('data.customerProductId', null);
    }

    // ── FAQ ──────────────────────────────────────────────────────────────────────

    public function test_a_faq_is_shown_in_the_portal_only_when_ticked_and_only_for_an_own_product(): void
    {
        $headers = $this->as($this->owner);
        $body = ['question' => 'How do I add a student?', 'answer' => 'Open Students.'];

        $this->postJson('/api/crm/faqs', $body, $headers)->assertStatus(201)->assertJsonPath('data.portalVisible', false);
        $id = $this->postJson('/api/crm/faqs', $body + ['portalVisible' => true, 'productMasterId' => $this->product], $headers)->assertStatus(201)
            ->assertJsonPath('data.portalVisible', true)->assertJsonPath('data.productMasterName', 'Attendance Suite')->json('data.id');
        $this->putJson("/api/crm/faqs/{$id}", ['productMasterId' => $this->otherProduct], $headers)->assertStatus(422);
        $this->putJson("/api/crm/faqs/{$id}", ['answer' => 'Open Students, then Add.'], $headers)->assertOk()->assertJsonPath('data.portalVisible', true);
    }

    // ── the world ────────────────────────────────────────────────────────────────

    private function buildWorld(): void
    {
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', array_map(fn ($p) => (string) $p, $parts)), -1);

        // Columns without a type keep the PHP type they are given.
        $stamps = 'created_at, updated_at';
        foreach ([
            'personal_access_tokens' => "tokenable_type, tokenable_id, name, token, abilities, last_used_at, expires_at, {$stamps}",
            'tbluser' => 'user_name, first_name, middle_name, last_name, sub_institute_id, user_profile_id, status DEFAULT 1, deleted_at',
            'tbluserprofilemaster' => 'name, role_key, sub_institute_id',
            'tenant_setting' => 'sub_institute_id, setting_key, setting_value',
            'g2g_event' => 'event_uuid, type, sub_institute_id, entity_type, entity_id, actor_id, acting_for_id, payload, metadata, correlation_id, causation_id, idempotency_key, occurred_at, recorded_at',
            'tblmenumaster_g2g' => 'access_link, parent_id, status DEFAULT 1, sub_institute_id, deleted_at',
            'tblgroupwise_rights_g2g' => 'menu_id, profile_id, sub_institute_id, can_view, can_add, can_edit, can_delete',
            'academic_year' => 'sub_institute_id, syear, start_date, end_date, deleted_at',
            'g2g_product_master' => 'sub_institute_id, name, status DEFAULT \'active\'',
            'crm_organizations' => "name, sub_institute_id, deleted_at, {$stamps}",
            'crm_contacts' => 'first_name, last_name, organization_id, sub_institute_id, updated_at, deleted_at',
            'crm_opportunities' => "name, organization_id, sales_stage, assigned_to, created_by, product_master_id, closing_date, sub_institute_id, deleted_at, {$stamps}",
            'crm_opportunity_contacts' => 'opportunity_id, contact_id',
            'crm_opportunity_stage_history' => 'opportunity_id, from_stage, to_stage, created_at',
            'crm_quotes' => 'sub_institute_id, opportunity_id, organization_id, updated_at, deleted_at',
            'crm_sales_orders' => 'sub_institute_id, opportunity_id, quote_id, organization_id, updated_at, deleted_at',
            'crm_invoices' => 'sub_institute_id, sales_order_id, organization_id, updated_at, deleted_at',
            'crm_tickets' => "legacy_id, sub_institute_id, ticket_no, title, organization_id, contact_id, product_id, asset_id, service_contract_id, status DEFAULT 'Open', priority, severity, category, description, solution, hours, days, first_response_at, sla_escalated_at, assigned_to, created_by, updated_by, deleted_by, deleted_at, {$stamps}",
            'crm_ticket_comments' => "ticket_id, sub_institute_id, comment, created_by, {$stamps}",
            'crm_ticket_status_history' => 'ticket_id, from_status, to_status, changed_by, created_at',
            'crm_sla_policies' => 'sub_institute_id, priority, response_hours',
            'crm_products' => 'name, sub_institute_id, deleted_at',
            'crm_assets' => 'asset_name, sub_institute_id, deleted_at',
            'crm_service_contracts' => 'contract_no, sub_institute_id, deleted_at',
            'crm_faqs' => "legacy_id, faq_no, question, answer, category, status, product_id, assigned_to, sub_institute_id, created_by, updated_by, deleted_by, deleted_at, {$stamps}",
            'task' => "task_title, task_description, task_date, planned_start_date, task_type, kra, kpa, task_allocated, task_allocated_to, status, sub_institute_id, SYEAR, created_by, deleted_at, {$stamps}",
            'task_management_idempotency_keys' => 'sub_institute_id, idempotency_key, task_id, created_at',
            'task_management_projects' => "code, name, category, description, manager_id, priority, status, start_date, due_date, client_name, crm_organization_id, crm_opportunity_id, regulatory_flags, sub_institute_id, syear, created_by, {$stamps}",
            'task_management_project_members' => "project_id, user_id, role, created_by, {$stamps}",
            'task_management_workstreams' => "project_id, name, owner_id, status, start_date, due_date, sort_order, created_by, {$stamps}",
            'task_management_project_tasks' => "project_id, workstream_id, task_id, created_by, {$stamps}",
            'task_management_milestones' => "project_id, workstream_id, name, target_date, status, sub_institute_id, syear, created_by, {$stamps}",
        ] as $table => $columns) {
            DB::statement("CREATE TABLE {$table} (id INTEGER PRIMARY KEY AUTOINCREMENT, {$columns})");
        }
        foreach ([
            '090000_create_crm_product_projects', '090100_create_crm_customer_products', '090200_create_crm_implementation_tables', '090300_create_crm_task_customers',
            '090500_add_portal_columns_to_crm_tickets', '090600_add_portal_columns_to_crm_faqs',
        ] as $migration) {
            (require base_path("database/migrations/2027_02_01_{$migration}.php"))->up();
        }

        foreach (['/module/crm/support/organizations', '/module/crm/support/tickets', '/module/crm/support/faq', '/module/crm/sales/products'] as $link) {
            $menu = $this->insert('tblmenumaster_g2g', ['access_link' => $link]);
            foreach ([self::STAFF => self::T, self::OTHER_STAFF => self::OTHER] as $profile => $tenant) {
                $this->insert('tblgroupwise_rights_g2g', ['menu_id' => $menu, 'profile_id' => $profile, 'sub_institute_id' => $tenant, 'can_view' => 1, 'can_add' => 1, 'can_edit' => 1, 'can_delete' => 1]);
            }
        }
        $this->owner = $this->insert('tbluser', ['first_name' => 'Olivia', 'last_name' => 'Owner', 'sub_institute_id' => self::T, 'user_profile_id' => self::STAFF]);
        $this->noRights = $this->insert('tbluser', ['first_name' => 'Nora', 'last_name' => 'Nobody', 'sub_institute_id' => self::T, 'user_profile_id' => self::NO_RIGHTS]);
        $this->outsider = $this->insert('tbluser', ['first_name' => 'Omar', 'last_name' => 'Other', 'sub_institute_id' => self::OTHER, 'user_profile_id' => self::OTHER_STAFF]);
        $this->insert('academic_year', ['sub_institute_id' => self::T, 'syear' => '2026', 'start_date' => '2026-04-01', 'end_date' => '2027-03-31']);
        $this->product = $this->insert('g2g_product_master', ['sub_institute_id' => self::T, 'name' => 'Attendance Suite']);
        $this->otherProduct = $this->insert('g2g_product_master', ['sub_institute_id' => self::OTHER, 'name' => 'Another Suite']);
        $this->orgA = $this->insert('crm_organizations', ['name' => 'Northwind School', 'sub_institute_id' => self::T]);
        $this->orgB = $this->insert('crm_organizations', ['name' => 'Lakeside College', 'sub_institute_id' => self::T]);
    }

    private function insert(string $table, array $row): int
    {
        return (int) DB::table($table)->insertGetId($row);
    }

    /** @return array<string, string> */
    private function as(int $userId): array
    {
        return ['Authorization' => 'Bearer ' . tbluserModel::find($userId)->createToken('t')->plainTextToken, 'Accept' => 'application/json'];
    }

    private function customerProduct(array $over = []): int
    {
        return $this->insert('crm_customer_products', $over + [
            'sub_institute_id' => self::T, 'organization_id' => $this->orgA, 'product_master_id' => $this->product, 'status' => 'not_started', 'purchased_on' => '2027-01-15', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function update(string $title, ?int $customerProductId, array $over = []): int
    {
        return $this->insert('crm_customer_updates', $over + [
            'sub_institute_id' => self::T, 'organization_id' => $this->orgA, 'customer_product_id' => $customerProductId, 'title' => $title, 'body' => $title, 'published_at' => now(), 'created_at' => now(),
        ]);
    }

    private function ticket(array $over = []): int
    {
        return $this->insert('crm_tickets', $over + [
            'sub_institute_id' => self::T, 'ticket_no' => 'TT-' . uniqid(), 'title' => 'Cannot sign in', 'organization_id' => $this->orgA, 'status' => 'Open', 'priority' => 'Normal', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * A deal for organisation A with a product, and the documents written for it before the organisation existed (some already name organisation B).
     *
     * @return array{0: int, 1: array<string, int>}
     */
    private function wonDeal(): array
    {
        $deal = $this->insert('crm_opportunities', [
            'name' => 'Northwind - Attendance', 'organization_id' => $this->orgA, 'sales_stage' => 'Closed Won', 'assigned_to' => $this->owner, 'product_master_id' => $this->product, 'sub_institute_id' => self::T,
        ]);
        $doc = fn (string $table, array $row) => $this->insert($table, $row + ['sub_institute_id' => self::T]);

        $docs = ['quote' => $doc('crm_quotes', ['opportunity_id' => $deal]), 'quoteOfB' => $doc('crm_quotes', ['opportunity_id' => $deal, 'organization_id' => $this->orgB])];
        $docs['otherTenantQuote'] = $this->insert('crm_quotes', ['opportunity_id' => $deal, 'sub_institute_id' => self::OTHER]);
        $docs['orderByQuote'] = $doc('crm_sales_orders', ['quote_id' => $docs['quote']]);
        $docs['orderByDeal'] = $doc('crm_sales_orders', ['opportunity_id' => $deal]);
        $docs['invoice'] = $doc('crm_invoices', ['sales_order_id' => $docs['orderByQuote']]);
        $docs['invoiceOfB'] = $doc('crm_invoices', ['sales_order_id' => $docs['orderByDeal'], 'organization_id' => $this->orgB]);

        return [$deal, $docs];
    }

    /** @return list<?int> */
    private function organisationsOf(string $table, array $ids): array
    {
        return array_map(fn (int $id) => DB::table($table)->where('id', $id)->value('organization_id'), $ids);
    }
}
