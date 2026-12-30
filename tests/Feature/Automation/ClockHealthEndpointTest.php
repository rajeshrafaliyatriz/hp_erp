<?php

namespace Tests\Feature\Automation;

use App\Domain\Automation\Support\Tables;
use App\Domain\Automation\Support\Utc;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsAutomationWorld;
use Tests\TestCase;

/**
 * The clock strip's one answer, `GET /api/platform/automations/health`, through the real route, middleware and tokens (Docs/week-2026-12-28/S4-CLOCK-CONTRACT.md).
 *
 * The rule itself is tested on its own, over the same recorded series, in tests/Unit/Automation/ClockHealthTest. What is tested HERE is what only the endpoint can get wrong: that the
 * answer reads the run ledger of the clock's own command and nothing else's, that it still answers when the ledger table is missing or unreadable (the old rule), that the new keys are
 * always on the wire, that an administrator sees host names and error text while everybody else sees "Server 1" and "It reported a problem.", and that the rhythm and the one-hour picture
 * are the same for everybody who may open the page, whichever organisation they belong to (a scheduled command belongs to the installation).
 *
 * The three recorded series (exported read-only from the live ledger on 30 Dec 2026) are written into the test database with every start moved by one fixed amount, so the newest start
 * is as old as the case needs; the gaps between starts are the real ones.
 */
class ClockHealthEndpointTest extends TestCase
{
    use BuildsAutomationWorld;

    private const URL = '/api/platform/automations/health';

    private const LMS = '/platform-services/workflow?module=lms';

    private const MY = '/platform-services/my-workflows';

    private const ALL = ['view', 'add', 'edit', 'delete'];

