<?php

namespace Tests\Feature\EmployeeRecord;

use PHPUnit\Framework\TestCase;

/**
 * THE EMPLOYEE RECORD AGAINST LIVE'S DATABASE (MariaDB 10.1.48), offline.
 *
 * `tests/Unit/MariaDb101SafetyTest.php` scans the migrations and the domains of an earlier effort; the files of the Employee record are not in its list, so they are scanned here, with the same
 * rules and a few more that come from this effort's own migrations (docs/agentic-crm/DB-RULES.md):
 *
 *  - no JSON column or function, no `->change()`, no generated column, no expression as a default, no `SKIP LOCKED`, no window function, no common table expression, no bound `SHOW ... LIKE ?`;
 *  - no foreign key and no CHECK constraint (10.1 parses a CHECK and does not enforce it: a rule that looks enforced and is not);
 *  - every TIMESTAMP is `NULL DEFAULT NULL` (live has explicit_defaults_for_timestamp OFF, so nothing is left to an implicit default);
 *  - every table is utf8mb4 / utf8mb4_unicode_ci, and no string longer than 191 characters is in an index (a 10.1 InnoDB key column is at most 767 bytes, four bytes a character);
 *  - `Schema::hasTable()`, `hasColumn()` and `getColumnListing()` are not used where they could run on MariaDB: the Employee record asks `information_schema` (App\Domain\EmployeeRecord\RecordSchema).
 *
 * The real MariaDB proof (a 10.11 scratch database: the migrations run, re-run, rolled back and re-run) is in docs/organization-management/_evidence/trackA-migrations.txt.
 * Comments are stripped before scanning, so a comment that names a forbidden construct is not a use of it.
 */
class EmployeeRecordMariaDb101SafetyTest extends TestCase
{
    private const MIGRATIONS = [
        'database/migrations/2027_01_27_100000_create_employee_emergency_contacts_table.php',
        'database/migrations/2027_01_27_100100_create_employee_responsibilities_table.php',
        'database/migrations/2027_01_27_100200_add_country_code_to_tbluser.php',
    ];

    private const FOLDERS = ['app/Domain/EmployeeRecord', 'app/Http/Controllers/Api/EmployeeRecord'];

    private const FILES = ['app/Domain/Audit/Catalogue/EmployeeRecord.php', 'app/Providers/EmployeeRecordServiceProvider.php', 'routes/employee_record.php'];

    /** The only files that may call the Schema helpers that throw on 10.1 (each has a driver branch that asks information_schema on MariaDB; the call is in its sqlite branch). */
    private const MAY_USE_SCHEMA_HELPERS = [
        'app/Domain/EmployeeRecord/RecordSchema.php',
        'database/migrations/2027_01_27_100200_add_country_code_to_tbluser.php',
    ];

    /** @var array<string, string> migration constructs 10.1 refuses (the rules of tests/Unit/MariaDb101SafetyTest.php) */
    private const MIGRATION_RULES = [
        'a JSON column' => '/->\s*jsonb?\s*\(/',
        '->change() (needs doctrine/dbal: use a guarded raw ALTER TABLE ... MODIFY)' => '/->\s*change\s*\(\s*\)/',
        'a generated column' => '/->\s*(virtualAs|storedAs)\s*\(/',
        'a DEFAULT that is an expression (10.2.1+)' => '/->\s*default\s*\(\s*(DB\s*::\s*raw|new\s+Expression)\s*\(/',
    ];

