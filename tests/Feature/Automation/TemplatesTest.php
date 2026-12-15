<?php

namespace Tests\Feature\Automation;

use App\Domain\Automation\Definition\DefinitionValidator;
use App\Domain\Automation\Engine\Tick;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Service\Templates;
use App\Domain\Automation\Support\Status;
use App\Domain\Automation\Support\Tables;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAutomationWorld;
use Tests\TestCase;

/**
 * The ready-made workflows a person starts from (Service\Templates), from the registry endpoint to a finished run.
 *
 * A template is only worth offering if the person who picks it can save it without editing anything, switch it on, and have it do what its sentence says. So
 * each one is taken through the real API exactly as the builder would (create, switch on, run now), then through the clock. The dates are written by hand:
 * the frozen "now" is Monday 14 Dec 2026, 10:00 UTC = 15:30 in India.
 */
class TemplatesTest extends TestCase
{
    use BuildsAutomationWorld;

    private const MY = '/platform-services/my-workflows';

    private const ALL = ['view', 'add', 'edit', 'delete'];

    private const BASE = '/api/platform/automations';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildAutomationWorld();
        $this->buildTaskTables();
    }

    protected function tearDown(): void
    {
        $this->tearDownAutomationWorld();
        parent::tearDown();
    }

    /** @return array<string, array<string, mixed>> the templates this installation offers, by key */
    private function templates(): array
    {
        return collect((new Templates(ProviderRegistry::shared()))->all('Asia/Kolkata'))->keyBy('key')->all();
    }

    /** @param  array{h: array<string, string>}  $as  @param  array<string, mixed>  $body */
    private function api(string $method, string $path, array $as, array $body = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($as['h'])->json($method, self::BASE . $path, $body);
    }

    /** Create a workflow from a template exactly as the builder posts it, and switch it on. @return int the workflow's id */
    private function startFrom(string $key, array $as, array $extra = []): int
    {
        $template = $this->templates()[$key];
        $id = (int) $this->api('POST', '', $as, $extra + ['name' => $template['name'], 'scope_type' => $template['scope_type'], 'module' => $template['module'], 'definition' => $template['definition']])
            ->assertCreated()->json('data.id');
        $this->api('POST', "/$id/activate", $as)->assertOk();

        return $id;
    }

    private function at(string $utc): void
    {
        $this->now = CarbonImmutable::parse($utc, 'UTC');
        $this->tick('+0 seconds');
    }

    private function nextFire(int $automation): ?string
    {
        return DB::table(Tables::SCHEDULE)->where('automation_id', $automation)->value('next_fire_at');
    }

    // ─── what is offered ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_three_templates_are_offered_and_each_is_a_valid_draft_in_its_own_scope(): void
    {
        $templates = $this->templates();

        $this->assertSame(['department.weekly_review', 'personal.recurring_task', 'personal.reminder'], collect($templates)->keys()->sort()->values()->all());
        foreach ($templates as $key => $template) {
            $result = (new DefinitionValidator(ProviderRegistry::shared()))->validate($template['definition'], $template['scope_type'], 'Asia/Kolkata');
            $this->assertSame([], $result['errors'], "$key must save without a single edit");
            $this->assertNotSame('', trim($template['title'] . $template['about']), $key);
        }
    }

    public function test_a_template_is_left_out_when_something_it_uses_is_not_installed(): void
    {
        ProviderRegistry::useProviders([]);

        $this->assertSame([], (new Templates(ProviderRegistry::shared()))->all('Asia/Kolkata'), 'never shown broken');
    }

    public function test_the_builder_is_given_the_same_templates_through_the_registry_endpoint(): void
    {
        $employee = $this->person('employee', [self::MY => self::ALL]);

        $offered = collect($this->api('GET', '/registry', $employee)->assertOk()->json('data.templates'))->pluck('key')->sort()->values()->all();

        $this->assertSame(['department.weekly_review', 'personal.recurring_task', 'personal.reminder'], $offered);
    }

    // ─── each one, from the builder to a finished run ──────────────────────────────────────────────────────────────────────────────────

    public function test_the_personal_reminder_waits_for_its_first_friday_does_nothing_before_it_and_then_tells_the_person(): void
    {
        $employee = $this->person('employee', [self::MY => self::ALL]);
        $id = $this->startFrom('personal.reminder', $employee);

        $this->assertSame('2026-12-18 10:30:00', $this->nextFire($id), 'Friday 16:00 India time');
        $this->assertSame(0, DB::table(Tables::RUN)->where('automation_id', $id)->count(), 'switching on never back-fills');

        $this->at('2026-12-17 23:59:00');
        (new Tick())->run();
        $this->assertSame(0, DB::table('g2g_notification')->count(), 'nothing happens before Friday');

        $this->at('2026-12-18 10:31:00');
        $result = (new Tick())->run();

        $this->assertSame(1, $result['schedules']['fired']);
        $this->assertSame(1, $result['runs']['succeeded'], 'the slot that came due is also run in the same minute');
        $notice = DB::table('g2g_notification')->first();
        $this->assertSame([$employee['id'], 'Send the weekly report'], [(int) $notice->user_id, $notice->subject]);
        $this->assertSame('2026-12-25 10:30:00', $this->nextFire($id), 'and the next Friday is booked');
    }

    public function test_the_monthly_task_waits_for_the_first_of_the_month_and_puts_a_task_on_the_persons_own_list(): void
    {
        $employee = $this->person('employee', [self::MY => self::ALL]);
        $id = $this->startFrom('personal.recurring_task', $employee);

        $this->assertSame('2027-01-01 03:30:00', $this->nextFire($id), '1 January, 09:00 India time');
        $this->assertSame(0, DB::table('task')->count());

        // Pressing "Run now" does it at once, by hand, through the same engine.
        $this->api('POST', "/$id/run", $employee)->assertAccepted();   // 202: queued, not yet done
        (new Tick())->run();

        $task = DB::table('task')->first();
        $this->assertSame(
            [$employee['id'], 'Monthly check', 'The monthly check for 2026-12-14.', '2026-12-19', 'Medium', 'PENDING'],
            [(int) $task->task_allocated_to, $task->task_title, $task->task_description, $task->task_date, $task->task_type, $task->status],
        );
        $this->assertSame(1, DB::table('task')->count());
        $this->assertSame('2027-01-01 03:30:00', $this->nextFire($id), 'a hand-made run does not move the schedule');
    }

    public function test_the_department_review_goes_to_its_own_department_only_and_tells_the_head_it_was_done(): void
    {
        $head = $this->person('department_head', [self::MY => self::ALL]);
        $dept = $this->department(self::T, $head['id']);
        $first = $this->person('employee', [], self::T, ['department_id' => $dept]);
        $second = $this->person('employee', [], self::T, ['department_id' => $dept]);
        $elsewhere = $this->person('employee', [], self::T, ['department_id' => $this->department()]);
        $id = $this->startFrom('department.weekly_review', $head, ['scope_ref' => $dept]);

        $this->assertSame('2026-12-21 04:30:00', $this->nextFire($id), 'this Monday\'s 10:00 India time has already passed: it waits for next Monday, it does not fire late on activation');
        $this->assertSame(0, DB::table(Tables::RUN)->where('automation_id', $id)->count());

        $this->api('POST', "/$id/run", $head)->assertAccepted();
        $result = (new Tick())->run();

        $this->assertSame(1, $result['runs']['succeeded']);
        $tasks = DB::table('task')->orderBy('task_allocated_to')->get();
        $this->assertEqualsCanonicalizing([$head['id'], $first['id'], $second['id']], $tasks->pluck('task_allocated_to')->map(fn ($v) => (int) $v)->all(), 'the members and the head, nobody else');
        $this->assertNotContains($elsewhere['id'], $tasks->pluck('task_allocated_to')->map(fn ($v) => (int) $v)->all());
        foreach ($tasks as $task) {
            $this->assertSame(['Update your weekly status', 'Weekly department review for 2026-12-14.', '2026-12-16'], [$task->task_title, $task->task_description, $task->task_date]);
        }
        $notices = DB::table('g2g_notification')->get();
        $this->assertCount(1, $notices);
        $this->assertSame([$head['id'], 'Weekly review tasks created'], [(int) $notices[0]->user_id, $notices[0]->subject]);
        $this->assertSame(Status::RUN_SUCCEEDED, DB::table(Tables::RUN)->where('automation_id', $id)->value('status'));
    }

    public function test_a_department_review_cannot_be_started_from_another_persons_department(): void
    {
        $head = $this->person('department_head', [self::MY => self::ALL]);
        $this->department(self::T, $head['id']);
        $someoneElsesDepartment = $this->department(self::T, $this->person('department_head')['id']);
        $template = $this->templates()['department.weekly_review'];

        $this->api('POST', '', $head, ['name' => $template['name'], 'scope_type' => 'department', 'scope_ref' => $someoneElsesDepartment, 'module' => 'platform', 'definition' => $template['definition']])
            ->assertStatus(403);
        $this->assertSame(0, DB::table(Tables::AUTOMATION)->count());
    }
}
