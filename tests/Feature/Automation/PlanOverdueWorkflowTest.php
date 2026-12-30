<?php

namespace Tests\Feature\Automation;

use App\Domain\Automation\Definition\DefinitionValidator;
use App\Domain\Automation\Engine\EventIntake;
use App\Domain\Automation\Engine\RunExecutor;
use App\Domain\Automation\Engine\Tick;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Registry\Providers\CompetencyProvider;
use App\Domain\Automation\Registry\Providers\CoreProvider;
use App\Domain\Automation\Service\Templates;
use App\Domain\Automation\Support\Status;
use App\Domain\Automation\Support\Tables;
use App\Domain\Automation\Support\Template;
use App\Domain\Automation\Support\Utc;
use App\Services\Events\EventRecorder;
use App\Support\Competency\PlanOverdue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsAutomationWorld;
use Tests\TestCase;

/**
 * The first ready-made workflow that is really switched on: "when a development plan is overdue, tell the person's manager and give HR a follow-up task"
 * (template `competency.plan_overdue_follow_up`, trigger `development_plan.overdue`).
 *
 * Everything is checked from the plan to the notice and the task: the trigger and the template the registry offers, the events the real morning sweep records for plan
 * rows, and what the real clock (Tick) makes of them. Every expected sentence is written by hand from the template and the contract, never read back from the code.
 * The frozen "now" is Monday 14 Dec 2026, 10:00 UTC, so "today" is 2026-12-14 and a task due in 3 days is due 2026-12-17.
 *
 * What is pinned, and why:
 *   - the trigger names its person and offers three facts under the names the sweep writes (a fact the sweep does not write would be a blank in a notice);
 *   - the template is offered only where the trigger exists, saves without an edit, and its "30 days" is the number the morning sweep really uses;
 *   - one notice to the manager and one task per HR manager for every overdue plan, once: a second tick adds nothing, two clocks that read the same events make one set;
 *   - a person with no manager recorded is a failed run with one plain sentence, and HR is still asked (that is the plan that needs a human most);
 *   - another organisation's event starts nothing here, and each organisation's own notices and tasks stay inside it.
 */
class PlanOverdueWorkflowTest extends TestCase
{
    use BuildsAutomationWorld;

    private const KEY = 'competency.plan_overdue_follow_up';

    /** @var array<int, string> person id => the name the engine will put in a sentence */
    private array $names = [];

    private int $planIds = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildAutomationWorld();
        $this->buildTaskTables();
        ProviderRegistry::useProviders([new CoreProvider(), new CompetencyProvider()]);

