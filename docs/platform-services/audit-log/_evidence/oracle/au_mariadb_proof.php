<?php
/**
 * PROOF ON A REAL MARIADB (15 Dec 2026): what sqlite cannot show. A PRIVATE MariaDB 10.4.32 (XAMPP's, its own data folder, localhost:3399, strict mode), NEVER the shared dev database.
 * Nothing on this PC runs 10.1.48 (live), so this is the closest engine available: it proves the DDL, strict-mode behaviour, FULLTEXT, the append-only triggers and the seals on a
 * real InnoDB, and says plainly what it cannot prove (10.1 itself).
 *
 *   mysqld --no-defaults --datadir=<private folder> --port=3399 --bind-address=127.0.0.1 --skip-grant-tables ...
 *   php docs/platform-services/audit-log/_evidence/oracle/au_mariadb_proof.php
 *
 * It creates the database `au_proof` on that private server, runs the base event-store migration and the two audit migrations, and exercises the real classes.
 */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Audit\Audit;
use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditIntegrity;
use App\Domain\Audit\AuditQuery;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\AuditViewer;
use App\Services\Events\EventRecorder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const HOST = '127.0.0.1';
const PORT = 3399;
$fails = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $fails;
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $name . ($ok ? '' : '   <-- ' . $detail) . "\n";
    $fails += $ok ? 0 : 1;
}

function refuses(callable $fn, string $needle): bool
{
    try {
        $fn();
    } catch (\Throwable $e) {
        return str_contains($e->getMessage(), $needle);
    }

    return false;
}

