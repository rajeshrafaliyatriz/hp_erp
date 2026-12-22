<?php

namespace Tests\Feature;

use App\Models\auth\tbluserModel;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The times the task module sends carry their offset (Track A6, 8 Dec 2026; FINDINGS Bug 1.2.1).
 *
 * The comments, the activity feed, the audit log, the extension queue and the backlog sent the stored wall clock as "2026-12-08 07:54:08", with the zone left off, and every
 * browser read that as its own zone: a task created a moment ago read "6 h ago" in Kolkata. Each of the four emitters below now sends "2026-12-08T07:54:08+00:00".
 *
 * Every stored value is zone-less on purpose: that is what a datetime column hands back, so a test that stored an ISO string would prove nothing about the fix.
 *
 * The profile ids (9631, 9632) are used by no other test: RoleKey caches a profile's role for the life of the process.
 */
class TaskManagementTimesOnTheWireTest extends TestCase
{
    private const T = 1;

    /** A zone-less stored value, and the ISO text the API must send for it (the app zone is UTC). */
    private const STORED = '2026-12-08 07:54:08';

    private const SENT = '2026-12-08T07:54:08+00:00';

    private const TABLES = [
        'personal_access_tokens', 'tbluserprofilemaster', 'tbluser', 'hrms_departments', 'task', 'task_deadline_extensions', 'task_management_project_tasks',
        'g2g_event', 'g2g_audit_log', 'task_management_comments', 'task_management_backlog_items', 'task_management_projects', 'task_management_workstreams',
    ];

    private int $admin;

