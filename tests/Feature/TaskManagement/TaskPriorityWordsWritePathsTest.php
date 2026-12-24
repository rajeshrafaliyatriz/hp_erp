<?php

namespace Tests\Feature\TaskManagement;

use App\Domain\MasterSetup\Areas\TaskPrioritySlaArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Http\Controllers\front_desk\taskController;
use App\Http\Requests\TaskManagement\StoreTaskRequest;
use App\Models\auth\tbluserModel;
use App\Services\Dashboard\MeDashboardService;
use App\Services\TaskManagement\TaskSla;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\SupportProjects\SupportProjectsWorld;
use Tests\TestCase;

/**
 * THE WORDS OF THE FOUR LEVELS, the back end (Track 20; the owner's answers D17 and D34: "Urgent" can be called "P1", and the word shows everywhere the product prints one).
 *
 * The stored word is the KEY and a label is NEVER stored: this class takes every place a priority is WRITTEN and proves it stores the key whatever word it was handed, and every list the
 * screens read and proves it carries the word BESIDE the key without changing a field it had. Through the real routes with real Sanctum tokens (in-memory sqlite); the old Create Task
 * route is called as its controller, with a real form request. Nothing is sent: a task's push notice needs a device token and a key file, and the test people have neither.
 *
 * The organisation (1) calls Urgent "P1" and Low "Whenever" from 1 Jan 2027; today is Mon 4 Jan 2027. Another organisation (2) saved nothing.
 */
class TaskPriorityWordsWritePathsTest extends TestCase
{
    use SupportProjectsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSupportWorld(['projects' => true, 'crm' => true]);
        Carbon::setTestNow('2027-01-04 10:30:00');

        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
        foreach (['2026_08_05_100000_create_task_option_sets', '2026_11_09_090000_add_color_to_task_management_priorities', '2026_09_02_120000_create_task_management_backlog_items'] as $file) {
            (include base_path("database/migrations/{$file}.php"))->up();
        }
        // what the old Create Task route and the CSV import write besides the columns the world has
        Schema::table('task', function (Blueprint $t) {
            $t->unsignedBigInteger('jobrole_task_id')->nullable();
            $t->integer('repeat_days')->nullable();
            $t->text('taskcompletation_remarks')->nullable();
            $t->string('CREATED_IP_ADDRESS', 64)->nullable();
        });
        Schema::table('tbluser', function (Blueprint $t) {
            $t->text('allocated_standards')->nullable();
        });
        Schema::create('s_user_jobrole_task', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('jobrole_id')->nullable();
            $t->string('task', 255)->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_user_jobrole', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('jobrole')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        // the notifications, the idempotency keys and the audit log the task routes write (the real file; it skips the tables the world already has)
        (include base_path('database/migrations/2026_08_04_140000_create_task_management_support_tables.php'))->up();

        $this->say(['urgent' => 'P1', 'low' => 'Whenever']);
    }

    protected function tearDown(): void
    {
        foreach (['s_user_jobrole_task', 's_user_jobrole', 'task_management_notifications', 'task_management_idempotency_keys', 'task_management_audit_logs', 'task_management_time_entries',
            'task_management_templates', 'task_management_recurrences', 'task_management_attachment_versions', 'task_management_priorities', 'task_management_statuses', PolicyStore::TABLE] as $table) {
            Schema::dropIfExists($table);
        }
        $this->tearDownSupportWorld();
        parent::tearDown();
    }

    // ── helpers ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The organisation's version, saved the way the screen saves it (the area cleans it first), from 1 Jan 2027. `$words` is level => word; no word at all drops them.
     *
     * @param  array<string, string>  $words
     */
    private function say(array $words, int $tenant = 0): void
    {
        $levels = [];
        foreach ($words as $level => $word) {
            $levels[$level] = ['label' => $word];
        }
        $tenant = $tenant ?: $this->T;
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', $tenant)->delete();   // the test's own reset; the application never deletes a version
        (new PolicyStore())->append($tenant, TaskSla::AREA, Scope::ORGANISATION, '', Version::SET, (new TaskPrioritySlaArea())->normalise($tenant, ['work_start' => '09:00', 'work_end' => '18:00', 'levels' => $levels]), '2027-01-01', '2027-01-01', null, $this->admin);
        app(TaskSla::class)->forget();
    }

