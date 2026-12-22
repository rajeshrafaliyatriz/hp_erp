<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\CompetencyLibraryCrudController;
use App\Support\Competency\CompetencyArchive;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Archiving and restoring leave ONE audit row each, and a restore puts the review state back (QF2b; gap GAP24).
 *
 * Archive is `approve_status = 'Cancelled'`. It used to overwrite the competency's review state (for example "Approved") and write nothing anywhere, so nobody could
 * see who archived or restored it, and a competency archived by mistake came back as "Not submitted" and had to go through approval again.
 *
 * The previous state travels in the audit row itself (no new column): `changes` holds `[{"field":"review_state","old":"Approved"}]`. That is deliberately short.
 * MEASURED on dev (SELECT, 5 Dec 2026): `s_competency_activity_log.changes` is varchar(50), not the json the migration asks for, so a longer value is refused by the
 * strict connection (and every one of the 612 existing values is cut at exactly 50 characters). The row also says it in words in `description`, which is a text column.
 *
 * What is pinned, and why:
 *  - archive writes exactly one row naming who, the competency, and the state it had; the value fits the 50-character column for every state;
 *  - restore writes exactly one row and puts the recorded state back (Approved stays Approved; never-submitted stays never-submitted);
 *  - a competency archived before this step has no record: restore says so and returns it to "Not submitted" (the old behaviour), never an invented state;
 *  - a second archive, or a restore of something that is not archived, changes nothing and writes nothing (a restore used to wipe an Approved state);
 *  - another organisation's competency is not found and nothing is written;
 *  - a failing audit write never fails the archive, and is said in the answer instead of being swallowed;
 *  - a log value outside the known states can never set an arbitrary review state.
 *
 * The REAL `archive` is driven; only the login lookup is replaced by a subclass. In-memory sqlite. Tenant ids 6301 / 6302 are sentinels.
 */
class CompetencyArchiveTrailTest extends TestCase
{
    private const T = 6301;

