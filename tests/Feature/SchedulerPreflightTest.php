<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Concerns\BuildsNotificationWorld;
use Tests\TestCase;

/**
 * `php artisan scheduler:preflight`: the read-only report the person with the server runs ONCE before the clock is switched on (S1 / SCH, audit section 6).
 *
 * Which KIND of check this is: a feature test on in-memory sqlite with FAKE rows (organisation 6541 is a sentinel). It proves the report reads what it says it reads, prints the
 * numbers the audit asks for, writes nothing and prints no address. It does not run against the dev or live databases (the lead does that, with SELECT-only effect).
 */
class SchedulerPreflightTest extends TestCase
{
    use BuildsNotificationWorld;

    private const T = 6541;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildNotificationTables();
        Schema::create('g2g_platform_task_runs', function ($t) {
            $t->bigIncrements('id');
            $t->string('task_key', 191);
            $t->string('started_at', 30);
            $t->string('finished_at', 30)->nullable();
            $t->string('status', 16)->nullable();
        });
        Schema::create('document_library', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('hrms_emp_leaves', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('status', 20);
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('hrms_leave_approval_steps', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('leave_id');
            $t->string('status', 20);
            $t->timestamp('pending_since')->nullable();
            $t->timestamp('escalated_at')->nullable();
        });
        Schema::create('s_competency_certifications', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->date('expiry_date')->nullable();
            $t->string('status', 30)->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('cache_locks', function ($t) {
            $t->string('key')->primary();
            $t->string('owner');
            $t->integer('expiration');
        });
        config(['cache.default' => 'database']);
    }

    private function preflight(array $options = []): array
    {
        $exit = Artisan::call('scheduler:preflight', $options);

        return [$exit, Artisan::output()];
    }

    /** @return array<string, int> row counts of every table the world built, to prove nothing was written */
    private function counts(): array
    {
        $out = [];
        foreach (['g2g_event', 'g2g_event_delivery', 'g2g_notification', 'tbluser', 'g2g_platform_task_runs', 'document_library', 'hrms_leave_approval_steps', 'cache_locks', 's_competency_certifications'] as $table) {
            $out[$table] = DB::table($table)->count();
        }

        return $out;
    }

    public function test_it_reports_the_held_tasks_the_email_mode_and_the_schedule_and_writes_nothing_and_prints_no_address(): void
    {
        $this->addPerson(1, self::T, 'Asha', 'Rao');
        $before = $this->counts();

        [$exit, $output] = $this->preflight();

        $this->assertSame($before, $this->counts(), 'read-only');
        $this->assertSame(0, $exit, $output);
        $this->assertStringNotContainsString('@', $output, 'never an address');
        $this->assertStringContainsString('leave.escalate', $output);
        $this->assertStringContainsString('documents.purge_trash', $output);
        $this->assertMatchesRegularExpression('/e-mail mode\s+off/i', $output);
        $this->assertStringContainsString('sync:data', $output, 'it says the dead job is gone');
        $this->assertStringContainsString('Nothing was written', $output);
    }

    public function test_one_command_scheduled_again_with_other_arguments_is_not_scheduled_twice_but_the_same_line_twice_is(): void
    {
        $schedule = app(\Illuminate\Console\Scheduling\Schedule::class);
        $schedule->command('inspire --source=leave');
        $schedule->command('inspire --source=payroll');

        [, $output] = $this->preflight();
        $this->assertMatchesRegularExpression('/PASS\s+a command scheduled twice\s+none/i', $output, 'the same command with other arguments is a different schedule');

        $schedule->command('inspire --source=leave');
        [, $output] = $this->preflight();
        $this->assertMatchesRegularExpression('/FAIL\s+a command scheduled twice\s+inspire --source=leave/i', $output, 'the very same line twice still fails, and the line is named');
    }

    public function test_it_counts_what_the_held_jobs_and_the_first_sweeps_would_act_on(): void
    {
        DB::table('document_library')->insert([
            ['sub_institute_id' => self::T, 'deleted_at' => now()->subDays(45)], ['sub_institute_id' => self::T, 'deleted_at' => now()->subDays(31)],
            ['sub_institute_id' => self::T, 'deleted_at' => now()->subDays(5)], ['sub_institute_id' => self::T, 'deleted_at' => null],
        ]);
        DB::table('hrms_emp_leaves')->insert([['sub_institute_id' => self::T, 'status' => 'pending'], ['sub_institute_id' => self::T, 'status' => 'pending'], ['sub_institute_id' => self::T, 'status' => 'approved']]);
        DB::table('hrms_leave_approval_steps')->insert([
            ['sub_institute_id' => self::T, 'leave_id' => 1, 'status' => 'pending', 'pending_since' => now()->subDays(10), 'escalated_at' => null],
            ['sub_institute_id' => self::T, 'leave_id' => 2, 'status' => 'pending', 'pending_since' => now()->subDays(3), 'escalated_at' => null],
            ['sub_institute_id' => self::T, 'leave_id' => 2, 'status' => 'pending', 'pending_since' => now()->subHours(2), 'escalated_at' => null],   // not yet 24 hours
            ['sub_institute_id' => self::T, 'leave_id' => 1, 'status' => 'pending', 'pending_since' => now()->subDays(9), 'escalated_at' => now()],     // already escalated
            ['sub_institute_id' => self::T, 'leave_id' => 3, 'status' => 'pending', 'pending_since' => now()->subDays(9), 'escalated_at' => null],     // its request is decided
        ]);
        DB::table('s_competency_certifications')->insert([
            ['sub_institute_id' => self::T, 'expiry_date' => now()->subDays(40)->toDateString(), 'status' => 'valid'],
            ['sub_institute_id' => self::T, 'expiry_date' => now()->subDays(40)->toDateString(), 'status' => 'expired'],
            ['sub_institute_id' => self::T, 'expiry_date' => now()->subDays(40)->toDateString(), 'status' => 'revoked'],
            ['sub_institute_id' => self::T, 'expiry_date' => now()->addDays(40)->toDateString(), 'status' => 'valid'],
        ]);

        [, $output] = $this->preflight();

        $this->assertMatchesRegularExpression('/documents due for purge\s+2\b/i', $output, 'two documents have been in the trash longer than 30 days');
        $this->assertMatchesRegularExpression('/leave steps waiting\s+2\b.*' . self::T . '/i', $output, 'two steps of the organisation, none of the three that do not count');
        $this->assertMatchesRegularExpression('/stale credential status\s+1\b/i', $output, 'one credential is past its date and still says valid');
    }

    public function test_it_reads_the_graph_outbox_the_cache_store_and_the_overlap_locks(): void
    {
        [, $missing] = $this->preflight();
        $this->assertMatchesRegularExpression('/graph outbox table\s+MISSING/i', $missing);

        Schema::create('g2g_graph_outbox', function ($t) {
            $t->bigIncrements('id');
        });
        $sha = str_repeat('a', 40);
        DB::table('cache_locks')->insert([
            ['key' => 'laravel_cache_framework\\schedule-' . $sha, 'owner' => 'x', 'expiration' => time() + 7200],           // an overlap lock still held
            ['key' => 'laravel_cache_framework\\schedule-' . $sha . '0945', 'owner' => 'x', 'expiration' => time() + 7200],   // a one-server minute lock: not an overlap lock
            ['key' => 'laravel_cache_framework\\schedule-' . str_repeat('b', 40), 'owner' => 'x', 'expiration' => time() - 60], // already expired
        ]);

        [, $output] = $this->preflight();

        $this->assertMatchesRegularExpression('/graph outbox table\s+exists/i', $output);
        $this->assertMatchesRegularExpression('/cache store\s+database/i', $output);
        $this->assertMatchesRegularExpression('/stuck overlap locks\s+1\b/i', $output, 'only the held overlap lock counts');
    }

    public function test_an_array_cache_store_fails_the_preflight_because_it_can_hold_no_lock_between_runs(): void
    {
        config(['cache.default' => 'array']);

        [$exit, $output] = $this->preflight();

        $this->assertSame(1, $exit);
        $this->assertMatchesRegularExpression('/FAIL\s+cache store\s+array/i', $output);
    }

    public function test_releasing_the_hold_is_visible_in_the_report(): void
    {
        config(['platform_services.scheduler_hold' => []]);

        [, $output] = $this->preflight();

        $this->assertMatchesRegularExpression('/held tasks\s+none/i', $output);
    }

    public function test_it_lists_the_dispatcher_backlog_with_the_age_cutoff_and_the_worst_case_email_count_without_an_address(): void
    {
        $this->addPerson(101, self::T, 'Asha', 'Rao');
        DB::table('school_setup')->insert(['id' => self::T, 'outbound_email_enabled' => true]);
        foreach (['inapp', 'email'] as $channel) {
            $this->seedTemplate(['event_type' => 'learning.auto_assigned', 'channel' => $channel, 'locale' => 'en', 'subject' => 'S', 'body' => 'B', 'action_path' => null, 'is_active' => true]);
        }
        foreach ([now(), now()->subDays(20)] as $when) {
            DB::table('g2g_event')->insert([
                'event_uuid' => uniqid('e'), 'type' => 'learning.auto_assigned', 'sub_institute_id' => self::T, 'entity_type' => 'course', 'entity_id' => 1,
                'payload' => json_encode(['user_id' => 101]), 'idempotency_key' => uniqid('k'), 'occurred_at' => $when->format('Y-m-d H:i:s.v'), 'recorded_at' => $when->format('Y-m-d H:i:s.v'),
            ]);
        }

        [, $output] = $this->preflight();

        $this->assertMatchesRegularExpression('/dispatcher backlog\s+2 event\(s\), 1 older than 7 days/i', $output);
        $this->assertMatchesRegularExpression('/e-mails if e-mail were fully open\s+1\b/i', $output);
        $this->assertMatchesRegularExpression('/e-mails the scheduled line sends\s+0\b/i', $output);
        $this->assertStringNotContainsString('@', $output);
    }

    // ─── STEP 8: the clock and the queues (S4, 30 Dec 2026) ────────────────────────────────────────────────────────────────────────────
    //
    // Why it exists: on 29 Dec 2026 the live clock stopped doing anything while its ledger showed a start every minute. Every task whose output file the web user could no longer write died
    // within milliseconds (exit 1, one row in the ledger), and nothing said so. These tests pin what the new step prints: the clock's rhythm and its newest heartbeat (a WARN, never a FAIL, when
    // it starts but nothing gets done), the task whose output file did not change with its recorded start, and the rows in each queue. Facts used here are made up (sentinel organisation 6541
    // and fake queue rows); the output files are real files in the system's temporary folder with the age each test needs.

    /** @return array{0: string, 1: string} [status, detail] of the one line of STEP 8 with this name */
    private function step8Line(string $report, string $name): array
    {
        $at = strpos($report, 'STEP 8  The clock and the queues');
        $this->assertNotFalse($at, 'the report carries step 8');

        $found = [];
        foreach (explode("\n", substr($report, (int) $at)) as $text) {
            if (preg_match('/^\s*(PASS|INFO|WARN|FAIL)\s+' . preg_quote($name, '/') . '\s{2,}(.*)$/', $text, $m) === 1) {
                $found[] = [$m[1], trim($m[2])];
            }
        }
        $this->assertCount(1, $found, "step 8 has exactly one line named '{$name}'");

        return $found[0];
    }

    /**
     * One report from a FRESH command object. The command keeps its lines on itself, so a second `Artisan::call` on the same object would print the first report's lines again,
     * and these tests read the same database more than once.
     *
     * @param  array<string, mixed>  $options
     * @return array{0: int, 1: string}
     */
    private function freshReport(array $options = []): array
    {
        Artisan::registerCommand(new \App\Console\Commands\SchedulerPreflightCommand());
        $exit = Artisan::call('scheduler:preflight', $options);

        return [$exit, Artisan::output()];
    }

    private function step8Text(string $report): string
    {
        return substr($report, (int) strpos($report, 'STEP 8  The clock and the queues'));
    }

    /** The workflow engine's own tables (the real migration), so the clock line can read a heartbeat. */
    private function buildEngineTables(): void
    {
        (require base_path('database/migrations/2027_01_12_140000_create_g2g_automation_core_tables.php'))->up();
    }

    /** One heartbeat row, `$ago` seconds old. */
    private function heartbeat(int $ago): void
    {
        DB::table('g2g_automation_heartbeat')->insert(['host' => 'sentinel-host', 'last_tick_at' => gmdate('Y-m-d H:i:s', time() - $ago) . '.000', 'last_ok_at' => null, 'ticks' => 9, 'last_duration_ms' => 100]);
    }

    /** Ledger rows of one task: `$count` starts `$gap` seconds apart, the newest `$newestAgo` seconds ago. */
    private function ledgerRows(string $task, int $count, int $gap, int $newestAgo, ?string $status): void
    {
        for ($i = 0; $i < $count; $i++) {
            DB::table('g2g_platform_task_runs')->insert(['task_key' => $task, 'started_at' => gmdate('Y-m-d H:i:s', time() - $newestAgo - $i * $gap) . '.000', 'status' => $status]);
        }
    }

    /** A real file in the temporary folder, last changed `$ago` seconds before `$reference` (now unless given); removed when the test ends. */
    private function outputFile(int $ago, ?int $reference = null): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'h1clock-' . uniqid('', true) . '.log';
        file_put_contents($path, 'sentinel output');
        touch($path, ($reference ?? time()) - $ago);
        $this->beforeApplicationDestroyed(static function () use ($path) {
            @unlink($path);
        });

        return $path;
    }

