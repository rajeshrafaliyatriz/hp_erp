<?php

namespace Tests\Unit\MasterSetup;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsTicketFinishWorld;
use Tests\TestCase;

/**
 * The migration `2027_01_28_100000_add_resolution_hours_to_crm_sla_policies` (Master Setup B9, the finish time per priority), run from its REAL file against `crm_sla_policies` built from ITS real
 * migration files (so it starts with exactly the columns a host has before this change), on in-memory sqlite: the column is added, nothing else moves, a second run changes nothing, `down()` takes
 * away that one column, and a host without the table is left alone.
 *
 * The MariaDB branch (the real `ALTER TABLE`) cannot run here: its statement text and the decisions that lead to it are checked through a mocked connection. That is NOT proof that the SQL runs on
 * MariaDB 10.1; that proof is the same statement rehearsed on a scratch table of the real server by whoever runs the migration (docs/agentic-crm/DB-RULES.md). Nothing here touches a real database.
 */
class FinishHoursMigrationTest extends TestCase
{
    use BuildsTicketFinishWorld;

    private const FILE = 'database/migrations/2027_01_28_100000_add_resolution_hours_to_crm_sla_policies.php';

    /** the rules the Master Setup scan of tests/Unit/MasterSetup/MasterSetupMariaDb101SafetyTest.php applies to its migrations */
    private const FORBIDDEN = [
        'a JSON column' => '/->\s*jsonb?\s*\(/',
        '->change()' => '/->\s*change\s*\(\s*\)/',
        'a generated column' => '/->\s*(virtualAs|storedAs)\s*\(/',
        'a DEFAULT that is an expression' => '/->\s*default\s*\(\s*(DB\s*::\s*raw|new\s+Expression)\s*\(/',
        'a foreign key' => '/->\s*foreign\s*\(|\bFOREIGN\s+KEY\b/i',
        'a TIMESTAMP column' => '/\bTIMESTAMP\b|->\s*timestamps?\s*\(/i',
        'a JSON function' => '/\bJSON_[A-Z]+\b/i',
        'a window function' => '/\bOVER\s*\(\s*(PARTITION|ORDER)\b/i',
        'a common table expression' => '/\bWITH\s+(RECURSIVE\s+)?[a-z_][a-z0-9_]*\s+AS\s*\(/i',
        'SKIP LOCKED / NOWAIT' => '/\b(SKIP\s+LOCKED|NOWAIT)\b/i',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildTicketFinishWorld(false);   // the shape of a host before this migration
    }

    private function migration(): object
    {
        return require base_path(self::FILE);
    }

    /** @return list<string> */
    private function columns(): array
    {
        return array_map(fn ($c) => (string) $c->name, DB::select('PRAGMA table_info(crm_sla_policies)'));
    }

