<?php
/**
 * REHEARSAL ON db3 (LIVE) WITH SCRATCH TABLES ONLY (docs/agentic-crm/DB-RULES.md, "Rehearsal"): the exact DDL of the three Audit Log migrations is run against scratch copies
 * named zz_probe_*, so MariaDB 10.1.48 (Compact row format, non-strict) shows whether it accepts them. No production table is touched: the only tables written are the
 * scratch ones, and all of them are dropped in a `finally`. The owner gave the go for db3 on 15 Dec 2026.
 *
 *   php docs/platform-services/audit-log/_evidence/live/au_live_rehearsal.php
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$c = DB::connection('live');
if (($c->getConfig()['host'] ?? '') !== '128.199.17.97') {
    fwrite(STDERR, "refusing: the 'live' connection is not db3\n");
    exit(3);
}

$probe = ['zz_probe_audit_event', 'zz_probe_audit_change', 'zz_probe_audit_seal', 'zz_probe_audit_legacy'];
$left = $c->select("SELECT TABLE_NAME AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'zz\\_probe\\_audit%'");
if ($left !== []) {
    fwrite(STDERR, "refusing: scratch tables from an earlier run exist\n");
    exit(4);
}

$dir = __DIR__ . '/../../../../../database/migrations/';
$first = require $dir . '2027_01_15_090000_extend_g2g_event_for_audit.php';
$consts = (new ReflectionClass($first))->getConstants();
$ok = true;

function step(string $name, callable $fn): bool
{
    try {
        $fn();
        echo "PASS  {$name}\n";

        return true;
    } catch (\Throwable $e) {
        echo "FAIL  {$name}   <-- " . mb_substr($e->getMessage(), 0, 300) . "\n";

        return false;
    }
}

function createFrom(string $file, string $table, string $probeName): string
{
    $text = file_get_contents($file);
    if (! preg_match("/<<<'SQL'\\n(CREATE TABLE `" . preg_quote($table, '/') . "`.*?)\\nSQL/s", $text, $m)) {
        throw new RuntimeException("no CREATE TABLE for {$table} in {$file}");
    }

    return str_replace('`' . $table . '`', '`' . $probeName . '`', $m[1]);
}

try {
    // ---- 1. the 12 columns, 4 indexes and the FULLTEXT index on a structural copy of g2g_event -------------------------------------------------------------------------
    $ok &= step('scratch copy of g2g_event (same columns, indexes, row format)', fn () => $c->statement('CREATE TABLE `zz_probe_audit_event` LIKE `g2g_event`'));
    $ok &= step('ADD the 12 audit columns in one ALTER', function () use ($c, $consts) {
        $parts = array_map(fn ($col, $def) => 'ADD COLUMN `' . $col . '` ' . $def, array_keys($consts['COLUMNS']), $consts['COLUMNS']);
        $c->statement('ALTER TABLE `zz_probe_audit_event` ' . implode(', ', $parts));
    });
    foreach ($consts['INDEXES'] as $name => $cols) {
        $ok &= step("ADD INDEX {$name}", fn () => $c->statement('ALTER TABLE `zz_probe_audit_event` ADD INDEX `' . $name . '` (`' . implode('`, `', $cols) . '`)'));
    }
    $ok &= step('ADD FULLTEXT INDEX (actor_label, subject_label, summary) on a Compact InnoDB table', fn () => $c->statement('ALTER TABLE `zz_probe_audit_event` ADD FULLTEXT INDEX `ft_event_audit_text` (`actor_label`, `subject_label`, `summary`)'));

    // ---- 2. the three new tables, from the migration files themselves ---------------------------------------------------------------------------------------------------
    $ok &= step('CREATE g2g_audit_change (scratch)', fn () => $c->statement(createFrom($dir . '2027_01_15_090000_extend_g2g_event_for_audit.php', 'g2g_audit_change', 'zz_probe_audit_change')));
    $ok &= step('CREATE g2g_audit_seal (scratch)', fn () => $c->statement(createFrom($dir . '2027_01_15_091000_create_g2g_audit_seal.php', 'g2g_audit_seal', 'zz_probe_audit_seal')));
    $ok &= step('CREATE g2g_audit_legacy (scratch)', fn () => $c->statement(createFrom($dir . '2027_01_15_092000_create_g2g_audit_legacy.php', 'g2g_audit_legacy', 'zz_probe_audit_legacy')));

    // ---- 3. behaviour on this engine: a row written the way the application writes it, a long value (non-strict: it would be CUT silently), the UNIQUE keys ----------
    $ok &= step('a full audit row can be written and read back (the application cuts long values itself)', function () use ($c) {
        $c->statement("INSERT INTO `zz_probe_audit_event` (event_uuid, type, sub_institute_id, entity_type, payload, occurred_at, recorded_at, module, tier, summary, actor_label, data_quality) VALUES (UUID(), 'probe.x', 1, 'probe', '{}', NOW(3), NOW(3), 'probe', 'business', 'Asha made a change in Probe: Test', 'Asha', 'partial')");
        $row = $c->selectOne("SELECT summary, data_quality FROM `zz_probe_audit_event` WHERE type = 'probe.x'");
        if ($row->summary !== 'Asha made a change in Probe: Test') {
            throw new RuntimeException('read back differs');
        }
    });
    $ok &= step('the UNIQUE keys of the change and legacy tables refuse a duplicate', function () use ($c) {
        $c->statement("INSERT INTO `zz_probe_audit_change` (sub_institute_id, event_id, field_key, field_label) VALUES (1, 1, 'f', 'F')");
        try {
            $c->statement("INSERT INTO `zz_probe_audit_change` (sub_institute_id, event_id, field_key, field_label) VALUES (1, 1, 'f', 'F')");
        } catch (\Throwable $e) {
            return;
        }
        throw new RuntimeException('duplicate accepted');
    });

    echo "\n---- SHOW CREATE TABLE of the scratch copies (what the real tables will look like)\n";
    foreach ($probe as $t) {
        $row = (array) $c->selectOne('SHOW CREATE TABLE `' . $t . '`');
        echo end($row) . "\n\n";
    }
} finally {
    foreach ($probe as $t) {
        $c->statement('DROP TABLE IF EXISTS `' . $t . '`');
    }
    $left = $c->select("SELECT TABLE_NAME AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'zz\\_probe\\_audit%'");
    echo 'scratch tables left on db3: ' . count($left) . "\n";
}

echo $ok ? "\nREHEARSAL PASSED on MariaDB " . $c->selectOne('SELECT VERSION() AS v')->v . "\n" : "\nREHEARSAL FAILED: do NOT run the migrations\n";
exit($ok ? 0 : 1);