        // The plan table as the sweep reads it, and the one inbox template the sweep insists on before it records anything for real.
        Schema::create('s_competency_development_plans', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('title');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('status', 30)->default('active');
            $t->string('approval_status', 30)->nullable();
            $t->unsignedBigInteger('approver_id')->nullable();
            $t->date('due_date')->nullable();
            $t->dateTime('completed_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('g2g_notification_template', function ($t) {
            $t->bigIncrements('id');
            $t->string('event_type', 96);
            $t->string('channel', 16);
            $t->string('locale', 10)->default('en');
            $t->string('subject', 255);
            $t->text('body');
            $t->string('action_path', 255)->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        DB::table('g2g_notification_template')->insert(PlanOverdue::template() + ['created_at' => now(), 'updated_at' => now()]);
    }

    protected function tearDown(): void
    {
        $this->tearDownAutomationWorld();
        parent::tearDown();
    }

    // ─── the world ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{id: int, profile: int, h: array<string, string>, name: string} */
    private function someone(string $role, string $first, string $last, int $tenant = self::T, array $over = []): array
    {
        $person = $this->person($role, [], $tenant, ['first_name' => $first, 'last_name' => $last] + $over);
        $this->names[$person['id']] = $first . ' ' . $last;

        return $person + ['name' => $first . ' ' . $last];
    }

    /**
     * An organisation with the workflow switched on, as the template defines it: an administrator who owns it, `$hr` people in the HR manager role, one reporting manager with
     * two people under them, and one person with no manager at all.
     *
     * @return array{admin: array, hr: list<array>, manager: array, ravi: array, neha: array, imran: array, workflow: int}
     */
    private function organisation(int $tenant = self::T, int $hr = 1): array
    {
        $admin = $this->someone('administrator', 'Anita', 'Admin', $tenant);
        $holders = [];
        for ($i = 1; $i <= $hr; $i++) {
            $holders[] = $this->someone('hr_manager', 'Hema' . $i, 'Joshi', $tenant);
        }
        $manager = $this->someone('reporting_manager', 'Meera', 'Shah', $tenant);
        $ravi = $this->someone('employee', 'Ravi', 'Patel', $tenant, ['reporting_manager_id' => $manager['id']]);
        $neha = $this->someone('employee', 'Neha', 'Desai', $tenant, ['reporting_manager_id' => $manager['id']]);
        $imran = $this->someone('employee', 'Imran', 'Khan', $tenant);

        $template = $this->template();
        $workflow = $this->workflow($template['definition'], [
            'sub_institute_id' => $tenant, 'owner_user_id' => $admin['id'], 'name' => $template['name'], 'module' => $template['module'], 'scope_type' => $template['scope_type'],
            'template_key' => self::KEY, '_modules' => ['competency'],
        ]);

        return ['admin' => $admin, 'hr' => $holders, 'manager' => $manager, 'ravi' => $ravi, 'neha' => $neha, 'imran' => $imran, 'workflow' => $workflow];
    }

    /** @return array<string, mixed> */
    private function template(): array
    {
        $template = (new Templates(ProviderRegistry::shared()))->find(self::KEY, 'Asia/Kolkata');
        $this->assertNotNull($template, 'the template must be offered when the competency module is installed');

        return $template;
    }

    /** The event the morning sweep records for a plan, with the payload PlanOverdue writes, two minutes ago (after the workflow was switched on). */
    private function overdue(array $person, string $title, string $due, int $tenant = self::T): int
    {
        $this->planIds++;

        return app(EventRecorder::class)->record(
            PlanOverdue::EVENT, $tenant, 'development_plan', $this->planIds, null,
            PlanOverdue::payload($this->planIds, $person['id'], $title, $this->names[$person['id']], $due, '2026-12-14', null, null),
            null, PlanOverdue::key($tenant, $this->planIds, $due), null, null, null, $this->now->subMinutes(2)->format('Y-m-d H:i:s.v'),
        );
    }

    /** @return list<object> */
    private function notices(): array
    {
        return DB::table('g2g_notification')->orderBy('id')->get()->all();
    }

    /** @return list<object> */
    private function tasks(): array
    {
        return DB::table('task')->orderBy('id')->get()->all();
    }

    // ─── what the registry offers ──────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_registry_offers_the_trigger_with_a_person_and_three_plain_facts_that_the_sweep_really_writes(): void
    {
        $trigger = collect(ProviderRegistry::shared()->catalogue()['triggers'])->firstWhere('type', 'development_plan.overdue');

        $this->assertNotNull($trigger);
        $this->assertSame(['A development plan is overdue', 'competency', true], [$trigger['label'], $trigger['module'], $trigger['has_subject']], 'it is about the plan\'s person, so a manager can be named');
        $this->assertSame(
            [['plan_title', 'The plan', 'string'], ['due_date_label', 'Was due on', 'string'], ['days_overdue', 'Days overdue', 'number']],
            collect($trigger['fields'])->map(fn ($f) => [$f['key'], $f['label'], $f['type']])->all(),
        );

        // Every fact is a key the sweep writes, and the person is the one the payload names.
        $payload = PlanOverdue::payload(7, 63, 'Learn Python', 'Asha Rao', '2026-12-04', '2026-12-14', null, null);
        foreach ($trigger['fields'] as $field) {
            $this->assertArrayHasKey($field['key'], $payload, 'the sweep does not write "' . $field['key'] . '"');
        }
        $this->assertSame(63, $payload['user_id']);
        $this->assertSame(['Learn Python', '4 Dec 2026', 10], [$payload['plan_title'], $payload['due_date_label'], $payload['days_overdue']]);

        // A person says these words; none of them is a system word.
        $words = $trigger['label'] . ' ' . $trigger['description'] . ' ' . collect($trigger['fields'])->pluck('label')->implode(' ');
        $this->assertDoesNotMatchRegularExpression('/_|payload|cron|idempot|dedupe|lease/i', $words);
    }

    public function test_the_ready_made_workflow_is_offered_for_the_whole_organisation_and_saves_without_an_edit(): void
    {
        $template = $this->template();

        $this->assertSame(['Follow up when a development plan is overdue', 'HR and learning leads', 'tenant', 'competency'], [$template['title'], $template['for'], $template['scope_type'], $template['module']]);
        $this->assertSame(
            'When a development plan is past its due date and not finished, tells the person\'s manager and gives every HR manager a follow-up task. It looks only at plans that fell due in the last 30 days.',
            $template['about'],
        );
        $this->assertSame(['kind' => 'event', 'event' => 'development_plan.overdue', 'subject' => 'any'], $template['definition']['trigger']);

        $result = (new DefinitionValidator(ProviderRegistry::shared()))->validate($template['definition'], 'tenant', 'Asia/Kolkata');
        $this->assertSame([], $result['errors'], 'a person who picks it must be able to save it as it is');
        $this->assertSame(['competency'], $result['modules']);

        // Who is reached, step by step (written by hand: HR first, then the manager).
        $steps = collect($template['definition']['steps']);
        $this->assertSame(['follow_up' => ['create_task', 'role:hr_manager'], 'tell_manager' => ['notify', 'subject_manager']], $steps->mapWithKeys(fn ($s) => [$s['key'] => [$s['type'], $s['params']['to']]])->all());
        $this->assertSame([3, 'Medium'], [$steps[0]['params']['due_in_days'], $steps[0]['params']['priority']]);

        // Every {{word}} the texts use is a fact the engine fills for this trigger (the validator would list the ones it cannot).
        $used = collect($steps)->flatMap(fn ($s) => collect($s['params'])->only(['title', 'description', 'body'])->flatMap(fn ($text) => Template::keys($text)))->unique()->sort()->values()->all();
        $this->assertSame(['due_date_label', 'plan_title', 'subject_name'], $used);
        $this->assertDoesNotMatchRegularExpression('/payload|cron|idempot|dedupe|lease|trigger/i', $template['title'] . ' ' . $template['about']);
    }

    public function test_the_ready_made_workflow_is_never_shown_where_its_trigger_does_not_exist(): void
    {
        $this->assertNotNull((new Templates(ProviderRegistry::shared()))->find(self::KEY, 'Asia/Kolkata'));

        ProviderRegistry::useProviders([new CoreProvider()]);

        $this->assertNull((new Templates(ProviderRegistry::shared()))->find(self::KEY, 'Asia/Kolkata'));
        $this->assertNotContains(self::KEY, array_column((new Templates(ProviderRegistry::shared()))->all('Asia/Kolkata'), 'key'));
    }

    public function test_the_builder_is_given_the_trigger_and_the_template_through_the_registry_endpoint(): void
    {
        $someone = $this->person('employee', ['/platform-services/my-workflows' => ['view', 'add', 'edit', 'delete']]);

        $data = $this->withHeaders($someone['h'])->getJson('/api/platform/automations/registry')->assertOk()->json('data');

        $this->assertContains('development_plan.overdue', array_column($data['triggers'], 'type'));
        $this->assertContains(self::KEY, array_column($data['templates'], 'key'));
    }

    public function test_the_thirty_days_in_the_sentence_are_the_days_the_morning_sweep_really_uses(): void
    {
        $this->assertStringContainsString('in the last 30 days', $this->template()['about']);

        $command = Artisan::all()['competency:scan-overdue-plans'];
        $this->assertSame('30', (string) $command->getDefinition()->getOption('within-days')->getDefault(), 'the command\'s own window');
        $this->assertMatchesRegularExpression(
            '/Schedule::command\(\'competency:scan-overdue-plans --within-days=30\'\)/',
            (string) file_get_contents(base_path('routes/console.php')),
            'the schedule passes the same window: change one, change the sentence',
        );
    }

    // ─── what the clock does with an overdue plan ──────────────────────────────────────────────────────────────────────────────────────

    public function test_every_overdue_plan_tells_the_persons_manager_and_gives_hr_a_task_and_a_second_tick_adds_nothing(): void
    {
        $o = $this->organisation();
        $this->overdue($o['ravi'], 'Leadership basics', '2026-12-13');
        $this->overdue($o['neha'], 'Data analysis', '2026-12-04');

        $result = (new Tick())->run();

        $this->assertSame([], $result['errors']);
        $this->assertSame(2, $result['events']['runs']);
        $this->assertSame(['claimed' => 2, 'succeeded' => 2, 'failed' => 0, 'waiting' => 0, 'skipped' => 0], $result['runs']);

        $notices = $this->notices();
        $this->assertCount(2, $notices, 'one notice for each plan');
        $this->assertSame(
            [
                [$o['manager']['id'], 'Ravi Patel: "Leadership basics" is overdue', 'This development plan was due on 13 Dec 2026 and is not finished. Please check in with them.'],
                [$o['manager']['id'], 'Neha Desai: "Data analysis" is overdue', 'This development plan was due on 4 Dec 2026 and is not finished. Please check in with them.'],
            ],
            array_map(fn ($n) => [(int) $n->user_id, $n->subject, $n->body], $notices),
            'to the person\'s manager, in their own words, and to nobody else (not the person, not HR)',
        );
        $this->assertSame(['inapp', 'workflow'], [$notices[0]->channel, $notices[0]->recipient_reason], 'an in-app notice, never a message outside the product');

        $tasks = $this->tasks();
        $this->assertCount(2, $tasks, 'one task for each plan');
        $this->assertSame(
            [
                [$o['hr'][0]['id'], 'Follow up: Ravi Patel\'s development plan', 'The development plan "Leadership basics" for Ravi Patel was due on 13 Dec 2026 and is still not finished. Find out what is holding it up and agree a new date with them and their manager.'],
                [$o['hr'][0]['id'], 'Follow up: Neha Desai\'s development plan', 'The development plan "Data analysis" for Neha Desai was due on 4 Dec 2026 and is still not finished. Find out what is holding it up and agree a new date with them and their manager.'],
            ],
            array_map(fn ($t) => [(int) $t->task_allocated_to, $t->task_title, $t->task_description], $tasks),
        );
        foreach ($tasks as $task) {
            $this->assertSame(['2026-12-17', 'Medium', 'PENDING', $o['admin']['id'], self::T], [$task->task_date, $task->task_type, $task->status, (int) $task->task_allocated, (int) $task->sub_institute_id], 'due in 3 days, from the workflow\'s owner');
        }
        $this->assertSame(
            ['Created 1 task, due 17 Dec 2026.', 'Told 1 person: "Ravi Patel: "Leadership basics" is overdue".'],
            [DB::table(Tables::STEP)->where('step_key', 'follow_up')->orderBy('id')->value('result'), DB::table(Tables::STEP)->where('step_key', 'tell_manager')->orderBy('id')->value('result')],
        );

        // A second tick, a minute later: the ledger remembers the events and nothing is made twice.
        $this->tick('+1 minute');
        $again = (new Tick())->run();

        $this->assertSame(0, $again['events']['events']);
        $this->assertSame(0, $again['runs']['claimed']);
        $this->assertSame([2, 2, 2], [DB::table(Tables::RUN)->count(), count($this->notices()), count($this->tasks())], 'nothing new');
    }

    public function test_every_person_who_holds_the_hr_role_gets_one_task_for_each_plan(): void
    {
        $o = $this->organisation(self::T, 2);
        $this->overdue($o['ravi'], 'Leadership basics', '2026-12-13');

        (new Tick())->run();

        $tasks = $this->tasks();
        $this->assertEqualsCanonicalizing([$o['hr'][0]['id'], $o['hr'][1]['id']], array_map(fn ($t) => (int) $t->task_allocated_to, $tasks), 'each HR manager is asked once, so nobody can think someone else has it');
        $this->assertCount(1, $this->notices(), 'but the manager is told once');
    }

    public function test_a_person_with_no_manager_still_gets_hr_asked_and_the_run_says_in_one_sentence_why_nobody_was_told(): void
    {
        $o = $this->organisation();
        $this->overdue($o['imran'], 'Safety refresher', '2026-12-12');

        $result = (new Tick())->run();

        $this->assertSame([], $result['errors'], 'not a crash');
        $run = DB::table(Tables::RUN)->where('automation_id', $o['workflow'])->first();
        $this->assertSame(Status::RUN_FAILED, $run->status, 'and not a silent success');
        $this->assertSame('That person has no reporting manager recorded, so there is no one to reach.', $run->reason);
        $this->assertSame(
            ['follow_up' => 'succeeded', 'tell_manager' => 'failed'],
            DB::table(Tables::STEP)->where('run_id', $run->id)->orderBy('position')->pluck('status', 'step_key')->all(),
            'HR comes first, so the step that cannot be done is the one that is left',
        );
        $this->assertSame('That person has no reporting manager recorded, so there is no one to reach.', DB::table(Tables::STEP)->where('run_id', $run->id)->where('step_key', 'tell_manager')->value('error'));
        $this->assertSame([$o['hr'][0]['id'], 'Follow up: Imran Khan\'s development plan'], [(int) $this->tasks()[0]->task_allocated_to, $this->tasks()[0]->task_title]);
        $this->assertCount(0, $this->notices(), 'nobody was told: there is nobody to tell');
    }

    public function test_the_template_never_pauses_the_workflow_by_itself_and_the_builder_is_told_so(): void
    {
        $this->assertSame(0, $this->template()['definition']['settings']['pause_after_failures'], 'a decision written in the template: see the comment above it in Templates.php');
        $checked = (new DefinitionValidator(ProviderRegistry::shared()))->validate($this->template()['definition'], Status::SCOPE_TENANT, 'Asia/Kolkata');
        $this->assertSame([], $checked['errors'], 'and the validator accepts it as it is');
        $this->assertSame(0, $checked['definition']['settings']['pause_after_failures'], 'and keeps it');
    }

    public function test_seven_people_with_no_manager_in_a_row_do_not_switch_the_workflow_off_and_hr_is_asked_about_every_one(): void
    {
        // The engine pauses a workflow after five failed runs in a row, and a paused workflow hears nothing. A run that fails only because the person has no manager recorded is expected
        // here (HR was asked first), so the first sweep of an organisation where managers are not recorded must not lose the plans after the fifth.
        $o = $this->organisation();
        for ($i = 1; $i <= 7; $i++) {
            $this->overdue($this->someone('employee', 'Person' . $i, 'Nomanager'), 'Plan ' . $i, '2026-12-10');
        }

        $result = (new Tick())->run();

        $this->assertSame([], $result['errors']);
        $this->assertSame(Status::ACTIVE, DB::table(Tables::AUTOMATION)->where('id', $o['workflow'])->value('status'), 'still on');
        $this->assertSame(7, DB::table(Tables::RUN)->where('automation_id', $o['workflow'])->where('status', Status::RUN_FAILED)->count(), 'seven runs, each failed for the one plain reason');
        $this->assertCount(7, $this->tasks(), 'but HR was asked about every one of them');
    }

    public function test_an_organisation_with_nobody_in_the_hr_role_gets_a_plain_failure_and_no_half_done_work(): void
    {
        $o = $this->organisation(self::T, 0);
        $this->overdue($o['ravi'], 'Leadership basics', '2026-12-13');

        $result = (new Tick())->run();

        $this->assertSame([], $result['errors']);
        $run = DB::table(Tables::RUN)->where('automation_id', $o['workflow'])->first();
        $this->assertSame([Status::RUN_FAILED, 'Nobody holds the role "hr_manager" in this organisation.'], [$run->status, $run->reason]);
        $this->assertSame([0, 0], [count($this->tasks()), count($this->notices())], 'the first step could not find anybody, so the second never started: the dry run of the switch-on command warns about this before anyone says go');
    }

    public function test_an_event_of_an_organisation_that_has_not_switched_it_on_starts_nothing_here(): void
    {
        $mine = $this->organisation(self::T);
        $theirs = $this->someone('employee', 'Zoya', 'Khan', self::T2);
        $this->someone('hr_manager', 'Hema', 'Other', self::T2);
        $this->overdue($theirs, 'Their plan', '2026-12-10', self::T2);

        $result = (new Tick())->run();

        $this->assertSame([], $result['errors']);
        $this->assertSame([0, 0, 0], [DB::table(Tables::RUN)->count(), count($this->tasks()), count($this->notices())], 'nothing here, and nothing there: they never switched it on');
        $this->assertSame(0, DB::table(Tables::RUN)->where('automation_id', $mine['workflow'])->count());
    }

    public function test_two_organisations_that_both_switched_it_on_each_get_only_their_own_notice_and_task(): void
    {
        $one = $this->organisation(self::T);
        $two = $this->organisation(self::T2);
        $this->overdue($one['ravi'], 'Plan one', '2026-12-13', self::T);
        $this->overdue($two['ravi'], 'Plan two', '2026-12-13', self::T2);

        (new Tick())->run();

        $this->assertSame(
            [[self::T, $one['manager']['id'], 'Ravi Patel: "Plan one" is overdue'], [self::T2, $two['manager']['id'], 'Ravi Patel: "Plan two" is overdue']],
            array_map(fn ($n) => [(int) $n->sub_institute_id, (int) $n->user_id, $n->subject], $this->notices()),
        );
        $this->assertSame(
            [[self::T, $one['hr'][0]['id']], [self::T2, $two['hr'][0]['id']]],
            array_map(fn ($t) => [(int) $t->sub_institute_id, (int) $t->task_allocated_to], $this->tasks()),
            'each organisation\'s own HR, and never the other\'s',
        );
        $this->assertSame(1, DB::table(Tables::RUN)->where('automation_id', $one['workflow'])->count());
        $this->assertSame(1, DB::table(Tables::RUN)->where('automation_id', $two['workflow'])->count());
    }

    public function test_two_clocks_that_read_the_same_events_at_the_same_moment_make_one_set(): void
    {
        $o = $this->organisation();
        $this->overdue($o['ravi'], 'Leadership basics', '2026-12-13');
        $this->overdue($o['neha'], 'Data analysis', '2026-12-04');
        $intake = new EventIntake(ProviderRegistry::shared());

        $first = $intake->run(Utc::now(), 100);
        DB::table(Tables::DELIVERY)->delete();   // the second clock read the same events before the first had written its ledger rows
        $second = $intake->run(Utc::now(), 100);

        $this->assertSame(['events' => 2, 'matched' => 2, 'runs' => 2], $first);
        $this->assertSame(['events' => 2, 'matched' => 2, 'runs' => 0], $second, 'it read both again, and the database refused both second runs');
        $this->assertSame(2, DB::table(Tables::RUN)->count());

        // Both clocks now go for every waiting run: the database gives each one to exactly one of them.
        $one = new RunExecutor(ProviderRegistry::shared());
        $other = new RunExecutor(ProviderRegistry::shared());
        foreach (DB::table(Tables::RUN)->orderBy('id')->pluck('id') as $id) {
            $mine = $one->claim((int) $id, Utc::now());
            $this->assertNotNull($mine);
            $this->assertNull($other->claim((int) $id, Utc::now()), 'the second clock is told the run is taken');
            $this->assertSame('succeeded', $one->execute($mine, Utc::now()->addSeconds(30)));
        }
        (new Tick())->run();

        $this->assertSame([2, 2, 2], [DB::table(Tables::RUN)->count(), count($this->notices()), count($this->tasks())], 'one set: two notices, two tasks');
    }

    // ─── from a plan row ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_from_a_plan_row_through_the_real_morning_sweep_to_the_notice_and_the_task(): void
    {
        $o = $this->organisation(self::T);
        $other = $this->organisation(self::T2);
        $today = '2026-12-14';
        $plan = function (array $person, string $title, string $due, array $extra = [], int $tenant = self::T): int {
            return (int) DB::table('s_competency_development_plans')->insertGetId($extra + ['sub_institute_id' => $tenant, 'title' => $title, 'user_id' => $person['id'], 'status' => 'active', 'due_date' => $due]);
        };

        $announced = [
            'one day' => $plan($o['ravi'], 'One day late', '2026-12-13'),
            'ten days, stored as overdue' => $plan($o['neha'], 'Ten days late', '2026-12-04', ['status' => 'overdue']),
            'no manager' => $plan($o['imran'], 'No manager', '2026-12-12'),
            'the other organisation' => $plan($other['ravi'], 'Their plan', '2026-12-10', [], self::T2),
        ];
        $quiet = [
            'due today' => $plan($o['ravi'], 'Due today', $today),
            'finished late' => $plan($o['ravi'], 'Finished late', '2026-12-10', ['completed_at' => '2026-12-12 09:00:00']),
            'forty-five days late' => $plan($o['neha'], 'Far too old', '2026-10-30'),
            'rejected' => $plan($o['neha'], 'Rejected', '2026-12-09', ['approval_status' => 'rejected']),
        ];

        $this->assertSame(0, Artisan::call('competency:scan-overdue-plans', ['--within-days' => 30]));
        $recorded = DB::table('g2g_event')->where('type', 'development_plan.overdue')->pluck('entity_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $expected = array_values($announced);
        sort($expected);
        $this->assertSame($expected, $recorded, 'the sweep announced the four plans that are open, overdue and recent, and none of ' . json_encode(array_keys($quiet)));

        (new Tick())->run();

        // This organisation: the manager hears about the two plans whose person has one; HR is asked about all three (the order the sweep found them in does not matter).
        $this->assertEqualsCanonicalizing(
            ['Ravi Patel: "One day late" is overdue', 'Neha Desai: "Ten days late" is overdue'],
            array_map(fn ($n) => $n->subject, array_values(array_filter($this->notices(), fn ($n) => (int) $n->sub_institute_id === self::T))),
        );
        $this->assertEqualsCanonicalizing(
            ['Follow up: Ravi Patel\'s development plan', 'Follow up: Neha Desai\'s development plan', 'Follow up: Imran Khan\'s development plan'],
            array_map(fn ($t) => $t->task_title, array_values(array_filter($this->tasks(), fn ($t) => (int) $t->sub_institute_id === self::T))),
        );
        $this->assertSame(['failed' => 1, 'succeeded' => 2], collect(DB::table(Tables::RUN)->where('automation_id', $o['workflow'])->pluck('status')->all())->countBy()->sortKeys()->all());
        $this->assertSame([$o['imran']['id']], DB::table(Tables::RUN)->where('automation_id', $o['workflow'])->where('status', Status::RUN_FAILED)->pluck('subject_user_id')->map(fn ($id) => (int) $id)->all(), 'the person with no manager is the only failed run');
        // The other organisation: its own manager, its own HR, one each.
        $this->assertSame([1, 1], [count(array_filter($this->notices(), fn ($n) => (int) $n->sub_institute_id === self::T2)), count(array_filter($this->tasks(), fn ($t) => (int) $t->sub_institute_id === self::T2))]);

        // The sweep tomorrow morning finds nothing new, and the clock after it does nothing.
        $this->tick('+1 minute');
        $this->assertSame(0, Artisan::call('competency:scan-overdue-plans', ['--within-days' => 30]));
        $this->assertSame(4, DB::table('g2g_event')->where('type', 'development_plan.overdue')->count(), 'one event for each plan and due date, however many times the sweep runs');
        (new Tick())->run();
        $this->assertSame([4, 3, 4], [DB::table(Tables::RUN)->count(), count($this->notices()), count($this->tasks())]);
    }
}