    /** Point the scheduled entry of this artisan command at a file, or (with null) at nowhere. The entry is the real one from routes/console.php. */
    private function sendOutputOf(string $command, ?string $path, bool $append = false): void
    {
        Artisan::call('list');   // loads routes/console.php, which registers the schedule
        $found = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->filter(fn ($e) => preg_match('/artisan[\'"]?\s+(?:[\'"])?' . preg_quote($command, '/') . '(\s|$)/i', (string) $e->command) === 1);
        $this->assertCount(1, $found, "{$command} is scheduled once");
        $event = $found->first();
        if ($path === null) {
            $event->output = $event->getDefaultOutput();
            $event->shouldAppendOutput = false;
        } else {
            $append ? $event->appendOutputTo($path) : $event->sendOutputTo($path);
        }
    }

    public function test_step_8_says_so_when_the_workflow_tables_are_missing_and_when_the_clock_has_never_run(): void
    {
        [$exit, $output] = $this->freshReport();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('STEP 8  The clock and the queues', $output, 'the step is in the report');
        $this->assertLessThan(strpos($output, 'STEP 8'), strpos($output, 'STEP 7'), 'it comes after step 7');
        $this->assertSame('INFO', $this->step8Line($output, 'automation clock')[0]);
        $this->assertStringContainsString('not known', $this->step8Line($output, 'automation clock')[1], 'no workflow tables on this database');

        $this->buildEngineTables();
        [, $output] = $this->freshReport();

        [$status, $detail] = $this->step8Line($output, 'automation clock');
        $this->assertSame('INFO', $status);
        $this->assertStringContainsString('has never run on this database', $detail);
    }

