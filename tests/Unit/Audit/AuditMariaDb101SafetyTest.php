<?php

namespace Tests\Unit\Audit;

use Tests\TestCase;

/**
 * THE AUDIT LOG RUNS AGAINST LIVE'S MARIADB 10.1.48.
 *
 * Same rules as tests/Unit/MariaDb101SafetyTest.php (which belongs to another session and names its own files), applied to the files of the Audit Log: no JSON column or function,
 * no generated column, no expression default, no window function, no common table expression, no SKIP LOCKED, no indexed string longer than 191 characters.
 * The scan reads the code with the comments removed, so documentation that NAMES a forbidden construct is not a use of it.
 *
 * This is a static scan: it cannot prove the SQL runs on 10.1 (nothing on this PC runs 10.1; the closest engine tried is 10.4). It stops the known 10.1 breakers from creeping in.
 */
class AuditMariaDb101SafetyTest extends TestCase
{
    private const MIGRATION_RULES = [
        'a JSON column' => '/->\s*jsonb?\s*\(/',
        '->change()' => '/->\s*change\s*\(\s*\)/',
        'a generated column' => '/->\s*(virtualAs|storedAs)\s*\(/',
        'a DEFAULT that is an expression' => '/->\s*default\s*\(\s*(DB\s*::\s*raw|new\s+Expression)\s*\(/',
    ];

    private const SQL_RULES = [
        'a JSON function' => '/\bJSON_(EXTRACT|UNQUOTE|CONTAINS|SEARCH|OBJECT|ARRAY|SET|VALUE|LENGTH|TYPE|VALID|KEYS|MERGE)\b/i',
        'a JSON query helper' => '/->\s*(whereJsonContains|whereJsonLength|whereJsonDoesntContain|orWhereJsonContains)\s*\(/',
        'a JSON path arrow in SQL (->>)' => '/[`\w\)]\s*->>\s*[\'"`]/',
        'SKIP LOCKED / NOWAIT' => '/\b(SKIP\s+LOCKED|NOWAIT)\b|->\s*skipLocked\s*\(/i',
        'a window function' => '/\bOVER\s*\(\s*(PARTITION|ORDER)\b/i',
        'a common table expression' => '/\bWITH\s+(RECURSIVE\s+)?[a-z_][a-z0-9_]*\s+AS\s*\(/i',
    ];

    /** @return list<string> */
    private function migrations(): array
    {
        return glob(base_path('database/migrations/2027_01_15_09*.php')) ?: [];
    }

    /** @return list<string> */
    private function phpFiles(): array
    {
        $files = [base_path('routes/audit.php'), base_path('config/audit.php')];

        foreach (['app/Domain/Audit', 'app/Http/Controllers/Api/Audit'] as $dir) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($dir), \FilesystemIterator::SKIP_DOTS));

            foreach ($iterator as $file) {
                if ($file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }

        return array_merge($files, glob(base_path('app/Console/Commands/Audit*.php')) ?: []);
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

    public function test_the_scan_is_not_looking_at_nothing(): void
    {
        $this->assertCount(3, $this->migrations(), 'all three audit migrations (event facts, seal, old-trail copy) are in scope');
        $this->assertGreaterThan(25, count($this->phpFiles()), 'the audit domain, controller, commands, routes and config are in scope');
    }

    public function test_no_audit_migration_uses_what_mariadb_101_cannot_run(): void
    {
        foreach ($this->migrations() as $path) {
            $code = $this->code($path);

            foreach (self::MIGRATION_RULES as $label => $pattern) {
                $this->assertSame(0, preg_match($pattern, $code), basename($path) . ' uses ' . $label);
            }
            foreach (self::SQL_RULES as $label => $pattern) {
                $this->assertSame(0, preg_match($pattern, $code), basename($path) . ' uses ' . $label);
            }
        }
    }

    public function test_no_audit_migration_indexes_a_long_string_column(): void
    {
        foreach ($this->migrations() as $path) {
            $code = $this->code($path);
            preg_match_all('/->\s*string\s*\(\s*[\'"](\w+)[\'"]\s*,\s*(\d+)\s*\)/', $code, $m, PREG_SET_ORDER);

            foreach ($m as $hit) {
                if ((int) $hit[2] > 191) {
                    $column = preg_quote($hit[1], '/');
                    $this->assertSame(0, preg_match('/->\s*(index|unique|primary)\s*\(\s*(\[[^\]]*[\'"]' . $column . '[\'"][^\]]*\]|[\'"]' . $column . '[\'"])/', $code), basename($path) . ': ' . $hit[1] . ' is indexed and longer than 191');
                }
            }
        }
    }

    public function test_the_audit_php_writes_no_sql_that_mariadb_101_cannot_run(): void
    {
        foreach ($this->phpFiles() as $path) {
            $code = $this->code($path);

            foreach (self::SQL_RULES as $label => $pattern) {
                $this->assertSame(0, preg_match($pattern, $code), str_replace(base_path() . DIRECTORY_SEPARATOR, '', $path) . ' uses ' . $label);
            }
        }
    }

    public function test_the_scan_really_finds_each_forbidden_construct(): void
    {
        $this->assertTrue($this->firesOn(self::MIGRATION_RULES, '$t->json("payload");'));
        $this->assertTrue($this->firesOn(self::MIGRATION_RULES, '$t->string("a")->storedAs("x");'));
        $this->assertTrue($this->firesOn(self::SQL_RULES, 'SELECT JSON_EXTRACT(a, "$.b") FROM t'));
        $this->assertTrue($this->firesOn(self::SQL_RULES, 'SELECT ROW_NUMBER() OVER (PARTITION BY a) FROM t'));
        $this->assertTrue($this->firesOn(self::SQL_RULES, 'WITH x AS (SELECT 1) SELECT * FROM x'));
        $this->assertFalse($this->firesOn(self::SQL_RULES, 'SELECT id FROM g2g_event WHERE sub_institute_id = 1 ORDER BY id'));
    }
}