// ---- the private server, and a guard that this script can never touch anything else -------------------------------------------------------------------------------------
$pdo = new PDO('mysql:host=' . HOST . ';port=' . PORT, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('DROP DATABASE IF EXISTS au_proof');
$pdo->exec('CREATE DATABASE au_proof CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
config(['database.connections.au_private' => ['driver' => 'mysql', 'host' => HOST, 'port' => PORT, 'database' => 'au_proof', 'username' => 'root', 'password' => '',
    'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true, 'engine' => null]]);
config(['database.default' => 'au_private']);
DB::purge();
DB::setDefaultConnection('au_private');
$conn = DB::connection();
if ($conn->getDatabaseName() !== 'au_proof' || $conn->getConfig('port') != PORT || $conn->getConfig('host') !== HOST) {
    fwrite(STDERR, "refusing to run: the default connection is not the private proof server\n");
    exit(3);
}
$version = $conn->selectOne('SELECT VERSION() AS v, @@sql_mode AS m');
echo 'Engine: ' . $version->v . '  sql_mode: ' . $version->m . "\n\n";
check('the server is MariaDB in strict mode (the closest available to live; live itself is 10.1.48 non-strict)', str_contains($version->v, 'MariaDB') && str_contains($version->m, 'STRICT_TRANS_TABLES'));

// ---- the base tables, then the two audit migrations (twice: they must be safe to repeat) ---------------------------------------------------------------------------------
(require base_path('database/migrations/2026_08_10_140000_create_g2g_event_store.php'))->up();
Schema::create('tbluser', function ($t) {
    $t->bigIncrements('id');
    $t->string('first_name')->nullable();
    $t->string('last_name')->nullable();
    $t->string('user_name')->nullable();
    $t->unsignedBigInteger('sub_institute_id')->nullable();
    $t->unsignedBigInteger('group_home_user_id')->nullable();
});
Schema::create('tbluserprofilemaster', function ($t) {
    $t->bigIncrements('id');
    $t->string('name');
    $t->string('data_scope')->nullable();
    $t->unsignedBigInteger('sub_institute_id')->nullable();
});
DB::table('tbluser')->insert([
    ['id' => 145, 'first_name' => 'Milan', 'last_name' => 'Baldaniya', 'user_name' => 'milan', 'sub_institute_id' => 1],
    ['id' => 77, 'first_name' => 'Asha', 'last_name' => 'Patel', 'user_name' => 'asha', 'sub_institute_id' => 1],
]);
DB::table('tbluserprofilemaster')->insert([['id' => 4, 'name' => 'HR Manager', 'data_scope' => 'self', 'sub_institute_id' => 1]]);

$migrations = ['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal'];
foreach ($migrations as $file) {
    (require base_path("database/migrations/{$file}.php"))->up();
}
$again = true;
try {
    foreach ($migrations as $file) {
        (require base_path("database/migrations/{$file}.php"))->up();
    }
} catch (\Throwable $e) {
    $again = false;
}
check('both audit migrations run on a real MariaDB, and run a second time without error', $again);

AuditSchema::flush();
$idx = array_column(DB::select("SELECT DISTINCT INDEX_NAME AS n FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'g2g_event'"), 'n');
check('12 fact columns and 4 tenant-first indexes and the FULLTEXT index exist on g2g_event', count(AuditSchema::factColumns()) === 12 && count(array_intersect($idx, ['idx_event_t_module_time', 'idx_event_t_actor_time', 'idx_event_t_subuser_time', 'idx_event_t_entity_time', 'ft_event_audit_text'])) === 5, json_encode([count(AuditSchema::factColumns()), $idx]));
check('the change table and the seal table exist (InnoDB, utf8mb4)', AuditSchema::hasChangeTable() && DB::selectOne("SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('g2g_audit_change','g2g_audit_seal') AND ENGINE = 'InnoDB'")->c == 2);

// ---- writing, under strict mode ------------------------------------------------------------------------------------------------------------------------------------------
app(EventRecorder::class)->record('leave.decided', 1, 'user', 77, 145, ['decision' => 'approved']);
$e = DB::table('g2g_event')->first();
check('an old-style writer gets readable facts on a real MariaDB', $e->actor_label === 'Milan Baldaniya' && $e->subject_label === 'Asha Patel' && $e->module === 'leave' && $e->data_quality === 'partial', json_encode($e));

config(['audit.references.role' => ['table' => 'tbluserprofilemaster', 'id' => 'id', 'label' => 'name']]);
$id = Audit::event('role.data_scope_changed')->tenant(1)->actor(145)->subject('role', 4)->change(['data_scope' => 'self'], ['data_scope' => 'organization'])->write();
$s = DB::table('g2g_event')->find($id);
$c = DB::table('g2g_audit_change')->where('event_id', $id)->first();
check('a before/after is stored in words, with its sentence', $s && str_contains($s->summary, '"HR Manager"') && $c && $c->old_display === 'Their own records only' && $c->new_display === 'Everybody in the organisation', json_encode([$s->summary ?? null, $c]));

$long = Audit::event('employee.updated')->tenant(1)->actor(145)->subject('employee', 77)->change(['qualification' => null], ['qualification' => str_repeat('x', 1500)])->write();
$lc = DB::table('g2g_audit_change')->where('event_id', $long)->first();
check('a 1,500-character value does not break strict mode: it is cut to 1,000 raw and 500 shown IN CODE (the varchar(50) lesson)', $long > 0 && mb_strlen((string) $lc->new_raw) === 1000 && mb_strlen((string) $lc->new_display) === 500);

DB::beginTransaction();
Audit::event('employee.updated')->tenant(1)->actor(145)->subject('employee', 77)->change(['qualification' => null], ['qualification' => 'MBA'])->write();
DB::rollBack();
check('a rolled-back action leaves no audit row on real InnoDB', DB::table('g2g_event')->where('type', 'employee.updated')->count() === 1);

$dup = null;
DB::transaction(function () use (&$dup) {
    $a = Audit::event('employee.updated')->tenant(1)->actor(145)->subject('employee', 77)->change(['qualification' => 'A'], ['qualification' => 'B'])->idempotency('proof:dup')->write();
    $b = Audit::event('employee.updated')->tenant(1)->actor(145)->subject('employee', 77)->change(['qualification' => 'A'], ['qualification' => 'B'])->idempotency('proof:dup')->write();
    $dup = [$a, $b];
});
check('a repeated idempotency key inside a transaction is ONE event and the transaction commits', $dup[0] === $dup[1] && DB::table('g2g_event')->where('idempotency_key', 'proof:dup')->count() === 1);

// ---- search: FULLTEXT for words of 3+ letters, LIKE for short ----------------------------------------------------------------------------------------------------------
$viewer = new AuditViewer(145, 1, 'administrator');
$ft = (new AuditQuery($viewer))->page(['q' => 'Baldaniya'])['entries'];
$short = (new AuditQuery($viewer))->page(['q' => 'Pa'])['entries'];
check('searching a name finds it with the FULLTEXT index; a two-letter word falls back to LIKE', count($ft) >= 3 && count($short) >= 1, count($ft) . ' / ' . count($short));

// ---- the legacy copy (old audit trails), added 15 Dec: the third migration, strict mode, the unique key, and the read side listing it next to the events ------------------------
$legacyMigration = base_path('database/migrations/2027_01_15_092000_create_g2g_audit_legacy.php');
(require $legacyMigration)->up();
$legacyAgain = true;
try {
    (require $legacyMigration)->up();
} catch (\Throwable $e) {
    $legacyAgain = false;
}
AuditSchema::flush();
check('the legacy migration runs on a real MariaDB, a second time without error, and the API sees the table', $legacyAgain && AuditSchema::hasLegacyTable());
$legacyRow = ['sub_institute_id' => 1, 'source_table' => 's_competency_activity_log', 'source_id' => 1, 'batch_id' => 'bf-proof', 'imported_at' => '2026-12-15 10:00:00.000', 'occurred_at' => '2026-03-01 10:00:00.000',
    'type' => 'competency.rating_changed', 'module' => 'competency', 'tier' => 'business', 'outcome' => 'success', 'actor_kind' => 'user', 'actor_id' => 145, 'actor_label' => 'Milan Baldaniya',
    'summary' => 'Milan Baldaniya changed a rating (the old log stored only the first 50 characters of this change)', 'data_quality' => 'legacy', 'detail' => str_repeat('d', 70000)];
DB::table('g2g_audit_legacy')->insert($legacyRow);
check('a 70,000-character old entry fits (LONGTEXT) under strict mode, whole', DB::table('g2g_audit_legacy')->whereRaw('CHAR_LENGTH(detail) = 70000')->count() === 1);
check('the same old row cannot be copied twice (UNIQUE organisation, source table, source id)', refuses(fn () => DB::table('g2g_audit_legacy')->insert($legacyRow), 'Duplicate entry'));
$legacyEntries = array_values(array_filter((new AuditQuery($viewer))->page([])['entries'], fn ($x) => ($x['data_quality'] ?? null) === 'legacy'));
check('the central list shows the old entry among the events, marked legacy, with an id that cannot collide with an event id', count($legacyEntries) === 1 && (int) $legacyEntries[0]['id'] >= 1000000000000, json_encode($legacyEntries));
check('another organisation sees none of it', (new AuditQuery(new AuditViewer(99, 2, 'administrator')))->page([])['entries'] === []);

// ---- append-only triggers -------------------------------------------------------------------------------------------------------------------------------------------
DB::table('g2g_event')->update(['recorded_at' => '2026-01-05 10:00:00.000']); // old enough to be sealed (done BEFORE the triggers exist)
check('audit:guards refuses to run without a named connection (it never guesses a database)', Artisan::call('audit:guards') === 1);
Artisan::call('audit:guards', ['--connection' => 'au_private', '--apply' => true]);
check('audit:guards --apply creates 6 triggers (update and delete on 3 tables)', (int) DB::selectOne('SELECT COUNT(*) AS c FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()')->c === 6);
check('UPDATE on g2g_event is refused by the database', refuses(fn () => DB::table('g2g_event')->where('id', 1)->update(['summary' => 'rewritten']), 'append-only'));
check('DELETE on g2g_event is refused by the database', refuses(fn () => DB::table('g2g_event')->where('id', 1)->delete(), 'append-only'));
check('UPDATE on g2g_audit_change is refused by the database', refuses(fn () => DB::table('g2g_audit_change')->where('event_id', $id)->update(['new_display' => 'x']), 'append-only'));
$before = DB::table('g2g_event')->count();
app(EventRecorder::class)->record('leave.decided', 1, 'user', 77, 145, ['after' => 'triggers']);
check('appending is still allowed with the triggers installed', DB::table('g2g_event')->count() === $before + 1);
DB::table('g2g_event')->where('type', 'leave.decided')->whereNull('summary')->count(); // (no-op read)

// ---- seals ------------------------------------------------------------------------------------------------------------------------------------------------------------
config(['audit.seal.hmac_key' => 'proof-key-not-a-secret']);
$sealed = AuditIntegrity::seal();
$ok = AuditIntegrity::verify();
check('events older than the settling window are sealed, and verify passes on real data', $sealed['sealed'] === true && $ok['ok'] === true && $ok['checked'] === 1, json_encode([$sealed, $ok]));
check('the newest event (not yet settled) is NOT sealed and is reported as unsealed', $ok['unsealed'] >= 1, json_encode($ok));

// ---- what the triggers cannot stop, and the seals then catch ----------------------------------------------------------------------------------------------------------
// (A) a privileged user (the migration user) drops a trigger and rewrites a sealed row.
$original = DB::table('g2g_event')->where('id', 1)->value('summary');
DB::unprepared('DROP TRIGGER trg_g2g_event_no_update');
DB::table('g2g_event')->where('id', 1)->update(['summary' => 'Somebody rewrote history']);
$tamper = AuditIntegrity::verify();
check('(A) a privileged user who drops the trigger and rewrites a sealed row is CAUGHT by audit:verify', $tamper['ok'] === false && str_contains(implode(' ', $tamper['problems']), 'no longer match'), json_encode($tamper));

// reset the throwaway database to a clean sealed state (a private proof database: everything here may be undone), then test (B) alone.
Artisan::call('audit:guards', ['--connection' => 'au_private', '--remove' => true, '--apply' => true]);
check('audit:guards --remove --apply drops all 6 triggers', (int) DB::selectOne('SELECT COUNT(*) AS c FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()')->c === 0);
DB::table('g2g_event')->where('id', 1)->update(['summary' => $original]);
DB::unprepared('TRUNCATE TABLE g2g_audit_seal');
AuditIntegrity::seal();
check('after the reset, the data seals and verifies clean again', AuditIntegrity::verify()['ok'] === true);
Artisan::call('audit:guards', ['--connection' => 'au_private', '--apply' => true]);

// (B) TRUNCATE is not stopped by a row trigger: said plainly. The seals must notice.
$truncated = true;
try {
    DB::unprepared('TRUNCATE TABLE g2g_audit_change');
} catch (\Throwable $e) {
    $truncated = false;
}
$trunc = AuditIntegrity::verify();
check('(B) TRUNCATE gets past the row triggers (a documented bypass) and audit:verify still CATCHES it', $truncated && DB::table('g2g_audit_change')->count() === 0 && $trunc['ok'] === false && str_contains(implode(' ', $trunc['problems']), 'no longer match'), json_encode($trunc));

$health = AuditIntegrity::summary(1);
check('the health summary counts the organisation\'s own unsealed events', is_int($health['unsealed']) && $health['unsealed'] >= 1 && $health['last_seal_at'] !== null, json_encode($health));

$pdo->exec('DROP DATABASE au_proof');
printf("\n%s  (%d failed)  engine %s\n", $fails === 0 ? 'ALL CHECKS PASSED' : 'THERE WERE FAILURES', $fails, $version->v);
exit($fails === 0 ? 0 : 1);
