<?php

namespace Tests\Unit\MasterSetup;

use App\Services\Leave\Policy\LeaveLedger;
use App\Services\Leave\Policy\LeaveStamps;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * The leave ledger (`hrms_leave_ledger`) and the decision stamps (`g2g_ms_leave_stamp`): append-only, repeatable, one organisation never sees another's rows. They run on the in-memory sqlite
 * database with the REAL migration files.
 */
class LeaveLedgerTest extends TestCase
{
    private const T = 10;

    private const T2 = 11;

    private const LEDGER_MIGRATION = 'database/migrations/2027_01_22_100200_create_hrms_leave_ledger_table.php';

    private const STAMP_MIGRATION = 'database/migrations/2027_01_22_100300_create_g2g_ms_leave_stamp_table.php';

    /** Statements that would change or remove a row (the policy store's own list, plus the settings writer, which the ledger must never use either). */
    private const FORBIDDEN = ['->update(', '->delete(', '->truncate(', '->upsert(', '->increment(', '->decrement(', 'updateOrInsert', 'DB::update', 'DB::delete'];

    private LeaveLedger $ledger;

    private LeaveStamps $stamps;

    protected function setUp(): void
    {
        parent::setUp();
        (require base_path(self::LEDGER_MIGRATION))->up();
        (require base_path(self::STAMP_MIGRATION))->up();
        $this->ledger = new LeaveLedger();
        $this->stamps = new LeaveStamps();
    }

    // ── the ledger ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_fact_is_written_once_and_a_repeat_returns_the_row_already_there(): void
    {
        $first = $this->ledger->append(self::T, 7, 2, 'opening', '2027-06-10', 1700, 'turn-on:2027-06-10', 5, 'Opening', 99);
        $again = $this->ledger->append(self::T, 7, 2, 'opening', '2027-06-10', 9999, 'turn-on:2027-06-10', 6, 'Something else', 100);

        $this->assertTrue($first['created']);
        $this->assertFalse($again['created'], 'the same fact is not written twice');
        $this->assertSame($first['row']['id'], $again['row']['id']);
        $this->assertSame(1700, (int) $again['row']['hundredths'], 'a repeat never overwrites, whatever the new amount');
        $this->assertSame(5, (int) $again['row']['policy_version_id']);
        $this->assertSame(1, DB::table('hrms_leave_ledger')->count());
        $this->assertSame('Opening', $first['row']['note']);
        $this->assertSame(99, (int) $first['row']['created_by']);
        $this->assertNotNull($first['row']['created_at']);
    }

    public function test_a_different_reference_kind_person_type_or_organisation_is_a_different_fact(): void
    {
        $this->ledger->append(self::T, 7, 2, 'adjust', '2027-06-10', 100, 'fix-1');
        $this->ledger->append(self::T, 7, 2, 'adjust', '2027-06-10', 100, 'fix-2');
        $this->ledger->append(self::T, 7, 2, 'encash', '2027-06-10', -100, 'fix-1');
        $this->ledger->append(self::T, 8, 2, 'adjust', '2027-06-10', 100, 'fix-1');
        $this->ledger->append(self::T, 7, 3, 'adjust', '2027-06-10', 100, 'fix-1');
        $this->ledger->append(self::T2, 7, 2, 'adjust', '2027-06-10', 100, 'fix-1');

        $this->assertSame(6, DB::table('hrms_leave_ledger')->count());
        $this->assertSame(1, DB::table('hrms_leave_ledger')->where('sub_institute_id', self::T2)->count());
    }

    public function test_the_database_itself_refuses_a_duplicate_fact(): void
    {
        $this->ledger->append(self::T, 7, 2, 'opening', '2027-06-10', 1700, 'turn-on:2027-06-10');

        $this->expectException(QueryException::class);
        DB::table('hrms_leave_ledger')->insert([
            'sub_institute_id' => self::T, 'user_id' => 7, 'leave_type_id' => 2, 'kind' => 'opening', 'effective_on' => '2027-06-10', 'hundredths' => 1,
            'ref_key' => 'turn-on:2027-06-10',
        ]);
    }

