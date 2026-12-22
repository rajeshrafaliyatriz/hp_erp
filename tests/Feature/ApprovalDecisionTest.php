<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\ApprovalController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use Tests\Support\CreatesEventStore;

/**
 * TWO RULES ON A DECISION (FO10, DEC6 = A): a rejection needs a reason, and an organisation may switch self-approval off.
 *
 * Before this step a rejection could be saved with no reason ("Reason (optional)"), so the person who had to fix it learned nothing; and whoever submitted a competency could also
 * approve it themselves (the audit called it "self-approval allowed").
 *
 * What is pinned, and why:
 *  - REJECT without a reason (empty or only spaces) is a 422 for a competency and for a framework, and NOTHING moves: the queue row stays pending, the subject keeps its state, no audit row;
 *    with a reason it is saved on the queue row, the subject becomes Rejected, and the audit row carries the reason. APPROVING still needs none, exactly as before;
 *  - self-approval is ALLOWED by default (today). With the organisation's switch OFF the submitter's own approve is a 403 that says why and changes nothing; somebody else may approve it;
 *    rejecting your own submission is still allowed (it is a withdrawal, not an approval); a submission with no known submitter has nobody to be "own";
 *  - bulk approve with the switch ON is byte-for-byte what it was (`approved` only); with it OFF it approves everything that is not the caller's own, says how many it left, and refuses
 *    outright (403) when everything pending is the caller's own;
 *  - another organisation's switch never decides this organisation's answer.
 *
 * The REAL controller is driven; only the login lookup is replaced by a subclass. In-memory sqlite. Tenant ids 6431 / 6432 are sentinels.
 */
class ApprovalDecisionTest extends TestCase
{
    use CreatesEventStore;

    private const T = 6431;

