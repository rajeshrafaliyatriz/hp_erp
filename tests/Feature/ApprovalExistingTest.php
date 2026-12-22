<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\ApprovalController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * "APPROVE EXISTING" (FO10, DEC6 = A): before an organisation switches the approval gate on, everything it already relies on has to be approved - otherwise the pickers would go empty
 * overnight. Measured on dev and live (SELECT, 5 Dec 2026): not one competency anywhere is Approved, and every role requirement row points at one that is not.
 *
 * What is pinned, and why:
 *  - the PREVIEW counts exactly what the apply would approve - competencies that were never submitted or are Pending - and writes nothing at all;
 *  - Rejected (somebody said no), archived (Cancelled), already Approved, deleted and other organisations' competencies are never touched;
 *  - the APPLY approves exactly those, writes ONE audit row each (the readable detail in `description`; the 50-character `changes` column is not relied on), and closes the pending
 *    queue row of each so the queue and the competency cannot disagree;
 *  - the number the person saw is part of the request: if it changed meanwhile nothing is written (409);
 *  - `ids` narrows the apply (the real check uses it to touch only its own throwaway rows);
 *  - with self-approval switched OFF the person's own pending submissions are held back - "approve existing" must not be a way round that switch - and the preview says how many;
 *  - a second apply finds nothing and writes nothing.
 *
 * The REAL controller is driven; only the login lookup is replaced by a subclass. In-memory sqlite. Tenant ids 6411 / 6412 are sentinels.
 */
class ApprovalExistingTest extends TestCase
{
    private const T = 6411;

    private const OTHER = 6412;

    private const ME = 7;

    private const COLLEAGUE = 8;

