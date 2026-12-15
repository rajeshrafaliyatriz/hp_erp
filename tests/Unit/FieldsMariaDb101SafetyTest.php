<?php

namespace Tests\Unit;

use Tests\TestCase;

/**
 * FIELD SETTINGS RUNS AGAINST LIVE'S MARIADB 10.1.48.
 *
 * Same rules as tests/Unit/MariaDb101SafetyTest.php and tests/Unit/Audit/AuditMariaDb101SafetyTest.php (which name their own sessions' files), applied to the files of Field Settings: no JSON
 * column or function, no generated column, no expression default, no window function, no common table expression, no SKIP LOCKED, no indexed string longer than 191 characters, and no
 * Schema::hasTable() / hasColumn() outside a sqlite branch (they throw on the 10.1 connection: information_schema is the way). The scan reads the code with the comments removed, so documentation
 * that NAMES a forbidden construct is not a use of it.
 *
 * This is a static scan: it cannot prove the SQL runs on 10.1 (nothing on this PC runs 10.1). The proof is the exact statements rehearsed on a `zz_probe_` copy on db3 before each real change.
 */
class FieldsMariaDb101SafetyTest extends TestCase
{
    private const MIGRATION_RULES = [
        'a JSON column' => '/->\s*jsonb?\s*\(/',
        '->change()' => '/->\s*change\s*\(\s*\)/',
        'a generated column' => '/->\s*(virtualAs|storedAs)\s*\(/',
        'a DEFAULT that is an expression' => '/->\s*default\s*\(\s*(DB\s*::\s*raw|new\s+Expression)\s*\(/',
        'a foreign key on a new table' => '/->\s*foreign\s*\(|\bFOREIGN\s+KEY\b/i',
    ];

    private const SQL_RULES = [
        'a JSON function' => '/\bJSON_(EXTRACT|UNQUOTE|CONTAINS|SEARCH|OBJECT|ARRAY|SET|VALUE|LENGTH|TYPE|VALID|KEYS|MERGE)\b/i',
        'a JSON query helper' => '/->\s*(whereJsonContains|whereJsonLength|whereJsonDoesntContain|orWhereJsonContains)\s*\(/',
        'a JSON path arrow in SQL (->>)' => '/[`\w\)]\s*->>\s*[\'"`]/',
        'SKIP LOCKED / NOWAIT' => '/\b(SKIP\s+LOCKED|NOWAIT)\b|->\s*skipLocked\s*\(/i',
        'a window function' => '/\bOVER\s*\(\s*(PARTITION|ORDER)\b/i',
        'a common table expression' => '/\bWITH\s+(RECURSIVE\s+)?[a-z_][a-z0-9_]*\s+AS\s*\(/i',
    ];

    /**
     * Laravel's `Schema::hasTable()` / `hasColumn()`, which throw on live's 10.1. `(?<!\w)` keeps `FieldSchema::hasColumn()` (this feature's own information_schema helper, whose name ends in
     * "Schema") from being mistaken for it; a namespace-qualified `\Illuminate\...\Schema::hasTable()` is still caught, since a backslash is not a word character.
     */
    private const SCHEMA_HAS = '/(?<!\w)Schema\s*::\s*has(Table|Column|Columns)\s*\(/';

    /** @return list<string> */
    private function migrations(): array
    {
        return glob(base_path('database/migrations/2027_01_16_09*.php')) ?: [];
    }

    /** Every PHP file Field Settings owns on the server side; a path that does not exist (yet) is simply not there. @return list<string> */
    private function phpFiles(): array
    {
        $files = [];

        foreach (['routes/fields.php', 'config/fields.php', 'app/Providers/FieldsServiceProvider.php', 'app/Http/Middleware/CustomFieldsGuard.php'] as $path) {
            if (is_file(base_path($path))) {
                $files[] = base_path($path);
            }
        }

        foreach (['app/Domain/Fields', 'app/Http/Controllers/Api/Fields', 'app/Services/Fields'] as $dir) {
            if (! is_dir(base_path($dir))) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($dir), \FilesystemIterator::SKIP_DOTS));

