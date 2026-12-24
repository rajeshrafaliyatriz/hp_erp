<?php

namespace Tests\Unit\MasterSetup;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Support\BuildsDocumentNumbersWorld;
use Tests\TestCase;

/**
 * The migration `2027_01_25_100000_make_crm_document_numbers_unique_per_organisation`, run from its REAL file against the three document tables built from THEIR real migration files (so they
 * start with the unique index on the number alone, as dev and db3 have them), on in-memory sqlite. Two organisations may hold the same number after it and not before it; nothing in the rows
 * changes; a second run changes nothing; `down()` puts the old indexes back and refuses, with the number named, while two organisations hold the same number, without changing any table when it refuses.
 *
 * The MariaDB branch (the real `ALTER TABLE`) cannot run here: its statement text and the decisions that lead to it are checked through a mocked connection, and the statement itself is rehearsed
 * on a scratch table by whoever runs the migration (docs/agentic-crm/DB-RULES.md). That is NOT proof that the SQL runs on MariaDB 10.1.
 */
class DocumentNumbersIndexMigrationTest extends TestCase
{
    use BuildsDocumentNumbersWorld;

    private const FILE = 'database/migrations/2027_01_25_100000_make_crm_document_numbers_unique_per_organisation.php';

    /** @var array<string, string> the three kinds and the table and column each keeps its number in */
    private const KINDS = ['invoice' => ['crm_invoices', 'invoice_no'], 'quote' => ['crm_quotes', 'quote_no'], 'order' => ['crm_sales_orders', 'so_no']];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDocumentNumbersWorld(false);   // the old indexes, as a host that has not been migrated has them
    }

    private function migration(): object
    {
        return require base_path(self::FILE);
    }

    /** @return array<string, list<string>> the unique indexes of a table: name => its columns in order */
    private function uniqueIndexes(string $table): array
    {
        $out = [];
        foreach (DB::select('PRAGMA index_list(' . $table . ')') as $index) {
            if ((int) $index->unique === 1) {
                $out[(string) $index->name] = array_map(fn ($c) => (string) $c->name, DB::select("PRAGMA index_info('" . $index->name . "')"));
            }
        }
        ksort($out);

        return $out;
    }

    private function oldIndexes(): array
    {
        return ['crm_invoices' => ['crm_invoices_invoice_no_unique' => ['invoice_no']], 'crm_quotes' => ['crm_quotes_quote_no_unique' => ['quote_no']], 'crm_sales_orders' => ['crm_sales_orders_so_no_unique' => ['so_no']]];
    }

    private function newIndexes(): array
    {
        return [
            'crm_invoices' => ['crm_invoices_sub_institute_id_invoice_no_unique' => ['sub_institute_id', 'invoice_no']],
            'crm_quotes' => ['crm_quotes_sub_institute_id_quote_no_unique' => ['sub_institute_id', 'quote_no']],
            'crm_sales_orders' => ['crm_sales_orders_sub_institute_id_so_no_unique' => ['sub_institute_id', 'so_no']],
        ];
    }

    private function allUniqueIndexes(): array
    {
        $out = [];
        foreach (self::KINDS as [$table]) {
            $out[$table] = $this->uniqueIndexes($table);
        }

        return $out;
    }

    // ── before and after ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_before_it_two_organisations_cannot_hold_the_same_number_and_after_it_they_can(): void
    {
        $this->assertSame($this->oldIndexes(), $this->allUniqueIndexes(), 'the three tables start with the unique index on the number alone');

        foreach (self::KINDS as $type => [$table]) {
            $this->document($type, self::DOC_T, 'X/2026-27/00001');
            try {
                $this->document($type, self::DOC_T2, 'X/2026-27/00001');
                $this->fail("{$table} accepted the same number in two organisations before the migration");
            } catch (UniqueConstraintViolationException) {
            }
        }

        $this->migration()->up();

        $this->assertSame($this->newIndexes(), $this->allUniqueIndexes());
        foreach (self::KINDS as $type => [$table]) {
            $this->document($type, self::DOC_T2, 'X/2026-27/00001');
            $this->assertSame(['X/2026-27/00001'], $this->numbersOf($type, self::DOC_T2), "{$table}: the second organisation holds the same number");

            // one organisation still cannot hold a number twice, a deleted row's number included
            try {
                $this->document($type, self::DOC_T, 'X/2026-27/00001');
                $this->fail("{$table} accepted the same number twice in one organisation");
            } catch (UniqueConstraintViolationException) {
            }
        }
    }

    public function test_it_changes_no_row(): void
    {
        $before = [];
        foreach (self::KINDS as $type => [$table, $column]) {
            $this->document($type, self::DOC_T, 'AA-' . strtoupper($type));
            $this->document($type, self::DOC_T2, 'BB-' . strtoupper($type), ['deleted_at' => now()]);
            $before[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        }

        $this->migration()->up();

        foreach (self::KINDS as [$table]) {
            $this->assertSame($before[$table], DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), "{$table}: every row is exactly as it was");
        }
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $this->migration()->up();
        $after = $this->allUniqueIndexes();

        $this->migration()->up();
        $this->assertSame($after, $this->allUniqueIndexes());
        $this->assertSame($this->newIndexes(), $after);
    }

    public function test_a_table_that_is_not_on_this_host_is_skipped_and_the_others_are_changed(): void
    {
        Schema::drop('crm_sales_orders');

        $this->migration()->up();

        $this->assertSame($this->newIndexes()['crm_invoices'], $this->uniqueIndexes('crm_invoices'));
        $this->assertSame($this->newIndexes()['crm_quotes'], $this->uniqueIndexes('crm_quotes'));
    }

    public function test_the_old_index_is_found_by_its_columns_whatever_it_is_called(): void
    {
        Schema::table('crm_invoices', function ($t) {
            $t->dropUnique('crm_invoices_invoice_no_unique');
        });
        Schema::table('crm_invoices', function ($t) {
            $t->unique('invoice_no', 'invoice_no_legacy_name');
        });

        $this->migration()->up();

        $this->assertSame($this->newIndexes()['crm_invoices'], $this->uniqueIndexes('crm_invoices'), 'the legacy name is gone and the new one is there');
    }

    public function test_a_half_made_change_is_finished_by_dropping_only_the_old_index(): void
    {
        Schema::table('crm_quotes', function ($t) {
            $t->unique(['sub_institute_id', 'quote_no'], 'crm_quotes_sub_institute_id_quote_no_unique');
        });
        $this->assertCount(2, $this->uniqueIndexes('crm_quotes'));

        $this->migration()->up();

        $this->assertSame($this->newIndexes()['crm_quotes'], $this->uniqueIndexes('crm_quotes'));
    }

    public function test_a_table_with_no_unique_index_on_its_number_is_left_alone(): void
    {
        Schema::table('crm_quotes', function ($t) {
            $t->dropUnique('crm_quotes_quote_no_unique');
        });

        $this->migration()->up();

        $this->assertSame([], $this->uniqueIndexes('crm_quotes'), 'nothing is added where nothing was widened');
        $this->assertSame($this->newIndexes()['crm_invoices'], $this->uniqueIndexes('crm_invoices'));
    }

    // ── down ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_down_puts_the_old_indexes_back_when_no_number_is_held_twice(): void
    {
        $this->migration()->up();
        foreach (self::KINDS as $type => [$table]) {
            $this->document($type, self::DOC_T, 'AA-' . strtoupper($type) . '-1');
            $this->document($type, self::DOC_T2, 'BB-' . strtoupper($type) . '-1');
        }

        $this->migration()->down();

        $this->assertSame($this->oldIndexes(), $this->allUniqueIndexes());
        $this->assertSame(1, count($this->numbersOf('invoice', self::DOC_T)), 'no row was touched');

        // and the old index is a real one again
        $this->expectException(UniqueConstraintViolationException::class);
        $this->document('invoice', self::DOC_T2, 'AA-INVOICE-1');
    }

    public function test_down_refuses_in_plain_words_while_two_organisations_hold_the_same_number_and_changes_no_table(): void
    {
        $this->migration()->up();
        $this->document('invoice', self::DOC_T, 'INV/2026-27/00001');
        $this->document('invoice', self::DOC_T2, 'INV/2026-27/00002');   // invoices are fine
        $this->document('quote', self::DOC_T, 'QT/2026-27/00001');
        $this->document('quote', self::DOC_T2, 'QT/2026-27/00001');      // quotes are not

        try {
            $this->migration()->down();
            $this->fail('down() put the old index back although two organisations hold the same number');
        } catch (RuntimeException $e) {
            $this->assertSame("The old index cannot be put back on crm_quotes.quote_no: the number 'QT/2026-27/00001' is held by more than one organisation. Give one of them another number first.", $e->getMessage());
        }

        $this->assertSame($this->newIndexes(), $this->allUniqueIndexes(), 'the invoice table, which was fine, was NOT changed either: it never stops half way');
    }

    public function test_a_deleted_row_counts_when_down_looks_for_a_number_held_twice(): void
    {
        $this->migration()->up();
        $this->document('order', self::DOC_T, 'SO/2026-27/00001', ['deleted_at' => now()]);
        $this->document('order', self::DOC_T2, 'SO/2026-27/00001');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("crm_sales_orders.so_no: the number 'SO/2026-27/00001'");
        $this->migration()->down();
    }

    public function test_down_before_up_and_a_second_down_change_nothing(): void
    {
        $this->migration()->down();
        $this->assertSame($this->oldIndexes(), $this->allUniqueIndexes(), 'nothing to put back');

        $this->migration()->up();
        $this->migration()->down();
        $this->migration()->down();
        $this->assertSame($this->oldIndexes(), $this->allUniqueIndexes());
    }

    // ── the MariaDB branch: the statements it would run (a mocked connection; the SQL itself is rehearsed on a scratch table) ──

    /**
     * @param  array<string, list<string>>  $indexes  table => the unique indexes the mocked information_schema reports (name => comma-separated columns)
     * @return list<string> the statements the migration ran
     */
    private function statementsOn(string $method, array $indexes, ?\Closure $before = null): array
    {
        $statements = [];
        $db = DB::partialMock();
        $db->shouldReceive('getDriverName')->andReturn('mysql');
        $db->shouldReceive('select')->andReturnUsing(function (string $sql, array $bindings = []) use (&$indexes) {
            if (str_contains($sql, 'information_schema.TABLES')) {
                return [(object) ['1' => 1]];
            }
            $this->assertStringContainsString('information_schema.STATISTICS', $sql);
            $this->assertStringContainsString("NON_UNIQUE = 0 AND INDEX_NAME <> 'PRIMARY'", $sql);
            $this->assertStringContainsString('GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX', $sql);

            return array_map(fn ($name, $cols) => (object) ['name' => $name, 'cols' => $cols], array_keys($indexes[$bindings[0]] ?? []), array_values($indexes[$bindings[0]] ?? []));
        });
        $db->shouldReceive('statement')->andReturnUsing(function (string $sql) use (&$statements) {
            $statements[] = preg_replace('/\s+/', ' ', $sql);

            return true;
        });
        // down() looks for a number held twice: here there is none (its own query is proved on sqlite above)
        $none = \Mockery::mock();
        $none->shouldReceive('select', 'groupBy', 'havingRaw')->andReturnSelf();
        $none->shouldReceive('first')->andReturn(null);
        $db->shouldReceive('table')->andReturn($none);

        if ($before !== null) {
            $before();
        }
        $this->migration()->{$method}();

        return $statements;
    }

    public function test_on_mariadb_each_table_is_one_alter_statement_that_drops_the_old_index_and_adds_the_new_one(): void
    {
        $statements = $this->statementsOn('up', [
            'crm_invoices' => ['crm_invoices_invoice_no_unique' => 'invoice_no'],
            'crm_quotes' => ['crm_quotes_quote_no_unique' => 'quote_no'],
            'crm_sales_orders' => ['crm_sales_orders_so_no_unique' => 'so_no'],
        ]);

        $this->assertSame([
            'ALTER TABLE `crm_invoices` DROP INDEX `crm_invoices_invoice_no_unique`, ADD UNIQUE `crm_invoices_sub_institute_id_invoice_no_unique` (`sub_institute_id`, `invoice_no`)',
            'ALTER TABLE `crm_quotes` DROP INDEX `crm_quotes_quote_no_unique`, ADD UNIQUE `crm_quotes_sub_institute_id_quote_no_unique` (`sub_institute_id`, `quote_no`)',
            'ALTER TABLE `crm_sales_orders` DROP INDEX `crm_sales_orders_so_no_unique`, ADD UNIQUE `crm_sales_orders_sub_institute_id_so_no_unique` (`sub_institute_id`, `so_no`)',
        ], $statements);
    }

    public function test_on_mariadb_a_table_already_changed_gets_no_statement_and_a_half_made_one_only_loses_the_old_index(): void
    {
        $statements = $this->statementsOn('up', [
            'crm_invoices' => ['crm_invoices_sub_institute_id_invoice_no_unique' => 'sub_institute_id,invoice_no'],
            'crm_quotes' => ['crm_quotes_quote_no_unique' => 'quote_no', 'crm_quotes_sub_institute_id_quote_no_unique' => 'sub_institute_id,quote_no'],
            'crm_sales_orders' => ['odd_name' => 'so_no'],
        ]);

        $this->assertSame([
            'ALTER TABLE `crm_quotes` DROP INDEX `crm_quotes_quote_no_unique`',
            'ALTER TABLE `crm_sales_orders` DROP INDEX `odd_name`, ADD UNIQUE `crm_sales_orders_sub_institute_id_so_no_unique` (`sub_institute_id`, `so_no`)',
        ], $statements, 'nothing for the invoices; only the old index of the quotes; the odd name is found by its column');
    }

    public function test_on_mariadb_down_is_one_alter_statement_per_table_putting_the_old_index_back(): void
    {
        $statements = $this->statementsOn('down', [
            'crm_invoices' => ['crm_invoices_sub_institute_id_invoice_no_unique' => 'sub_institute_id,invoice_no'],
            'crm_quotes' => ['crm_quotes_sub_institute_id_quote_no_unique' => 'sub_institute_id,quote_no'],
            'crm_sales_orders' => ['crm_sales_orders_sub_institute_id_so_no_unique' => 'sub_institute_id,so_no'],
        ]);

        $this->assertSame([
            'ALTER TABLE `crm_invoices` DROP INDEX `crm_invoices_sub_institute_id_invoice_no_unique`, ADD UNIQUE `crm_invoices_invoice_no_unique` (`invoice_no`)',
            'ALTER TABLE `crm_quotes` DROP INDEX `crm_quotes_sub_institute_id_quote_no_unique`, ADD UNIQUE `crm_quotes_quote_no_unique` (`quote_no`)',
            'ALTER TABLE `crm_sales_orders` DROP INDEX `crm_sales_orders_sub_institute_id_so_no_unique`, ADD UNIQUE `crm_sales_orders_so_no_unique` (`so_no`)',
        ], $statements);
    }

    public function test_on_mariadb_a_name_with_a_backtick_cannot_break_out_of_the_statement(): void
    {
        $statements = $this->statementsOn('up', ['crm_invoices' => ['odd`name' => 'invoice_no'], 'crm_quotes' => [], 'crm_sales_orders' => []]);

        $this->assertSame(['ALTER TABLE `crm_invoices` DROP INDEX `odd``name`, ADD UNIQUE `crm_invoices_sub_institute_id_invoice_no_unique` (`sub_institute_id`, `invoice_no`)'], $statements);
    }
}
