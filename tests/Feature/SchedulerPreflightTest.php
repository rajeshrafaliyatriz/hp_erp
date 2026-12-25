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
}
