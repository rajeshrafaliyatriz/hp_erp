<?php
/**
 * MASTER SETUP end-to-end proof: removes exactly the rows ms_sentinel_seed.php wrote, and the rows the proof created inside those five organisations. DEV database only.
 *
 *   php docs/platform-services/master-setup/_evidence/e2e/ms_sentinel_cleanup.php              # dry run (the default): counts only, deletes nothing
 *   php docs/platform-services/master-setup/_evidence/e2e/ms_sentinel_cleanup.php --dry-run    # the same, spelled out
 *   php docs/platform-services/master-setup/_evidence/e2e/ms_sentinel_cleanup.php --apply      # delete, then count what is left (must be zero)
 *
 * WHAT IT MAY TOUCH. Organisation ids come ONLY from ms_sentinel_manifest.json (ids, no secrets), so another session's sentinels (99501-99504, 99601-99610, 99701-99702) can never
 * be matched: the manifest naming one of them stops the run. THE NAME GUARD: an organisation is touched only while school_setup still carries the seed's name ("MS TEST ORG ..."); if
 * another session has taken the id over, it is skipped and said so, never deleted. Every delete is one of
 *   - a table's own `sub_institute_id` IN (the manifest organisations that passed the guard), never anything else,
 *   - rows keyed by an id that belongs to those organisations (their profiles, their users, their audit events, the client the provisioner made for E).
 * Tables are discovered from information_schema (every base table with a `sub_institute_id` column), so leave rows, ledger rows (hrms_leave_ledger, g2g_ms_leave_stamp), policy
 * versions (g2g_ms_policy_version), tenant_setting, audit events (g2g_event, g2g_audit_change, g2g_audit_legacy) and anything a later migration adds are all covered. The audit SEAL
 * table (g2g_audit_seal) is never touched: its rows carry sub_institute_id 0.
 *
 * FOREIGN KEYS. The tables are deleted in a sensible order and then retried in passes: a delete that a foreign key refuses is tried again after the others, until nothing more
 * can go. Anything that still cannot go is reported with the database's message and the run exits 1 with the manifest kept.
 *
 * Exit codes: 0 clean (or dry run), 1 rows remain, 2 bad usage, 3 refused (the manifest names an organisation that belongs to another session).
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const BLOCKED_HOSTS = ['128.199.17.97'];
const FOREIGN_ORGS = [99501, 99502, 99503, 99504, 99601, 99602, 99603, 99604, 99605, 99606, 99607, 99608, 99609, 99610, 99701, 99702];
const NAME_PATTERN = 'MS TEST ORG %';
/** Tables the generic tenant sweep must never touch, whatever columns they have. */
const NEVER_SWEEP = ['tbluser', 'tbluserprofilemaster', 'tblgroupwise_rights_g2g', 'school_setup', 'personal_access_tokens', 'tblclient', 'g2g_audit_seal'];
/** Deleted first, in this order, when they exist (children before parents). Everything else with a tenant column follows. */
const FIRST = ['hrms_leave_approval_steps', 'hrms_leave_ledger', 'g2g_ms_leave_stamp', 'hrms_emp_leaves', 'hrms_leave_allocation', 'hrms_attendances', 'employee_monthly_salary_data',
    'employee_salary_structures', 'payroll_types', 'hrms_holidays', 'hrms_weekdays', 'g2g_ms_policy_version', 'tenant_setting', 'g2g_audit_change', 'g2g_audit_legacy', 'g2g_event',
    'hrms_leave_types'];

$apply = in_array('--apply', $argv, true);
$dry = in_array('--dry-run', $argv, true);
if ($apply && $dry) {
    fwrite(STDERR, "choose one: --dry-run (the default) or --apply\n");
    exit(2);
}

$connection = (string) config('database.default');
$host = (string) config("database.connections.$connection.host", '');
if (in_array($host, BLOCKED_HOSTS, true) || app()->environment('production')) {
    fwrite(STDERR, "refusing: this is the deployed database or a production environment (host $host). The sentinel organisations are for DEV only.\n");
    exit(2);
}

$file = __DIR__ . '/ms_sentinel_manifest.json';
if (! is_file($file)) {
    fwrite(STDERR, "no manifest, nothing to clean\n");
    exit(0);
}
$manifest = json_decode((string) file_get_contents($file), true);
$tenants = array_values(array_unique(array_filter(array_map('intval', $manifest['organisations'] ?? []), fn (int $id) => $id > 0)));
if ($tenants === [] || array_intersect($tenants, FOREIGN_ORGS) !== []) {
    fwrite(STDERR, "refusing: the manifest is empty or names an organisation that belongs to another session\n");
    exit(3);
}

// THE NAME GUARD.
$mine = DB::table('school_setup')->whereIn('id', $tenants)->where('SchoolName', 'like', NAME_PATTERN)->pluck('id')->map(fn ($id) => (int) $id)->all();
$skipped = array_values(array_diff($tenants, $mine));
if ($skipped !== []) {
    fwrite(STDERR, 'SKIPPED (the name is not the seed\'s any more, or the row is gone): ' . implode(',', $skipped) . "\n");
}
$tenants = $mine;
if ($tenants === []) {
    fwrite(STDERR, "nothing of the seed's left to clean\n");
    if ($apply) {
        @unlink($file);
    }
    exit(0);
}