    /** @var array<string, string> constructs 10.1 refuses anywhere in SQL the app writes */
    private const SQL_RULES = [
        'a JSON function' => '/\bJSON_(EXTRACT|UNQUOTE|CONTAINS|SEARCH|OBJECT|ARRAY|SET|VALUE|LENGTH|TYPE|VALID|KEYS|MERGE)\b/i',
        'a JSON query helper' => '/->\s*(whereJsonContains|whereJsonLength|whereJsonDoesntContain|orWhereJsonContains)\s*\(/',
        'a JSON path arrow in SQL (->>)' => '/[`\w\)]\s*->>\s*[\'"`]/',
        'a bound parameter in SHOW ... LIKE ?' => '/\bSHOW\s+(FULL\s+)?(COLUMNS|INDEX|INDEXES|KEYS|TABLES)\b[^;"\']*\bLIKE\s*\?/i',
        'SKIP LOCKED / NOWAIT' => '/\b(SKIP\s+LOCKED|NOWAIT)\b|->\s*skipLocked\s*\(/i',
        'a window function' => '/\bOVER\s*\(\s*(PARTITION|ORDER)\b/i',
        'a common table expression' => '/\bWITH\s+(RECURSIVE\s+)?[a-z_][a-z0-9_]*\s+AS\s*\(/i',
    ];

    /** @var array<string, string> what this effort's own DDL must not contain (DB-RULES.md) */
    private const DDL_RULES = [
        'a foreign key' => '/\bFOREIGN\s+KEY\b|->\s*(foreign|constrained)\s*\(|\bforeignId\s*\(|\bREFERENCES\s+`?\w+`?\s*\(/i',
        'a CHECK constraint (10.1 parses it and never enforces it)' => '/\bCHECK\s*\(/i',
        'a TIMESTAMP that is not NULL DEFAULT NULL' => '/`\w+`\s+TIMESTAMP\b(?!\s+NULL\s+DEFAULT\s+NULL)/i',
        'DEFAULT CURRENT_TIMESTAMP / ON UPDATE CURRENT_TIMESTAMP' => '/\b(DEFAULT|ON\s+UPDATE)\s+CURRENT_TIMESTAMP\b/i',
        'a table that is not InnoDB' => '/ENGINE\s*=\s*(?!InnoDB\b)\w+/i',
    ];

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** The code of a PHP file with every comment removed. */
    private function code(string $path): string
    {
        return $this->strip((string) file_get_contents($path));
    }

