<?php
/**
 * READ-ONLY measurement of everything that stores, sends or records a message
 * (Platform Services > Communication, started 14 Dec 2026).
 *
 *   php Docs/platform-services/communication/_evidence/dev-measure/com_measure.php [connection] [output-folder]
 *
 * SELECT and SHOW only. The session is made read-only first. The report holds counts, booleans, status words, tenant ids, dates and
 * the HOST NAME of a gateway; it NEVER holds a password, token, API key, SMTP login, e-mail address, phone number, message body,
 * subject or OTP. Where a column could hold one (a gateway's `pram`, a "last test message") the script derives a yes/no or redacts
 * the text before it is stored. The connection defaults to the app's own (dev, 202.47.117.220). `live` / `db3` is the production
 * host (MariaDB 10.1): the owner allowed live work with safeguards on 14 Dec 2026, but the permission layer may still refuse the
 * connection: if so, do not retry or work around it; hand the owner the commands instead.
 *
 * Every query is wrapped so one missing table or column on one host is reported as "error" instead of ending the run (a migration
 * is not a schema: the two hosts have diverged before). Table and column existence use information_schema, never Schema::hasTable()
 * (it throws on 10.1).
 *
 * Writes two files into the output folder (default: this folder):
 *   com_measure-<connection>-<YYYYMMDD>.json   the numbers
 *   schema-<connection>-<YYYYMMDD>.sql         SHOW CREATE TABLE for every table in $TABLES that exists (the schema as the host really has it)
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$conn = $argv[1] ?? config('database.default');
$outDir = $argv[2] ?? __DIR__;
$db = DB::connection($conn);
$out = [
    'connection' => $conn,
    'host' => config("database.connections.$conn.host"),
    'database' => config("database.connections.$conn.database"),
    'measured_at_php' => date('c'),
];

function q(string $label, callable $fn, array &$out): void
{
    try {
        $out[$label] = $fn();
    } catch (Throwable $e) {
        $out[$label] = ['error' => substr($e->getMessage(), 0, 240)];
    }
}

/** Text that may carry an address, a number or a secret is cut down to a short, redacted phrase before it is stored. */
function redact(?string $s, int $max = 80): ?string
{
    if ($s === null) {
        return null;
    }
    $s = preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+/', '<email>', $s);
    $s = preg_replace('/\+?\d[\d\s\-]{7,}\d/', '<number>', $s);
    $s = preg_replace('/(api[_-]?key|token|password|pwd|secret)\s*[=:]\s*\S+/i', '$1=<redacted>', $s);

    return mb_substr($s, 0, $max);
}

