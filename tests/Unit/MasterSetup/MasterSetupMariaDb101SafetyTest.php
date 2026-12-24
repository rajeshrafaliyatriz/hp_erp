<?php

namespace Tests\Unit\MasterSetup;

use Tests\TestCase;

/**
 * MASTER SETUP RUNS AGAINST LIVE'S MARIADB 10.1.48.
 *
 * Same rules as tests/Unit/FieldsMariaDb101SafetyTest.php, applied to the files of Master Setup and the leave engine, plus the two hazards written in docs/agentic-crm/DB-RULES.md:
 *  - an indexed string is at most 191 characters, which under utf8mb4 is 764 bytes (10.1 stops a column at 767 bytes and a whole key at 3072), checked here from the real DDL of each
 *    new table, not guessed;
 *  - no TIMESTAMP column at all: the first `NOT NULL DEFAULT CURRENT_TIMESTAMP` one silently gets `ON UPDATE CURRENT_TIMESTAMP` on live, so every new table uses DATETIME.
 * Plus: no JSON column or function, no generated column, no expression default, no foreign key, no window function, no common table expression, no SKIP LOCKED, and no
 * Schema::hasTable() / hasColumn() outside a sqlite branch (they throw on the 10.1 connection). The scan reads code with the comments removed.
 *
 * This is a static scan: it cannot prove the SQL runs on 10.1 (nothing on this PC runs 10.1). That proof is the exact statements rehearsed on a `zz_probe_ms_` table on db3 before each
 * real change; until then it is not claimed.
 */
class MasterSetupMariaDb101SafetyTest extends TestCase
{
    private const MIGRATION_RULES = [
        'a JSON column' => '/->\s*jsonb?\s*\(/',
        '->change()' => '/->\s*change\s*\(\s*\)/',
        'a generated column' => '/->\s*(virtualAs|storedAs)\s*\(/',
        'a DEFAULT that is an expression' => '/->\s*default\s*\(\s*(DB\s*::\s*raw|new\s+Expression)\s*\(/',
        'a foreign key on a new table' => '/->\s*foreign\s*\(|\bFOREIGN\s+KEY\b/i',
        'a TIMESTAMP column' => '/\bTIMESTAMP\b|->\s*timestamps?\s*\(/i',
    ];

    private const SQL_RULES = [
        'a JSON function' => '/\bJSON_(EXTRACT|UNQUOTE|CONTAINS|SEARCH|OBJECT|ARRAY|SET|VALUE|LENGTH|TYPE|VALID|KEYS|MERGE)\b/i',
        'a JSON query helper' => '/->\s*(whereJsonContains|whereJsonLength|whereJsonDoesntContain|orWhereJsonContains)\s*\(/',
        'a JSON path arrow in SQL (->>)' => '/[`\w\)]\s*->>\s*[\'"`]/',
        'SKIP LOCKED / NOWAIT' => '/\b(SKIP\s+LOCKED|NOWAIT)\b|->\s*skipLocked\s*\(/i',
        'a window function' => '/\bOVER\s*\(\s*(PARTITION|ORDER)\b/i',
        'a common table expression' => '/\bWITH\s+(RECURSIVE\s+)?[a-z_][a-z0-9_]*\s+AS\s*\(/i',
    ];

    private const SCHEMA_HAS = '/(?<!\w)Schema\s*::\s*has(Table|Column|Columns)\s*\(/';

    /** @return list<string> */
    private function migrations(): array
    {
        return array_merge(
            glob(base_path('database/migrations/2027_01_22_10*.php')) ?: [],
            // CRM > Document numbers: the three number indexes become "organisation + number" (an ALTER, no new table)
            glob(base_path('database/migrations/2027_01_25_100000_make_crm_document_numbers_unique_per_organisation.php')) ?: [],
        );
    }