    protected function setUp(): void
    {
        parent::setUp();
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
            $t->string('user_name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
        });
        DB::table('tbluser')->insert([
            ['id' => self::ME, 'first_name' => 'Hira', 'last_name' => 'Manager'],
            ['id' => self::COLLEAGUE, 'first_name' => 'Dev', 'last_name' => 'Colleague'],
        ]);
    }

    private function competency(?string $approve, string $name, int $tenant = self::T, ?string $deletedAt = null): int
    {
        return (int) DB::table('competency')->insertGetId([
            'sub_institute_id' => $tenant, 'code' => strtoupper(substr(md5($name . $tenant), 0, 8)), 'name' => $name, 'status' => 'active',
            'approve_status' => $approve, 'created_at' => now(), 'updated_at' => null, 'deleted_at' => $deletedAt,
        ]);
    }

    private function queued(int $competencyId, int $submittedBy, string $name, int $tenant = self::T): int
    {
        return (int) DB::table('s_competency_approvals')->insertGetId([
            'sub_institute_id' => $tenant, 'subject_type' => 'competency', 'subject_id' => $competencyId, 'subject_name' => $name, 'status' => 'pending',
            'note' => 'Please review', 'submitted_by' => $submittedBy, 'submitted_by_name' => 'Someone', 'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Tenant T: two never submitted (one stored as an empty string), two Pending with a queue row, one Rejected, one archived, one Approved, one deleted - and one unset competency of another organisation. */
    private function world(): array
    {
        $w = [
            'never' => $this->competency(null, 'Never Submitted'),
            'blank' => $this->competency('', 'Blank State'),
            'mine' => $this->competency('Pending', 'Pending Mine'),
            'theirs' => $this->competency('Pending', 'Pending Colleague'),
            'rejected' => $this->competency('Rejected', 'Rejected One'),
            'archived' => $this->competency('Cancelled', 'Archived One'),
            'approved' => $this->competency('Approved', 'Already Approved'),
            'deleted' => $this->competency(null, 'Deleted One', self::T, now()->toDateTimeString()),
            'foreign' => $this->competency(null, 'Foreign One', self::OTHER),
        ];
        $w['q_mine'] = $this->queued($w['mine'], self::ME, 'Pending Mine');
        $w['q_theirs'] = $this->queued($w['theirs'], self::COLLEAGUE, 'Pending Colleague');

        return $w;
    }

    private function controller(int $tenant = self::T): ApprovalController
    {
        return new class($tenant) extends ApprovalController {
            public function __construct(private int $tenant) {}

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->tenant, 'user_id' => 7];
            }
        };
    }

    private function preview(int $tenant = self::T): array
    {
        $response = $this->controller($tenant)->approveExistingPreview(Request::create('/x', 'GET'));

        return ['status' => $response->getStatusCode(), 'body' => $response->getData(true)];
    }

    private function apply(array $body = [], int $tenant = self::T): array
    {
        $response = $this->controller($tenant)->approveExisting(Request::create('/x', 'POST', $body));

        return ['status' => $response->getStatusCode(), 'body' => $response->getData(true)];
    }

    private function states(): array
    {
        return DB::table('competency')->orderBy('id')->pluck('approve_status', 'name')->all();
    }

    private function selfApprovalOff(): void
    {
        DB::table('s_competency_settings')->insert(['sub_institute_id' => self::T, 'scope' => 'approval', 'scope_id' => null, 'key' => 'self_approval_allowed', 'value' => '0']);
    }

    public function test_the_preview_counts_what_the_apply_would_approve_and_writes_nothing(): void
    {
        $this->world();
        $snapshot = fn () => [$this->states(), DB::table('s_competency_approvals')->get()->map(fn ($r) => (array) $r)->all()];
        $before = $snapshot();

        $answer = $this->preview();

        $this->assertSame(200, $answer['status']);
        $data = $answer['body']['data'];
        $this->assertSame(4, $data['would_approve'], 'never submitted (2) + pending (2)');
        $this->assertSame(2, $data['never_submitted']);
        $this->assertSame(2, $data['waiting']);
        $this->assertSame(0, $data['held_back_own'], 'self-approval is allowed, so nothing is held back');
        $this->assertSame(['rejected' => 1, 'archived' => 1], $data['left_alone']);
        $this->assertEqualsCanonicalizing(['Never Submitted', 'Blank State', 'Pending Mine', 'Pending Colleague'], $data['sample'], 'names, so the person knows what they are about to approve');
        $this->assertSame($before, $snapshot(), 'a preview changes nothing');
        $this->assertSame(0, DB::table('s_competency_activity_log')->count(), 'and logs nothing');

        $this->assertSame(1, $this->preview(self::OTHER)['body']['data']['would_approve'], 'another organisation counts only its own');
    }

    public function test_the_apply_approves_exactly_those_with_one_audit_row_each_and_leaves_rejected_archived_deleted_and_foreign_ones_alone(): void
    {
        $w = $this->world();

        $answer = $this->apply(['expected' => 4]);

        $this->assertSame(200, $answer['status']);
        $this->assertSame(4, $answer['body']['data']['approved']);

        $states = $this->states();
        foreach (['Never Submitted', 'Blank State', 'Pending Mine', 'Pending Colleague'] as $name) {
            $this->assertSame('Approved', $states[$name], $name);
        }
        $this->assertSame('Rejected', $states['Rejected One'], 'somebody said no: not touched');
        $this->assertSame('Cancelled', $states['Archived One'], 'archived: not touched');
        $this->assertSame('Approved', $states['Already Approved']);
        $this->assertNull($states['Deleted One'], 'deleted: not touched');
        $this->assertNull($states['Foreign One'], 'another organisation: not touched');
        $this->assertNull(DB::table('competency')->where('id', $w['archived'])->value('updated_by'), 'a row that is left alone is not even stamped');
        $this->assertSame(7, (int) DB::table('competency')->where('id', $w['never'])->value('updated_by'));

        $rows = DB::table('s_competency_activity_log')->orderBy('id')->get();
        $this->assertCount(4, $rows, 'ONE audit row each, no summary row on top');
        $this->assertEqualsCanonicalizing([$w['never'], $w['blank'], $w['mine'], $w['theirs']], $rows->pluck('subject_id')->map(fn ($i) => (int) $i)->all());
        foreach ($rows as $row) {
            $this->assertSame('approved_existing_competency', $row->action);
            $this->assertSame('competency', $row->subject_type);
            $this->assertSame(self::T, (int) $row->sub_institute_id);
            $this->assertSame(7, (int) $row->user_id);
            $this->assertSame('Hira Manager', $row->actor_name);
            $this->assertStringContainsString($row->subject_name, (string) $row->description);
            $this->assertNull($row->changes, 'the 50-character column is not relied on');
        }
        $byId = $rows->keyBy(fn ($r) => (int) $r->subject_id);
        $this->assertStringContainsString('never been submitted', (string) $byId[$w['never']]->description);
        $this->assertStringContainsString('waiting for approval', (string) $byId[$w['mine']]->description);

        // the queue agrees with the competencies: the two pending rows are closed as approved by the reviewer
        foreach ([$w['q_mine'], $w['q_theirs']] as $queueId) {
            $q = DB::table('s_competency_approvals')->where('id', $queueId)->first();
            $this->assertSame('approved', $q->status);
            $this->assertSame(7, (int) $q->reviewer_id);
            $this->assertSame('Hira Manager', $q->reviewer_name);
            $this->assertNotNull($q->reviewed_at);
            $this->assertSame('Please review', $q->note, 'the submitter\'s note is kept');
        }

        // a second apply finds nothing and writes nothing
        $again = $this->apply();
        $this->assertSame(200, $again['status']);
        $this->assertSame(0, $again['body']['data']['approved']);
        $this->assertSame(4, DB::table('s_competency_activity_log')->count());
    }

    public function test_a_changed_number_is_refused_and_ids_narrow_the_apply(): void
    {
        $w = $this->world();

        $stale = $this->apply(['expected' => 3]);
        $this->assertSame(409, $stale['status']);
        $this->assertStringContainsString('4', $stale['body']['message'], 'it says what the number is now');
        $this->assertSame(0, DB::table('s_competency_activity_log')->count(), 'refused: nothing written');
        $this->assertNull($this->states()['Never Submitted']);

        $narrow = $this->apply(['ids' => [$w['never'], $w['rejected'], $w['foreign']], 'expected' => 1]);
        $this->assertSame(200, $narrow['status']);
        $this->assertSame(1, $narrow['body']['data']['approved'], 'only the one in the list that qualifies: a Rejected or foreign id is not "existing"');
        $this->assertSame('Approved', $this->states()['Never Submitted']);
        $this->assertSame('Rejected', $this->states()['Rejected One']);
        $this->assertNull($this->states()['Foreign One']);
        $this->assertSame(1, DB::table('s_competency_activity_log')->count());
        $this->assertSame(3, $this->preview()['body']['data']['would_approve'], 'the rest is still waiting');
    }

    public function test_with_self_approval_off_the_persons_own_pending_submission_is_held_back_and_the_preview_says_so(): void
    {
        $w = $this->world();
        $this->selfApprovalOff();

        $data = $this->preview()['body']['data'];
        $this->assertSame(3, $data['would_approve'], 'the one I submitted myself is not counted');
        $this->assertSame(1, $data['held_back_own']);

        $answer = $this->apply(['expected' => 3]);
        $this->assertSame(200, $answer['status']);
        $this->assertSame(3, $answer['body']['data']['approved']);
        $this->assertSame(1, $answer['body']['data']['held_back_own']);
        $this->assertSame('Pending', $this->states()['Pending Mine'], 'still waiting for somebody else');
        $this->assertSame('pending', DB::table('s_competency_approvals')->where('id', $w['q_mine'])->value('status'));
        $this->assertSame('Approved', $this->states()['Pending Colleague'], 'a colleague\'s submission is not mine to hold back');
        $this->assertSame(3, DB::table('s_competency_activity_log')->count());
    }
}