    private function customPriority(string $name, ?int $hours = null, bool $active = true, int $tenant = 0): void
    {
        DB::table('task_management_priorities')->insert(['sub_institute_id' => $tenant ?: $this->T, 'name' => $name, 'sort_order' => 50, 'sla_hours' => $hours, 'color' => null, 'active' => $active ? 1 : 0]);
    }

    /** @return array<string, mixed> */
    private function lastTask(): array
    {
        return (array) DB::table('task')->orderByDesc('id')->first();
    }

    /**
     * The old Create Task route (`POST /task`, what the modal sends) called as its controller, with a real form request: validated by `StoreTaskRequest`, the organisation read from the token.
     *
     * @param  array<string, mixed>  $fields
     */
    private function createTask(array $fields, int $as = 0, array $without = []): JsonResponse
    {
        $as = $as ?: $this->admin;
        $request = StoreTaskRequest::create('/task', 'POST', array_diff_key($fields + [
            'type' => 'API', 'sub_institute_id' => $this->T, 'syear' => $this->YEAR, 'user_id' => $as, 'manageby' => $as, 'task_title' => 'From the modal', 'formType' => 'multiUser', 'TASK_ALLOCATED_TO' => (string) $this->ann,
        ], array_flip($without)));
        $request->headers->set('Authorization', $this->as($as)['Authorization']);
        $request->setContainer($this->app)->setRedirector($this->app->make('redirect'));
        $request->validateResolved();

        return app(taskController::class)->store($request);
    }

    // ── the lists the screens read: the word beside the key ───────────────────────────────────────────────────────────────────────

    public function test_the_priority_list_carries_a_label_on_every_row_beside_the_same_fields_it_always_had(): void
    {
        $this->customPriority('Critical', 12);
        $this->customPriority('Retired', 6, false);

        $list = $this->api('GET', 'task-management/priorities', $this->admin)->assertOk()->json('data.priorities');

        $this->assertSame(['Urgent', 'High', 'Medium', 'Low', 'Critical', 'Retired'], array_column($list, 'name'), '`name` is the KEY and is exactly what it was');
        $this->assertSame(['P1', 'High', 'Medium', 'Whenever', 'Critical', 'Retired'], array_column($list, 'label'), 'the word the organisation calls it; a custom priority is its own name');
        $this->assertSame([true, true, true, true, false, false], array_column($list, 'is_system'));
        $this->assertSame([5, 10, 20, 30, 50, 50], array_column($list, 'sort_order'));
        $this->assertSame(['#7E22CE', '#EB1414', '#F59F0A', '#21C45D'], array_slice(array_column($list, 'color'), 0, 4));

        // additive only: the keys a row had are all still there, and `label` is the one more
        $keys = array_keys($list[0]);
        sort($keys);
        $this->assertSame(['active', 'color', 'id', 'is_system', 'label', 'name', 'sla_hours', 'sort_order'], $keys);
        $custom = array_keys($list[4]);
        sort($custom);
        $this->assertSame(['active', 'color', 'id', 'is_system', 'label', 'name', 'sla_hours', 'sort_order'], $custom);
    }

