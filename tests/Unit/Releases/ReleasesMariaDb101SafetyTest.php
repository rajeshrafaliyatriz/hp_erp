<?php

namespace Tests\Unit\Releases;

use App\Domain\Releases\ModuleCatalogue;
use App\Domain\Releases\ReleaseInput;
use App\Domain\Releases\ReleaseKinds;
use Tests\TestCase;

/**
 * RELEASES RUN AGAINST LIVE'S MARIADB 10.1.48.
 *
 * Same rules as tests/Unit/MasterSetup/MasterSetupMariaDb101SafetyTest.php, applied to the files of the Releases feature, plus the two hazards written in docs/agentic-crm/DB-RULES.md:
 *  - an indexed string is at most 191 characters, which under utf8mb4 is 764 bytes (10.1 stops a column at 767 bytes and a whole key at 3072), checked here from the real DDL of each new
 *    table, not guessed;
 *  - no TIMESTAMP column at all: the first `NOT NULL DEFAULT CURRENT_TIMESTAMP` one silently gets `ON UPDATE CURRENT_TIMESTAMP` on live, so every new table uses DATETIME.
 * Plus: no JSON column or function, no generated column, no expression default, no foreign key, no window function, no common table expression, no SKIP LOCKED, and no
 * Schema::hasTable() / hasColumn() outside a sqlite branch (they throw on the 10.1 connection). The scan reads code with the comments removed.
 *
 * And the one that belongs to this feature: LIVE IS NOT STRICT, so a text longer than its column is cut without a word. Every limit the writer enforces is read from the real DDL here and
 * compared with the column it protects, so a column cannot be narrowed (or a limit widened) without this test saying so.
 *
 * This is a static scan: it cannot prove the SQL runs on 10.1 (nothing on this PC runs 10.1). That proof is the exact statements rehearsed on a `zz_probe_` table on db3 before the real
 * change, by the lead, after the owner's go; until then it is not claimed.
 */