    public function test_step_8_begins_by_saying_where_the_file_names_are_built_and_why_it_matters(): void
    {
        // The files this step compares are on the disk of the machine that ran the task, named from the command text of the copy of the application that built the schedule. Run with another
        // php, from another copy or on another machine than the cron line, this command looks at other files (on dev it printed a false warning for a 15-day-old file): so the first line of the
        // step says which php and which folder it was run with, and that the same copy and machine as the cron line are the safe way to run it (the php program alone does not change a name).
        [$exit, $output] = $this->freshReport();

        $lines = array_values(array_filter(array_map('rtrim', explode("\n", $this->step8Text($output))), static fn (string $line): bool => $line !== ''));
        $this->assertSame('STEP 8  The clock and the queues', $lines[0]);
        $this->assertMatchesRegularExpression('/^\s*INFO\s+where the file names are built\s{2,}/', $lines[1], 'it is the first line of the step');
        [$status, $detail] = $this->step8Line($output, 'where the file names are built');
        $this->assertSame('INFO', $status);
        $this->assertSame(
            PHP_BINARY . ' in ' . base_path() . ': the output files are in storage/logs of the copy of the application that runs the cron line, on that machine (their names come from the command, not from the php program);'
            . ' run this command from that copy, on that machine, or the lines below will not match what the clock does',
            $detail,
        );
        $this->assertStringContainsString('run this command from that copy, on that machine', $detail);
        $this->assertSame(0, $exit);
    }