    public function test_the_latest_opening_is_the_one_that_counts(): void
    {
        $this->assertNull($this->ledger->openingFor(self::T, 7, 2), 'nothing written yet');

        $this->ledger->append(self::T, 7, 2, 'opening', '2027-06-10', 1700, 'turn-on:2027-06-10');
        $this->assertSame(['date' => '2027-06-10', 'hundredths' => 1700], $this->ledger->openingFor(self::T, 7, 2));

        // switched off and on again later: the newer opening replaces the older one, and both stay in the ledger
        $this->ledger->append(self::T, 7, 2, 'opening', '2027-09-01', 900, 'turn-on:2027-09-01');
        $this->assertSame(['date' => '2027-09-01', 'hundredths' => 900], $this->ledger->openingFor(self::T, 7, 2));
        $this->assertSame(2, DB::table('hrms_leave_ledger')->count());

        // an adjustment is not an opening
        $this->ledger->append(self::T, 7, 2, 'adjust', '2027-12-01', 500, 'fix');
        $this->assertSame(['date' => '2027-09-01', 'hundredths' => 900], $this->ledger->openingFor(self::T, 7, 2));
        $this->assertNull($this->ledger->openingFor(self::T, 7, 3), 'another leave type has none');
        $this->assertNull($this->ledger->openingFor(self::T2, 7, 2), 'another organisation has none');
    }

    public function test_openings_of_many_people_come_in_one_read(): void
    {
        $this->ledger->append(self::T, 7, 2, 'opening', '2027-06-10', 1700, 'turn-on:2027-06-10');
        $this->ledger->append(self::T, 7, 2, 'opening', '2027-09-01', 900, 'turn-on:2027-09-01');
        $this->ledger->append(self::T, 7, 1, 'opening', '2027-06-10', 1000, 'turn-on:2027-06-10');
        $this->ledger->append(self::T, 8, 2, 'opening', '2027-06-10', 1500, 'turn-on:2027-06-10');
        $this->ledger->append(self::T2, 9, 2, 'opening', '2027-06-10', 1100, 'turn-on:2027-06-10');
        $this->ledger->append(self::T, 7, 2, 'adjust', '2027-12-01', 500, 'fix');

        DB::enableQueryLog();
        $all = $this->ledger->openingsFor(self::T, [7, 8, 9, 0, 7]);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(1, $queries);
        $this->assertSame([
            7 => [2 => ['date' => '2027-09-01', 'hundredths' => 900], 1 => ['date' => '2027-06-10', 'hundredths' => 1000]],
            8 => [2 => ['date' => '2027-06-10', 'hundredths' => 1500]],
        ], $all, 'the latest opening per person and type; person 9 belongs to another organisation');
        $this->assertSame([], $this->ledger->openingsFor(self::T, []));
    }

    public function test_many_openings_are_written_in_a_few_statements_and_a_repeat_writes_nothing(): void
    {
        $items = [];
        for ($user = 1; $user <= 450; $user++) {
            $items[] = ['user_id' => $user, 'leave_type_id' => 2, 'effective_on' => '2027-06-10', 'hundredths' => $user * 10, 'policy_version_id' => 3, 'note' => 'Opening'];
        }

        $this->assertSame(450, $this->ledger->appendMany(self::T, 'opening', 'turn-on:2027-06-10', $items, 99));
        $this->assertSame(0, $this->ledger->appendMany(self::T, 'opening', 'turn-on:2027-06-10', $items, 99), 'a repeat writes nothing');
        $this->assertSame(450, DB::table('hrms_leave_ledger')->count());
        $this->assertSame(['date' => '2027-06-10', 'hundredths' => 2500], $this->ledger->openingFor(self::T, 250, 2));
        $this->assertSame(99, (int) DB::table('hrms_leave_ledger')->value('created_by'));
        $this->assertSame(0, $this->ledger->appendMany(self::T, 'opening', 'turn-on:2027-06-10', []));

        // one bad item refuses the whole call: nothing is half written
        try {
            $this->ledger->appendMany(self::T, 'opening', 'turn-on:2027-07-01', [
                ['user_id' => 1, 'leave_type_id' => 2, 'effective_on' => '2027-07-01', 'hundredths' => 1],
                ['user_id' => 2, 'leave_type_id' => 2, 'effective_on' => 'not a date', 'hundredths' => 1],
            ]);
            $this->fail('a bad item must refuse the call');
        } catch (InvalidArgumentException) {
            $this->assertSame(450, DB::table('hrms_leave_ledger')->count());
        }
    }