class ReleasesMariaDb101SafetyTest extends TestCase
{
    private const MIGRATION = 'database/migrations/2027_01_26_090000_create_release_tables.php';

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
        'REGEXP_REPLACE, REGEXP_SUBSTR or REGEXP_INSTR (10.0.5 and later, not on 10.1 with the same meaning)' => '/\bREGEXP_(REPLACE|SUBSTR|INSTR)\b/i',
        'GROUP_CONCAT with a DISTINCT ... ORDER BY' => '/GROUP_CONCAT\s*\(\s*DISTINCT[^)]*ORDER\s+BY/i',
    ];

    private const SCHEMA_HAS = '/(?<!\w)Schema\s*::\s*has(Table|Column|Columns)\s*\(/';

    /** @return list<string> */
    private function migrations(): array
    {
        return glob(base_path(self::MIGRATION)) ?: [];
    }

    /** @return list<string> every PHP file the Releases feature owns on the server side */
    private function phpFiles(): array
    {
        $files = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app/Domain/Releases'), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        foreach (['app/Http/Controllers/Platform/ReleaseController.php', 'app/Console/Commands/ReleasesImport.php', 'app/Domain/Audit/Catalogue/Releases.php'] as $path) {
            if (is_file(base_path($path))) {
                $files[] = base_path($path);
            }
        }

        return $files;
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

    /**
     * Every VARCHAR of every table of the raw DDL, by the table's real name.
     *
     * @return array<string, array<string, int>>
     */
    private function varchars(string $code): array
    {
        $names = ['RELEASES' => 'g2g_releases', 'ITEMS' => 'g2g_release_items', 'DOCS' => 'g2g_release_docs'];
        $out = [];

        preg_match_all('/CREATE\s+TABLE\s+([^(]*)\((.*?)\)\s*ENGINE/is', $code, $tables, PREG_SET_ORDER);

        foreach ($tables as $table) {
            foreach ($names as $constant => $name) {
                if (str_contains($table[1], 'self::' . $constant)) {
                    preg_match_all('/`(\w+)`\s+VARCHAR\s*\(\s*(\d+)\s*\)/i', $table[2], $cols, PREG_SET_ORDER);
                    foreach ($cols as $col) {
                        $out[$name][$col[1]] = (int) $col[2];
                    }
                }
            }
        }

        return $out;
    }

    public function test_the_scan_is_not_looking_at_nothing(): void
    {
        $this->assertCount(1, $this->migrations(), 'the migration of the three release tables is in scope');
        $this->assertGreaterThanOrEqual(17, count($this->phpFiles()), 'the domain (10 classes and 4 errors), the controller, the command and the audit catalogue are in scope');
    }

    public function test_the_migration_uses_nothing_mariadb_101_cannot_run(): void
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
        $seen = [];
        foreach ($this->migrations() as $path) {
            foreach ($this->keyWidths($this->code($path)) as $key) {
                $seen[] = $key['key'];
                $this->assertLessThanOrEqual(767, $key['widest'], basename($path) . ': key ' . $key['key'] . ' of ' . $key['table'] . ' has a column of ' . $key['widest'] . ' bytes');
                $this->assertLessThanOrEqual(3072, $key['total'], basename($path) . ': key ' . $key['key'] . ' of ' . $key['table'] . ' is ' . $key['total'] . ' bytes');
            }
        }

        sort($seen);
        $this->assertSame(['g2g_rel_status_ver_idx', 'g2g_rel_version_uq', 'g2g_reldoc_rel_idx', 'g2g_reldoc_slug_uq', 'g2g_relitem_rel_idx'], $seen, 'the five keys of the contract, all read');
    }

    public function test_the_ddl_is_the_contracts_engine_charset_and_collation_with_no_tenant_column_and_no_foreign_key(): void
    {
        $code = $this->code(base_path(self::MIGRATION));

        $this->assertSame(3, preg_match_all('/ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci/', $code), 'each of the three tables says its charset (dev\'s database default is latin1)');
        $this->assertSame(3, preg_match_all('/CREATE TABLE/', $code));
        $this->assertStringNotContainsString('sub_institute_id', $code, 'a release is the same for every organisation: the one recorded exception to DB-RULES rule 4');
        $this->assertStringContainsString('Schema::drop', $code, 'down() drops tables');
        $this->assertSame(0, preg_match('/->dropColumn|ALTER\s+TABLE/i', $code), 'nothing existing is altered: the migration only creates, and down() only removes what up() created');
    }

    public function test_every_length_the_writer_enforces_is_the_width_of_the_column_it_protects(): void
    {
        $columns = $this->varchars($this->code(base_path(self::MIGRATION)));

        $this->assertSame([
            'g2g_releases' => ['version' => 20, 'title' => ReleaseInput::MAX_TITLE, 'summary' => ReleaseInput::MAX_SUMMARY, 'status' => 12, 'withdraw_reason' => ReleaseInput::MAX_REASON, 'source' => 12],
            'g2g_release_items' => [
                'kind' => 12, 'module_link' => ReleaseInput::MAX_LINK, 'module_label' => ModuleCatalogue::LABEL_MAX, 'title' => ReleaseInput::MAX_LINE_TITLE, 'detail' => ReleaseInput::MAX_DETAIL,
                'admin_action' => ReleaseInput::MAX_ACTION, 'refs' => ReleaseInput::MAX_REFS,
            ],
            'g2g_release_docs' => ['slug' => ReleaseInput::MAX_SLUG, 'title' => ReleaseInput::MAX_DOC_TITLE, 'module_link' => ReleaseInput::MAX_LINK, 'module_label' => ModuleCatalogue::LABEL_MAX],
        ], $columns, 'every VARCHAR of the three tables, and the limit that protects it');

        $this->assertSame(20, strlen('999999.999999.999999'), 'the widest version a person may write fits `version` exactly');
        $this->assertLessThanOrEqual(12, max(array_map('strlen', ReleaseKinds::ALL)), 'every kind fits `kind`');
        $this->assertLessThanOrEqual(12, max(array_map('strlen', ['draft', 'upcoming', 'published', 'withdrawn'])), 'every status fits `status`');
        $this->assertLessThanOrEqual(12, max(array_map('strlen', ['manual', 'github'])), 'every source fits `source`');
    }

    public function test_no_application_code_of_releases_writes_sql_that_mariadb_101_cannot_run(): void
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
        foreach (array_merge($this->migrations(), $this->phpFiles()) as $path) {
            $code = $this->code($path);

            if (preg_match(self::SCHEMA_HAS, $code) === 1) {
                $this->assertStringContainsString("getDriverName() === 'sqlite'", $code, $this->relative($path) . ' calls Schema::hasTable / hasColumn outside a sqlite branch');
                $this->assertStringContainsString('information_schema', $code, $this->relative($path) . ' has a sqlite branch but no information_schema query for the real database');
            }
        }
    }

    public function test_the_domain_never_reads_a_request_and_the_writer_checks_every_text_it_stores_through_the_input_rules(): void
    {
        foreach ($this->phpFiles() as $path) {
            if (str_contains($this->relative($path), 'app/Domain/Releases/')) {
                $this->assertSame(0, preg_match('/\$request\b|\brequest\s*\(/', $this->code($path)), $this->relative($path) . ' reads a request: identity and values come in as arguments');
            }
        }

        // live is not strict: nothing a person typed reaches an insert or an update except after ReleaseInput has judged it
        $writer = $this->code(base_path('app/Domain/Releases/ReleaseWriter.php'));
        $this->assertStringContainsString('ReleaseInput::text(', $writer);
        $this->assertStringContainsString('ReleaseInput::version(', $writer);
        $this->assertStringContainsString('ReleaseInput::line(', $writer);
        $this->assertStringContainsString('ReleaseInput::doc(', $writer);
        $this->assertStringContainsString('ReleaseInput::date(', $writer);
    }

    public function test_the_scan_really_finds_each_forbidden_construct(): void
    {
        $this->assertTrue($this->firesOn(self::MIGRATION_RULES, '$t->json("payload");'));
        $this->assertTrue($this->firesOn(self::MIGRATION_RULES, '`created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP'));
        $this->assertTrue($this->firesOn(self::MIGRATION_RULES, '$t->timestamps();'));
        $this->assertTrue($this->firesOn(self::MIGRATION_RULES, 'CREATE TABLE x (a INT, FOREIGN KEY (a) REFERENCES y (id))'));
        $this->assertTrue($this->firesOn(self::SQL_RULES, 'SELECT JSON_EXTRACT(a, "$.b") FROM t'));
        $this->assertTrue($this->firesOn(self::SQL_RULES, 'WITH x AS (SELECT 1) SELECT * FROM x'));
        $this->assertTrue($this->firesOn(self::SQL_RULES, 'SELECT REGEXP_REPLACE(a, "x", "y") FROM t'));
        $this->assertFalse($this->firesOn(self::MIGRATION_RULES + self::SQL_RULES, '`created_at` DATETIME NULL'));
        $this->assertSame(1, preg_match(self::SCHEMA_HAS, 'if (Schema::hasColumn("t", "c")) {}'));

        // the width calculator: a 255-character indexed column is refused, a 64-character one is not
        $wide = $this->keyWidths("DB::statement('CREATE TABLE `t` (`a` VARCHAR(255) NOT NULL, `b` BIGINT UNSIGNED NOT NULL, UNIQUE KEY `uq` (`b`, `a`)) ENGINE=InnoDB')");
        $this->assertSame([['table' => 't', 'key' => 'uq', 'widest' => 1020, 'total' => 1028]], $wide);
        $narrow = $this->keyWidths("DB::statement('CREATE TABLE `t` (`a` VARCHAR(64) NOT NULL, KEY `k` (`a`)) ENGINE=InnoDB')");
        $this->assertSame(256, $narrow[0]['widest']);

        // the column reader names a table by the constant its DDL is built from
        $read = $this->varchars("DB::statement('CREATE TABLE `' . self::ITEMS . '` (`kind` VARCHAR(12) NOT NULL, `title` VARCHAR(200) NOT NULL) ENGINE=InnoDB')");
        $this->assertSame(['g2g_release_items' => ['kind' => 12, 'title' => 200]], $read);
    }
}
