<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CRM > Document numbers (Master Setup, B7): the number of an invoice, a quote and a sales order becomes unique PER ORGANISATION instead of across all of them.
 *
 * The owner's answer of 23 Dec 2026 (`02-DECISIONS-GUJARATI.md` D25): "Index 'organisation + number'". `crm_invoices.invoice_no`, `crm_quotes.quote_no` and `crm_sales_orders.so_no` each carry a UNIQUE
 * index on the number ALONE (`crm_invoices_invoice_no_unique`, `crm_quotes_quote_no_unique`, `crm_sales_orders_so_no_unique`, read on dev and db3 on 23 Dec 2026), so two organisations could never both
 * hold `INV/2026-27/00001`, and the second one's first invoice of a numbered series would fail. Each becomes UNIQUE (`sub_institute_id`, number).
 *
 * WIDENING CANNOT FAIL ON EXISTING DATA. Adding a column to a unique key only ever relaxes it: any set of rows unique under (number) is necessarily unique under (organisation, number). There is no
 * duplicate check to run and NO DATA CHANGES: no row is read or written. The numbers already there (the random `INV-XXXXXXXX` codes) are untouched, and until an organisation turns a numbered series on in
 * Master Setup every document still gets one.
 *
 * ONE STATEMENT PER TABLE on MariaDB: `ALTER TABLE ... DROP INDEX old, ADD UNIQUE new (sub_institute_id, number)`, so there is never a moment with neither index (nothing can slip in between). Per table, and
 * only when it is needed (checked in information_schema, so a second run changes nothing):
 *   - the single-column unique index is there and the per-organisation one is not  -> swap them;
 *   - both are there (a half-made change)                                          -> drop the single-column one, the per-organisation one already protects the numbers;
 *   - the single-column one is not there (already done, or never was)              -> nothing.
 * The old index is found by its COLUMNS, not by its name, so a host where it was made with another name is still found. A table that does not exist on a host is skipped.
 *
 * MARIADB 10.1 (db3): the new key is 8 bytes (`sub_institute_id` BIGINT UNSIGNED) + 400 bytes (`VARCHAR(100)` under utf8mb4) = 408, far under the 767-byte limit of one column of the Compact row format
 * and the 3072-byte limit of a whole key, so no prefix index is needed (`MasterSetupMariaDb101SafetyTest` pins the widths). No JSON, no generated column, no `TIMESTAMP`, no foreign key. Nothing here needs
 * `Schema::hasTable()` / `hasColumn()` on MariaDB: information_schema is asked directly (sqlite, the PHPUnit database, has none, so it is asked with `PRAGMA`).
 *
 * `down()` puts the single-column indexes back, and REFUSES, with the number named, while two rows of one table (a deleted row counts: the index covers it) hold the same number, which is exactly what
 * this migration made possible. It checks all three tables first and changes none of them if any is refused, so it never stops half way.
 *
 * RUN ON DEV, ONE FILE AT A TIME (never an unscoped migrate); on db3 only after the owner's "go", and only after the same ALTER has been rehearsed on a scratch table (`docs/agentic-crm/DB-RULES.md`):
 *   php artisan migrate --path=database/migrations/2027_01_25_100000_make_crm_document_numbers_unique_per_organisation.php
 *   php artisan migrate --database=live --path=database/migrations/2027_01_25_100000_make_crm_document_numbers_unique_per_organisation.php   (owner's go + a `zz_probe_` rehearsal first)
 * The code does not depend on the order: until this has run on a host, `DocumentNumbers::perOrganisationIndexes()` is false there, saving a numbered series is refused and a series that is somehow saved
 * still makes the random code.
 */
return new class extends Migration
{
    /** table => [the number column, the name of the per-organisation index (Laravel's own name for a unique index on those two columns)] */
    private const TABLES = [
        'crm_invoices' => ['invoice_no', 'crm_invoices_sub_institute_id_invoice_no_unique'],
        'crm_quotes' => ['quote_no', 'crm_quotes_sub_institute_id_quote_no_unique'],
        'crm_sales_orders' => ['so_no', 'crm_sales_orders_sub_institute_id_so_no_unique'],
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table => [$column, $perOrganisation]) {
            if (! $this->tableExists($table)) {
                continue;
            }

            $global = $this->uniqueIndexOn($table, [$column]);
            if ($global === null) {
                continue;
            }

            // both there: only the single-column one goes; otherwise the per-organisation one comes in the same statement
            $this->swap($table, $global, $this->uniqueIndexOn($table, ['sub_institute_id', $column]) === null ? [$perOrganisation, ['sub_institute_id', $column]] : null);
        }
    }

    public function down(): void
    {
        // check first, change after: a refusal on the last table must not leave the first one changed
        $back = [];
        foreach (self::TABLES as $table => [$column]) {
            if (! $this->tableExists($table)) {
                continue;
            }

            $perOrganisation = $this->uniqueIndexOn($table, ['sub_institute_id', $column]);
            if ($perOrganisation === null) {
                continue;
            }

            $duplicate = $this->duplicateNumber($table, $column);
            if ($duplicate !== null) {
                throw new RuntimeException("The old index cannot be put back on {$table}.{$column}: the number '{$duplicate}' is held by more than one organisation. Give one of them another number first.");
            }
            $back[$table] = $perOrganisation;
        }

        foreach ($back as $table => $perOrganisation) {
            [$column] = self::TABLES[$table];
            // the single-column index may already be there (a half-made change): then only the per-organisation one goes
            $this->swap($table, $perOrganisation, $this->uniqueIndexOn($table, [$column]) === null ? [$table . '_' . $column . '_unique', [$column]] : null);
        }
    }

    /**
     * Drop one unique index and, in the same statement, add another.
     *
     * @param  array{0: string, 1: list<string>}|null  $add  the name and columns of the unique index to add
     */
    private function swap(string $table, string $drop, ?array $add): void
    {
        if (DB::getDriverName() === 'sqlite') {
            // the PHPUnit database
            Schema::table($table, function (Blueprint $blueprint) use ($drop, $add) {
                $blueprint->dropUnique($drop);
                if ($add !== null) {
                    $blueprint->unique($add[1], $add[0]);
                }
            });

            return;
        }

        $quote = static fn (string $name): string => '`' . str_replace('`', '``', $name) . '`';
        DB::statement(
            'ALTER TABLE ' . $quote($table) . ' DROP INDEX ' . $quote($drop)
            . ($add === null ? '' : ', ADD UNIQUE ' . $quote($add[0]) . ' (' . implode(', ', array_map($quote, $add[1])) . ')')
        );
    }

    /** The name of the UNIQUE index of a table that holds exactly these columns, in this order (the primary key does not count), or null. */
    private function uniqueIndexOn(string $table, array $columns): ?string
    {
        if (DB::getDriverName() === 'sqlite') {
            foreach (DB::select('PRAGMA index_list(' . $table . ')') as $index) {
                if ((int) $index->unique !== 1) {
                    continue;
                }
                $held = array_map(static fn (object $held): string => (string) $held->name, DB::select("PRAGMA index_info('" . str_replace("'", "''", (string) $index->name) . "')"));
                if ($held === $columns) {
                    return (string) $index->name;
                }
            }

            return null;
        }

        $rows = DB::select(
            "SELECT INDEX_NAME AS name, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') AS cols
               FROM information_schema.STATISTICS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND NON_UNIQUE = 0 AND INDEX_NAME <> 'PRIMARY'
              GROUP BY INDEX_NAME",
            [$table]
        );
        foreach ($rows as $row) {
            if (explode(',', (string) $row->cols) === $columns) {
                return (string) $row->name;
            }
        }

        return null;
    }

    /** A number held by more than one row of the table (a deleted row counts: the index covers it), or null. The column's own collation decides what "the same" means, as the index does. */
    private function duplicateNumber(string $table, string $column): ?string
    {
        $row = DB::table($table)->select($column)->groupBy($column)->havingRaw('COUNT(*) > 1')->first();

        return $row === null ? null : (string) $row->{$column};
    }

    /** information_schema directly: Schema::hasTable() throws on live's MariaDB 10.1. sqlite (the PHPUnit database) has no information_schema. */
    private function tableExists(string $table): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            return Schema::hasTable($table);
        }

        return DB::select('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1', [$table]) !== [];
    }
};