    public function test_step_8_reads_a_healthy_per_minute_clock_as_a_pass_and_a_slow_one_as_a_warning_that_names_the_minutes(): void
    {
        $this->buildEngineTables();
        $this->heartbeat(19);
        $this->ledgerRows('automations:tick', 10, 60, 20, 'ok');

        [$exit, $output] = $this->freshReport();

        [$status, $detail] = $this->step8Line($output, 'automation clock');
        $this->assertSame(0, $exit);
        $this->assertSame('PASS', $status);
        $this->assertMatchesRegularExpression('/^running \(a start every minute; newest heartbeat \d+ s ago\)$/', $detail);
        $this->assertMatchesRegularExpression('/^10 start\(s\): 10 ok, 0 failed, 0 skipped, 0 not finished; newest start \d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $this->step8Line($output, 'automation clock, last hour')[1]);

        // A clock that starts only every 30 minutes (the live one of 16 Dec): running, but the person who looks after the server must know, and is told how late a workflow can be.
        DB::table('g2g_automation_heartbeat')->delete();
        DB::table('g2g_platform_task_runs')->delete();
        $this->heartbeat(600);
        $this->ledgerRows('automations:tick', 5, 1800, 600, 'ok');

        [$exit, $output] = $this->freshReport();

        [$status, $detail] = $this->step8Line($output, 'automation clock');
        $this->assertSame(0, $exit, 'a slow clock is a WARN, never a FAIL');
        $this->assertSame('WARN', $status);
        $this->assertStringContainsString('running, but workflows and reminders can start up to 30 minute(s) late (a start only every 30 minute(s); newest heartbeat 10 min ago)', $detail);
    }

    public function test_step_8_reads_a_clock_that_starts_every_minute_and_fails_every_time_as_a_warning_and_never_a_failure(): void
    {
        // The live clock of 29 Dec to 30 Dec: a start every minute, every one failed, the heartbeat frozen 28 hours ago.
        $this->buildEngineTables();
        $this->heartbeat(28 * 3600);
        $this->ledgerRows('automations:tick', 12, 60, 30, 'failed');
        $before = [DB::table('g2g_automation_heartbeat')->count(), DB::table('g2g_platform_task_runs')->count()];

        [$exit, $output] = $this->freshReport();

        [$status, $detail] = $this->step8Line($output, 'automation clock');
        $this->assertSame('WARN', $status);
        $this->assertStringContainsString('starts but gets nothing done', $detail);
        $this->assertStringContainsString('newest heartbeat 28 h ago', $detail);
        $this->assertStringContainsString('php artisan automations:tick', $detail, 'it says what to run by hand');
        $this->assertSame(0, $exit, 'a WARN never makes the command fail');
        $this->assertMatchesRegularExpression('/^12 start\(s\): 0 ok, 12 failed, 0 skipped, 0 not finished/', $this->step8Line($output, 'automation clock, last hour')[1]);
        $this->assertSame($before, [DB::table('g2g_automation_heartbeat')->count(), DB::table('g2g_platform_task_runs')->count()], 'read-only');
    }

    public function test_step_8_reads_a_clock_that_is_late_or_stopped_as_a_warning(): void
    {
        $this->buildEngineTables();
        $this->heartbeat(200);

        $this->assertSame('WARN', $this->step8Line($this->freshReport()[1], 'automation clock')[0], '200 s since the heartbeat is late');
        $this->assertStringContainsString('running late', $this->step8Line($this->freshReport()[1], 'automation clock')[1]);

        DB::table('g2g_automation_heartbeat')->delete();
        $this->heartbeat(2 * 3600);
        [$status, $detail] = $this->step8Line($this->freshReport()[1], 'automation clock');

        $this->assertSame('WARN', $status);
        $this->assertStringContainsString('stopped: scheduled workflows are not starting', $detail);
        $this->assertStringContainsString('newest heartbeat 2 h ago', $detail);
    }

    public function test_step_8_warns_when_a_task_started_but_its_output_file_did_not_change_and_names_the_owner_and_the_mode(): void
    {
        // The live outage of 29 Dec: the ledger says the task started, and its output file is as it was hours ago, because the shell could not open it and the command never ran.
        $file = $this->outputFile(3 * 3600);
        $this->sendOutputOf('communications:dispatch', $file);
        $this->ledgerRows('communications:dispatch', 1, 60, 120, 'failed');
        $before = [DB::table('g2g_platform_task_runs')->count(), filemtime($file)];

        [$exit, $output] = $this->freshReport();

        [$status, $detail] = $this->step8Line($output, 'stale output: communications:dispatch');
        $this->assertSame('WARN', $status);
        $this->assertMatchesRegularExpression('/^recorded as started, but its output file has not changed for 18[01] minutes: look at who owns the file and at its permissions \(owner [^,]+, mode \d{4}, /', $detail);
        $this->assertSame('WARN', $this->step8Line($output, 'output files of the tasks')[0]);
        $this->assertStringContainsString('1 of 1 task(s) that started in the last 15 minutes did not write to their output file', $this->step8Line($output, 'output files of the tasks')[1]);
        $this->assertSame(0, $exit, 'a WARN exits 0');
        $this->assertSame($before, [DB::table('g2g_platform_task_runs')->count(), filemtime($file)], 'it wrote nothing and touched nothing');
        $this->assertStringNotContainsString('@', $this->step8Text($output), 'never an address');
    }

    /** @return array<string, array{int, bool}> */
    public static function outputFileAgeAtTheStart(): array
    {
        return [
            'the file changed 299 s before the start' => [299, false],
            'the file changed exactly 300 s before the start: not MORE than five minutes' => [300, false],
            'the file changed 301 s before the start' => [301, true],
            'the file changed after the start (the run wrote to it)' => [-1, false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('outputFileAgeAtTheStart')]
    public function test_step_8_judges_a_task_by_whether_its_start_came_more_than_five_minutes_after_its_file_last_changed(int $secondsBeforeTheStart, bool $warned): void
    {
        $start = time() - 120;
        $file = $this->outputFile($secondsBeforeTheStart, $start);
        $this->sendOutputOf('communications:dispatch', $file);
        DB::table('g2g_platform_task_runs')->insert(['task_key' => 'communications:dispatch', 'started_at' => gmdate('Y-m-d H:i:s', $start) . '.000', 'status' => 'ok']);

        [, $output] = $this->freshReport();

        $this->assertStringContainsString('output files of the tasks', $output);
        $this->assertSame($warned, str_contains($output, 'stale output: communications:dispatch'));
        $this->assertSame($warned ? 'WARN' : 'PASS', $this->step8Line($output, 'output files of the tasks')[0]);
    }

    public function test_step_8_calls_a_missing_output_file_information_and_not_a_warning(): void
    {
        $this->sendOutputOf('communications:dispatch', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'h1clock-never-written-' . uniqid('', true) . '.log');
        $this->ledgerRows('communications:dispatch', 1, 60, 120, 'ok');

        [$exit, $output] = $this->freshReport();

        [$status, $detail] = $this->step8Line($output, 'output file: communications:dispatch');
        $this->assertSame('INFO', $status);
        $this->assertStringContainsString('has no output file yet', $detail);
        $this->assertStringNotContainsString('stale output', $output);
        $this->assertSame(0, $exit);
    }

    public function test_step_8_leaves_a_held_task_and_a_guarded_one_alone_however_old_their_files_are(): void
    {
        // leave:escalate is held by default (SCHEDULER_HOLD) and g2g:graph-drain is guarded while its table is missing (this database has none): neither is started by the clock, so a file
        // that has not changed is the right state of things, and a recent row for them (a person pressing "Run now") must not make a finding.
        $held = $this->outputFile(3 * 3600);
        $guarded = $this->outputFile(3 * 3600);
        $this->sendOutputOf('leave:escalate', $held);
        $this->sendOutputOf('g2g:graph-drain', $guarded);
        $this->ledgerRows('leave:escalate', 1, 60, 120, 'ok');
        $this->ledgerRows('g2g:graph-drain', 1, 60, 120, 'ok');

        [$exit, $output] = $this->freshReport();

        $this->assertSame(0, $exit);
        $this->assertStringNotContainsString('stale output', $output, 'a held or guarded task is not warned about');
        $this->assertStringContainsString('no task that started in the last 15 minutes has an output file to compare', $this->step8Line($output, 'output files of the tasks')[1]);

        // The hold is the reason: release it and the same row and the same file are a finding.
        config(['platform_services.scheduler_hold' => []]);
        [, $output] = $this->freshReport();

        $this->assertStringContainsString('stale output: leave:escalate', $output);
        $this->assertStringNotContainsString('stale output: g2g:graph-drain', $output, 'the guard is still there');
    }

    public function test_step_8_does_not_count_a_skipped_row_a_start_and_looks_only_at_the_last_fifteen_minutes(): void
    {
        $file = $this->outputFile(3 * 3600);
        $this->sendOutputOf('communications:dispatch', $file);
        // A skipped row (the previous run had not finished) is no start: the run never opened its file.
        $this->ledgerRows('communications:dispatch', 1, 60, 60, 'skipped');
        // A real start, but 16 minutes ago: older than the window.
        $this->ledgerRows('communications:dispatch', 1, 60, 16 * 60, 'failed');

        [, $output] = $this->freshReport();

        $this->assertStringNotContainsString('stale output', $output);
        $this->assertStringContainsString('no task started in the last 15 minutes', $this->step8Line($output, 'output files of the tasks')[1]);

        // 14 minutes ago is inside it.
        $this->ledgerRows('communications:dispatch', 1, 60, 14 * 60, 'failed');
        [, $output] = $this->freshReport();

        $this->assertStringContainsString('stale output: communications:dispatch', $output);
    }

    public function test_step_8_does_not_judge_a_file_that_is_only_appended_to(): void
    {
        // `>>` leaves the file as it was when the command prints nothing, so a quiet task proves nothing about it.
        $file = $this->outputFile(3 * 3600);
        $this->sendOutputOf('communications:dispatch', $file, true);
        $this->ledgerRows('communications:dispatch', 1, 60, 120, 'ok');

        [, $output] = $this->freshReport();

        $this->assertStringNotContainsString('stale output', $output);
        $this->assertStringContainsString('no task that started in the last 15 minutes has an output file to compare', $this->step8Line($output, 'output files of the tasks')[1]);
    }

    public function test_step_8_does_not_judge_an_entry_whose_output_goes_nowhere(): void
    {
        // An entry with no output file (the default output, /dev/null) has no file that could be stale or missing.
        $this->sendOutputOf('communications:dispatch', null);
        $this->ledgerRows('communications:dispatch', 1, 60, 120, 'ok');

        [, $output] = $this->freshReport();

        $this->assertStringNotContainsString('stale output', $output);
        $this->assertStringNotContainsString('output file: communications:dispatch', $output, 'no "missing file" line for a file that was never meant to exist');
        $this->assertStringContainsString('no task that started in the last 15 minutes has an output file to compare', $this->step8Line($output, 'output files of the tasks')[1]);
    }

    public function test_step_8_looks_back_exactly_fifteen_minutes(): void
    {
        // With the clock held still, a start 15 minutes and a millisecond ago is outside the window and one exactly 15 minutes ago is inside it.
        \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-12-30 12:00:00', 'UTC'));
        $this->beforeApplicationDestroyed(static function () {
            \Carbon\CarbonImmutable::setTestNow();
        });
        $file = $this->outputFile(3 * 3600, strtotime('2026-12-30 11:45:00 UTC'));
        $this->sendOutputOf('communications:dispatch', $file);
        DB::table('g2g_platform_task_runs')->insert(['task_key' => 'communications:dispatch', 'started_at' => '2026-12-30 11:44:59.999', 'status' => 'ok']);

        [, $output] = $this->freshReport();

        $this->assertStringNotContainsString('stale output', $output, 'a start 15 minutes and a millisecond ago is outside the window');

        DB::table('g2g_platform_task_runs')->insert(['task_key' => 'communications:dispatch', 'started_at' => '2026-12-30 11:45:00.000', 'status' => 'ok']);
        [, $output] = $this->freshReport();

        $this->assertStringContainsString('stale output: communications:dispatch', $output, 'a start exactly 15 minutes ago is inside it');
    }

    public function test_step_8_names_the_file_a_scheduled_entry_really_writes_to(): void
    {
        // The path the check compares is the one TaskRunLedger::track gives every entry: storage/logs/schedule-<sha1 of the entry's mutex name>.log.
        Artisan::call('list');
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'communications:dispatch'));
        $this->assertCount(1, $events);
        $event = $events->first();

        $this->assertSame(storage_path('logs/schedule-' . sha1($event->mutexName()) . '.log'), $event->output);
        $this->assertFalse($event->shouldAppendOutput, 'a quiet run still truncates the file, so its modification time follows the run');
    }

    public function test_step_8_lists_each_queue_with_its_rows_its_oldest_age_and_the_rows_tried_before_and_the_failed_jobs(): void
    {
        Schema::create('jobs', function ($t) {
            $t->bigIncrements('id');
            $t->string('queue');
            $t->longText('payload');
            $t->unsignedTinyInteger('attempts');
            $t->unsignedInteger('reserved_at')->nullable();
            $t->unsignedInteger('available_at');
            $t->unsignedInteger('created_at');
        });
        Schema::create('failed_jobs', function ($t) {
            $t->bigIncrements('id');
            $t->string('uuid');
            $t->text('connection');
            $t->text('queue');
            $t->longText('payload');
            $t->longText('exception');
            $t->timestamp('failed_at')->nullable();
        });
        $old = time() - 90 * 86400;
        foreach ([[$old, 0], [$old + 600, 0], [$old + 1200, 1]] as [$created, $attempts]) {
            DB::table('jobs')->insert(['queue' => 'documents', 'payload' => '{"displayName":"Fake\\\\Job"}', 'attempts' => $attempts, 'available_at' => $created, 'created_at' => $created]);
        }
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => time() - 600, 'created_at' => time() - 600]);
        DB::table('failed_jobs')->insert([
            ['uuid' => 'a', 'connection' => 'database', 'queue' => 'signals', 'payload' => '{}', 'exception' => 'boom, someone@example.org', 'failed_at' => '2026-10-10 12:00:00'],
            ['uuid' => 'b', 'connection' => 'database', 'queue' => 'signals', 'payload' => '{}', 'exception' => 'boom', 'failed_at' => '2026-10-09 08:00:00'],
        ]);
        $before = [DB::table('jobs')->count(), DB::table('failed_jobs')->count()];

