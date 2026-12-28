<?php

namespace Tests\Feature;

use App\Models\auth\tbluserModel;
use App\Services\TaskManagement\LinkedTaskService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The task card of a ticket page, and the two filters of the ticket list that the Organization's Tickets tab uses (chain effort W6, 25 Dec 2026), through the REAL routes with REAL Sanctum
 * tokens and the real `platformright` middleware against the in-memory database.
 *
 * What must hold:
 *  - GET crm/tickets/{id}/task needs the ticket view right (401 / 403) and a ticket of the caller's own organisation that is not deleted (404 otherwise);
 *  - while linked tasks are off it answers `enabled: false` and nothing else (the page then draws no card);
 *  - an assigned ticket's live task is reported with its title, status, priority, due date and assignee, and NO description (that carries the ticket's own text);
 *  - `canOpen` follows the rule every task reader uses: the assignee, the person who gave the task, the assignee's manager, anyone when the task is on a project, a privileged viewer; a
 *    PRIVATE task only its assignee and a privileged viewer. A person who may not open it still sees that it exists (the ticket shows it);
 *  - `canPickUp` is the claim's own rule: the ticket is unassigned and not Closed;
 *  - the ticket list takes `customer_product_id` and `open=1` and, asked with neither, answers exactly what it did.
 *
 * Profile ids 97301-97305 are used by no other test: RoleKey caches a profile's role for the life of the process.
 */
class TicketTaskRouteTest extends TestCase
{
    private const T = 1;

    private const OTHER = 2;

    private const STAFF = 97301;

    private const OTHER_STAFF = 97302;

    private const NO_RIGHTS = 97303;

    private const ADMIN = 97304;

    private int $asha;

    private int $bela;

    private int $manager;

    private int $giver;

    private int $admin;

    private int $nobody;

    private int $outsider;