    private function strip(string $source): string
    {
        $out = '';
        foreach (token_get_all($source) as $token) {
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

    /** @return list<string> the relative paths of every PHP file of the Employee record that runs on the server */
    private function phpFiles(): array
    {
        $files = self::FILES;

        foreach (self::FOLDERS as $folder) {
            $found = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root() . '/' . $folder, \FilesystemIterator::SKIP_DOTS));

            foreach ($found as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($this->root()) + 1));
                }
            }
        }

        sort($files);

        return $files;
    }

    public function test_there_is_something_to_scan_so_the_scan_cannot_pass_by_looking_at_nothing(): void
    {
        foreach (self::MIGRATIONS as $migration) {
            $this->assertFileExists($this->root() . '/' . $migration);
        }

        $this->assertGreaterThanOrEqual(25, count($this->phpFiles()), 'the domain, the controllers, the catalogue entry, the provider and the routes of the Employee record');
        $this->assertContains('app/Domain/EmployeeRecord/HistoryReader.php', $this->phpFiles());
        $this->assertContains('app/Http/Controllers/Api/EmployeeRecord/HistoryController.php', $this->phpFiles());
    }

    public function test_no_migration_uses_what_mariadb_101_cannot_run(): void
    {
        $offences = [];

        foreach (self::MIGRATIONS as $migration) {
            $code = $this->code($this->root() . '/' . $migration);

            foreach ([...self::MIGRATION_RULES, ...self::SQL_RULES, ...self::DDL_RULES] as $label => $pattern) {
                if (preg_match($pattern, $code) === 1) {
                    $offences[] = basename($migration) . ': ' . $label;
                }
            }
        }

        $this->assertSame([], $offences, "MariaDB 10.1 (live) would refuse, or silently not enforce:\n" . implode("\n", $offences));
    }

    public function test_the_php_of_the_employee_record_writes_no_sql_that_mariadb_101_cannot_run(): void
    {
        $offences = [];

        foreach ($this->phpFiles() as $file) {
            $code = $this->code($this->root() . '/' . $file);

            foreach (self::SQL_RULES as $label => $pattern) {
                if (preg_match($pattern, $code) === 1) {
                    $offences[] = $file . ': ' . $label;
                }
            }

            // A column definition has no place in application code. (`->json(` is not tested here: `response()->json()` is the API's own answer, not a column.)
            if (preg_match(self::MIGRATION_RULES['a generated column'], $code) === 1 || preg_match(self::MIGRATION_RULES['->change() (needs doctrine/dbal: use a guarded raw ALTER TABLE ... MODIFY)'], $code) === 1) {
                $offences[] = $file . ': a column definition in application code';
            }
        }

        $this->assertSame([], $offences, "MariaDB 10.1 (live) would refuse this SQL:\n" . implode("\n", $offences));
    }

    public function test_every_table_the_migrations_create_is_utf8mb4_with_the_unicode_collation(): void
    {
        $created = 0;

        foreach (self::MIGRATIONS as $migration) {
            $code = $this->code($this->root() . '/' . $migration);

            // The raw DDL a MariaDB host runs: `CREATE TABLE ... ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`.
            preg_match_all('/CREATE TABLE[^;]*?\)\s*ENGINE=InnoDB([^\']*)\'/s', $code, $tables, PREG_SET_ORDER);

            foreach ($tables as $table) {
                $created++;
                $this->assertStringContainsString('DEFAULT CHARSET=utf8mb4', $table[1], basename($migration));
                $this->assertStringContainsString('COLLATE=utf8mb4_unicode_ci', $table[1], basename($migration));
            }

            // A column added to an existing table says its own character set (dev's database default is latin1).
            if (preg_match('/ADD COLUMN[^\']*\b(CHAR|VARCHAR|TEXT)\b/i', $code) === 1) {
                $this->assertMatchesRegularExpression('/CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci/', $code, basename($migration));
            }
        }

        $this->assertSame(2, $created, 'the two tables of the Employee record');
    }

    public function test_no_string_longer_than_191_characters_is_in_an_index(): void
    {
        $offences = [];

        foreach (self::MIGRATIONS as $migration) {
            $code = $this->code($this->root() . '/' . $migration);

            // Column sizes from the raw DDL, then every KEY (...) definition: a column of more than 191 characters in a key, without a prefix, is 764+ bytes in utf8mb4.
            preg_match_all('/`(\w+)`\s+VARCHAR\((\d+)\)/i', $code, $columns, PREG_SET_ORDER);
            $size = [];
            foreach ($columns as $column) {
                $size[$column[1]] = (int) $column[2];
            }

            preg_match_all('/\b(?:UNIQUE\s+)?KEY\s+[`\'"\s.\w]*?\(([^)]*)\)/i', $code, $keys, PREG_SET_ORDER);

            foreach ($keys as $key) {
                foreach (explode(',', $key[1]) as $part) {
                    if (preg_match('/`(\w+)`(\s*\(\d+\))?/', $part, $m) === 1 && ($size[$m[1]] ?? 0) > 191 && empty($m[2])) {
                        $offences[] = basename($migration) . ": {$m[1]} ({$size[$m[1]]} characters) is in a key without a prefix";
                    }
                }
            }

            // The Blueprint branch: ->string('x', 300) and ->index(['x']).
            preg_match_all('/->\s*string\s*\(\s*[\'"](\w+)[\'"]\s*,\s*(\d+)\s*\)/', $code, $blueprint, PREG_SET_ORDER);
            foreach ($blueprint as $hit) {
                if ((int) $hit[2] > 191 && preg_match('/->\s*(index|unique|primary)\s*\(\s*(\[[^\]]*[\'"]' . preg_quote($hit[1], '/') . '[\'"][^\]]*\]|[\'"]' . preg_quote($hit[1], '/') . '[\'"])/', $code) === 1) {
                    $offences[] = basename($migration) . ": {$hit[1]} is in a normal index";
                }
            }
        }

        $this->assertSame([], $offences, implode("\n", $offences));
    }

    public function test_the_schema_helpers_that_throw_on_mariadb_101_are_only_called_in_the_sqlite_branch_of_two_files(): void
    {
        $callers = [];

        foreach ([...$this->phpFiles(), ...self::MIGRATIONS] as $file) {
            if (preg_match('/\bSchema\s*::\s*(hasTable|hasColumn|hasColumns|getColumnListing|getColumns)\s*\(/', $this->code($this->root() . '/' . $file)) === 1) {
                $callers[] = $file;
            }
        }

        $this->assertSame(self::MAY_USE_SCHEMA_HELPERS, $callers, 'every other file asks RecordSchema, which asks information_schema on MariaDB');

        foreach (self::MAY_USE_SCHEMA_HELPERS as $file) {
            $code = $this->code($this->root() . '/' . $file);

            $this->assertStringContainsString('getDriverName()', $code, "{$file}: a driver branch before the helper");
            $this->assertMatchesRegularExpression('/information_schema|\[\'mysql\', \'mariadb\'\]/', $code, "{$file}: a MariaDB branch that does not use the helper");
        }
    }

    public function test_the_scan_really_finds_each_forbidden_construct(): void
    {
        // The scan must be able to fail: every rule fires on a sample that uses the construct, and stays quiet on a comment that only names it.
        foreach ([
            '$table->json(\'x\');', '$table->jsonb(\'x\');', '$table->string(\'a\')->change();', '$table->string(\'a\')->virtualAs(\'1\');', '$table->string(\'a\')->default(DB::raw(\'(uuid())\'));',
        ] as $sample) {
            $this->assertTrue($this->firesOn(self::MIGRATION_RULES, $sample), "no migration rule fires on: {$sample}");
        }

        foreach ([
            'SELECT JSON_EXTRACT(a, \'$.b\') FROM t', '$q->whereJsonContains(\'a\', 1);', 'SELECT a->>\'$.b\' FROM t', 'SELECT * FROM t FOR UPDATE SKIP LOCKED',
            'SELECT ROW_NUMBER() OVER (PARTITION BY a ORDER BY b) FROM t', 'SHOW COLUMNS FROM t LIKE ?', 'WITH RECURSIVE r AS (SELECT 1) SELECT * FROM r', 'WITH x AS (SELECT 1) SELECT * FROM x',
        ] as $sample) {
            $this->assertTrue($this->firesOn(self::SQL_RULES, $sample), "no SQL rule fires on: {$sample}");
        }

        foreach ([
            '`a` BIGINT, FOREIGN KEY (`a`) REFERENCES `b` (`id`)', '$table->foreign(\'a\')->references(\'id\')->on(\'b\');', '$table->foreignId(\'a\')->constrained();',
            '`a` INT, CHECK (`a` > 0)', '`created_at` TIMESTAMP,', '`created_at` TIMESTAMP NOT NULL', '`created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP', ') ENGINE=MyISAM',
        ] as $sample) {
            $this->assertTrue($this->firesOn(self::DDL_RULES, $sample), "no DDL rule fires on: {$sample}");
        }

        foreach (['`created_at` TIMESTAMP NULL DEFAULT NULL,', ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'] as $fine) {
            $this->assertFalse($this->firesOn(self::DDL_RULES, $fine), "a DDL rule fires on what is fine: {$fine}");
        }

        $comment = "<?php\n// no json() column, no ->change(), no JSON_EXTRACT, no SKIP LOCKED, no FOREIGN KEY\n/* SHOW COLUMNS FROM t LIKE ? */\n\$a = 1;\n";
        $this->assertFalse($this->firesOn([...self::MIGRATION_RULES, ...self::SQL_RULES, ...self::DDL_RULES], $this->strip($comment)), 'a comment that only names a construct is not a use of it');
    }

    /** @param array<string, string> $rules */
    private function firesOn(array $rules, string $code): bool
    {
        foreach ($rules as $pattern) {
            if (preg_match($pattern, $code) === 1) {
                return true;
            }
        }

        return false;
    }
}