    private const OTHER = 6302;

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
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tbluser', function ($t) {
            $t->bigIncrements('id');
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('user_name')->nullable();
        });
        // `changes` is declared as dev really has it: varchar(50).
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
        DB::table('tbluser')->insert(['id' => 7, 'first_name' => 'Hira', 'last_name' => 'Manager']);
    }

    private function competency(?string $approve, int $tenant = self::T, string $name = 'Secure Software Engineering'): int
    {
        return (int) DB::table('competency')->insertGetId([
            'sub_institute_id' => $tenant, 'code' => strtoupper(substr(md5($name . $approve . $tenant . microtime()), 0, 8)), 'name' => $name, 'status' => 'active',
            'approve_status' => $approve, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function controller(int $tenant): CompetencyLibraryCrudController
    {
        return new class($tenant) extends CompetencyLibraryCrudController {
            public function __construct(private int $tenant) {}

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->tenant, 'user_id' => 7];
            }
        };
    }

    private function archive(int $id, bool $restore = false, int $tenant = self::T): array
    {
        $response = $this->controller($tenant)->archive(Request::create('/x', 'PUT', ['restore' => $restore]), $id);

        return ['status' => $response->getStatusCode(), 'body' => $response->getData(true)];
    }

    private function state(int $id): ?string
    {
        return DB::table('competency')->where('id', $id)->value('approve_status');
    }

    private function log(): array
    {
        return DB::table('s_competency_activity_log')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    public function test_archiving_writes_one_audit_row_that_records_who_what_and_the_previous_review_state(): void
    {
        $id = $this->competency('Approved');

        $answer = $this->archive($id);

        $this->assertSame(200, $answer['status']);
        $this->assertSame('Cancelled', $this->state($id), 'archived');
        $this->assertSame('Approved', $answer['body']['data']['previous_approve_status']);
        $this->assertTrue($answer['body']['data']['audit_recorded']);

        $rows = $this->log();
        $this->assertCount(1, $rows, 'exactly one audit row');
        $row = $rows[0];
        $this->assertSame('archived_competency', $row['action']);
        $this->assertSame('competency', $row['subject_type']);
        $this->assertSame($id, (int) $row['subject_id']);
        $this->assertSame('Secure Software Engineering', $row['subject_name']);
        $this->assertSame(self::T, (int) $row['sub_institute_id']);
        $this->assertSame(7, (int) $row['user_id']);
        $this->assertSame('Hira Manager', $row['actor_name']);
        $this->assertStringContainsString('Secure Software Engineering', $row['description']);
        $this->assertStringContainsString('Approved', $row['description'], 'the sentence says what the review state was');
        $this->assertSame([['field' => 'review_state', 'old' => 'Approved']], json_decode($row['changes'], true), 'and so does the machine-readable part');
    }

    public function test_every_review_state_fits_the_fifty_character_column_the_log_really_has(): void
    {
        foreach ([null, 'Approved', 'Pending', 'Rejected'] as $state) {
            $entry = CompetencyArchive::archiveEntry('Any competency', $state);
            $this->assertLessThanOrEqual(50, strlen(json_encode($entry['changes'])), 'archive, previous state ' . var_export($state, true));
        }
        foreach ([null, 'Approved', 'Pending', 'Rejected'] as $state) {
            $entry = CompetencyArchive::restoreEntry('Any competency', true, $state);
            $this->assertLessThanOrEqual(50, strlen(json_encode($entry['changes'])), 'restore, state ' . var_export($state, true));
        }
    }

    public function test_restoring_puts_the_previous_review_state_back_and_writes_one_row_of_its_own(): void
    {
        $approved = $this->competency('Approved');
        $this->archive($approved);
        $answer = $this->archive($approved, true);

        $this->assertSame('Approved', $this->state($approved), 'an Approved competency is Approved again - it does not go back through approval');
        $this->assertSame('Approved', $answer['body']['data']['approve_status']);
        $this->assertStringContainsString('back to Approved', $answer['body']['message']);
        $this->assertSame(['archived_competency', 'restored_competency'], array_column($this->log(), 'action'), 'one row for each, in order');
        $this->assertStringContainsString('Approved', $this->log()[1]['description']);

        $never = $this->competency(null, self::T, 'Never submitted one');
        $this->archive($never);
        $answerNever = $this->archive($never, true);
        $this->assertNull($this->state($never), 'never submitted stays never submitted');
        $this->assertNull($answerNever['body']['data']['approve_status']);
        $this->assertStringContainsString('never submitted', strtolower($answerNever['body']['message']));
        $this->assertCount(4, $this->log());
    }

    public function test_a_competency_archived_before_this_step_has_no_record_so_restore_says_so_and_returns_it_to_not_submitted(): void
    {
        $id = $this->competency('Cancelled');   // archived by the old code: nothing was written

        $answer = $this->archive($id, true);

        $this->assertSame(200, $answer['status']);
        $this->assertNull($this->state($id));
        $this->assertStringContainsString('No earlier review state was recorded', $answer['body']['message']);
        $rows = $this->log();
        $this->assertCount(1, $rows);
        $this->assertSame('restored_competency', $rows[0]['action']);
    }

    public function test_a_second_archive_and_a_restore_of_something_that_is_not_archived_change_nothing_and_write_nothing(): void
    {
        $id = $this->competency('Approved');

        $notArchived = $this->archive($id, true);
        $this->assertSame(200, $notArchived['status']);
        $this->assertSame('Approved', $this->state($id), 'a restore of an active competency must not wipe its review state');
        $this->assertCount(0, $this->log());

        $this->archive($id);
        $again = $this->archive($id);
        $this->assertSame(200, $again['status']);
        $this->assertSame('Cancelled', $this->state($id));
        $this->assertCount(1, $this->log(), 'archiving twice is one archive');
        $this->assertSame('Approved', json_decode($this->log()[0]['changes'], true)[0]['old'], 'and the record still holds the real earlier state, not "Cancelled"');
    }

    public function test_another_organisations_competency_is_not_found_and_nothing_is_written(): void
    {
        $id = $this->competency('Approved');

        $this->assertSame(404, $this->archive($id, false, self::OTHER)['status']);
        $this->assertSame(404, $this->archive($id, true, self::OTHER)['status']);
        $this->assertSame('Approved', $this->state($id));
        $this->assertCount(0, $this->log());
    }

    public function test_a_failing_audit_write_does_not_fail_the_archive_but_the_answer_says_so(): void
    {
        $id = $this->competency('Approved');
        Schema::drop('s_competency_activity_log');

        $answer = $this->archive($id);

        $this->assertSame(200, $answer['status'], 'the archive itself still happens');
        $this->assertSame('Cancelled', $this->state($id));
        $this->assertFalse($answer['body']['data']['audit_recorded']);
        $this->assertStringContainsString('audit', strtolower($answer['body']['message']), 'and it is not silent');
    }

    public function test_a_log_value_outside_the_known_states_can_never_set_an_arbitrary_review_state(): void
    {
        $id = $this->competency('Cancelled');
        DB::table('s_competency_activity_log')->insert([
            'sub_institute_id' => self::T, 'user_id' => 7, 'action' => 'archived_competency', 'description' => 'tampered', 'subject_type' => 'competency', 'subject_id' => $id,
            'subject_name' => 'x', 'changes' => '[{"field":"review_state","old":"Superuser"}]', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->archive($id, true);

        $this->assertNull($this->state($id), 'only Approved, Pending or Rejected can be put back');
    }
}
