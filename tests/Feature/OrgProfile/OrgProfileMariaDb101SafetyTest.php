<?php

namespace Tests\Feature\OrgProfile;

use PHPUnit\Framework\TestCase;

/**
 * Live is MariaDB 10.1.48. What this track adds must run there: the same constructs `Tests\Unit\MariaDb101SafetyTest` looks for, applied to THIS track's files (that test names the
 * files of the earlier efforts and does not look at these). Comments are stripped before scanning, so a comment that names a forbidden construct is not a use of it.
 */
class OrgProfileMariaDb101SafetyTest extends TestCase
{
    /** The migrations of this track. */
    private const MIGRATIONS = [
        'database/migrations/2027_01_27_100300_add_structured_registered_address_to_org_details.php',
        'database/migrations/2027_01_27_110000_reorder_organisation_sidebar_rows.php',
    ];

    /** The PHP of this track (a directory is scanned whole). */
    private const CODE = [
        'app/Domain/OrgProfile',
        'app/Http/Controllers/Api/Organization/SisterCompanyController.php',
        'app/Providers/OrgProfileServiceProvider.php',
        'routes/org_profile.php',
    ];

    /** @var array<string, string> constructs a migration must not use (10.1 cannot run them) */
    private const MIGRATION_RULES = [
        'a JSON column' => '/->\s*jsonb?\s*\(/',
        '->change() (needs doctrine/dbal)' => '/->\s*change\s*\(\s*\)/',
        'a generated column' => '/->\s*(virtualAs|storedAs)\s*\(/',
        'a DEFAULT that is an expression' => '/->\s*default\s*\(\s*(DB\s*::\s*raw|new\s+Expression)\s*\(/',
    ];

    /** @var array<string, string> constructs no SQL of this track may use */
    private const SQL_RULES = [
        'a JSON function' => '/\bJSON_(EXTRACT|UNQUOTE|CONTAINS|SEARCH|OBJECT|ARRAY|SET|VALUE|LENGTH|TYPE|VALID|KEYS|MERGE)\b/i',
        'a JSON query helper' => '/->\s*(whereJsonContains|whereJsonLength|whereJsonDoesntContain|orWhereJsonContains)\s*\(/',
        'a JSON path arrow in SQL (->>)' => '/[`\w\)]\s*->>\s*[\'"`]/',
        'a bound parameter in SHOW ... LIKE ?' => '/\bSHOW\s+(FULL\s+)?(COLUMNS|INDEX|INDEXES|KEYS|TABLES)\b[^;"\']*\bLIKE\s*\?/i',
        'SKIP LOCKED / NOWAIT' => '/\b(SKIP\s+LOCKED|NOWAIT)\b|->\s*skipLocked\s*\(/i',
        'a window function' => '/\bOVER\s*\(\s*(PARTITION|ORDER)\b/i',
        'a common table expression' => '/\bWITH\s+(RECURSIVE\s+)?[a-z_][a-z0-9_]*\s+AS\s*\(/i',
    ];

    private function root(): string
    {
        return dirname(__DIR__, 3);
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

    /** @return list<string> */
    private function files(array $paths): array
    {
        $files = [];
        foreach ($paths as $rel) {
            $path = $this->root().'/'.$rel;
            if (is_dir($path)) {
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)) as $file) {
                    if ($file->isFile() && $file->getExtension() === 'php') {
                        $files[] = $file->getPathname();
                    }
                }
            } elseif (is_file($path)) {
                $files[] = $path;
            }
        }

        return $files;
    }

    public function test_the_scan_has_something_to_look_at(): void
    {
        $this->assertGreaterThanOrEqual(1, count($this->files(self::MIGRATIONS)));
        $this->assertGreaterThanOrEqual(8, count($this->files(self::CODE)));
    }

    public function test_the_migrations_use_nothing_mariadb_101_cannot_run(): void
    {
        $offences = [];
        foreach ($this->files(self::MIGRATIONS) as $file) {
            $code = $this->code($file);
            foreach ([...self::MIGRATION_RULES, ...self::SQL_RULES] as $label => $pattern) {
                if (preg_match($pattern, $code) === 1) {
                    $offences[] = basename($file).': '.$label;
                }
            }
        }

        $this->assertSame([], $offences, implode("\n", $offences));
    }

    public function test_the_code_writes_no_sql_mariadb_101_cannot_run(): void
    {
        $offences = [];
        foreach ($this->files(self::CODE) as $file) {
            $code = $this->code($file);
            foreach (self::SQL_RULES as $label => $pattern) {
                if (preg_match($pattern, $code) === 1) {
                    $offences[] = basename($file).': '.$label;
                }
            }
        }

        $this->assertSame([], $offences, implode("\n", $offences));
    }

    public function test_the_scan_can_fail(): void
    {
        $this->assertSame(1, preg_match(self::MIGRATION_RULES['a JSON column'], '$table->json(\'x\');'));
        $this->assertSame(1, preg_match(self::MIGRATION_RULES['a generated column'], '$table->string(\'a\')->virtualAs(\'1\');'));
        $this->assertSame(1, preg_match(self::SQL_RULES['SKIP LOCKED / NOWAIT'], 'SELECT 1 FOR UPDATE SKIP LOCKED'));
        $this->assertSame(0, preg_match(self::SQL_RULES['a JSON function'], 'a comment that says JSON is not used'));
    }
}