    private function columnInfo(string $name): ?object
    {
        foreach (DB::select('PRAGMA table_info(crm_sla_policies)') as $column) {
            if ($column->name === $name) {
                return $column;
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        return DB::table('crm_sla_policies')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    private function seedPolicies(): void
    {
        $this->fwPolicy('Urgent', 4);
        $this->fwPolicy('High', 2.5);
        $this->fwPolicy('Normal', 24, null, self::FW_OTHER);
        DB::table('crm_sla_policies')->where('id', 1)->update(['escalate_to_user_id' => 7, 'auto_reassign_on_breach' => true]);
    }

    // ── sqlite: the real file against the real table ───────────────────────────────────────────────────────────────────────────

    public function test_it_adds_one_nullable_decimal_column_and_nothing_else(): void
    {
        $this->seedPolicies();
        $before = $this->columns();
        $this->assertNull($this->columnInfo('resolution_hours'), 'a host before this change has no such column');

        $this->migration()->up();

        $after = $this->columns();
        $this->assertSame([], array_values(array_diff($before, $after)), 'no column was lost');
        $this->assertSame(['resolution_hours'], array_values(array_diff($after, $before)), 'exactly one column was added');

        $column = $this->columnInfo('resolution_hours');
        $this->assertSame(0, (int) $column->notnull, 'it allows NULL: a priority with no finish time');
        $this->assertNull($column->dflt_value, 'and it defaults to NULL');
        $this->assertSame('numeric', strtolower((string) $column->type), 'a decimal (sqlite names every decimal "numeric")');
        $this->assertSame(0, (int) $column->pk);
    }

    public function test_every_row_that_exists_keeps_its_values_and_gets_null_for_the_new_column(): void
    {
        $this->seedPolicies();
        $before = $this->rows();

        $this->migration()->up();

        $after = $this->rows();
        $this->assertCount(3, $after);
        foreach ($after as $i => $row) {
            $this->assertNull($row['resolution_hours'], 'nothing changes for an organisation that saves no finish hours');
            unset($row['resolution_hours']);
            $this->assertSame($before[$i], $row, 'every other value of the row is exactly as it was');
        }
    }

    public function test_the_column_keeps_two_decimals_and_a_value_survives_a_read(): void
    {
        $this->migration()->up();
        $this->fwPolicy('Urgent', 4, 8.25);
        $this->fwPolicy('High', 2, 100);

        $this->assertSame([8.25, 100.0], [(float) DB::table('crm_sla_policies')->where('priority', 'Urgent')->value('resolution_hours'), (float) DB::table('crm_sla_policies')->where('priority', 'High')->value('resolution_hours')]);
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $this->seedPolicies();
        $this->migration()->up();
        DB::table('crm_sla_policies')->where('id', 1)->update(['resolution_hours' => 8]);
        $columns = $this->columns();
        $rows = $this->rows();

        $this->migration()->up();

        $this->assertSame($columns, $this->columns());
        $this->assertSame($rows, $this->rows(), 'a value people saved is never reset by running it again');
    }

    public function test_down_takes_away_that_one_column_and_leaves_every_other_value(): void
    {
        $this->seedPolicies();
        $before = $this->rows();
        $columnsBefore = $this->columns();

        $this->migration()->up();
        DB::table('crm_sla_policies')->where('id', 1)->update(['resolution_hours' => 8]);
        $this->migration()->down();

        $this->assertSame($columnsBefore, $this->columns(), 'the table is exactly as it was before up()');
        $this->assertSame($before, $this->rows(), 'every other value is untouched');
        $this->assertFalse(Schema::hasColumn('crm_sla_policies', 'resolution_hours'));
    }

    public function test_down_before_up_and_a_second_down_change_nothing_and_do_not_fail(): void
    {
        $this->seedPolicies();
        $columns = $this->columns();

        $this->migration()->down();
        $this->assertSame($columns, $this->columns(), 'nothing to take away');

        $this->migration()->up();
        $this->migration()->down();
        $this->migration()->down();
        $this->assertSame($columns, $this->columns());
    }

    public function test_a_host_without_the_policy_table_is_left_alone(): void
    {
        Schema::drop('crm_sla_policies');

        $this->migration()->up();
        $this->assertFalse(Schema::hasTable('crm_sla_policies'), 'the table is not made by this file');

        $this->migration()->down();
        $this->assertFalse(Schema::hasTable('crm_sla_policies'));
    }

    // ── the MariaDB branch: the statements it would run (a mocked connection; the SQL itself is rehearsed on a scratch table) ──

    /**
     * Run the migration as if the connection were MariaDB, answering only the two literal questions it may ask.
     *
     * @param  list<string>  $columns  the columns the mocked table has
     * @return array{statements: list<string>, selects: list<array{0: string, 1: array}>}
     */
    private function onMariaDb(string $method, array $columns, bool $tableExists = true): array
    {
        $statements = [];
        $selects = [];
        $db = DB::partialMock();
        $db->shouldReceive('getDriverName')->andReturn('mysql');
        $db->shouldReceive('select')->andReturnUsing(function (string $sql, array $bindings = []) use (&$selects, $columns, $tableExists) {
            $selects[] = [$sql, $bindings];

            if ($sql === "SHOW TABLES LIKE 'crm_sla_policies'") {
                return $tableExists ? [(object) ['Tables_in_scratch (crm_sla_policies)' => 'crm_sla_policies']] : [];
            }
            if (preg_match('/^SHOW COLUMNS FROM `crm_sla_policies` LIKE \'(\w+)\'$/', $sql, $m) === 1) {
                return in_array($m[1], $columns, true) ? [(object) ['Field' => $m[1], 'Type' => 'decimal(8,2)', 'Null' => 'YES']] : [];
            }

            $this->fail('the migration asked a question it should not ask: ' . $sql);
        });
        $db->shouldReceive('statement')->andReturnUsing(function (string $sql) use (&$statements) {
            $statements[] = preg_replace('/\s+/', ' ', $sql);

            return true;
        });

        $this->migration()->{$method}();

        return ['statements' => $statements, 'selects' => $selects];
    }

    public function test_on_mariadb_the_column_is_one_alter_statement_placed_after_the_reply_hours(): void
    {
        $run = $this->onMariaDb('up', ['id', 'priority', 'response_hours', 'escalate_to_user_id']);

        $this->assertSame(['ALTER TABLE `crm_sla_policies` ADD COLUMN `resolution_hours` DECIMAL(8,2) NULL DEFAULT NULL AFTER `response_hours`'], $run['statements']);
    }

    public function test_on_mariadb_every_question_it_asks_is_a_literal_show_statement_with_nothing_bound(): void
    {
        $run = $this->onMariaDb('up', ['id', 'response_hours']);

        $this->assertSame([
            "SHOW TABLES LIKE 'crm_sla_policies'",
            "SHOW COLUMNS FROM `crm_sla_policies` LIKE 'resolution_hours'",
            "SHOW COLUMNS FROM `crm_sla_policies` LIKE 'response_hours'",
        ], array_column($run['selects'], 0));
        foreach ($run['selects'] as [$sql, $bindings]) {
            $this->assertSame([], $bindings, 'nothing is bound: MariaDB 10.1 refuses SHOW ... LIKE ?');
            $this->assertStringNotContainsString('?', $sql);
            $this->assertStringNotContainsStringIgnoringCase('information_schema', $sql, 'nor does it read information_schema.columns, which has no generation_expression on 10.1');
        }
    }

    public function test_on_mariadb_a_table_that_already_has_the_column_gets_no_statement(): void
    {
        $run = $this->onMariaDb('up', ['id', 'response_hours', 'resolution_hours']);

        $this->assertSame([], $run['statements']);
    }

    public function test_on_mariadb_a_host_without_the_table_gets_no_statement_and_no_other_question(): void
    {
        $run = $this->onMariaDb('up', [], false);

        $this->assertSame([], $run['statements']);
        $this->assertSame(["SHOW TABLES LIKE 'crm_sla_policies'"], array_column($run['selects'], 0));
    }

    public function test_on_mariadb_with_no_reply_hours_column_to_anchor_on_the_column_is_added_without_a_position(): void
    {
        $run = $this->onMariaDb('up', ['id', 'priority']);

        $this->assertSame(['ALTER TABLE `crm_sla_policies` ADD COLUMN `resolution_hours` DECIMAL(8,2) NULL DEFAULT NULL'], $run['statements']);
    }

    public function test_on_mariadb_down_drops_only_this_column_and_only_when_it_is_there(): void
    {
        $this->assertSame(
            ['ALTER TABLE `crm_sla_policies` DROP COLUMN `resolution_hours`'],
            $this->onMariaDb('down', ['id', 'response_hours', 'resolution_hours'])['statements']
        );
        $this->assertSame([], $this->onMariaDb('down', ['id', 'response_hours'])['statements'], 'nothing to drop');
        $this->assertSame([], $this->onMariaDb('down', [], false)['statements'], 'no table, nothing to drop');
    }

    // ── what the file may contain ──────────────────────────────────────────────────────────────────────────────────────────────

    /** the file without its comments, as the scans of the other migrations read it */
    private function code(): string
    {
        $out = '';
        foreach (token_get_all((string) file_get_contents(base_path(self::FILE))) as $token) {
            if (is_array($token)) {
                if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $out .= $token[1];
            } else {
                $out .= $token;
            }
        }

        return $out;
    }

    public function test_the_file_uses_nothing_that_mariadb_101_cannot_run(): void
    {
        $code = $this->code();

        foreach (self::FORBIDDEN as $label => $pattern) {
            $this->assertSame(0, preg_match($pattern, $code), "the migration uses {$label}");
        }
        $this->assertSame(0, preg_match('/ColumnExists|information_schema/i', $code), 'the SHOW statements are literal in the file itself');
        $this->assertSame(0, preg_match('/SHOW\s+(COLUMNS|TABLES|INDEX)[^\'"]*(LIKE|WHERE)\s*\?/i', $code), 'no bound ? after LIKE');
    }

    public function test_the_portable_schema_calls_sit_only_in_the_sqlite_branch(): void
    {
        $code = $this->code();

        $this->assertGreaterThan(0, preg_match_all('/(?<!\w)Schema\s*::\s*has(Table|Column|Columns)\s*\(/', $code, $found, PREG_OFFSET_CAPTURE));
        foreach ($found[0] as [$call, $offset]) {
            $line = substr($code, (int) strrpos(substr($code, 0, $offset), "\n"), (int) (strpos($code, "\n", $offset) - strrpos(substr($code, 0, $offset), "\n")));
            $this->assertStringContainsString("getDriverName() === 'sqlite'", $line, 'a Schema::has call that is not guarded by the sqlite test: ' . trim($line));
        }
    }

    public function test_the_file_only_adds_and_drops_this_one_column(): void
    {
        $code = $this->code();

        $this->assertSame(1, preg_match_all('/ADD\s+COLUMN/i', $code), 'one ALTER that adds');
        $this->assertSame(1, preg_match_all('/DROP\s+COLUMN/i', $code), 'one ALTER that drops');
        $this->assertSame(0, preg_match('/\b(DROP\s+TABLE|DROP\s+INDEX|TRUNCATE|DELETE\s+FROM|UPDATE\s+`|INSERT\s+INTO)\b/i', $code), 'no table, index or row is touched');
        $this->assertSame(0, preg_match('/->\s*(insert|update|delete|truncate)\s*\(/', $code), 'no row is written through the query builder either');
        $this->assertStringContainsString("private const COLUMN = 'resolution_hours';", $code, 'the one column it is about');
        $this->assertStringContainsString("private const TABLE = 'crm_sla_policies';", $code, 'and the one table');
    }

    public function test_the_file_runs_after_the_migrations_that_make_the_table_and_no_other_file_makes_the_same_column(): void
    {
        $mine = basename(self::FILE);

        foreach (['2026_11_30_110000_create_crm_sla_policies_and_ticket_response.php', '2026_12_01_080000_add_sla_escalation_to_crm_sla_policies_and_tickets.php'] as $earlier) {
            $this->assertFileExists(base_path('database/migrations/' . $earlier));
            $this->assertLessThan(0, strcmp($earlier, $mine), "{$mine} sorts after {$earlier}, so the table and its columns are there when it runs");
        }

        foreach (glob(base_path('database/migrations/*.php')) ?: [] as $path) {
            if (basename($path) === $mine) {
                continue;
            }
            $this->assertStringNotContainsString("'resolution_hours'", (string) file_get_contents($path), basename($path) . ' also names the column');
        }
    }
}