    public function test_adjustments_come_back_oldest_first_and_can_be_narrowed_by_date(): void
    {
        $this->ledger->append(self::T, 7, 2, 'opening', '2027-06-10', 1700, 'turn-on');
        $this->ledger->append(self::T, 7, 2, 'adjust', '2027-08-01', -200, 'fix-b', null, 'Took too many');
        $this->ledger->append(self::T, 7, 2, 'adjust', '2027-07-01', 300, 'fix-a');
        $this->ledger->append(self::T, 7, 2, 'encash', '2027-09-01', -400, 'cash-1');
        $this->ledger->append(self::T, 7, 3, 'adjust', '2027-07-01', 100, 'other-type');
        $this->ledger->append(self::T2, 7, 2, 'adjust', '2027-07-01', 100, 'other-org');

        $all = $this->ledger->adjustments(self::T, 7, 2);
        $this->assertSame(['fix-a', 'fix-b', 'cash-1'], array_column($all, 'ref_key'), 'the opening is not an adjustment');
        $this->assertSame([300, -200, -400], array_column($all, 'hundredths'));
        $this->assertSame(['adjust', 'adjust', 'encash'], array_column($all, 'kind'));
        $this->assertSame('Took too many', $all[1]['note']);
        $this->assertSame(['fix-b'], array_column($this->ledger->adjustments(self::T, 7, 2, '2027-08-01', '2027-08-31'), 'ref_key'));
        $this->assertSame(['fix-b', 'cash-1'], array_column($this->ledger->adjustments(self::T, 7, 2, '2027-08-01'), 'ref_key'));
        $this->assertSame([], $this->ledger->adjustments(self::T2, 8, 2));
    }

    public function test_a_row_the_ledger_cannot_hold_is_refused(): void
    {
        foreach ([
            'unknown kind' => [self::T, 7, 2, 'grant', '2027-06-10', 100, 'a'],
            'not a date' => [self::T, 7, 2, 'adjust', '10/06/2027', 100, 'a'],
            'impossible date' => [self::T, 7, 2, 'adjust', '2027-02-30', 100, 'a'],
            'no reference' => [self::T, 7, 2, 'adjust', '2027-06-10', 100, ''],
            'reference too long' => [self::T, 7, 2, 'adjust', '2027-06-10', 100, str_repeat('x', 65)],
            'no organisation' => [0, 7, 2, 'adjust', '2027-06-10', 100, 'a'],
            'no person' => [self::T, 0, 2, 'adjust', '2027-06-10', 100, 'a'],
            'no leave type' => [self::T, 7, 0, 'adjust', '2027-06-10', 100, 'a'],
        ] as $why => $args) {
            try {
                $this->ledger->append(...$args);
                $this->fail("$why must be refused");
            } catch (InvalidArgumentException) {
                $this->assertSame(0, DB::table('hrms_leave_ledger')->count(), $why);
            }
        }

        $row = $this->ledger->append(self::T, 7, 2, 'adjust', '2027-06-10', 100, str_repeat('x', 64), null, '<b>bold</b> ' . str_repeat('n', 300));
        $this->assertSame(255, mb_strlen((string) $row['row']['note']), 'a note is cleaned of markup and cut to the column');
        $this->assertStringStartsWith('bold ', (string) $row['row']['note']);
    }

    // ── the stamps ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_decision_is_stamped_once_and_the_first_stamp_is_the_stamp(): void
    {
        $this->assertNull($this->stamps->for(self::T, 41));

        $first = $this->stamps->stamp(self::T, 41, 5, 300, 200);
        $again = $this->stamps->stamp(self::T, 41, 6, 0, 500);

        $this->assertTrue($first['created']);
        $this->assertFalse($again['created']);
        $this->assertSame($first['row']['id'], $again['row']['id']);
        $this->assertSame(1, DB::table('g2g_ms_leave_stamp')->count());
        $this->assertSame(
            ['id' => $first['row']['id'], 'leave_id' => 41, 'policy_version_id' => 5, 'paid_hundredths' => 300, 'lop_hundredths' => 200, 'created_at' => $first['row']['created_at']],
            $this->stamps->for(self::T, 41),
        );
        $this->assertNotNull($first['row']['created_at']);
    }

    public function test_a_stamp_belongs_to_one_organisation(): void
    {
        $this->stamps->stamp(self::T, 41, 5, 300, 0);
        $this->stamps->stamp(self::T2, 41, null, 100, 100);

        $this->assertSame(2, DB::table('g2g_ms_leave_stamp')->count(), 'the same request id in another organisation is another stamp');
        $this->assertSame(5, $this->stamps->for(self::T, 41)['policy_version_id']);
        $this->assertNull($this->stamps->for(self::T2, 41)['policy_version_id'], 'a stamp may be written without a version');
        $this->assertNull($this->stamps->for(self::T, 42));

        $many = $this->stamps->forMany(self::T, [41, 42, 0]);
        $this->assertSame([41], array_keys($many));
        $this->assertSame(300, $many[41]['paid_hundredths']);
    }