$profiles = DB::table('tbluserprofilemaster')->whereIn('sub_institute_id', $tenants)->pluck('id')->map(fn ($id) => (int) $id)->all();
$users = DB::table('tbluser')->whereIn('sub_institute_id', $tenants)->pluck('id')->map(fn ($id) => (int) $id)->all();
$clients = DB::table('school_setup')->whereIn('id', $tenants)->whereNotNull('client_id')->pluck('client_id')->map(fn ($id) => (int) $id)->all();

/** Every base table that has a tenant column, from the schema. */
$tenantTables = array_map(fn ($row) => $row->TABLE_NAME, DB::select(
    "SELECT DISTINCT c.TABLE_NAME FROM information_schema.COLUMNS c JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME
     WHERE c.TABLE_SCHEMA = DATABASE() AND c.COLUMN_NAME = 'sub_institute_id' AND t.TABLE_TYPE = 'BASE TABLE'"
));
$tenantTables = array_values(array_diff($tenantTables, NEVER_SWEEP));
$ordered = array_values(array_merge(array_intersect(FIRST, $tenantTables), array_diff($tenantTables, FIRST)));

/** label => closure returning the query that selects EXACTLY the rows that step deletes (so a count and a delete can never disagree). */
$jobs = [];
if (Schema::hasTable('personal_access_tokens')) {
    $jobs['personal_access_tokens (their users)'] = fn () => DB::table('personal_access_tokens')->whereIn('tokenable_id', $users)->where('tokenable_type', 'like', '%tbluser%');
}
if (Schema::hasTable('g2g_event_delivery') && Schema::hasTable('g2g_event')) {
    $jobs['g2g_event_delivery (their events)'] = fn () => DB::table('g2g_event_delivery')->whereIn('event_id', DB::table('g2g_event')->whereIn('sub_institute_id', $tenants)->select('id'));
}
$jobs['tblgroupwise_rights_g2g (their profiles)'] = fn () => DB::table('tblgroupwise_rights_g2g')->whereIn('profile_id', $profiles);
foreach ($ordered as $table) {
    $jobs[$table . ' (sub_institute_id)'] = fn () => DB::table($table)->whereIn('sub_institute_id', $tenants);
}
$jobs['tbluser (their users)'] = fn () => DB::table('tbluser')->whereIn('id', $users)->whereIn('sub_institute_id', $tenants);
$jobs['tbluserprofilemaster (their profiles)'] = fn () => DB::table('tbluserprofilemaster')->whereIn('id', $profiles)->whereIn('sub_institute_id', $tenants);
$jobs['school_setup (the organisations)'] = fn () => DB::table('school_setup')->whereIn('id', $tenants);
if (Schema::hasTable('tblclient')) {
    $jobs['tblclient (the one the provisioner made for E)'] = fn () => DB::table('tblclient')->whereIn('id', $clients)->where('client_name', 'like', NAME_PATTERN);
}

$counts = function () use ($jobs): array {
    $out = [];
    foreach ($jobs as $label => $make) {
        $n = $make()->count();
        if ($n > 0) {
            $out[$label] = $n;
        }
    }

    return $out;
};

$before = $counts();
if (! $apply) {
    echo json_encode(['mode' => 'DRY RUN, nothing deleted', 'connection_host' => $host, 'organisations' => $tenants, 'skipped' => $skipped, 'would_delete' => $before, 'total_rows' => array_sum($before),
        'next' => 'review the counts, then re-run with --apply'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
}

$deleted = [];
$refused = [];
$pending = $jobs;
for ($pass = 1; $pass <= 10 && $pending !== []; $pass++) {
    $next = [];
    $progress = false;
    foreach ($pending as $label => $make) {
        try {
            $deleted[$label] = ($deleted[$label] ?? 0) + $make()->delete();
            $progress = true;
        } catch (QueryException $e) {
            $state = (string) ($e->errorInfo[0] ?? $e->getCode());
            if ($state !== '23000') {
                throw $e;
            }
            $next[$label] = $make;
            $refused[$label] = $e->getMessage();
        }
    }
    $pending = $next;
    if (! $progress) {
        break;
    }
}

// The final count: every step again, so a row a foreign key kept (or one the proof added after the plan was made) is seen. Rights rows STAMPED with a manifest organisation but
// belonging to a profile that is not one of its profiles are counted too: they are not deleted (not the seed's), but they must not be there.
$remaining = $counts();
$strayRights = DB::table('tblgroupwise_rights_g2g')->whereIn('sub_institute_id', array_map('strval', $tenants))->whereNotIn('profile_id', $profiles)->count();
if ($strayRights > 0) {
    $remaining['tblgroupwise_rights_g2g (stamped with an organisation, profile not its own: NOT deleted)'] = $strayRights;
}

$report = ['mode' => 'APPLY', 'connection_host' => $host, 'organisations' => $tenants, 'skipped' => $skipped, 'deleted' => array_filter($deleted), 'remaining_rows_per_table' => $remaining];
if ($remaining !== []) {
    $report['status'] = 'NOT CLEAN: rows remain (the manifest is kept so this can be re-run)';
    $report['refused_by_the_database'] = array_map(fn ($m) => mb_substr($m, 0, 300), array_intersect_key($refused, $remaining));
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
    exit(1);
}

$report['status'] = 'clean: every count is zero';
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
@unlink($file);
exit(0);