    private const ERROR_TEXT = 'schedules: SQLSTATE[HY000]: General error: 1 no such table: g2g_automation_run (SQL: select * from g2g_automation_run)';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildAutomationWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownAutomationWorld();
        parent::tearDown();
    }

    // ─── helpers ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{id: int, profile: int, h: array<string, string>} */
    private function admin(int $tenant = self::T): array
    {
        return $this->person('administrator', [self::LMS => self::ALL, self::MY => self::ALL], $tenant);
    }

    /** @return array{id: int, profile: int, h: array<string, string>} */
    private function employee(int $tenant = self::T): array
    {
        return $this->person('employee', [self::MY => self::ALL], $tenant);
    }

    /**
     * @param  array{id: int, profile: int, h: array<string, string>}  $as
     * @return array<string, mixed>
     */
    private function health(array $as): array
    {
        return $this->withHeaders($as['h'])->getJson(self::URL)->assertOk()->json('data');
    }

    /** The real migration file of the run ledger: the table the framework listener writes in production. */
    private function ledger(): void
    {
        (require base_path('database/migrations/2026_09_25_100100_create_g2g_platform_task_runs_table.php'))->up();
    }

    /**
     * One recorded series written into the ledger, every start moved by the same number of seconds so that the newest one is `$newestAgo` seconds before the frozen "now".
     * Beside each start of `automations:tick` goes a failed start of ANOTHER task one second later: the clock's picture must be made of its own command only.
     *
     * @return list<array{at: CarbonImmutable, status: string}> the moved starts of the clock's command, oldest first
     */
    private function replay(string $file, int $newestAgo): array
    {
        $json = json_decode((string) file_get_contents(base_path('tests/Fixtures/automation/clock/' . $file)), true, 512, JSON_THROW_ON_ERROR);
        $ticks = $json['ticks'];
        $shift = $this->now->getTimestamp() - $newestAgo - CarbonImmutable::parse($ticks[array_key_last($ticks)]['at'], 'UTC')->getTimestamp();

        $moved = [];
        foreach ($ticks as $tick) {
            $at = CarbonImmutable::parse($tick['at'], 'UTC')->addSeconds($shift);
            DB::table('g2g_platform_task_runs')->insert([
                ['task_key' => 'automations:tick', 'started_at' => Utc::ms($at), 'finished_at' => Utc::ms($at->addSeconds(1)), 'status' => $tick['status'], 'exit_code' => $tick['exit_code'], 'host' => 'lms.example.org'],
                ['task_key' => 'communications:dispatch', 'started_at' => Utc::ms($at->addSeconds(1)), 'finished_at' => Utc::ms($at->addSeconds(2)), 'status' => 'failed', 'exit_code' => 1, 'host' => 'lms.example.org'],
            ]);
            $moved[] = ['at' => $at, 'status' => $tick['status']];
        }

        return $moved;
    }

    /** One server's heartbeat, `$ago` seconds old, carrying an error whose text names a table and a query. */
    private function heartbeat(int $ago, string $host = 'srv-internal-07'): void
    {
        DB::table(Tables::HEARTBEAT)->insert([
            'host' => $host, 'last_tick_at' => Utc::ms($this->now->subSeconds($ago)), 'last_ok_at' => Utc::ms($this->now->subSeconds($ago + 600)), 'ticks' => 12, 'last_duration_ms' => 400,
            'last_error' => self::ERROR_TEXT,
        ]);
    }

    /** What the one-hour picture must be, worked out here from the moved starts: those no older than 60 minutes, oldest first. @param list<array{at: CarbonImmutable, status: string}> $moved */
    private function expectedTicks(array $moved): array
    {
        $from = $this->now->subMinutes(60);

        return array_values(array_map(
            static fn (array $start): array => ['at' => $start['at']->format('Y-m-d\TH:i:s\Z'), 'outcome' => $start['status']],
            array_filter($moved, static fn (array $start): bool => $start['at'] >= $from),
        ));
    }

    /** The keys that say how the clock is doing: the same for everybody who may open the page. @param array<string, mixed> $data */
    private function picture(array $data): array
    {
        return array_intersect_key($data, array_flip(['status', 'message', 'cadence_seconds', 'rhythm', 'problem', 'ticks', 'ledger_last_start_at', 'last_tick_at', 'seconds_since']));
    }

    // ─── a healthy clock that starts every minute ──────────────────────────────────────────────────────────────────────────────────────

    public function test_a_healthy_every_minute_clock_reads_running_every_minute_and_only_the_administrator_sees_server_names_and_error_text(): void
    {
        $this->ledger();
        $moved = $this->replay('live_2026-12-29_every_minute_healthy.json', 25);
        $this->heartbeat(24);
        $admin = $this->admin();
        $employee = $this->employee();

        $forAdmin = $this->health($admin);
        $forEmployee = $this->health($employee);

        // The sentence and the word.
        $this->assertSame('running', $forAdmin['status']);
        $this->assertSame('The clock is running every minute.', $forAdmin['message']);
        $this->assertSame('every_minute', $forAdmin['rhythm']);
        $this->assertGreaterThanOrEqual(54, $forAdmin['cadence_seconds'], 'every recorded gap of this series is between 54 and 66 s');
        $this->assertLessThanOrEqual(66, $forAdmin['cadence_seconds']);
        $this->assertNull($forAdmin['problem']);
        // The old keys keep their meaning.
        $this->assertSame(24, $forAdmin['seconds_since']);
        $this->assertSame($this->now->subSeconds(24)->format('Y-m-d\TH:i:s\Z'), $forAdmin['last_tick_at']);
        foreach (['hosts', 'due_now', 'stuck_runs', 'now', 'zone'] as $key) {
            $this->assertArrayHasKey($key, $forAdmin, "the old key '$key' is still there");
        }
        // The picture: the clock's own starts of the last hour, oldest first, none of the other task's failed ones.
        $this->assertSame($this->expectedTicks($moved), $forAdmin['ticks']);
        $this->assertGreaterThanOrEqual(59, count($forAdmin['ticks']), 'one start a minute for an hour');
        $this->assertSame(end($moved)['at']->format('Y-m-d\TH:i:s\Z'), $forAdmin['ledger_last_start_at']);

        // Who sees what: a server's name and the text of its error are the administrator's.
        $this->assertSame('srv-internal-07', $forAdmin['hosts'][0]['host']);
        $this->assertSame(self::ERROR_TEXT, $forAdmin['hosts'][0]['last_error']);
        $this->assertSame('Server 1', $forEmployee['hosts'][0]['host']);
        $this->assertSame('It reported a problem.', $forEmployee['hosts'][0]['last_error']);
        $this->assertStringNotContainsString('srv-internal-07', json_encode($forEmployee));
        $this->assertStringNotContainsString('SQLSTATE', json_encode($forEmployee));
        $this->assertStringNotContainsString('lms.example.org', json_encode($forEmployee), 'the ledger\'s host column never reaches the screen');

        // Everything that says how the clock is doing is the same for both.
        $this->assertSame($this->picture($forAdmin), $this->picture($forEmployee));
    }

    // ─── a real 30-minute clock: what the old rule got wrong ───────────────────────────────────────────────────────────────────────────

    public function test_a_real_thirty_minute_clock_reads_running_and_slow_where_the_old_rule_said_stopped(): void
    {
        $this->ledger();
        $this->replay('live_2026-12-16_every_30_minutes_healthy.json', 600);
        $this->heartbeat(600);

        $data = $this->health($this->employee());

        // The old rule: 600 s since the heartbeat is more than 300, so "stopped". The contract's rule: running while the heartbeat is no older than one gap plus 120 s.
        $this->assertSame(600, $data['seconds_since']);
        $this->assertSame('running', $data['status']);
        $this->assertSame('slow', $data['rhythm']);
        $this->assertGreaterThanOrEqual(1795, $data['cadence_seconds'], 'every recorded gap of this series is between 1795 and 1805 s');
        $this->assertLessThanOrEqual(1805, $data['cadence_seconds']);
        $this->assertNull($data['problem']);
        $this->assertSame('The clock is running, but only every 30 minutes. Workflows and reminders can start up to 30 minutes late. Ask the person who looks after the server to run it every minute.', $data['message']);
        $this->assertCount(2, $data['ticks'], 'a start every 30 minutes: the last hour holds two (10 and 40 minutes ago)');
    }

    // ─── a clock that starts every minute and fails every time ─────────────────────────────────────────────────────────────────────────

    public function test_a_clock_that_starts_every_minute_and_fails_every_time_reads_stopped_and_failing_with_the_same_picture_for_everybody(): void
    {
        $this->ledger();
        $moved = $this->replay('live_2026-12-30_every_minute_failing.json', 56);
        $this->heartbeat(28 * 3600);
        $admin = $this->admin();
        $employee = $this->employee();

        $forAdmin = $this->health($admin);
        $forEmployee = $this->health($employee);

        $this->assertSame('stopped', $forAdmin['status']);
        $this->assertSame('failing', $forAdmin['problem']);
        $this->assertSame('The clock starts every minute, but none of its latest runs worked, so nothing scheduled is being done. Ask the person who looks after the server to run the clock by hand and read the first message it prints.', $forAdmin['message']);
        $this->assertSame('every_minute', $forAdmin['rhythm']);
        $this->assertSame(28 * 3600, $forAdmin['seconds_since']);
        $this->assertSame($this->expectedTicks($moved), $forAdmin['ticks']);
        $this->assertCount(60, $forAdmin['ticks']);
        $this->assertSame(['failed'], array_values(array_unique(array_column($forAdmin['ticks'], 'outcome'))));

        $this->assertSame($this->picture($forAdmin), $this->picture($forEmployee));
        $this->assertSame('srv-internal-07', $forAdmin['hosts'][0]['host']);
        $this->assertSame('Server 1', $forEmployee['hosts'][0]['host']);
        $this->assertSame('It reported a problem.', $forEmployee['hosts'][0]['last_error']);
    }

    // ─── a gap of 40 minutes ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_clock_that_worked_every_minute_and_has_been_silent_for_forty_minutes_is_stopped_and_not_blamed_for_a_failure(): void
    {
        $this->ledger();
        $moved = $this->replay('live_2026-12-29_every_minute_healthy.json', 40 * 60);
        $this->heartbeat(40 * 60);

        $data = $this->health($this->employee());

        $this->assertSame('stopped', $data['status']);
        $this->assertNull($data['problem']);
        $this->assertSame('every_minute', $data['rhythm']);
        $this->assertSame('The clock is not running. Scheduled workflows will not start until it is switched on again. Ask the person who looks after the server.', $data['message']);
        $this->assertSame($this->expectedTicks($moved), $data['ticks']);
        $this->assertSame(end($moved)['at']->format('Y-m-d\TH:i:s\Z'), $data['ledger_last_start_at']);
    }

    // ─── a long ledger ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_ledger_with_more_than_120_rows_is_read_from_its_newest_end(): void
    {
        // "Read the newest 120 rows of the last 24 hours": 150 starts a minute apart, ok, the newest 20 seconds ago. The 30 oldest are not read; the newest is.
        $this->ledger();
        $newest = $this->now->subSeconds(20);
        for ($i = 0; $i < 150; $i++) {
            DB::table('g2g_platform_task_runs')->insert(['task_key' => 'automations:tick', 'started_at' => Utc::ms($newest->subSeconds($i * 60)), 'status' => 'ok', 'exit_code' => 0]);
        }
        $this->heartbeat(19);

        $data = $this->health($this->employee());

        $this->assertSame($newest->format('Y-m-d\TH:i:s\Z'), $data['ledger_last_start_at'], 'the newest start, not the newest of the oldest 120');
        $this->assertSame(60, $data['cadence_seconds']);
        $this->assertSame('running', $data['status']);
        $this->assertCount(60, $data['ticks'], 'a start a minute for an hour: the cap is 60');
    }

    // ─── another organisation ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_person_of_another_organisation_gets_the_same_installation_wide_clock_and_no_host_names(): void
    {
        $this->ledger();
        $this->replay('live_2026-12-30_every_minute_failing.json', 56);
        $this->heartbeat(28 * 3600);
        $mine = $this->employee(self::T);
        $theirs = $this->employee(self::T2);

        $forMine = $this->health($mine);
        $forTheirs = $this->health($theirs);

        // "The organisation check is unchanged (the ledger rows are installation-wide: a scheduled command belongs to the installation, sub_institute_id NULL)."
        $this->assertSame($this->picture($forMine), $this->picture($forTheirs));
        $this->assertSame('failing', $forTheirs['problem']);
        $this->assertSame('Server 1', $forTheirs['hosts'][0]['host']);
        $this->assertStringNotContainsString('srv-internal-07', json_encode($forTheirs));
        $this->assertStringNotContainsString('SQLSTATE', json_encode($forTheirs));

        // The rule about names is by role, not by organisation: an administrator of the other organisation reads the same clock with its server names (unchanged).
        $this->assertSame('srv-internal-07', $this->health($this->admin(self::T2))['hosts'][0]['host']);
    }

    // ─── the ledger is not there ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_endpoint_still_answers_with_the_old_rule_when_the_ledger_table_is_absent(): void
    {
        $this->assertFalse(Schema::hasTable('g2g_platform_task_runs'), 'this host has no run ledger');
        $this->heartbeat(30);
        $admin = $this->admin();
        $employee = $this->employee();

        foreach ([$admin, $employee] as $as) {
            $data = $this->health($as);

            $this->assertSame('running', $data['status']);
            $this->assertSame('The clock is running.', $data['message'], 'no rhythm to name: the sentence the screen has always shown');
            $this->assertSame('unknown', $data['rhythm']);
            $this->assertNull($data['cadence_seconds']);
            $this->assertNull($data['problem']);
            $this->assertSame([], $data['ticks']);
            $this->assertNull($data['ledger_last_start_at']);
            $this->assertSame(30, $data['seconds_since']);
        }

        // and the old numbers decide: 200 s is late, 400 s is stopped
        DB::table(Tables::HEARTBEAT)->update(['last_tick_at' => Utc::ms($this->now->subSeconds(200))]);
        $this->assertSame('late', $this->health($employee)['status']);
        DB::table(Tables::HEARTBEAT)->update(['last_tick_at' => Utc::ms($this->now->subSeconds(400))]);
        $this->assertSame('stopped', $this->health($employee)['status']);
    }

    public function test_the_endpoint_still_answers_when_the_ledger_table_cannot_be_read(): void
    {
        // The table is there (the migration's own), and the first question put to it fails: the database drops the connection, a lock times out, a column was renamed. The strip must not
        // fail with it. (A table without the right columns would not do for this test: sqlite reads a missing column as a piece of text and answers without an error.)
        $this->ledger();
        $this->replay('live_2026-12-29_every_minute_healthy.json', 25);
        $this->heartbeat(400);
        $asked = 0;
        DB::beforeExecuting(function (string $query) use (&$asked) {
            if (str_contains($query, 'task_key')) {
                $asked++;

                throw new \RuntimeException('the ledger cannot be read right now');
            }
        });

        $data = $this->health($this->employee());

        $this->assertGreaterThan(0, $asked, 'the ledger WAS asked, and it failed');
        $this->assertSame('stopped', $data['status'], '400 s since the heartbeat, and no ledger to say otherwise: the old rule');
        $this->assertSame('unknown', $data['rhythm']);
        $this->assertNull($data['cadence_seconds']);
        $this->assertSame([], $data['ticks']);
        $this->assertNull($data['ledger_last_start_at']);
    }

    public function test_nothing_at_all_is_never_and_every_new_key_is_on_the_wire(): void
    {
        $data = $this->health($this->employee());

        $this->assertSame('never', $data['status']);
        $this->assertStringContainsString('never run', $data['message']);
        foreach (['cadence_seconds' => null, 'rhythm' => 'unknown', 'problem' => null, 'ticks' => [], 'ledger_last_start_at' => null] as $key => $expected) {
            $this->assertArrayHasKey($key, $data, "'$key' is always present");
            $this->assertSame($expected, $data[$key], $key);
        }
    }
}