    public function test_a_stamp_that_cannot_be_a_split_of_a_request_is_refused(): void
    {
        foreach (['negative paid' => [self::T, 41, 5, -1, 0], 'negative unpaid' => [self::T, 41, 5, 0, -1], 'no request' => [self::T, 0, 5, 1, 0], 'no organisation' => [0, 41, 5, 1, 0]] as $why => $args) {
            try {
                $this->stamps->stamp(...$args);
                $this->fail("$why must be refused");
            } catch (InvalidArgumentException) {
                $this->assertSame(0, DB::table('g2g_ms_leave_stamp')->count(), $why);
            }
        }
    }

    // ── append-only, and the migrations ───────────────────────────────────────────────────────────────────────────────────────────

    public function test_nothing_in_the_application_changes_or_removes_a_ledger_or_stamp_row(): void
    {
        foreach (['app/Services/Leave/Policy/LeaveLedger.php', 'app/Services/Leave/Policy/LeaveStamps.php', self::LEDGER_MIGRATION, self::STAMP_MIGRATION] as $file) {
            $source = (string) file_get_contents(base_path($file));
            foreach (self::FORBIDDEN as $verb) {
                $this->assertStringNotContainsString($verb, $source, "$file must stay append-only: found $verb");
            }
        }

        // No other file of the application may name either table: the ledger and the stamps have exactly one door each.
        $offenders = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app'), \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $path = str_replace('\\', '/', $file->getPathname());
            if ($file->getExtension() !== 'php' || str_ends_with($path, 'Policy/LeaveLedger.php') || str_ends_with($path, 'Policy/LeaveStamps.php')) {
                continue;
            }
            $source = (string) file_get_contents($path);
            if (str_contains($source, 'hrms_leave_ledger') || str_contains($source, 'g2g_ms_leave_stamp') || str_contains($source, 'LeaveLedger::TABLE') || str_contains($source, 'LeaveStamps::TABLE')) {
                $offenders[] = str_replace(str_replace('\\', '/', base_path()) . '/', '', $path);
            }
        }
        $this->assertSame([], $offenders, 'only LeaveLedger may touch hrms_leave_ledger and only LeaveStamps g2g_ms_leave_stamp');
    }

    public function test_the_migrations_are_guarded_and_their_down_removes_only_their_own_table(): void
    {
        foreach ([[self::LEDGER_MIGRATION, 'hrms_leave_ledger'], [self::STAMP_MIGRATION, 'g2g_ms_leave_stamp']] as [$file, $table]) {
            $migration = require base_path($file);
            DB::table($table)->count();   // exists

            $migration->up();   // a second run on a host that already has the table is a no-op
            $this->assertTrue(Schema::hasTable($table));

            $migration->down();
            $this->assertFalse(Schema::hasTable($table));
            $migration->down();   // and so is a second down
            $migration->up();
            $this->assertTrue(Schema::hasTable($table));
        }
        $this->assertTrue(Schema::hasTable('hrms_leave_ledger') && Schema::hasTable('g2g_ms_leave_stamp'));
    }

    public function test_the_columns_are_the_ones_the_plan_names(): void
    {
        $this->assertEqualsCanonicalizing(
            ['id', 'sub_institute_id', 'user_id', 'leave_type_id', 'kind', 'effective_on', 'hundredths', 'ref_key', 'policy_version_id', 'note', 'created_by', 'created_at'],
            Schema::getColumnListing('hrms_leave_ledger'),
        );
        $this->assertEqualsCanonicalizing(
            ['id', 'sub_institute_id', 'leave_id', 'policy_version_id', 'paid_hundredths', 'lop_hundredths', 'created_at'],
            Schema::getColumnListing('g2g_ms_leave_stamp'),
        );
    }

    public function test_the_migrations_follow_the_database_rules_of_the_repository(): void
    {
        foreach ([self::LEDGER_MIGRATION, self::STAMP_MIGRATION] as $file) {
            $source = (string) file_get_contents(base_path($file));
            $this->assertStringContainsString('utf8mb4_unicode_ci', $source, 'the collation is stated');
            $this->assertStringContainsString('information_schema.TABLES', $source, 'the existence check is information_schema');
            $this->assertStringNotContainsString('->json(', $source, 'live is MariaDB 10.1');
            $this->assertStringNotContainsString('foreign(', $source, 'no foreign keys');
            $this->assertDoesNotMatchRegularExpression('/`\s+TIMESTAMP\b/i', $source, 'DATETIME, never a TIMESTAMP column');
            $this->assertStringContainsString('`sub_institute_id` BIGINT UNSIGNED NOT NULL', $source);
        }
    }
}