    private const OTHER = 6432;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createEventStoreTable();
        Schema::create('competency', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->string('approve_status')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('s_competency_frameworks', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('name');
            $t->string('status')->default('draft');
            $t->unsignedBigInteger('updated_by')->nullable();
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
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
        });
        DB::table('tbluser')->insert([
            ['id' => 7, 'first_name' => 'Hira', 'last_name' => 'Manager'],
            ['id' => 8, 'first_name' => 'Dev', 'last_name' => 'Colleague'],
            ['id' => 9, 'first_name' => 'Asha', 'last_name' => 'Reviewer'],
        ]);
    }

    /** One pending competency submitted by $by (null = no known submitter) with its queue row. @return array{competency: int, queue: int} */
    private function submitted(string $name, ?int $by, int $tenant = self::T): array
    {
        $competency = (int) DB::table('competency')->insertGetId(['sub_institute_id' => $tenant, 'name' => $name, 'approve_status' => 'Pending']);
        $queue = (int) DB::table('s_competency_approvals')->insertGetId([
            'sub_institute_id' => $tenant, 'subject_type' => 'competency', 'subject_id' => $competency, 'subject_name' => $name, 'status' => 'pending',
            'note' => 'Please review', 'submitted_by' => $by, 'submitted_by_name' => 'Someone', 'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['competency' => $competency, 'queue' => $queue];
    }

    private function submittedFramework(string $name, int $by): array
    {
        $framework = (int) DB::table('s_competency_frameworks')->insertGetId(['sub_institute_id' => self::T, 'name' => $name, 'status' => 'draft']);
        $queue = (int) DB::table('s_competency_approvals')->insertGetId([
            'sub_institute_id' => self::T, 'subject_type' => 'framework', 'subject_id' => $framework, 'subject_name' => $name, 'status' => 'pending',
            'submitted_by' => $by, 'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['framework' => $framework, 'queue' => $queue];
    }

    private function selfApprovalOff(int $tenant = self::T): void
    {
        DB::table('s_competency_settings')->insert(['sub_institute_id' => $tenant, 'scope' => 'approval', 'scope_id' => null, 'key' => 'self_approval_allowed', 'value' => '0']);
    }

    private function as(int $user, int $tenant = self::T): ApprovalController
    {
        return new class($tenant, $user) extends ApprovalController {
            public function __construct(private int $tenant, private int $user) {}

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->tenant, 'user_id' => $this->user];
            }
        };
    }

    private function decide(int $user, int $queueId, string $decision, ?string $note = null, int $tenant = self::T): array
    {
        $body = ['decision' => $decision] + ($note === null ? [] : ['note' => $note]);
        $response = $this->as($user, $tenant)->update(Request::create('/x', 'PUT', $body), $queueId);

        return ['status' => $response->getStatusCode(), 'body' => $response->getData(true)];
    }

    private function bulk(int $user, array $ids = []): array
    {
        $response = $this->as($user)->bulkApprove(Request::create('/x', 'POST', $ids === [] ? [] : ['ids' => $ids]));

        return ['status' => $response->getStatusCode(), 'body' => $response->getData(true)];
    }

    private function queueStatus(int $id): string
    {
        return (string) DB::table('s_competency_approvals')->where('id', $id)->value('status');
    }

    private function competencyState(int $id): ?string
    {
        return DB::table('competency')->where('id', $id)->value('approve_status');
    }

    public function test_a_rejection_needs_a_reason_and_nothing_moves_without_one_while_an_approval_still_needs_none(): void
    {
        $a = $this->submitted('Secure Software Engineering', 8);

        foreach ([null, '', '   '] as $missing) {
            $refused = $this->decide(7, $a['queue'], 'reject', $missing);
            $this->assertSame(422, $refused['status'], 'reason: ' . var_export($missing, true));
            $this->assertStringContainsString('why', strtolower($refused['body']['message']));
        }
        $this->assertSame('pending', $this->queueStatus($a['queue']), 'refused: the queue row did not move');
        $this->assertSame('Pending', $this->competencyState($a['competency']));
        $this->assertSame(0, DB::table('s_competency_activity_log')->count());

        // a framework is the same rule: its queue goes through the same method
        $f = $this->submittedFramework('Engineering Framework', 8);
        $this->assertSame(422, $this->decide(7, $f['queue'], 'reject')['status']);
        $this->assertSame('pending', $this->queueStatus($f['queue']));
        $this->assertSame('draft', DB::table('s_competency_frameworks')->where('id', $f['framework'])->value('status'));

        // with a reason it is saved, the subject becomes Rejected, and the audit row carries the reason
        $done = $this->decide(7, $a['queue'], 'reject', 'The level descriptors are missing');
        $this->assertSame(200, $done['status']);
        $queue = DB::table('s_competency_approvals')->where('id', $a['queue'])->first();
        $this->assertSame('rejected', $queue->status);
        $this->assertSame('The level descriptors are missing', $queue->note, 'the reviewer\'s reason replaces the submitter\'s note');
        $this->assertSame('Rejected', $this->competencyState($a['competency']));
        $log = DB::table('s_competency_activity_log')->get();
        $this->assertCount(1, $log);
        $this->assertSame('rejected_competency', $log[0]->action);
        $this->assertStringContainsString('The level descriptors are missing', (string) $log[0]->description);

        // approving needs no note, as before
        $b = $this->submitted('Stakeholder Management', 8);
        $this->assertSame(200, $this->decide(7, $b['queue'], 'approve')['status']);
        $this->assertSame('Approved', $this->competencyState($b['competency']));
    }

    public function test_self_approval_is_allowed_by_default_and_refused_when_the_organisation_switches_it_off(): void
    {
        // default: today's behaviour - the submitter may approve their own
        $own = $this->submitted('Mine', 7);
        $this->assertSame(200, $this->decide(7, $own['queue'], 'approve')['status'], 'allowed until somebody switches it off');
        $this->assertSame('Approved', $this->competencyState($own['competency']));

        // another organisation's switch does not decide this one
        $this->selfApprovalOff(self::OTHER);
        $stillAllowed = $this->submitted('Mine Too', 7);
        $this->assertSame(200, $this->decide(7, $stillAllowed['queue'], 'approve')['status']);

        // this organisation's switch OFF
        $this->selfApprovalOff();
        $mine = $this->submitted('Secure Software Engineering', 7);
        $logged = DB::table('s_competency_activity_log')->count();
        $refused = $this->decide(7, $mine['queue'], 'approve');
        $this->assertSame(403, $refused['status']);
        $this->assertStringContainsString('someone else', strtolower($refused['body']['message']));
        $this->assertSame('pending', $this->queueStatus($mine['queue']));
        $this->assertSame('Pending', $this->competencyState($mine['competency']), 'refused: nothing moved');
        $this->assertSame($logged, DB::table('s_competency_activity_log')->count(), 'and nothing was logged');

        // somebody else may approve it
        $this->assertSame(200, $this->decide(9, $mine['queue'], 'approve')['status']);
        $this->assertSame('Approved', $this->competencyState($mine['competency']));

        // rejecting your own submission is a withdrawal, not an approval
        $withdrawn = $this->submitted('Withdrawn', 7);
        $this->assertSame(200, $this->decide(7, $withdrawn['queue'], 'reject', 'I want to rework it first')['status']);

        // a submission with no known submitter has nobody to be "own"
        $system = $this->submitted('From An Import', null);
        $this->assertSame(200, $this->decide(7, $system['queue'], 'approve')['status']);
    }

    public function test_bulk_approve_is_what_it_was_with_the_switch_on_and_skips_the_callers_own_with_it_off(): void
    {
        // ON (default): byte-for-byte the old answer
        $this->submitted('One', 7);
        $this->submitted('Two', 8);
        $this->submitted('Three', null);
        $all = $this->bulk(7);
        $this->assertSame(200, $all['status']);
        $this->assertSame(['approved' => 3], $all['body']['data'], 'nothing new in the answer while self-approval is allowed');
        $this->assertSame('Approved 3 requests', $all['body']['message']);

        // OFF: the caller's own are left for somebody else, and the answer says so
        $this->selfApprovalOff();
        $mine = $this->submitted('Mine', 7);
        $theirs = $this->submitted('Theirs', 8);
        $system = $this->submitted('Imported', null);
        $some = $this->bulk(7);
        $this->assertSame(200, $some['status']);
        $this->assertSame(2, $some['body']['data']['approved']);
        $this->assertSame(1, $some['body']['data']['skipped_own']);
        $this->assertStringContainsString('you submitted', strtolower($some['body']['message']));
        $this->assertSame('pending', $this->queueStatus($mine['queue']), 'my own submission is still waiting');
        $this->assertSame('Pending', $this->competencyState($mine['competency']));
        $this->assertSame('approved', $this->queueStatus($theirs['queue']));
        $this->assertSame('approved', $this->queueStatus($system['queue']));

        // everything pending is my own: refused outright, nothing moves
        $refused = $this->bulk(7);
        $this->assertSame(403, $refused['status']);
        $this->assertSame('pending', $this->queueStatus($mine['queue']));

        // somebody else's bulk approve takes it
        $this->assertSame(1, $this->bulk(9)['body']['data']['approved']);
        $this->assertSame('Approved', $this->competencyState($mine['competency']));
    }
}
