<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `php artisan capability:approve-existing` (7 Dec 2026, owner: "approve all existing competencies of organisation 6; tenant-scoped and auditable").
 *
 * The command drives the SAME controller code as the screen's "Approve existing" button (ApprovalExistingTest pins that rule); what is pinned HERE is the command around it:
 *  - a DRY RUN is the default and writes nothing;
 *  - --apply needs an ACTIVE person of THAT organisation as the recorded approver, saves a before-image first and a summary after, approves exactly the never-submitted and waiting
 *    competencies of ONE organisation (never a rejected, archived, already approved, deleted or another organisation's one), one audit row each, and closes the waiting queue rows;
 *  - a second run approves nothing;
 *  - --rollback puts every competency and queue row back exactly as the before-image had it, but only where it is still as the approval left it, and writes one audit row;
 *  - it never switches the approval gate on.
 * In-memory sqlite; tenant ids 6421 / 6422 are sentinels.
 */
class CapabilityApproveExistingCommandTest extends TestCase
{
    private const T = 6421;

    private const OTHER = 6422;

    private const ADMIN = 31;

    private string $imageDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->imageDir = sys_get_temp_dir() . '/approve-existing-test-' . bin2hex(random_bytes(4));

        Schema::create('competency', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('code');
            $t->string('name');
            $t->string('status')->default('active');
            $t->string('approve_status')->nullable();
            $t->integer('version')->default(1);
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_competency_approvals', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('subject_type', 30);
            $t->unsignedBigInteger('subject_id');
            $t->string('subject_name', 191)->nullable();
            $t->string('status', 20)->default('pending');
            $t->text('note')->nullable();
            $t->unsignedBigInteger('submitted_by')->nullable();
            $t->string('submitted_by_name', 191)->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->unsignedBigInteger('reviewer_id')->nullable();
            $t->string('reviewer_name', 191)->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_competency_settings', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('scope', 50);
            $t->unsignedBigInteger('scope_id')->nullable();
            $t->string('key', 100);
            $t->text('value')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
        Schema::create('s_competency_activity_log', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('actor_name', 191)->nullable();
            $t->string('action', 191);
            $t->text('description')->nullable();
            $t->string('subject_type', 100)->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('subject_name', 191)->nullable();
            $t->string('changes', 50)->nullable();
            $t->timestamps();
        });
        Schema::create('tbluser', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->integer('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
        DB::table('tbluser')->insert([
            ['id' => self::ADMIN, 'sub_institute_id' => self::T, 'first_name' => 'Asha', 'last_name' => 'Admin', 'status' => 1],
            ['id' => 32, 'sub_institute_id' => self::OTHER, 'first_name' => 'Other', 'last_name' => 'Org', 'status' => 1],
            ['id' => 33, 'sub_institute_id' => self::T, 'first_name' => 'Gone', 'last_name' => 'Person', 'status' => 0],
        ]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->imageDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->imageDir);
        parent::tearDown();
    }

    private function competency(?string $approve, string $name, int $tenant = self::T, ?string $deletedAt = null): int
    {
        return (int) DB::table('competency')->insertGetId([
            'sub_institute_id' => $tenant, 'code' => strtoupper(substr(md5($name . $tenant), 0, 8)), 'name' => $name, 'status' => 'active',
            'approve_status' => $approve, 'created_at' => now(), 'updated_at' => '2026-01-01 00:00:00', 'updated_by' => 5, 'deleted_at' => $deletedAt,
        ]);
    }

    /** @return array<string,int> */
    private function world(): array
    {
        $w = [
            'never'    => $this->competency(null, 'Never Submitted'),
            'blank'    => $this->competency('', 'Blank State'),
            'waiting'  => $this->competency('Pending', 'Waiting One'),
            'rejected' => $this->competency('Rejected', 'Rejected One'),
            'archived' => $this->competency('Cancelled', 'Archived One'),
            'approved' => $this->competency('Approved', 'Already Approved'),
            'deleted'  => $this->competency(null, 'Deleted One', self::T, now()->toDateTimeString()),
            'foreign'  => $this->competency(null, 'Foreign One', self::OTHER),
        ];
        $w['queue'] = (int) DB::table('s_competency_approvals')->insertGetId([
            'sub_institute_id' => self::T, 'subject_type' => 'competency', 'subject_id' => $w['waiting'], 'subject_name' => 'Waiting One', 'status' => 'pending',
            'submitted_by' => 8, 'submitted_by_name' => 'Dev', 'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $w;
    }

    private function approveCommand(array $args)
    {
        return $this->artisan('capability:approve-existing', array_merge(['--image-dir' => $this->imageDir], $args));
    }

    /** @return array<int,string|null> approve_status by competency id */
    private function states(): array
    {
        return DB::table('competency')->orderBy('id')->pluck('approve_status', 'id')->all();
    }

    private function files(string $kind): array
    {
        return glob($this->imageDir . '/approve-existing-*-' . $kind . '.json') ?: [];
    }

    public function test_a_dry_run_is_the_default_prints_what_it_would_do_and_writes_nothing(): void
    {
        $this->world();
        $before = $this->states();
        $logs = DB::table('s_competency_activity_log')->count();

        $this->approveCommand(['--tenant' => (string) self::T])->expectsOutputToContain('Would approve: 3 (never submitted: 2, waiting for approval: 1)')->assertExitCode(0);

        $this->assertSame($before, $this->states());
        $this->assertSame($logs, DB::table('s_competency_activity_log')->count());
        $this->assertSame([], $this->files('before'));
    }

    public function test_apply_approves_exactly_the_never_submitted_and_waiting_ones_of_one_organisation_and_leaves_everything_else(): void
    {
        $w = $this->world();

        $this->approveCommand(['--tenant' => (string) self::T, '--actor' => (string) self::ADMIN, '--apply' => true])->expectsOutputToContain('approved 3 competencies')->assertExitCode(0);

        $states = $this->states();
        foreach (['never', 'blank', 'waiting'] as $key) {
            $this->assertSame('Approved', $states[$w[$key]], $key . ' is approved');
            $this->assertSame(self::ADMIN, (int) DB::table('competency')->where('id', $w[$key])->value('updated_by'), 'the recorded approver');
        }
        $this->assertSame('Rejected', $states[$w['rejected']]);
        $this->assertSame('Cancelled', $states[$w['archived']], 'an archived competency is not touched');
        $this->assertNull($states[$w['deleted']]);
        $this->assertNull($states[$w['foreign']], 'another organisation is never named');

        $this->assertSame('approved', DB::table('s_competency_approvals')->where('id', $w['queue'])->value('status'), 'the waiting queue row is closed');
        $this->assertSame(3, DB::table('s_competency_activity_log')->where('sub_institute_id', self::T)->where('action', 'like', '%approv%')->count(), 'one audit row each');
        $this->assertSame(0, DB::table('s_competency_activity_log')->where('sub_institute_id', self::OTHER)->count());
        $this->assertSame(0, DB::table('s_competency_settings')->count(), 'the approval gate is not switched on (nor any setting written)');
        $this->assertCount(1, $this->files('before'));
        $this->assertCount(1, $this->files('summary'));
        $image = json_decode((string) file_get_contents($this->files('before')[0]), true);
        $this->assertSame(3, count($image['competencies']), 'the before-image holds exactly the three');
    }

    public function test_a_second_run_approves_nothing_more(): void
    {
        $this->world();
        $this->approveCommand(['--tenant' => (string) self::T, '--actor' => (string) self::ADMIN, '--apply' => true])->assertExitCode(0);
        $logs = DB::table('s_competency_activity_log')->count();

        $this->approveCommand(['--tenant' => (string) self::T, '--actor' => (string) self::ADMIN, '--apply' => true])->expectsOutputToContain('Nothing to approve.')->assertExitCode(0);

        $this->assertSame($logs, DB::table('s_competency_activity_log')->count());
    }

    public function test_apply_is_refused_without_an_active_person_of_that_organisation_and_writes_nothing(): void
    {
        $this->world();
        $before = $this->states();

        $this->approveCommand(['--tenant' => (string) self::T, '--apply' => true])->assertExitCode(2);
        $this->approveCommand(['--tenant' => (string) self::T, '--actor' => '32', '--apply' => true])->assertExitCode(2);   // a person of ANOTHER organisation
        $this->approveCommand(['--tenant' => (string) self::T, '--actor' => '33', '--apply' => true])->assertExitCode(2);   // a disabled person
        $this->approveCommand(['--tenant' => 'abc', '--actor' => (string) self::ADMIN, '--apply' => true])->assertExitCode(2);

        $this->assertSame($before, $this->states());
        $this->assertSame([], $this->files('before'));
    }

    public function test_rollback_puts_each_competency_and_queue_row_back_but_only_where_it_is_still_as_the_approval_left_it(): void
    {
        $w = $this->world();
        $original = $this->states();
        $this->approveCommand(['--tenant' => (string) self::T, '--actor' => (string) self::ADMIN, '--apply' => true])->assertExitCode(0);
        $summary = $this->files('summary')[0];

        // a person has since changed one of them: the rollback must not take that back
        DB::table('competency')->where('id', $w['never'])->update(['approve_status' => 'Rejected', 'updated_by' => 77]);

        $this->approveCommand(['--rollback' => $summary])->expectsOutputToContain('Would put back: 2 competencies')->assertExitCode(0);
        $this->assertSame('Approved', $this->states()[$w['blank']], 'the dry run writes nothing');

        $this->approveCommand(['--rollback' => $summary, '--apply' => true])->assertExitCode(0);

        $states = $this->states();
        $this->assertSame($original[$w['blank']], $states[$w['blank']]);
        $this->assertSame($original[$w['waiting']], $states[$w['waiting']]);
        $this->assertSame('Rejected', $states[$w['never']], 'a change a person made afterwards is kept');
        $this->assertSame('pending', DB::table('s_competency_approvals')->where('id', $w['queue'])->value('status'), 'the queue row is waiting again');
        $this->assertSame(1, DB::table('s_competency_activity_log')->where('action', 'rolled_back_approve_existing')->count());
    }
}