    private int $orgA;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-25 09:00:00');
        Cache::flush();
        config(['task_links.enabled' => true]);
        LinkedTaskService::forgetTableCache();
        $this->buildWorld();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        LinkedTaskService::forgetTableCache();
        parent::tearDown();
    }

    // ── the world ────────────────────────────────────────────────────────────────

    private function buildWorld(bool $portal = true): void
    {
        DB::connection()->getPdo()->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', array_map(fn ($p) => (string) $p, $parts)), -1);

        // Columns without a type keep the PHP type they are given.
        $stamps = 'created_at, updated_at';
        foreach ([
            'personal_access_tokens' => "tokenable_type, tokenable_id, name, token, abilities, last_used_at, expires_at, {$stamps}",
            'tbluser' => 'user_name, first_name, middle_name, last_name, sub_institute_id, user_profile_id, employee_id, status DEFAULT 1, deleted_at',
            'tbluserprofilemaster' => 'name, role_key, sub_institute_id',
            'tenant_setting' => 'sub_institute_id, setting_key, setting_value',
            'tblmenumaster_g2g' => 'access_link, parent_id, status DEFAULT 1, sub_institute_id, deleted_at',
            'tblgroupwise_rights_g2g' => 'menu_id, profile_id, sub_institute_id, can_view, can_add, can_edit, can_delete',
            'crm_organizations' => "name, sub_institute_id, deleted_at, {$stamps}",
            'crm_contacts' => 'first_name, last_name, organization_id, sub_institute_id, updated_at, deleted_at',
            'crm_products' => 'name, sub_institute_id, deleted_at',
            'crm_assets' => 'asset_name, sub_institute_id, deleted_at',
            'crm_service_contracts' => 'contract_no, sub_institute_id, deleted_at',
            'crm_ticket_status_history' => 'ticket_id, from_status, to_status, changed_by, created_at',
            'crm_sla_policies' => 'sub_institute_id, priority, response_hours',
            'task' => "task_title, task_description, task_date, time_start, time_end, task_type, status, status_label, task_allocated, task_allocated_to, sub_institute_id, SYEAR, visibility, created_by, deleted_at, {$stamps}",
            'task_management_project_tasks' => "project_id, workstream_id, task_id, created_by, {$stamps}",
        ] as $table => $columns) {
            DB::statement("CREATE TABLE {$table} (id INTEGER PRIMARY KEY AUTOINCREMENT, {$columns})");
        }
        $this->ticketsTable();
        if ($portal) {
            (require base_path('database/migrations/2027_02_01_090500_add_portal_columns_to_crm_tickets.php'))->up();
        }
        (require base_path('database/migrations/2027_01_10_094000_create_task_links_table.php'))->up();

        $menu = $this->insert('tblmenumaster_g2g', ['access_link' => '/module/crm/support/tickets']);
        foreach ([self::STAFF => self::T, self::OTHER_STAFF => self::OTHER, self::ADMIN => self::T] as $profile => $tenant) {
            $this->insert('tblgroupwise_rights_g2g', ['menu_id' => $menu, 'profile_id' => $profile, 'sub_institute_id' => $tenant, 'can_view' => 1, 'can_add' => 0, 'can_edit' => 0, 'can_delete' => 0]);
        }
        $this->insert('tbluserprofilemaster', ['id' => self::ADMIN, 'name' => 'Administrator', 'role_key' => 'administrator', 'sub_institute_id' => self::T]);

        $this->manager = $this->insert('tbluser', ['first_name' => 'Maya', 'last_name' => 'Manager', 'sub_institute_id' => self::T, 'user_profile_id' => self::STAFF]);
        $this->asha = $this->insert('tbluser', ['first_name' => 'Asha', 'last_name' => 'Rao', 'sub_institute_id' => self::T, 'user_profile_id' => self::STAFF, 'employee_id' => $this->manager]);
        $this->bela = $this->insert('tbluser', ['first_name' => 'Bela', 'last_name' => 'Nair', 'sub_institute_id' => self::T, 'user_profile_id' => self::STAFF]);
        $this->giver = $this->insert('tbluser', ['first_name' => 'Gita', 'last_name' => 'Giver', 'sub_institute_id' => self::T, 'user_profile_id' => self::STAFF]);
        $this->admin = $this->insert('tbluser', ['first_name' => 'Ada', 'last_name' => 'Admin', 'sub_institute_id' => self::T, 'user_profile_id' => self::ADMIN]);
        $this->nobody = $this->insert('tbluser', ['first_name' => 'Nora', 'last_name' => 'Nobody', 'sub_institute_id' => self::T, 'user_profile_id' => self::NO_RIGHTS]);
        $this->outsider = $this->insert('tbluser', ['first_name' => 'Omar', 'last_name' => 'Other', 'sub_institute_id' => self::OTHER, 'user_profile_id' => self::OTHER_STAFF]);
        $this->orgA = $this->insert('crm_organizations', ['name' => 'Northwind School', 'sub_institute_id' => self::T]);
    }

    private function ticketsTable(): void
    {
        $stamps = 'created_at, updated_at';
        DB::statement("CREATE TABLE crm_tickets (id INTEGER PRIMARY KEY AUTOINCREMENT, legacy_id, sub_institute_id, ticket_no, title, organization_id, contact_id, product_id, asset_id, service_contract_id, status DEFAULT 'Open', priority, severity, category, description, solution, hours, days, first_response_at, sla_escalated_at, assigned_to, created_by, updated_by, deleted_by, deleted_at, {$stamps})");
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

    private function ticket(array $over = []): int
    {
        return $this->insert('crm_tickets', $over + [
            'sub_institute_id' => self::T, 'ticket_no' => 'TT-' . uniqid(), 'title' => 'Cannot sign in', 'organization_id' => $this->orgA, 'status' => 'Open', 'priority' => 'High',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** The task of a ticket, made the way the mirror and the claim make it: through the one writer, so the link row is the real one. @param array<string, mixed> $fields */
    private function taskOf(int $ticket, int $assignee, int $giver, array $fields = []): int
    {
        return app(LinkedTaskService::class)->ensure(self::T, '2026', LinkedTaskService::TICKET, $ticket, $assignee, $giver, $fields + [
            'title' => '[TT] Cannot sign in', 'description' => 'SECRET-DESCRIPTION: the customer says the password reset mail never arrives.', 'priority' => 'High', 'due_date' => '2026-12-29',
        ])['task_id'];
    }

    private function card(int $ticket, int $as): \Illuminate\Testing\TestResponse
    {
        return $this->getJson("/api/crm/tickets/{$ticket}/task", $this->as($as));
    }

    // ── the card ─────────────────────────────────────────────────────────────────

    public function test_an_assigned_tickets_task_is_reported_with_who_has_it_and_without_the_description(): void
    {
        $ticket = $this->ticket(['assigned_to' => $this->asha]);
        $task = $this->taskOf($ticket, $this->asha, $this->giver);

        $response = $this->card($ticket, $this->asha)->assertOk();

        $data = $response->json('data');
        $this->assertSame(['enabled', 'task', 'canPickUp'], array_keys($data));
        $this->assertTrue($data['enabled']);
        $this->assertSame(['id', 'title', 'status', 'priority', 'due', 'assignee', 'canOpen'], array_keys($data['task']));
        $this->assertSame(['id' => $task, 'title' => '[TT] Cannot sign in', 'status' => 'PENDING', 'priority' => 'High', 'due' => '2026-12-29', 'assignee' => 'Asha Rao', 'canOpen' => true], $data['task']);
        $this->assertFalse($data['canPickUp'], 'an assigned ticket is not for picking up');
        $this->assertStringNotContainsString('SECRET-DESCRIPTION', $response->getContent(), 'the ticket page holds the ticket\'s own text; the task card never carries it');
    }

    public function test_who_may_open_the_task_follows_the_one_rule_every_task_reader_uses(): void
    {
        $ticket = $this->ticket(['assigned_to' => $this->asha]);
        $task = $this->taskOf($ticket, $this->asha, $this->giver);
        $canOpen = fn (int $viewer) => $this->card($ticket, $viewer)->assertOk()->json('data.task.canOpen');

        $this->assertTrue($canOpen($this->asha), 'the assignee');
        $this->assertTrue($canOpen($this->giver), 'the person who gave the task');
        $this->assertTrue($canOpen($this->manager), 'the assignee\'s manager');
        $this->assertTrue($canOpen($this->admin), 'a privileged viewer');
        $this->assertFalse($canOpen($this->bela), 'a stranger: the task is shown on the ticket, but opening it would answer 404');

        // On a project, anyone who may see the ticket may open it.
        DB::table('task_management_project_tasks')->insert(['project_id' => 5, 'task_id' => $task, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertTrue($canOpen($this->bela), 'a task on a project');

        // A private task: only its assignee and a privileged viewer, not even the person who gave it, not the manager, not the project.
        DB::table('task')->where('id', $task)->update(['visibility' => 'PRIVATE']);
        $this->assertTrue($canOpen($this->asha));
        $this->assertTrue($canOpen($this->admin));
        $this->assertFalse($canOpen($this->giver));
        $this->assertFalse($canOpen($this->manager));
        $this->assertFalse($canOpen($this->bela));
    }

    public function test_a_person_who_may_not_open_the_task_still_sees_what_the_ticket_shows_of_it(): void
    {
        $ticket = $this->ticket(['assigned_to' => $this->asha]);
        $this->taskOf($ticket, $this->asha, $this->giver);

        $task = $this->card($ticket, $this->bela)->assertOk()->json('data.task');

        $this->assertSame(['[TT] Cannot sign in', 'PENDING', 'Asha Rao', false], [$task['title'], $task['status'], $task['assignee'], $task['canOpen']]);
    }

    public function test_a_ticket_with_no_task_says_so_and_a_deleted_task_is_not_there(): void
    {
        $none = $this->ticket(['assigned_to' => $this->asha]);
        $this->assertNull($this->card($none, $this->asha)->assertOk()->json('data.task'));

        $deleted = $this->ticket(['assigned_to' => $this->asha]);
        $task = $this->taskOf($deleted, $this->asha, $this->giver);
        DB::table('task')->where('id', $task)->update(['deleted_at' => now()]);
        $this->assertNull($this->card($deleted, $this->asha)->assertOk()->json('data.task'), 'the link row stays after a task is deleted: the deleted task must not be reported');
    }

    public function test_the_task_of_another_organisations_ticket_is_never_reported(): void
    {
        // A link row of ANOTHER organisation that carries this ticket's number (a corrupt row) is not this ticket's task.
        $ticket = $this->ticket(['assigned_to' => $this->asha]);
        $strangers = $this->insert('task', ['task_title' => 'Not ours', 'status' => 'PENDING', 'task_allocated_to' => $this->outsider, 'sub_institute_id' => self::OTHER, 'SYEAR' => '2026']);
        DB::table('task_links')->insert(['sub_institute_id' => self::OTHER, 'task_id' => $strangers, 'source_type' => 'ticket', 'source_id' => $ticket, 'created_at' => now(), 'updated_at' => now()]);

        $this->assertNull($this->card($ticket, $this->asha)->assertOk()->json('data.task'));
    }

    // ── pick up ──────────────────────────────────────────────────────────────────

    public function test_an_unassigned_open_ticket_can_be_picked_up_and_no_other_can(): void
    {
        $canPickUp = fn (int $ticket) => $this->card($ticket, $this->bela)->assertOk()->json('data.canPickUp');

        $this->assertTrue($canPickUp($this->ticket(['assigned_to' => null, 'status' => 'Open'])));
        $this->assertTrue($canPickUp($this->ticket(['assigned_to' => null, 'status' => 'Wait For Response'])));
        $this->assertFalse($canPickUp($this->ticket(['assigned_to' => null, 'status' => 'Closed'])), 'a closed ticket has no task by design');
        $this->assertFalse($canPickUp($this->ticket(['assigned_to' => null, 'status' => 'closed'])), 'the claim compares the status without regard to case');
        $this->assertFalse($canPickUp($this->ticket(['assigned_to' => $this->asha])), 'somebody has it');
        $this->assertFalse($canPickUp($this->ticket(['assigned_to' => null, 'status' => null])), 'the claim refuses a ticket with no status (status <> Closed is not true for NULL)');
    }

    // ── switch off, rights, other organisations ──────────────────────────────────

    public function test_with_linked_tasks_switched_off_the_answer_is_enabled_false_and_nothing_else(): void
    {
        $ticket = $this->ticket(['assigned_to' => null]);
        $this->taskOf($ticket, $this->asha, $this->giver);
        config(['task_links.enabled' => false]);
        LinkedTaskService::forgetTableCache();

        $this->assertSame(['enabled' => false, 'task' => null, 'canPickUp' => false], $this->card($ticket, $this->asha)->assertOk()->json('data'), 'an unassigned open ticket, a task, and still no card');
    }

    public function test_it_needs_a_token_the_view_right_and_a_ticket_of_the_callers_own_organisation(): void
    {
        $ticket = $this->ticket(['assigned_to' => $this->asha]);

        $this->getJson("/api/crm/tickets/{$ticket}/task")->assertStatus(401);
        $this->card($ticket, $this->nobody)->assertStatus(403);
        $this->card($ticket, $this->outsider)->assertStatus(404);
        $this->card(999999, $this->asha)->assertStatus(404);
        $this->getJson("/api/crm/tickets/abc/task", $this->as($this->asha))->assertStatus(404);

        DB::table('crm_tickets')->where('id', $ticket)->update(['deleted_at' => now()]);
        $this->card($ticket, $this->asha)->assertStatus(404);
    }

    // ── the ticket list: the two additive filters ────────────────────────────────

    public function test_the_ticket_list_takes_customer_product_id_and_open_and_is_what_it_was_without_them(): void
    {
        $open5 = $this->ticket(['title' => 'Open on product 5', 'customer_product_id' => 5, 'status' => 'Open']);
        $waiting5 = $this->ticket(['title' => 'Waiting on product 5', 'customer_product_id' => 5, 'status' => 'Wait For Response']);
        $closed5 = $this->ticket(['title' => 'Closed on product 5', 'customer_product_id' => 5, 'status' => 'Closed']);
        $open6 = $this->ticket(['title' => 'Open on product 6', 'customer_product_id' => 6, 'status' => 'Open']);
        $noStatus = $this->ticket(['title' => 'No status on product 5', 'customer_product_id' => 5, 'status' => null]);
        $this->ticket(['title' => 'Of another organisation', 'customer_product_id' => 5, 'status' => 'Open', 'sub_institute_id' => self::OTHER]);
        $titles = fn (string $query) => collect($this->getJson("/api/crm/tickets?per_page=100{$query}", $this->as($this->asha))->assertOk()->json('data.items'))->pluck('title')->sort()->values()->all();

        $everything = $titles('');
        $this->assertCount(5, $everything, 'with neither filter: every ticket of the organisation, as before');
        $this->assertSame($everything, $titles('&open=0'), 'open=0 is not a filter');
        $this->assertSame(['Closed on product 5', 'No status on product 5', 'Open on product 5', 'Waiting on product 5'], $titles('&customer_product_id=5'), 'one product, every status, this organisation only');
        $this->assertSame(['No status on product 5', 'Open on product 5', 'Waiting on product 5'], $titles('&customer_product_id=5&open=1'), 'the very rule the "Open tickets" chip counts with: status empty or not Closed');
        $this->assertSame(['No status on product 5', 'Open on product 5', 'Open on product 6', 'Waiting on product 5'], $titles('&open=1'), 'open alone');
        $this->assertSame(['Open on product 6'], $titles('&customer_product_id=6'));
        $this->assertSame([], $titles('&customer_product_id=7'));
        $this->assertNotEmpty([$open5, $waiting5, $closed5, $open6, $noStatus]);
    }

    public function test_on_a_host_without_the_portal_columns_the_product_filter_finds_nothing_and_the_rest_still_works(): void
    {
        DB::statement('DROP TABLE crm_tickets');
        $this->ticketsTable();
        $this->ticket(['title' => 'Open', 'status' => 'Open']);
        $this->ticket(['title' => 'Closed', 'status' => 'Closed']);
        $titles = fn (string $query) => collect($this->getJson("/api/crm/tickets?per_page=100{$query}", $this->as($this->asha))->assertOk()->json('data.items'))->pluck('title')->sort()->values()->all();

        $this->assertSame(['Closed', 'Open'], $titles(''));
        $this->assertSame([], $titles('&customer_product_id=5'), 'a host that has no such column has no such tickets');
        $this->assertSame(['Open'], $titles('&open=1'));
    }
}