        [$exit, $output] = $this->freshReport();

        [$status, $detail] = $this->step8Line($output, 'queue: documents');
        $this->assertSame('WARN', $status, 'one row has attempts above 0');
        $this->assertStringContainsString('3 row(s) waiting; oldest 90 days old (' . gmdate('Y-m-d H:i', $old) . ' UTC); 1 row(s) with attempts above 0', $detail);
        [$status, $detail] = $this->step8Line($output, 'queue: default');
        $this->assertSame('INFO', $status);
        $this->assertMatchesRegularExpression('/^1 row\(s\) waiting; oldest (9|10) min old \(.* UTC\); 0 row\(s\) with attempts above 0$/', $detail);
        $this->assertSame(['INFO', '2 row(s); the newest failed at 2026-10-10 12:00:00'], $this->step8Line($output, 'failed jobs'));
        $this->assertSame(['INFO', 'cannot be seen from here: this command reads the database only. To look for one, on the server run: ps -eo user,pid,etime,cmd | grep "queue:work" (the grep itself is one of the lines it prints)'], $this->step8Line($output, 'queue worker'));
        $this->assertSame(0, $exit);
        $this->assertSame($before, [DB::table('jobs')->count(), DB::table('failed_jobs')->count()], 'read-only');
        $this->assertStringNotContainsString('example.org', $output, 'the text of a failure is never printed: it can hold an address');
        $this->assertStringNotContainsString('@', $this->step8Text($output), 'never an address');
    }

    public function test_step_8_does_not_call_a_job_a_healthy_worker_is_working_on_right_now_put_back_but_does_when_nobody_holds_it(): void
    {
        Schema::create('jobs', function ($t) {
            $t->bigIncrements('id');
            $t->string('queue');
            $t->longText('payload');
            $t->unsignedTinyInteger('attempts');
            $t->unsignedInteger('reserved_at')->nullable();
            $t->unsignedInteger('available_at');
            $t->unsignedInteger('created_at');
        });
        $now = time();
        // documents: one job a worker took five seconds ago (attempts 1, being done); signals: one taken a day ago and never finished; default: one taken and put back (attempts 2, no reservation).
        DB::table('jobs')->insert([
            ['queue' => 'documents', 'payload' => '{}', 'attempts' => 1, 'reserved_at' => $now - 5, 'available_at' => $now - 60, 'created_at' => $now - 60],
            ['queue' => 'signals', 'payload' => '{}', 'attempts' => 1, 'reserved_at' => $now - 86400, 'available_at' => $now - 90000, 'created_at' => $now - 90000],
            ['queue' => 'default', 'payload' => '{}', 'attempts' => 2, 'reserved_at' => null, 'available_at' => $now - 600, 'created_at' => $now - 600],
        ]);

        [, $output] = $this->freshReport();

        [$status, $detail] = $this->step8Line($output, 'queue: documents');
        $this->assertSame('INFO', $status, 'a job being worked on is not a problem');
        $this->assertStringContainsString('1 row(s) with attempts above 0; 1 being worked on now', $detail);
        $this->assertStringNotContainsString('put back', $detail);
        [$status, $detail] = $this->step8Line($output, 'queue: signals');
        $this->assertSame('WARN', $status, 'a job reserved a day ago, longer than any worker keeps one, is one nobody holds');
        $this->assertStringContainsString('1 row(s) with attempts above 0', $detail);
        $this->assertStringNotContainsString('being worked on now', $detail);
        $this->assertStringContainsString('put back', $detail);
        [$status, $detail] = $this->step8Line($output, 'queue: default');
        $this->assertSame('WARN', $status, 'a job that was taken and put back (never reserved) is one nobody holds');
        $this->assertStringContainsString('1 row(s) with attempts above 0', $detail);
        $this->assertStringContainsString('put back', $detail);
    }

    public function test_step_8_does_not_compare_this_machines_output_files_with_another_database_when_one_is_chosen(): void
    {
        // A ledger read from another server says nothing about the files on this disk: with --database the file check is not made, and says why (it printed a false warning before).
        [$exit, $output] = $this->freshReport(['--database' => (string) config('database.default')]);

        [$status, $detail] = $this->step8Line($output, 'output files of the tasks');
        $this->assertSame('INFO', $status);
        $this->assertStringContainsString("not checked: this run reads the database '" . config('database.default') . "'", $detail);
        $this->assertStringContainsString('run this command on that machine, without --database', $detail);
        $this->assertStringNotContainsString('stale output', $this->step8Text($output));
        $this->assertSame(0, $exit);
    }

    public function test_step_8_says_so_when_there_is_no_jobs_table_or_nothing_in_it_and_always_says_a_worker_cannot_be_seen(): void
    {
        [$exit, $output] = $this->freshReport();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('no jobs table on this database', $this->step8Line($output, 'queues')[1]);
        $this->assertStringContainsString('no failed_jobs table on this database', $this->step8Line($output, 'failed jobs')[1]);
        $this->assertStringContainsString('ps -eo user,pid,etime,cmd | grep "queue:work"', $this->step8Line($output, 'queue worker')[1]);

        Schema::create('jobs', function ($t) {
            $t->bigIncrements('id');
            $t->string('queue');
            $t->unsignedTinyInteger('attempts');
            $t->unsignedInteger('reserved_at')->nullable();
            $t->unsignedInteger('created_at');
        });
        Schema::create('failed_jobs', function ($t) {
            $t->bigIncrements('id');
            $t->timestamp('failed_at')->nullable();
        });
        [, $output] = $this->freshReport();

        $this->assertSame(['PASS', 'nothing is waiting in any queue'], $this->step8Line($output, 'queues'));
        $this->assertSame(['INFO', '0 row(s)'], $this->step8Line($output, 'failed jobs'));
        $this->assertStringContainsString('ps -eo user,pid,etime,cmd | grep "queue:work"', $this->step8Line($output, 'queue worker')[1]);
    }
}