    public function test_every_screen_that_lists_priorities_sends_the_keys_as_they_were_and_the_rows_with_their_word(): void
    {
        $this->customPriority('Critical', 12);

        foreach (['task-management/my-tasks', 'task-management/workspace'] as $uri) {
            $filters = $this->api('GET', $uri, $this->admin)->assertOk()->json('data.filters');
            $this->assertSame(['Urgent', 'High', 'Medium', 'Low', 'Critical'], $filters['priorities'], $uri . ': the plain list stays the keys');
            $this->assertSame(['Urgent', 'High', 'Medium', 'Low', 'Critical'], array_column($filters['priority_options'], 'name'), $uri);
            $this->assertSame(['P1', 'High', 'Medium', 'Whenever', 'Critical'], array_column($filters['priority_options'], 'label'), $uri);
        }

        $backlog = $this->api('GET', 'task-management/backlog', $this->ann)->assertOk()->json('data.options');
        $this->assertSame(['Urgent', 'High', 'Medium', 'Low', 'Critical'], $backlog['priorities'], 'the backlog\'s plain list stays the keys');
        $this->assertSame(['P1', 'High', 'Medium', 'Whenever', 'Critical'], array_column($backlog['priority_options'], 'label'));

        $options = $this->api('GET', 'task-management/projects/options', $this->admin)->assertOk()->json('data');
        $this->assertSame(['Urgent', 'High', 'Medium', 'Low', 'Critical'], $options['priorities']);
        $this->assertSame(['P1', 'High', 'Medium', 'Whenever', 'Critical'], array_column($options['priority_options'], 'label'));

        $projects = $this->api('GET', 'task-management/projects', $this->admin)->assertOk()->json('data.filters');
        $this->assertSame(['Urgent', 'High', 'Medium', 'Low', 'Critical'], $projects['priorities']);
        $this->assertSame(['P1', 'High', 'Medium', 'Whenever', 'Critical'], array_column($projects['priority_options'], 'label'));
    }

    public function test_another_organisation_that_renamed_nothing_sees_the_standard_words_and_the_default_answer_has_no_word_of_its_own(): void
    {
        $this->customPriority('Theirs', 5, true, $this->OTHER_T);

        $list = $this->api('GET', 'task-management/priorities', $this->olive)->assertOk()->json('data.priorities');
        $this->assertSame(['Urgent', 'High', 'Medium', 'Low', 'Theirs'], array_column($list, 'label'), 'organisation 1\'s P1 is never read for organisation 2');

        $this->say([], $this->T);
        $this->assertSame(['Urgent', 'High', 'Medium', 'Low'], array_column($this->api('GET', 'task-management/priorities', $this->admin)->json('data.priorities'), 'label'), 'a policy with no word says the standard words');
    }

    public function test_the_default_due_time_read_names_the_word_and_takes_the_word_or_the_key_in_any_capitals(): void
    {
        foreach (['Urgent' => 'P1', 'urgent' => 'P1', 'P1' => 'P1', ' p1 ' => 'P1', 'Low' => 'Whenever', 'whenever' => 'Whenever', 'High' => 'High'] as $asked => $label) {
            $this->api('GET', 'task-management/sla-default', $this->ann, ['priority' => $asked])->assertOk()->assertJsonPath('data.label', $label);
        }

        $this->customPriority('Critical', 12);
        $this->api('GET', 'task-management/sla-default', $this->ann, ['priority' => 'critical'])->assertOk()->assertJsonPath('data.label', 'Critical');
        $this->api('GET', 'task-management/sla-default', $this->ann, ['priority' => 'Normal'])->assertStatus(422)->assertJsonPath('errors.priority', 'Unknown priority for this organisation.');
    }

    public function test_a_priority_of_the_organisations_own_cannot_take_the_word_of_a_level_when_it_is_made_or_renamed(): void
    {
        foreach (['P1', 'p1', ' P1 ', 'whenever', 'WHENEVER'] as $name) {
            $this->api('POST', 'task-management/priorities', $this->admin, ['name' => $name])->assertStatus(409)->assertJsonPath('message', 'A priority with this name already exists.');
        }
        $this->assertSame(0, DB::table('task_management_priorities')->count());

        $id = (int) $this->api('POST', 'task-management/priorities', $this->admin, ['name' => 'Critical', 'sla_hours' => 12])->assertCreated()->json('data.id');
        $this->api('PUT', "task-management/priorities/{$id}", $this->admin, ['name' => 'p1'])->assertStatus(409);
        $this->api('PUT', "task-management/priorities/{$id}", $this->admin, ['name' => 'Crucial'])->assertOk();
        $this->assertSame('Crucial', DB::table('task_management_priorities')->where('id', $id)->value('name'));

        // another organisation's "P1" is nobody's word there
        $this->api('POST', 'task-management/priorities', $this->olive, ['name' => 'P1'])->assertCreated();
    }