    /** @return list<string> every PHP file Master Setup and the leave engine own on the server side */
    private function phpFiles(): array
    {
        $files = [];
        foreach (['routes/master_setup.php', 'config/master_setup.php', 'app/Providers/MasterSetupServiceProvider.php', 'app/Services/Payroll/LeaveCountingPolicy.php', 'app/Domain/Audit/Catalogue/MasterSetup.php', 'app/Services/Crm/DocumentNumbers.php'] as $path) {
            if (is_file(base_path($path))) {
                $files[] = base_path($path);
            }
        }
        foreach (['app/Domain/MasterSetup', 'app/Http/Controllers/Api/MasterSetup', 'app/Services/Leave/Policy'] as $dir) {
            if (! is_dir(base_path($dir))) {
                continue;
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($dir), \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }

        return array_merge($files, glob(base_path('app/Console/Commands/MasterSetup*.php')) ?: [], glob(base_path('app/Console/Commands/PayrollLeaveCountFrom.php')) ?: []);
    }

    private function code(string $path): string
    {
        $out = '';
        foreach (token_get_all((string) file_get_contents($path)) as $token) {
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

    /** @param array<string,string> $rules */
    private function firesOn(array $rules, string $code): bool
    {
        foreach ($rules as $pattern) {
            if (preg_match($pattern, $code) === 1) {
                return true;
            }
        }

        return false;
    }

    private function relative(string $path): string
    {
        return str_replace([base_path() . DIRECTORY_SEPARATOR, '\\'], ['', '/'], $path);
    }

    /**
     * The byte width of every key of every `CREATE TABLE` in a migration's raw DDL, under utf8mb4 (4 bytes a character).
     *
     * @return list<array{table: string, key: string, widest: int, total: int}>
     */
    private function keyWidths(string $code): array
    {
        $out = [];
        if (preg_match_all('/CREATE\s+TABLE\s+([^(]*)\((.*?)\)\s*ENGINE/is', $code, $tables, PREG_SET_ORDER) === 0) {
            return $out;
        }
        foreach ($tables as $table) {
            $columns = [];
            if (preg_match_all('/`(\w+)`\s+(VARCHAR|CHAR)\s*\(\s*(\d+)\s*\)/i', $table[2], $cols, PREG_SET_ORDER)) {
                foreach ($cols as $col) {
                    $columns[$col[1]] = ((int) $col[3]) * 4;
                }
            }
            if (preg_match_all('/(?:UNIQUE\s+)?(?:KEY|INDEX)\s+`?(\w+)`?\s*\(([^)]*)\)/i', $table[2], $keys, PREG_SET_ORDER)) {
                foreach ($keys as $key) {
                    $widths = [];
                    foreach (explode(',', $key[2]) as $name) {
                        $widths[] = $columns[trim($name, " `\t\n\r")] ?? 8; // a number or date column is at most 8 bytes
                    }
                    $out[] = ['table' => trim((string) preg_replace('/[^\w]+/', ' ', $table[1])), 'key' => $key[1], 'widest' => max($widths), 'total' => array_sum($widths)];
                }
            }
        }

        return $out;
    }

    public function test_the_scan_is_not_looking_at_nothing(): void
    {
        $this->assertCount(7, $this->migrations(), 'the six Master Setup migrations (policy versions, menu row, leave ledger, leave stamps, encashment requests, encashment menu row) and the document numbers index change are in scope');
        $this->assertGreaterThan(30, count($this->phpFiles()), 'the Master Setup and leave engine PHP files are in scope');
    }

    public function test_no_master_setup_migration_uses_what_mariadb_101_cannot_run(): void
    {
        foreach ($this->migrations() as $path) {
            $code = $this->code($path);
            foreach (self::MIGRATION_RULES + self::SQL_RULES as $label => $pattern) {
                $this->assertSame(0, preg_match($pattern, $code), basename($path) . ' uses ' . $label);
            }
        }
    }

    public function test_every_index_of_the_new_tables_fits_in_767_bytes_a_column_and_3072_a_key(): void
    {
        $seen = 0;
        foreach ($this->migrations() as $path) {
            foreach ($this->keyWidths($this->code($path)) as $key) {
                $seen++;
                $this->assertLessThanOrEqual(767, $key['widest'], basename($path) . ': key ' . $key['key'] . ' of ' . $key['table'] . ' has a column of ' . $key['widest'] . ' bytes');
                $this->assertLessThanOrEqual(3072, $key['total'], basename($path) . ': key ' . $key['key'] . ' of ' . $key['table'] . ' is ' . $key['total'] . ' bytes');
            }
        }
        $this->assertSame(7, $seen, 'the four new tables carry seven keys between them (a unique key and a lookup key on two, a unique key on the third, two lookup keys on the fourth), and the scan must have read all of them');
    }

    /**
     * The document numbers' index change is an ALTER of three existing tables, which `keyWidths` (it reads `CREATE TABLE`) cannot see: the new key is the organisation (8 bytes, BIGINT) and the number,
     * a VARCHAR whose length is read from the real create migration (utf8mb4, 4 bytes a character).
     */
    public function test_the_per_organisation_number_keys_fit_in_767_bytes_a_column_and_3072_a_key(): void
    {
        $code = $this->code(base_path('database/migrations/2027_01_25_100000_make_crm_document_numbers_unique_per_organisation.php'));
        $this->assertSame(1, preg_match("/'ALTER TABLE '.*?' DROP INDEX '.*?', ADD UNIQUE '/s", $code), 'the swap is ONE statement: DROP INDEX and ADD UNIQUE in the same ALTER');
        $this->assertSame(1, preg_match_all('/DROP INDEX/', $code), 'and it is the only place an index is dropped');
        $this->assertSame(3, preg_match_all("/'(crm_invoices|crm_quotes|crm_sales_orders)' => \['(invoice_no|quote_no|so_no)', '/", $code), 'the three tables and their number columns are named');

        $seen = 0;
        foreach ([
            '2026_11_24_082800_create_crm_invoices_table' => 'invoice_no',
            '2026_11_24_080700_create_crm_quotes_table' => 'quote_no',
            '2026_11_24_082400_create_crm_sales_orders_table' => 'so_no',
        ] as $create => $column) {
            $this->assertSame(1, preg_match("/->string\('{$column}', (\d+)\)->unique\(\)/", $this->code(base_path("database/migrations/{$create}.php")), $m), "{$column} is a string with a unique index in {$create}");
            $bytes = ((int) $m[1]) * 4;
            $this->assertLessThanOrEqual(767, $bytes, "{$column} is {$bytes} bytes");
            $this->assertLessThanOrEqual(3072, 8 + $bytes, 'the key (sub_institute_id, ' . $column . ') is ' . (8 + $bytes) . ' bytes');
            $seen++;
        }
        $this->assertSame(3, $seen);
    }

    public function test_no_application_code_of_master_setup_writes_sql_that_mariadb_101_cannot_run(): void
    {
        foreach ($this->phpFiles() as $path) {
            $code = $this->code($path);
            foreach (self::SQL_RULES as $label => $pattern) {
                $this->assertSame(0, preg_match($pattern, $code), $this->relative($path) . ' uses ' . $label);
            }
        }
    }

    public function test_schema_has_table_and_has_column_are_only_used_inside_a_sqlite_branch(): void
    {
        foreach ($this->migrations() as $path) {
            $code = $this->code($path);
            if (preg_match(self::SCHEMA_HAS, $code) === 1) {
                $this->assertStringContainsString("getDriverName() === 'sqlite'", $code, $this->relative($path) . ' calls Schema::hasTable / hasColumn outside a sqlite branch');
            }
        }
        // application code may use it only as the sqlite branch of an information_schema helper (the PHPUnit database has no information_schema)
        foreach ($this->phpFiles() as $path) {
            $code = $this->code($path);
            if (preg_match(self::SCHEMA_HAS, $code) === 1) {
                $this->assertStringContainsString("getDriverName() === 'sqlite'", $code, $this->relative($path) . ' calls Schema::has* outside a sqlite branch: ask information_schema');
                $this->assertStringContainsString('information_schema', $code, $this->relative($path) . ' has a sqlite branch but no information_schema query for the real database');
            }
        }
    }

    public function test_the_scan_really_finds_each_forbidden_construct(): void
    {
        $this->assertTrue($this->firesOn(self::MIGRATION_RULES, '$t->json("payload");'));
        $this->assertTrue($this->firesOn(self::MIGRATION_RULES, '`created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP'));
        $this->assertTrue($this->firesOn(self::MIGRATION_RULES, '$t->timestamps();'));
        $this->assertTrue($this->firesOn(self::MIGRATION_RULES, 'CREATE TABLE x (a INT, FOREIGN KEY (a) REFERENCES y (id))'));
        $this->assertTrue($this->firesOn(self::SQL_RULES, 'SELECT JSON_EXTRACT(a, "$.b") FROM t'));
        $this->assertTrue($this->firesOn(self::SQL_RULES, 'WITH x AS (SELECT 1) SELECT * FROM x'));
        $this->assertFalse($this->firesOn(self::MIGRATION_RULES + self::SQL_RULES, '`created_at` DATETIME NULL'));
        $this->assertSame(1, preg_match(self::SCHEMA_HAS, 'if (Schema::hasColumn("t", "c")) {}'));

        // the width calculator: a 255-character indexed column is refused, a 64-character one is not
        $wide = $this->keyWidths("DB::statement('CREATE TABLE `t` (`a` VARCHAR(255) NOT NULL, `b` BIGINT UNSIGNED NOT NULL, UNIQUE KEY `uq` (`b`, `a`)) ENGINE=InnoDB')");
        $this->assertSame([['table' => 't', 'key' => 'uq', 'widest' => 1020, 'total' => 1028]], $wide);
        $narrow = $this->keyWidths("DB::statement('CREATE TABLE `t` (`a` VARCHAR(64) NOT NULL, KEY `k` (`a`)) ENGINE=InnoDB')");
        $this->assertSame(256, $narrow[0]['widest']);
    }
}