            foreach ($iterator as $file) {
                if ($file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }

        return array_merge($files, glob(base_path('app/Console/Commands/Fields*.php')) ?: []);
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

    public function test_the_scan_is_not_looking_at_nothing(): void
    {
        $this->assertCount(6, $this->migrations(), 'all six Field Settings migrations (definition columns, meta, org state, choice flag, menu row, preset) are in scope');
    }

    /** A scan over zero files would pass for the wrong reason, so the PHP checks say "skipped" until there is something to scan. */
    private function requirePhpFiles(): void
    {
        if ($this->phpFiles() === []) {
            $this->markTestSkipped('no Field Settings PHP file exists yet (app/Domain/Fields, routes/fields.php, ...)');
        }
    }

    public function test_no_field_settings_migration_uses_what_mariadb_101_cannot_run(): void
    {
        foreach ($this->migrations() as $path) {
            $code = $this->code($path);

            foreach (self::MIGRATION_RULES + self::SQL_RULES as $label => $pattern) {
                $this->assertSame(0, preg_match($pattern, $code), basename($path) . ' uses ' . $label);
            }
        }
    }

    public function test_no_field_settings_migration_indexes_a_long_string_column(): void
    {
        foreach ($this->migrations() as $path) {
            $code = $this->code($path);

            // Blueprint: ->string('x', 255)->unique() or ->index(['x'])
            preg_match_all('/->\s*string\s*\(\s*[\'"](\w+)[\'"]\s*,\s*(\d+)\s*\)/', $code, $m, PREG_SET_ORDER);
            foreach ($m as $hit) {
                if ((int) $hit[2] > 191) {
                    $column = preg_quote($hit[1], '/');
                    $this->assertSame(0, preg_match('/->\s*(index|unique|primary)\s*\(\s*(\[[^\]]*[\'"]' . $column . '[\'"][^\]]*\]|[\'"]' . $column . '[\'"])/', $code), basename($path) . ': ' . $hit[1] . ' is indexed and longer than 191');
                }
            }

            // Raw DDL: `x` VARCHAR(255) ... and then the column named in a KEY / UNIQUE INDEX list
            preg_match_all('/`(\w+)`\s+VARCHAR\s*\(\s*(\d+)\s*\)/i', $code, $raw, PREG_SET_ORDER);
            foreach ($raw as $hit) {
                if ((int) $hit[2] > 191) {
                    $column = preg_quote($hit[1], '/');
                    $this->assertSame(0, preg_match('/\b(UNIQUE\s+)?(KEY|INDEX)\b[^()]*\([^)]*`' . $column . '`/i', $code), basename($path) . ': ' . $hit[1] . ' is indexed and longer than 191');
                }
            }
        }
    }

    public function test_the_php_of_field_settings_writes_no_sql_that_mariadb_101_cannot_run(): void
    {
        $this->requirePhpFiles();

        foreach ($this->phpFiles() as $path) {
            $code = $this->code($path);

            foreach (self::SQL_RULES as $label => $pattern) {
                $this->assertSame(0, preg_match($pattern, $code), $this->relative($path) . ' uses ' . $label);
            }
        }
    }

    public function test_schema_has_table_and_has_column_are_only_used_inside_a_sqlite_branch(): void
    {
        foreach (array_merge($this->migrations(), $this->phpFiles()) as $path) {
            $code = $this->code($path);

            if (preg_match(self::SCHEMA_HAS, $code) === 1) {
                $this->assertStringContainsString("getDriverName() === 'sqlite'", $code, $this->relative($path) . ' calls Schema::hasTable / hasColumn, which throws on live (10.1), outside a sqlite branch');
            }
        }

        // Application code (not migrations) has no excuse: there is no sqlite branch to hide behind.
        foreach ($this->phpFiles() as $path) {
            $this->assertSame(0, preg_match(self::SCHEMA_HAS, $this->code($path)), $this->relative($path) . ' must ask information_schema instead');
        }

        $this->assertNotEmpty($this->migrations());
    }

    public function test_the_scan_really_finds_each_forbidden_construct(): void
    {
        $this->assertTrue($this->firesOn(self::MIGRATION_RULES, '$t->json("payload");'));
        $this->assertTrue($this->firesOn(self::MIGRATION_RULES, '$t->string("a")->storedAs("x");'));
        $this->assertTrue($this->firesOn(self::MIGRATION_RULES, '$t->foreign("field_id")->references("id")->on("tblcustom_fields");'));
        $this->assertTrue($this->firesOn(self::MIGRATION_RULES, 'CREATE TABLE x (a INT, FOREIGN KEY (a) REFERENCES y (id))'));
        $this->assertTrue($this->firesOn(self::SQL_RULES, 'SELECT JSON_EXTRACT(a, "$.b") FROM t'));
        $this->assertTrue($this->firesOn(self::SQL_RULES, 'SELECT ROW_NUMBER() OVER (PARTITION BY a) FROM t'));
        $this->assertTrue($this->firesOn(self::SQL_RULES, 'WITH x AS (SELECT 1) SELECT * FROM x'));
        $this->assertFalse($this->firesOn(self::SQL_RULES, 'SELECT id FROM tblcustom_fields WHERE sub_institute_id = 1 ORDER BY sort_order'));
        $this->assertSame(1, preg_match(self::SCHEMA_HAS, 'if (Schema::hasColumn("t", "c")) {}'), 'a plain Schema call is caught');
        $this->assertSame(1, preg_match(self::SCHEMA_HAS, 'if (\Illuminate\Support\Facades\Schema::hasTable("t")) {}'), 'a fully qualified Schema call is caught');
        $this->assertSame(0, preg_match(self::SCHEMA_HAS, 'if (FieldSchema::hasColumn("t", "c")) {}'), 'the safe helper called FieldSchema is not mistaken for it');
        $this->assertFalse($this->firesOn(self::MIGRATION_RULES, 'ALTER TABLE `tblcustom_fields` ADD COLUMN `scope` VARCHAR(12) NOT NULL DEFAULT \'org\''));
    }
}