    // ── the writers: the key is stored, whatever word they were handed ────────────────────────────────────────────────────────────

    public function test_my_tasks_the_create_route_and_the_edit_store_the_key_when_given_the_word_and_never_the_word(): void
    {
        $this->api('POST', 'task-management/my-tasks/quick', $this->ann, ['title' => 'By the word', 'priority' => 'P1'])->assertCreated();
        $this->assertSame('Urgent', $this->lastTask()['task_type']);

        $this->api('POST', 'task-management/my-tasks/quick', $this->ann, ['title' => 'By the other word', 'priority' => ' whenever '])->assertCreated();
        $this->assertSame('Low', $this->lastTask()['task_type']);

        // the modal's own route used to make "P1" a Medium task without saying so
        $this->api('POST', 'task-management/legacy-tasks', $this->admin, ['title' => 'Modal', 'priority' => 'P1', 'assignee_id' => $this->ann])->assertCreated();
        $this->assertSame('Urgent', $this->lastTask()['task_type']);
        $id = (int) $this->lastTask()['id'];

        $this->api('PUT', "task-management/legacy-tasks/{$id}", $this->admin, ['title' => 'Modal', 'priority' => 'Whenever', 'assignee_id' => $this->ann])->assertOk();
        $this->assertSame('Low', DB::table('task')->where('id', $id)->value('task_type'));

        // the workspace edit, which has always refused a word it does not know
        $this->api('PUT', "task-management/workspace/{$id}", $this->admin, ['title' => 'Modal', 'priority' => 'P1', 'status' => 'PENDING', 'assignee_id' => $this->ann, 'owner_id' => $this->dan])->assertOk();
        $this->assertSame('Urgent', DB::table('task')->where('id', $id)->value('task_type'));
        $this->api('PUT', "task-management/workspace/{$id}", $this->admin, ['title' => 'Modal', 'priority' => 'Nope', 'status' => 'PENDING', 'assignee_id' => $this->ann, 'owner_id' => $this->dan])
            ->assertStatus(422)->assertJsonPath('message', 'Unknown priority for this organisation.');

        $this->assertSame([], DB::table('task')->whereIn('task_type', ['P1', 'Whenever', ' whenever '])->pluck('id')->all(), 'no word was ever written to the priority column');
    }