    private int $assignee;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-08 07:54:08');
        config(['app.timezone' => 'UTC']);

        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }

        // The functions the real queries use and sqlite does not have.
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('CONCAT_WS', fn (...$parts) => implode((string) array_shift($parts), array_filter($parts, fn ($p) => $p !== null && $p !== '')), -1);
        $pdo->sqliteCreateFunction('LOCATE', fn ($needle, $haystack) => ($at = strpos((string) $haystack, (string) $needle)) === false ? 0 : $at + 1, 2);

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
        Schema::create('tbluserprofilemaster', function (Blueprint $t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });
        Schema::create('tbluser', function (Blueprint $t) {
            $t->id();
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('middle_name')->nullable();
            $t->string('last_name')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->integer('status')->default(1);
        });
        Schema::create('hrms_departments', function (Blueprint $t) {
            $t->id();
            $t->string('department');
        });
        Schema::create('task', function (Blueprint $t) {
            $t->id();
            $t->string('task_title');
            $t->date('task_date')->nullable();
            $t->string('status')->nullable();
            $t->string('task_type')->nullable();
            $t->unsignedBigInteger('task_allocated')->nullable();
            $t->unsignedBigInteger('task_allocated_to')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->default(self::T);
            $t->string('syear')->default('2026');
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('task_deadline_extensions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('task_id');
            $t->unsignedBigInteger('requested_by');
            $t->date('requested_date');
            $t->date('original_date')->nullable();
            $t->smallInteger('days_requested')->nullable();
            $t->text('reason')->nullable();
            $t->string('status', 20)->default('pending');
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->timestamp('decided_on')->nullable();
            $t->text('decision_remarks')->nullable();
            $t->timestamps();
        });
        Schema::create('task_management_project_tasks', function (Blueprint $t) {
            $t->unsignedBigInteger('task_id');
            $t->unsignedBigInteger('project_id');
        });
        Schema::create('g2g_event', function (Blueprint $t) {
            $t->id();
            $t->string('type');
            $t->string('entity_type');
            $t->unsignedBigInteger('entity_id')->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->dateTime('occurred_at');
        });
        Schema::create('g2g_audit_log', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('entity_type');
            $t->unsignedBigInteger('entity_id')->nullable();
            $t->string('type');
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->text('detail')->nullable();
            $t->dateTime('occurred_at');
        });
        Schema::create('task_management_comments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('task_id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('author_id')->nullable();
            $t->text('content');
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('task_management_projects', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('code')->nullable();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('syear', 50);
        });
        Schema::create('task_management_workstreams', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->string('name');
        });
        Schema::create('task_management_backlog_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('syear', 50);
            $t->unsignedBigInteger('project_id')->nullable();
            $t->unsignedBigInteger('workstream_id')->nullable();
            $t->unsignedBigInteger('task_id')->nullable();
            $t->string('title');
            $t->text('notes')->nullable();
            $t->string('type')->default('REQUEST');
            $t->string('priority')->default('Medium');
            $t->string('status')->default('OPEN');
            $t->integer('rank')->default(0);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        DB::table('tbluserprofilemaster')->insert([
            ['id' => 9631, 'name' => 'Employee', 'role_key' => 'employee'],
            ['id' => 9632, 'name' => 'Admin', 'role_key' => 'administrator'],
        ]);
        $this->admin = DB::table('tbluser')->insertGetId(['user_name' => 'ada', 'first_name' => 'Ada', 'last_name' => 'Admin', 'sub_institute_id' => self::T, 'user_profile_id' => 9632]);
        $this->assignee = DB::table('tbluser')->insertGetId(['user_name' => 'asha', 'first_name' => 'Asha', 'last_name' => 'Assignee', 'sub_institute_id' => self::T, 'user_profile_id' => 9631]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
        parent::tearDown();
    }

    /** @return array<string, string> */
    private function as(int $userId): array
    {
        return ['Authorization' => 'Bearer ' . tbluserModel::find($userId)->createToken('t')->plainTextToken];
    }

    private function read(string $uri, int $user)
    {
        return $this->withHeaders($this->as($user))->getJson('/api/task-management/' . $uri . (str_contains($uri, '?') ? '&' : '?') . 'syear=2026');
    }

    private function task(): int
    {
        return DB::table('task')->insertGetId([
            'task_title' => 'Vendor audit', 'task_date' => '2026-12-12', 'status' => 'PENDING', 'task_type' => 'High',
            'task_allocated' => $this->admin, 'task_allocated_to' => $this->assignee, 'created_by' => $this->admin,
        ]);
    }

    public function test_the_activity_feed_sends_comments_and_events_with_their_offset(): void
    {
        $task = $this->task();
        DB::table('g2g_event')->insert(['type' => 'task.created', 'entity_type' => 'task', 'entity_id' => $task, 'actor_id' => $this->admin, 'sub_institute_id' => self::T, 'occurred_at' => '2026-12-08 07:54:49.393']);
        DB::table('task_management_comments')->insert(['task_id' => $task, 'sub_institute_id' => self::T, 'author_id' => $this->assignee, 'content' => 'On it', 'created_at' => self::STORED]);

        $feed = $this->read("workspace/{$task}/activity", $this->assignee)->assertOk()->json('data.activity');

        $this->assertSame(['created', 'comment'], array_column($feed, 'type'), 'newest first');
        $this->assertSame('2026-12-08T07:54:49+00:00', $feed[0]['created_at'], 'an event time that came out as "2026-12-08 07:54:49.393"');
        $this->assertSame(self::SENT, $feed[1]['created_at'], 'a comment time that came out as "2026-12-08 07:54:08"');
    }

    public function test_the_audit_log_and_its_csv_send_the_time_with_its_offset(): void
    {
        $task = $this->task();
        DB::table('g2g_audit_log')->insert(['sub_institute_id' => self::T, 'entity_type' => 'task', 'entity_id' => $task, 'type' => 'task.updated', 'actor_id' => $this->admin, 'detail' => '{"subject":"x"}', 'occurred_at' => self::STORED]);

        $logs = $this->read('audit-logs', $this->admin)->assertOk()->json('data.logs');
        $this->assertCount(1, $logs);
        $this->assertSame('updated', $logs[0]['event']);
        $this->assertSame(self::SENT, $logs[0]['created_at']);

        $csv = $this->read('audit-logs/export', $this->admin)->assertOk()->streamedContent();
        $this->assertStringContainsString(self::SENT, $csv, 'the export is read outside a browser, where a bare wall clock is the more ambiguous');
        $this->assertStringNotContainsString(self::STORED, $csv);
    }

    public function test_the_extension_queue_and_its_csv_send_the_time_with_its_offset(): void
    {
        $task = $this->task();
        DB::table('task_deadline_extensions')->insert([
            'sub_institute_id' => self::T, 'task_id' => $task, 'requested_by' => $this->assignee, 'requested_date' => '2026-12-15', 'original_date' => '2026-12-12',
            'days_requested' => 3, 'reason' => 'Supplier is late', 'status' => 'approved', 'decided_by' => $this->admin, 'decided_on' => '2026-12-08 08:10:00',
            'created_at' => self::STORED, 'updated_at' => self::STORED,
        ]);

        $row = $this->read('deadline-extensions/queue', $this->admin)->assertOk()->json('data.requests.0');
        $this->assertSame(self::SENT, $row['created_at']);
        $this->assertSame('2026-12-08T08:10:00+00:00', $row['decided_on']);

        $pending = DB::table('task_deadline_extensions')->insertGetId([
            'sub_institute_id' => self::T, 'task_id' => $task, 'requested_by' => $this->assignee, 'requested_date' => '2026-12-20', 'original_date' => '2026-12-15',
            'days_requested' => 5, 'reason' => 'Still late', 'status' => 'pending', 'created_at' => self::STORED, 'updated_at' => self::STORED,
        ]);
        $rows = $this->read("deadline-extensions?task_id={$task}", $this->admin)->assertOk()->json('data.extensions');
        $byId = array_column($rows, null, 'id');
        $this->assertNull($byId[(string) $pending]['decided_on'], 'nothing decided yet stays null, not a made-up time');
        $this->assertSame(self::SENT, $byId[(string) $pending]['created_at']);

        $csv = $this->read('deadline-extensions/queue/export', $this->admin)->assertOk()->streamedContent();
        $this->assertStringContainsString(self::SENT, $csv);
    }

    public function test_the_backlog_list_and_a_new_item_send_the_time_with_its_offset(): void
    {
        DB::table('task_management_backlog_items')->insert(['sub_institute_id' => self::T, 'syear' => '2026', 'title' => 'Post on social media', 'rank' => 1000, 'created_at' => self::STORED, 'updated_at' => self::STORED]);

        $items = $this->read('backlog', $this->assignee)->assertOk()->json('data.items');
        $this->assertSame(self::SENT, $items[0]['created_at']);

        // A new item is stamped with now() and read back through the same list: the whole round trip, not only a seeded row.
        $this->withHeaders($this->as($this->assignee))->postJson('/api/task-management/backlog', ['title' => 'Write the brief', 'syear' => '2026'])->assertCreated();
        $titles = $this->read('backlog', $this->assignee)->json('data.items');
        $fresh = collect($titles)->firstWhere('title', 'Write the brief');
        $this->assertSame(self::SENT, $fresh['created_at'], 'created at the frozen now(), 07:54:08 UTC');
    }

    public function test_an_app_zone_that_is_not_utc_prints_its_own_offset(): void
    {
        // A stored wall clock means the zone the app wrote it in. Here that is Kolkata, so the same stored text must carry +05:30, not +00:00.
        config(['app.timezone' => 'Asia/Kolkata']);
        $task = $this->task();
        DB::table('task_management_comments')->insert(['task_id' => $task, 'sub_institute_id' => self::T, 'author_id' => $this->assignee, 'content' => 'On it', 'created_at' => self::STORED]);

        $feed = $this->read("workspace/{$task}/activity", $this->assignee)->assertOk()->json('data.activity');

        $this->assertSame('2026-12-08T07:54:08+05:30', $feed[0]['created_at']);
    }
}