$exists = function (string $t) use ($db): bool {
    return (int) $db->selectOne('SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t])->n > 0;
};
$has = function (string $t, string $c) use ($db, $exists): bool {
    return $exists($t) && (int) $db->selectOne('SELECT COUNT(*) AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$t, $c])->n > 0;
};
$rows = fn (string $sql, array $b = []): array => array_map(fn ($r) => (array) $r, $db->select($sql, $b));

try {
    $db->statement('SET SESSION TRANSACTION READ ONLY');
    $out['session_read_only'] = true;
} catch (Throwable $e) {
    $out['session_read_only'] = 'not set: ' . substr($e->getMessage(), 0, 120);
}

// 0. Server identity: the version decides what SQL is allowed (10.1 has no JSON, no SKIP LOCKED, no CTE, no window functions)
q('server', fn () => (array) $db->selectOne('SELECT VERSION() AS version, NOW() AS db_now, UTC_TIMESTAMP() AS db_utc_now, @@session.time_zone AS session_tz, @@global.time_zone AS global_tz, @@system_time_zone AS system_tz, @@sql_mode AS sql_mode'), $out);

// 1. What THIS host is configured to do with mail (non-secret keys only). Evidence for COM-006 and COM-018.
q('host_config', function () {
    $gate = class_exists(\App\Support\MailGate::class) ? \App\Support\MailGate::allowed() : null;

    return [
        'app_env' => config('app.env'),
        'app_url_host' => parse_url((string) config('app.url'), PHP_URL_HOST),
        'mail_default' => config('mail.default'),
        'mail_smtp_host' => config('mail.mailers.smtp.host'),
        'mail_smtp_port' => config('mail.mailers.smtp.port'),
        'mail_from_set' => (bool) config('mail.from.address'),
        'queue_default' => config('queue.default'),
        'queue_database_retry_after' => config('queue.connections.database.retry_after'),
        'notify_config_keys' => array_keys((array) config('notify')),
        'notify_email_mode' => config('notify.email_mode'),
        'notify_email_allowlist_entries' => count((array) config('notify.email_allowlist', [])),
        'mail_gate_global_allowed' => $gate,
        'mail_gate_reason_when_closed' => $gate === false ? \App\Support\MailGate::reason() : null,
        'env_flags' => [
            'MAIL_MAILER' => env('MAIL_MAILER'),
            'G2G_NOTIFY_EMAIL' => env('G2G_NOTIFY_EMAIL'),
            'NOTIFY_EMAIL_MODE' => env('NOTIFY_EMAIL_MODE'),
            'CRM_EMAIL_SENDING_ENABLED' => env('CRM_EMAIL_SENDING_ENABLED'),
            'GTM_OUTREACH_SENDING_ENABLED' => env('GTM_OUTREACH_SENDING_ENABLED'),
        ],
    ];
}, $out);

// 2. Tables that hold an account, credential, template, preference, history or queue, and the Workflows spine for reference
$TABLES = [
    'smtp_details', 'g2g_integration_credentials', 'sms_api_details', 'whatapp_user_details',
    'crm_emails', 'crm_email_links', 'crm_email_templates', 'crm_sms_log', 'crm_inbound_events',
    'gtm_outreach_messages', 'gtm_outreach_attempts', 'ai_report_deliveries', 'report_schedules',
    'g2g_notification', 'g2g_notification_template', 'task_management_notifications',
    'user_preferences', 'tenant_setting', 'school_setup', 'signup_otp', 'password_reset_tokens',
    'jobs', 'failed_jobs', 'g2g_event', 'g2g_event_delivery', 'g2g_platform_task_runs',
    'tblmenumaster_g2g', 'tblgroupwise_rights_g2g', 'tbluserprofilemaster',
    'g2g_automation', 'g2g_automation_run', 'g2g_automation_heartbeat',
    // the six tables this work adds (CONTRACT.md section 3): absent on 14 Dec before the migrations, listed so the schema file shows them afterwards
    'g2g_comm_message', 'g2g_comm_event', 'g2g_comm_heartbeat', 'g2g_comm_template', 'g2g_comm_account', 'g2g_comm_account_health',
];
$out['tables_present'] = [];
$schemaSql = "-- SHOW CREATE TABLE as host {$out['host']} / {$out['database']} really has it, measured " . date('c') . "\n\n";
foreach ($TABLES as $t) {
    try {
        $present = $exists($t);
        $out['tables_present'][$t] = $present;
        if ($present) {
            $create = (array) $db->selectOne('SHOW CREATE TABLE `' . $t . '`');
            $schemaSql .= '-- ' . $t . "\n" . ($create['Create Table'] ?? json_encode($create)) . ";\n\n";
        }
    } catch (Throwable $e) {
        $out['tables_present'][$t] = 'error: ' . substr($e->getMessage(), 0, 100);
    }
}

// 3. Organisations and the per-organisation e-mail switch (school_setup.outbound_email_enabled is what MailGate::allowedForTenant reads)
// school_setup IS the organisation table: its `id` is the sub_institute_id every other table carries (smtp_details has a foreign key to it on dev);
// `client_id` is the customer above it (tblclient) and `parent_sub_institute_id` a parent organisation. Ids and flags only: no names, no contacts.
q('tenants', function () use ($has, $rows) {
    if (! $has('school_setup', 'id')) {
        return ['note' => 'school_setup absent'];
    }
    $flag = $has('school_setup', 'outbound_email_enabled');
    $cli = $has('school_setup', 'client_id');
    $par = $has('school_setup', 'parent_sub_institute_id');
    $list = $rows('SELECT id AS sub_institute_id' . ($cli ? ', client_id' : '') . ($par ? ', parent_sub_institute_id' : '') . ($flag ? ', outbound_email_enabled' : '') . ' FROM school_setup ORDER BY id');

    return [
        'organisations' => count($list),
        'distinct_clients' => $cli ? count(array_unique(array_column($list, 'client_id'))) : null,
        'organisations_with_a_parent' => $par ? count(array_filter($list, fn ($r) => $r['parent_sub_institute_id'] !== null)) : null,
        'outbound_email_column_present' => $flag,
        'organisations_open_for_email' => $flag ? array_values(array_column(array_filter($list, fn ($r) => (int) $r['outbound_email_enabled'] === 1), 'sub_institute_id')) : null,
        'rows' => $list,
    ];
}, $out);

// 4. SMTP profiles (smtp_details): host and port only; the login and the password are never selected
q('smtp_details', function () use ($has, $rows) {
    if (! $has('smtp_details', 'sub_institute_id')) {
        return ['note' => 'table absent'];
    }
    $softDelete = $has('smtp_details', 'deleted_at');

    return [
        'profiles' => $rows('SELECT sub_institute_id, module_key, server_address, port, (password IS NOT NULL AND password <> \'\') AS has_password, DATE(updated_at) AS updated_on' . ($softDelete ? ', (deleted_at IS NOT NULL) AS deleted' : '') . ' FROM smtp_details ORDER BY sub_institute_id, module_key'),
        'rows_with_a_gmail_login' => (int) (array_values($rows('SELECT COUNT(*) AS n FROM smtp_details WHERE gmail LIKE \'%@gmail.com\''))[0]['n'] ?? 0),
        'tenants_with_any_profile' => (int) (array_values($rows('SELECT COUNT(DISTINCT sub_institute_id) AS n FROM smtp_details' . ($softDelete ? ' WHERE deleted_at IS NULL' : '')))[0]['n'] ?? 0),
    ];
}, $out);

// 5. The Integrations vault: status and the last test, with any address or number redacted
q('integration_vault', function () use ($has, $rows) {
    if (! $has('g2g_integration_credentials', 'provider_key')) {
        return ['note' => 'table absent'];
    }
    $list = $rows('SELECT sub_institute_id, provider_key, status, last_tested_at, last_test_message FROM g2g_integration_credentials ORDER BY sub_institute_id, provider_key');
    foreach ($list as &$r) {
        $r['last_test_message'] = redact($r['last_test_message'] ?? null);
    }

    return $list;
}, $out);

// 6. SMS gateways: the gateway HOST and yes/no facts about `pram`; the URL path, the parameters and any key are never stored
q('sms_gateways', function () use ($has, $rows) {
    if (! $has('sms_api_details', 'url')) {
        return ['note' => 'table absent'];
    }
    $activeCol = $has('sms_api_details', 'is_active');
    $list = $rows('SELECT id, sub_institute_id, url, pram' . ($activeCol ? ', is_active' : '') . ' FROM sms_api_details ORDER BY sub_institute_id, id');
    $shaped = array_map(fn ($r) => [
        'id' => $r['id'],
        'sub_institute_id' => $r['sub_institute_id'],
        'gateway_host' => parse_url((string) $r['url'], PHP_URL_HOST) ?: null,
        'url_is_https' => str_starts_with(strtolower((string) $r['url']), 'https://'),
        'pram_contains_apikey' => stripos((string) $r['pram'], 'apikey=') !== false,
        'pram_contains_a_credential_word' => (bool) preg_match('/(key|token|pass|pwd|secret|user)[a-z_]*=/i', (string) $r['pram']),
        'is_active' => $activeCol ? (int) $r['is_active'] : null,
    ], $list);

    return ['rows' => $shaped, 'row_count' => count($shaped)];
}, $out);

// 7. WhatsApp: yes/no facts only (the token and the numbers are never selected into the report)
q('whatsapp_accounts', function () use ($has, $rows) {
    if (! $has('whatapp_user_details', 'sub_institute_id')) {
        return ['note' => 'table absent'];
    }
    $tok = $has('whatapp_user_details', 'cloud_api_access_token');
    $pid = $has('whatapp_user_details', 'cloud_api_phone_number_id');
    $num = $has('whatapp_user_details', 'user_whatsapp_no');
    $act = $has('whatapp_user_details', 'is_active');
    $sel = 'id, sub_institute_id'
        . ($tok ? ", (cloud_api_access_token IS NOT NULL AND cloud_api_access_token <> '') AS has_token" : '')
        . ($pid ? ", (cloud_api_phone_number_id IS NOT NULL AND cloud_api_phone_number_id <> '') AS has_phone_number_id" : '')
        . ($num ? ", (user_whatsapp_no IS NOT NULL AND user_whatsapp_no <> '') AS has_user_number" : '')
        . ($act ? ', is_active' : '');

    return $rows("SELECT $sel FROM whatapp_user_details ORDER BY sub_institute_id, id");
}, $out);

// 8. COM-001: which organisations would be handed ANOTHER organisation's SMS / WhatsApp configuration by DeliveryController::index,
//    and which row it would hand over (its tenant, and whether that row carries an apikey). Same ordering the controller uses.
q('delivery_fallback_exposure', function () use ($has, $rows, $db) {
    $res = [];
    $tenants = $has('school_setup', 'id') ? array_column($rows('SELECT id FROM school_setup'), 'id') : [];
    $res['tenants_total'] = count($tenants);
    if ($has('sms_api_details', 'sub_institute_id')) {
        $own = array_column($rows('SELECT DISTINCT sub_institute_id FROM sms_api_details'), 'sub_institute_id');
        $res['sms_tenants_without_own_row'] = count(array_diff($tenants, $own));
        $src = $has('sms_api_details', 'is_active')
            ? $rows('SELECT id, sub_institute_id, url, pram FROM sms_api_details WHERE is_active = 1 ORDER BY sub_institute_id IN (1, 6) DESC, id DESC LIMIT 1')
            : [];
        $res['sms_borrowed_source'] = $src ? [
            'row_id' => $src[0]['id'],
            'from_sub_institute_id' => $src[0]['sub_institute_id'],
            'gateway_host' => parse_url((string) $src[0]['url'], PHP_URL_HOST) ?: null,
            'pram_contains_apikey' => stripos((string) $src[0]['pram'], 'apikey=') !== false,
        ] : null;
    }
    if ($has('whatapp_user_details', 'sub_institute_id')) {
        $own = array_column($rows('SELECT DISTINCT sub_institute_id FROM whatapp_user_details'), 'sub_institute_id');
        $res['whatsapp_tenants_without_own_row'] = count(array_diff($tenants, $own));
        $src = $has('whatapp_user_details', 'is_active')
            ? $rows('SELECT id, sub_institute_id FROM whatapp_user_details WHERE is_active = 1 ORDER BY sub_institute_id IN (1, 6) DESC, id DESC LIMIT 1')
            : [];
        $res['whatsapp_borrowed_source'] = $src ? ['row_id' => $src[0]['id'], 'from_sub_institute_id' => $src[0]['sub_institute_id']] : null;
    }

    return $res;
}, $out);

// 9. Histories: counts by status (and by tenant), first and last dates. Bodies, subjects, addresses and numbers are never selected.
$hist = function (string $table, string $statusCol, ?string $dateCol, ?string $tenantCol = 'sub_institute_id') use ($has, $rows) {
    if (! $has($table, $statusCol)) {
        return ['note' => "$table.$statusCol absent"];
    }
    $by = $tenantCol && $has($table, $tenantCol) ? "$tenantCol, " : '';
    $date = $dateCol && $has($table, $dateCol) ? ", MIN($dateCol) AS first_at, MAX($dateCol) AS last_at" : '';

    return $rows("SELECT {$by}{$statusCol} AS status, COUNT(*) AS n{$date} FROM {$table} GROUP BY {$by}{$statusCol} ORDER BY " . ($by ? $tenantCol . ', ' : '') . "{$statusCol}");
};
q('history_crm_emails', fn () => $hist('crm_emails', 'status', 'created_at'), $out);
q('history_crm_sms_log', fn () => $hist('crm_sms_log', 'status', 'created_at'), $out);
q('history_gtm_outreach_messages', fn () => $hist('gtm_outreach_messages', 'status', 'created_at'), $out);
q('history_ai_report_deliveries', fn () => $hist('ai_report_deliveries', 'status', 'created_at'), $out);
q('history_gtm_outreach_attempts', fn () => $hist('gtm_outreach_attempts', 'outcome', 'created_at'), $out);
q('history_crm_inbound_events', fn () => $hist('crm_inbound_events', 'status', 'created_at'), $out);
q('history_g2g_notification_by_channel', fn () => $hist('g2g_notification', 'channel', 'created_at'), $out);
q('crm_sms_log_whatsapp_rows', fn () => $has('crm_sms_log', 'message')
    ? $rows("SELECT sub_institute_id, COUNT(*) AS whatsapp_marked_rows FROM crm_sms_log WHERE message LIKE '[WhatsApp] %' GROUP BY sub_institute_id")
    : ['note' => 'absent'], $out);
q('report_schedules', fn () => $has('report_schedules', 'id')
    ? ['rows' => (int) (array_values($rows('SELECT COUNT(*) AS n FROM report_schedules'))[0]['n'] ?? 0)]
    : ['note' => 'absent'], $out);

// 10. Templates and preferences
q('notification_templates', fn () => $has('g2g_notification_template', 'channel')
    ? $rows('SELECT channel, is_active, COUNT(*) AS rows_n, COUNT(DISTINCT event_type) AS event_types FROM g2g_notification_template GROUP BY channel, is_active ORDER BY channel, is_active')
    : ['note' => 'absent'], $out);
q('crm_email_templates', fn () => $has('crm_email_templates', 'id')
    ? $rows('SELECT sub_institute_id, COUNT(*) AS n FROM crm_email_templates' . ($has('crm_email_templates', 'deleted_at') ? ' WHERE deleted_at IS NULL' : '') . ' GROUP BY sub_institute_id')
    : ['note' => 'absent'], $out);
q('user_preferences_notify_keys', fn () => $has('user_preferences', 'pref_key')
    ? $rows("SELECT pref_key, pref_value, COUNT(*) AS n FROM user_preferences WHERE pref_key = 'notify_email' OR pref_key LIKE 'notify\\_event.%' GROUP BY pref_key, pref_value ORDER BY pref_key, pref_value")
    : ['note' => 'absent'], $out);
q('tenant_setting_rows', fn () => $has('tenant_setting', 'setting_key')
    ? $rows('SELECT setting_key, COUNT(*) AS n FROM tenant_setting GROUP BY setting_key ORDER BY setting_key')
    : ['note' => 'absent'], $out);

// 11. The queue and the clock (COM-006)
q('queue_jobs', function () use ($has, $rows) {
    if (! $has('jobs', 'queue')) {
        return ['note' => 'jobs absent'];
    }
    $r = $rows('SELECT queue, COUNT(*) AS waiting, MIN(created_at) AS oldest_unix, MAX(attempts) AS max_attempts, SUM(reserved_at IS NOT NULL) AS reserved FROM jobs GROUP BY queue');
    foreach ($r as &$x) {
        $x['oldest'] = $x['oldest_unix'] ? date('c', (int) $x['oldest_unix']) : null;
    }

    return $r;
}, $out);
q('queue_failed_jobs', fn () => $has('failed_jobs', 'queue')
    ? $rows("SELECT queue, SUBSTRING_INDEX(exception, ':', 1) AS exception_class, COUNT(*) AS n, MAX(failed_at) AS last_failed FROM failed_jobs GROUP BY queue, exception_class ORDER BY n DESC LIMIT 30")
    : ['note' => 'failed_jobs absent'], $out);
q('scheduler_ledger_recent', fn () => $has('g2g_platform_task_runs', 'id')
    ? $rows('SELECT COUNT(*) AS total_rows, MAX(started_at) AS last_started, SUM(started_at > (UTC_TIMESTAMP() - INTERVAL 1 DAY)) AS runs_last_24h FROM g2g_platform_task_runs')
    : ['note' => 'absent'], $out);
q('automation_heartbeat', fn () => $has('g2g_automation_heartbeat', 'host')
    ? $rows('SELECT host, last_tick_at, last_ok_at, ticks FROM g2g_automation_heartbeat')
    : ['note' => 'Workflows heartbeat table absent on this host'], $out);

// 12. OTP: is the signup flow used at all, and are login OTPs stored in the clear (counts only, never a value)
q('otp', function () use ($has, $rows) {
    return [
        'signup_otp_rows' => $has('signup_otp', 'id') ? $rows('SELECT COUNT(*) AS n, MAX(created_at) AS last_created FROM signup_otp') : 'table absent',
        'tbluser_rows_holding_an_otp' => $has('tbluser', 'otp') ? (int) (array_values($rows("SELECT COUNT(*) AS n FROM tbluser WHERE otp IS NOT NULL AND otp <> ''"))[0]['n'] ?? 0) : 'column absent',
        'password_reset_tokens_rows' => $has('password_reset_tokens', 'token') ? $rows('SELECT COUNT(*) AS n, MAX(created_at) AS last_created FROM password_reset_tokens') : 'table absent',
    ];
}, $out);

// 13. Rights on the Platform Services module rows: do administrators hold add / edit / delete there? (COM-004)
q('platform_services_rights', function () use ($has, $rows, $db) {
    if (! $has('tblmenumaster_g2g', 'access_link') || ! $has('tblgroupwise_rights_g2g', 'menu_id')) {
        return ['note' => 'menu or rights table absent'];
    }
    $menus = $rows("SELECT id, menu_name, access_link, status, parent_id, sub_institute_id FROM tblmenumaster_g2g WHERE access_link LIKE '/platform-services/%' ORDER BY id");
    $ids = array_map('intval', array_column($menus, 'id'));
    if (! $ids) {
        return ['menus' => [], 'note' => 'no /platform-services rows'];
    }
    $in = implode(',', $ids);
    $r = $rows("SELECT menu_id, profile_id, MAX(can_view) AS v, MAX(can_add) AS a, MAX(can_edit) AS e, MAX(can_delete) AS d, COUNT(*) AS n FROM tblgroupwise_rights_g2g WHERE menu_id IN ($in) GROUP BY menu_id, profile_id");
    $prof = $has('tbluserprofilemaster', 'name')
        ? array_column($rows('SELECT id, name' . ($has('tbluserprofilemaster', 'role_key') ? ', role_key' : ', NULL AS role_key') . ' FROM tbluserprofilemaster'), null, 'id')
        : [];
    $isAdmin = fn ($pid) => isset($prof[$pid]) && (strtolower((string) $prof[$pid]['role_key']) === 'administrator' || stripos((string) $prof[$pid]['name'], 'admin') === 0);
    $perMenu = [];
    foreach ($menus as $m) {
        $mine = array_filter($r, fn ($x) => (int) $x['menu_id'] === (int) $m['id']);
        $adm = array_filter($mine, fn ($x) => $isAdmin($x['profile_id']));
        $perMenu[] = $m + [
            'profiles_with_rights_row' => count($mine),
            'profiles_view' => count(array_filter($mine, fn ($x) => (int) $x['v'] === 1)),
            'profiles_add' => count(array_filter($mine, fn ($x) => (int) $x['a'] === 1)),
            'profiles_edit' => count(array_filter($mine, fn ($x) => (int) $x['e'] === 1)),
            'profiles_delete' => count(array_filter($mine, fn ($x) => (int) $x['d'] === 1)),
            'administrator_profiles_with_row' => count($adm),
            'administrator_profiles_view' => count(array_filter($adm, fn ($x) => (int) $x['v'] === 1)),
            'administrator_profiles_add' => count(array_filter($adm, fn ($x) => (int) $x['a'] === 1)),
            'administrator_profiles_edit' => count(array_filter($adm, fn ($x) => (int) $x['e'] === 1)),
            'administrator_profiles_delete' => count(array_filter($adm, fn ($x) => (int) $x['d'] === 1)),
        ];
    }

    return ['administrator_profiles_known' => count(array_filter(array_keys($prof), $isAdmin)), 'menus' => $perMenu];
}, $out);

// 14. Every menu row whose name or link looks communication-related (so "Decentralise" and "Communication" can be found for real)
q('communication_related_menu_rows', fn () => $has('tblmenumaster_g2g', 'access_link')
    ? $rows("SELECT id, menu_name, access_link, status, parent_id FROM tblmenumaster_g2g WHERE access_link REGEXP 'communic|integrat|deliver|e-?mail|sms|whatsapp|notif|decentral' OR menu_name REGEXP 'ommunic|ntegrat|elivery|mail|SMS|hatsApp|otific|ecentral' ORDER BY id")
    : ['note' => 'absent'], $out);

// ---- write the two files -------------------------------------------------------------------------------------------------------------
$stamp = date('Ymd');
$safe = preg_replace('/[^A-Za-z0-9_]/', '', $conn);
@mkdir($outDir, 0777, true);
file_put_contents("$outDir/com_measure-$safe-$stamp.json", json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
file_put_contents("$outDir/schema-$safe-$stamp.sql", $schemaSql);
echo "wrote com_measure-$safe-$stamp.json and schema-$safe-$stamp.sql in $outDir\n";
echo 'session_read_only: ' . json_encode($out['session_read_only']) . "\n";
echo 'server: ' . json_encode($out['server']['version'] ?? $out['server']) . "\n";