    /** @return array<string, array{0: string, 1: string}> what the old Create Task route is sent and what it stores */
    public static function typedAtCreate(): array
    {
        return [
            'the key' => ['Urgent', 'Urgent'], 'the key in other capitals' => ['urgent', 'Urgent'], 'the word' => ['P1', 'Urgent'], 'the word in other capitals' => ['p1', 'Urgent'],
            'a word with spaces round it' => [' P1 ', 'Urgent'], 'the other renamed word' => ['Whenever', 'Low'], 'a level that was not renamed' => ['High', 'High'], 'a custom priority' => ['critical', 'Critical'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('typedAtCreate')]
    public function test_the_create_task_route_stores_the_key_of_the_priority_it_was_sent(string $sent, string $stored): void
    {
        $this->customPriority('Critical', 12);

        $made = $this->createTask(['selType' => $sent]);

        $this->assertSame(200, $made->getStatusCode(), json_encode($made->getData(true)));
        $this->assertSame('1', $made->getData(true)['status_code']);
        $this->assertSame($stored, $this->lastTask()['task_type']);
        $this->assertSame(1, DB::table('task')->count());
    }

    public function test_the_create_task_route_keeps_a_priority_the_organisation_does_not_have_as_it_was_sent_exactly_as_it_always_did(): void
    {
        // The lead's decision of 23 Dec 2026 ("nothing saved = today's behaviour"; D34 asked for the label never to be saved, not for a new refusal): an unknown word is NOT refused here.
        $this->customPriority('Retired', 6, false);
        $this->customPriority('Theirs', 5, true, $this->OTHER_T);

        foreach (['Whenever?', 'Retired', 'Theirs', 'Normal'] as $unknown) {
            $made = $this->createTask(['selType' => $unknown]);
            $this->assertSame(200, $made->getStatusCode(), $unknown);
            $this->assertSame($unknown, $this->lastTask()['task_type'], 'stored as it was sent');
        }
        $this->assertSame(4, DB::table('task')->count());
        // and the organisation's own word for a level is still never written
        $this->assertSame([], DB::table('task')->whereIn('task_type', ['P1', 'Whenever'])->pluck('id')->all());
    }

    public function test_a_create_with_no_priority_stores_what_it_always_stored_and_nothing_that_worked_changes(): void
    {
        // not sent at all, and sent empty: the column was written with an empty text and still is
        foreach ([[], ['selType' => '']] as $fields) {
            $this->assertSame(200, $this->createTask($fields)->getStatusCode());
            $this->assertSame('', (string) $this->lastTask()['task_type']);
        }
        // the four keys the modal sends today
        foreach (['Urgent', 'High', 'Medium', 'Low'] as $key) {
            $this->createTask(['selType' => $key]);
            $this->assertSame($key, $this->lastTask()['task_type']);
        }
    }

    public function test_a_bulk_form_maps_the_priority_of_each_row_and_leaves_a_word_it_does_not_know_as_it_was_sent(): void
    {
        $row = fn (string $title, string $priority) => ['task_title' => $title, 'task_description' => 'd', 'task_type' => $priority, 'TASK_DATE' => '2027-01-08', 'repeat_days' => 1, 'task_allocated' => $this->admin];

        $odd = $this->createTask(['formType' => 'BulkTask', 'task_details' => json_encode([$row('One', 'P1'), $row('Two', 'Nope')])], 0, ['manageby']);
        $this->assertSame(200, $odd->getStatusCode(), json_encode($odd->getData(true)));
        $this->assertSame(['Urgent', 'Nope'], array_values(array_unique(DB::table('task')->orderBy('id')->pluck('task_type')->all())), 'the known word became its key, the unknown one stayed as sent');
        DB::table('task')->delete();

        $made = $this->createTask(['formType' => 'BulkTask', 'task_details' => json_encode([$row('One', 'P1'), $row('Two', 'high'), $row('Three', 'Whenever')])], 0, ['manageby']);
        $this->assertSame(200, $made->getStatusCode(), json_encode($made->getData(true)));
        // the old form makes one task for each date a row spans (the date walk is its own, unchanged): what matters is the stored word of each row, in order
        $this->assertSame(['Urgent', 'High', 'Low'], array_values(array_unique(DB::table('task')->orderBy('id')->pluck('task_type')->all())));
    }

    // ── the audit line ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_priority_line_of_the_audit_keeps_the_key_as_its_raw_value_and_says_the_organisations_word(): void
    {
        $fields = ['priority' => ['label' => 'Priority', 'type' => 'priority']];

        $mine = \App\Domain\Audit\ChangeSet::build(['priority' => 'High'], ['priority' => 'Urgent'], $fields, $this->T)[0];
        $this->assertSame(['High', 'Urgent'], [$mine['old_raw'], $mine['new_raw']], 'what is stored is still the key');
        $this->assertSame(['High', 'P1'], [$mine['old_display'], $mine['new_display']], 'what the line says is the word of the organisation on the day');

        $other = \App\Domain\Audit\ChangeSet::build(['priority' => 'High'], ['priority' => 'Urgent'], $fields, $this->OTHER_T)[0];
        $this->assertSame(['High', 'Urgent'], [$other['old_display'], $other['new_display']], 'an organisation that renamed nothing reads the standard words');

        $custom = \App\Domain\Audit\ChangeSet::build(['priority' => 'High'], ['priority' => 'Critical'], $fields, $this->T)[0];
        $this->assertSame('Critical', $custom['new_display'], 'a word that is not a level is printed as it is');
    }

    // ── the CSV import ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @param list<array<string, string>> $rows */
    private function import(array $rows)
    {
        return $this->api('POST', 'task-management/bulk-tasks/import', $this->admin, ['formType' => 'BulkTask', 'type' => 'API', 'user_id' => $this->admin, 'syear' => $this->YEAR, 'task_details' => json_encode($rows)]);
    }

    public function test_the_csv_import_reads_the_key_or_the_word_of_any_level_and_any_priority_of_the_organisation_and_urgent_is_no_longer_medium(): void
    {
        $this->customPriority('Critical', 12);
        $row = fn (string $title, string $priority) => ['task_title' => $title, 'assigned_to' => 'Ann Assignee', 'task_type' => $priority, 'task_date' => '2027-01-08'];

        $answer = $this->import([
            $row('urgent key', 'Urgent'), $row('urgent word', 'P1'), $row('urgent word lower', 'p1'), $row('high', 'HIGH'), $row('low word', 'Whenever'), $row('custom', 'critical'),
            $row('unknown', 'Whenever?'), $row('empty', ''), $row('priority column', ''),
        ])->assertOk();

        $this->assertSame(9, $answer->json('imported'), json_encode($answer->json()));
        $stored = DB::table('task')->orderBy('id')->pluck('task_type', 'task_title')->all();
        $this->assertSame([
            'urgent key' => 'Urgent', 'urgent word' => 'Urgent', 'urgent word lower' => 'Urgent', 'high' => 'High', 'low word' => 'Low', 'custom' => 'Critical',
            'unknown' => 'Medium', 'empty' => 'Medium', 'priority column' => 'Medium',
        ], $stored, 'the key is stored whatever was typed (Urgent used to be Medium); a word that is nothing is Medium, as it always was');
    }

    public function test_an_urgent_row_steps_through_its_dates_as_a_medium_row_did_and_not_day_by_day(): void
    {
        // Mon 4 Jan to Fri 8 Jan every 2 days: Mon, Wed, Fri. The walk is keyed on the word, and Urgent must walk like the Medium it used to be turned into.
        $this->import([['task_title' => 'Every other day', 'assigned_to' => 'Ann Assignee', 'task_type' => 'P1', 'task_date' => '2027-01-04', 'repeat_until' => '2027-01-08', 'repeat_days' => '2']])->assertOk();

        $this->assertSame(['2027-01-04', '2027-01-06', '2027-01-08'], DB::table('task')->orderBy('id')->pluck('task_date')->map(fn ($d) => substr((string) $d, 0, 10))->all());
        $this->assertSame(['Urgent'], DB::table('task')->distinct()->pluck('task_type')->all());
    }

    // ── Projects and the Backlog: the key, never the word ─────────────────────────────────────────────────────────────────────────

    public function test_the_backlog_takes_the_word_or_the_key_and_stores_the_key(): void
    {
        $this->api('POST', 'task-management/backlog', $this->ann, ['title' => 'By the word', 'priority' => 'P1'])->assertCreated();
        $this->api('POST', 'task-management/backlog', $this->ann, ['title' => 'By the other word', 'priority' => 'whenever'])->assertCreated();
        $this->api('POST', 'task-management/backlog', $this->ann, ['title' => 'By the key', 'priority' => 'High'])->assertCreated();
        $this->assertSame(['By the word' => 'Urgent', 'By the other word' => 'Low', 'By the key' => 'High'], DB::table('task_management_backlog_items')->orderBy('id')->pluck('priority', 'title')->all());

        $id = (int) DB::table('task_management_backlog_items')->where('title', 'By the key')->value('id');
        $this->api('PUT', "task-management/backlog/{$id}", $this->ann, ['title' => 'By the key', 'priority' => 'P1'])->assertOk();
        $this->assertSame('Urgent', DB::table('task_management_backlog_items')->where('id', $id)->value('priority'));

        $this->api('POST', 'task-management/backlog', $this->ann, ['title' => 'Nonsense', 'priority' => 'P2'])->assertStatus(422)->assertJsonStructure(['errors' => ['priority']]);
        $this->assertSame([], DB::table('task_management_backlog_items')->whereIn('priority', ['P1', 'Whenever', 'whenever'])->pluck('id')->all());
    }

    public function test_a_project_takes_the_word_or_the_key_and_stores_the_key(): void
    {
        $form = fn (string $priority) => [
            'name' => 'Rollout ' . $priority, 'description' => 'Move the offices', 'manager_id' => $this->pm, 'priority' => $priority, 'start_date' => '2027-01-04', 'due_date' => '2027-03-01',
            'member_ids' => [$this->member],
        ];

        $made = $this->api('POST', 'task-management/projects', $this->admin, $form('P1'));
        $this->assertContains($made->getStatusCode(), [200, 201], json_encode($made->json()));
        $this->assertSame(['Urgent'], DB::table('task_management_projects')->pluck('priority')->all(), 'stored as the key');
        $id = (int) DB::table('task_management_projects')->value('id');

        $this->api('PUT', "task-management/projects/{$id}", $this->admin, $form('Whenever'))->assertOk();
        $this->assertSame('Low', DB::table('task_management_projects')->where('id', $id)->value('priority'));

        $errors = $this->api('POST', 'task-management/projects', $this->admin, ['priority' => 'P2'])->assertStatus(422)->json('errors') ?? [];
        $this->assertArrayHasKey('priority', $errors, 'a word nobody has is still refused');
    }

    // ── My dashboard ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_my_dashboard_counts_urgent_as_a_level_of_its_own_and_prints_the_organisations_words(): void
    {
        foreach (['Urgent', 'URGENT', 'High', 'medium', 'Low', 'Critical', null] as $i => $priority) {
            $this->task(['task_title' => 'Mine ' . $i, 'task_type' => $priority, 'task_allocated_to' => $this->ann, 'status' => 'PENDING']);
        }

        $summary = app(MeDashboardService::class)->taskSummary($this->T, $this->YEAR, $this->ann);

        $this->assertSame(
            [['label' => 'P1', 'value' => 2, 'key' => 'Urgent'], ['label' => 'High', 'value' => 1, 'key' => 'High'], ['label' => 'Medium', 'value' => 1, 'key' => 'Medium'], ['label' => 'Whenever', 'value' => 1, 'key' => 'Low'], ['label' => 'Unset', 'value' => 2]],
            $summary['priority_breakdown'],
            'Urgent used to be counted as Unset; a custom priority and a task with none still are',
        );
        $this->assertSame(7, array_sum(array_column($summary['priority_breakdown'], 'value')), 'every task is counted once');

        $upcoming = app(MeDashboardService::class)->upcomingTasks($this->T, $this->YEAR, $this->ann, 10);
        $byTitle = array_column($upcoming, null, 'title');
        $this->assertSame(['Urgent', 'P1'], [$byTitle['Mine 0']['priority'], $byTitle['Mine 0']['priority_label']], 'the row keeps the key and says the word');
        $this->assertSame(['Critical', 'Critical'], [$byTitle['Mine 5']['priority'], $byTitle['Mine 5']['priority_label']]);

        $this->say([]);
        $plain = app(MeDashboardService::class)->taskSummary($this->T, $this->YEAR, $this->ann);
        $this->assertSame(['Urgent', 'High', 'Medium', 'Low', 'Unset'], array_column($plain['priority_breakdown'], 'label'), 'nothing renamed: the standard words');
    }

    public function test_a_token_is_still_what_decides_the_organisation_so_a_word_typed_for_another_organisation_means_nothing(): void
    {
        // Olive belongs to organisation 2, which has no word "P1": the same request is an unknown priority there
        $this->api('POST', 'task-management/my-tasks/quick', $this->olive, ['title' => 'Theirs', 'priority' => 'P1'])->assertStatus(422);
        $this->assertSame(0, DB::table('task')->count());
        $this->assertNotNull(tbluserModel::find($this->olive));
    }
}
