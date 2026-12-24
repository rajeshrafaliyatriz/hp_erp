<?php
/**
 * MASTER SETUP > Outreach limits: the reader's two counting queries against the REAL schema and real data.
 *
 *   php Docs/platform-services/master-setup/_evidence/e2e/ms_outreach_check.php schema                 # READ-ONLY on dev AND on db3 (the `live` connection): SELECT / information_schema only
 *   php Docs/platform-services/master-setup/_evidence/e2e/ms_outreach_check.php oracle                  # READ-ONLY on dev: the reader against an independent SQL count on real rows
 *   php Docs/platform-services/master-setup/_evidence/e2e/ms_outreach_check.php sentinel <tenant>       # DEV, WRITES rows into one sentinel organisation (removed by ms_sentinel_cleanup.php)
 *
 * Why: the unit tests build their own sqlite tables. This asks the real MariaDB the same questions: do the columns the reader uses exist with the names it uses, do the status words
 * it counts ('sent', 'Sent') exist in real data, and does the reader's answer equal a plain SQL count made another way. A mailer is never called and nothing is sent: `sentinel` only
 * writes `crm_emails` rows of a sentinel organisation (status Sent, so the weekly count has something to count) and asks `OutreachLimits::refusal`.
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Crm\OutreachLimits;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

$mode = $argv[1] ?? '';
$failures = [];
$check = function (string $name, $got, $want) use (&$failures): void {
    $ok = $got === $want;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok ? '' : '  got ' . json_encode($got) . '  want ' . json_encode($want)) . PHP_EOL;
    if (! $ok) {
        $failures[] = $name;
    }
};

/** table => the columns the reader's queries name */
const NEEDS = [
    'gtm_outreach_messages' => ['sub_institute_id', 'status', 'sent_at', 'to_email', 'contact_id'],
    'gtm_contacts' => ['id', 'sub_institute_id', 'email'],
    'crm_emails' => ['sub_institute_id', 'status', 'sent_at', 'to_address'],
];

if ($mode === 'schema') {
    foreach (['dev' => DB::connection(), 'db3' => DB::connection('live')] as $label => $c) {
        echo "---- $label (" . config('database.connections.' . $c->getName() . '.host') . ")" . PHP_EOL;
        foreach (NEEDS as $table => $columns) {
            $have = array_map(fn ($r) => $r->COLUMN_NAME . ' ' . $r->COLUMN_TYPE, $c->select('select COLUMN_NAME, COLUMN_TYPE from information_schema.COLUMNS where TABLE_SCHEMA = database() and TABLE_NAME = ? and COLUMN_NAME in (' . implode(',', array_fill(0, count($columns), '?')) . ')', array_merge([$table], $columns)));
            $names = array_map(fn ($h) => explode(' ', $h)[0], $have);
            $check("$label: $table has every column the reader names (" . implode(', ', $columns) . ')', array_values(array_intersect($columns, $names)) === $columns || count($names) === count($columns), true);
            echo '      ' . implode(' | ', $have) . PHP_EOL;
        }
        echo '      gtm_outreach_messages.status values: ' . json_encode($c->table('gtm_outreach_messages')->select('status', DB::raw('count(*) n'))->groupBy('status')->pluck('n', 'status')->all()) . PHP_EOL;
        echo '      crm_emails.status values: ' . json_encode($c->table('crm_emails')->select('status', DB::raw('count(*) n'))->groupBy('status')->pluck('n', 'status')->all()) . PHP_EOL;
        echo '      collation of the address columns: ' . json_encode(array_map(fn ($r) => $r->TABLE_NAME . '.' . $r->COLUMN_NAME . '=' . $r->COLLATION_NAME, $c->select("select TABLE_NAME, COLUMN_NAME, COLLATION_NAME from information_schema.COLUMNS where TABLE_SCHEMA = database() and ((TABLE_NAME = 'gtm_outreach_messages' and COLUMN_NAME = 'to_email') or (TABLE_NAME = 'gtm_contacts' and COLUMN_NAME = 'email') or (TABLE_NAME = 'crm_emails' and COLUMN_NAME = 'to_address'))"))) . PHP_EOL;
    }
    echo $failures ? 'FAILED: ' . implode(', ', $failures) . PHP_EOL : 'ALL PASS' . PHP_EOL;
    exit($failures ? 1 : 0);
}

if ($mode === 'oracle') {
    // an address that really was sent to, the moment just after its latest send, and the same question asked two ways
    $row = DB::table('crm_emails')->where('status', 'Sent')->whereNotNull('sent_at')->whereNotNull('to_address')->orderByDesc('sent_at')->first(['sub_institute_id', 'to_address', 'sent_at']);
    $gtm = DB::table('gtm_outreach_messages')->where('status', 'sent')->whereNotNull('sent_at')->whereNotNull('to_email')->orderByDesc('sent_at')->first(['sub_institute_id', 'to_email', 'sent_at']);
    $samples = array_filter([$row ? [(int) $row->sub_institute_id, (string) $row->to_address, (string) $row->sent_at] : null, $gtm ? [(int) $gtm->sub_institute_id, (string) $gtm->to_email, (string) $gtm->sent_at] : null]);
    if ($samples === []) {
        echo "SKIP: dev has no sent message in either table (sending is off), so there is no real row to count" . PHP_EOL;
        exit(0);
    }
    $limits = new OutreachLimits();
    foreach ($samples as [$tenant, $address, $sentAt]) {
        $now = CarbonImmutable::parse($sentAt, (string) config('app.timezone', 'UTC'))->addMinute();
        $since = $now->subDays(7)->format('Y-m-d H:i:s');
        $until = $now->format('Y-m-d H:i:s');
        $oracle = (int) DB::selectOne("select ((select count(*) from crm_emails where sub_institute_id = ? and status = 'Sent' and sent_at > ? and sent_at <= ? and lower(to_address) = lower(?)) + (select count(distinct m.id) from gtm_outreach_messages m left join gtm_contacts c on c.id = m.contact_id and c.sub_institute_id = m.sub_institute_id where m.sub_institute_id = ? and m.status = 'sent' and m.sent_at > ? and m.sent_at <= ? and (lower(m.to_email) = lower(?) or lower(c.email) = lower(?)))) as n", [$tenant, $since, $until, $address, $tenant, $since, $until, $address, $address])->n;
        $check("the reader counts what plain SQL counts for organisation $tenant at $until", $limits->sentInLastWeek($tenant, $address, $now), $oracle);
        echo "      (that count is $oracle)" . PHP_EOL;
    }
    echo $failures ? 'FAILED: ' . implode(', ', $failures) . PHP_EOL : 'ALL PASS' . PHP_EOL;
    exit($failures ? 1 : 0);
}

if ($mode === 'sentinel') {
    $tenant = (int) ($argv[2] ?? 0);
    if (in_array((string) config('database.connections.' . config('database.default') . '.host'), ['128.199.17.97'], true) || app()->environment('production')) {
        fwrite(STDERR, "refusing: the deployed database or production\n");
        exit(2);
    }
    $known = array_map('intval', (json_decode((string) @file_get_contents(__DIR__ . '/ms_sentinel_manifest.json'), true)['organisations'] ?? []));
    if ($tenant <= 0 || ! in_array($tenant, $known, true) || ! DB::table('school_setup')->where('id', $tenant)->where('SchoolName', 'like', 'MS TEST ORG %')->exists()) {
        fwrite(STDERR, "refusing: give the id of an organisation of ms_sentinel_seed.php\n");
        exit(2);
    }
    // the organisation's own clock decides "quiet"; the checks below assume the policy saved through the screen: weekly_per_contact 2, quiet 21:00 to 08:00
    $limits = new OutreachLimits();
    $policy = $limits->for($tenant);
    echo '      policy in force: ' . json_encode($policy) . PHP_EOL;
    $check('the saved policy has 2 a week and quiet 21:00-08:00', [$policy['weekly_per_contact'] ?? null, $policy['quiet_from'] ?? null, $policy['quiet_to'] ?? null], [2, '21:00', '08:00']);

    $columns = DB::select("select COLUMN_NAME, DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA from information_schema.COLUMNS where TABLE_SCHEMA = database() and TABLE_NAME = 'crm_emails'");
    $now = CarbonImmutable::now((string) config('app.timezone', 'UTC'));
    $make = function (string $address, string $sentAt) use ($columns, $tenant): void {
        $row = [];
        foreach ($columns as $col) {
            $name = $col->COLUMN_NAME;
            if (stripos((string) $col->EXTRA, 'auto_increment') !== false) {
                continue;
            }
            if ($col->IS_NULLABLE === 'NO' && $col->COLUMN_DEFAULT === null) {
                $row[$name] = in_array($col->DATA_TYPE, ['int', 'bigint', 'tinyint', 'smallint', 'decimal'], true) ? 0 : (in_array($col->DATA_TYPE, ['datetime', 'timestamp'], true) ? $sentAt : (in_array($col->DATA_TYPE, ['date'], true) ? substr($sentAt, 0, 10) : 'MS proof'));
            }
        }
        $row['sub_institute_id'] = $tenant;
        $row['to_address'] = $address;
        $row['status'] = 'Sent';
        $row['sent_at'] = $sentAt;
        DB::table('crm_emails')->insert($row);
    };
    $a = 'ms.proof.one@contacts.invalid';
    $b = 'ms.proof.two@contacts.invalid';
    $make($a, $now->subDays(1)->format('Y-m-d H:i:s'));
    $make($a, $now->subDays(3)->format('Y-m-d H:i:s'));
    $make($b, $now->subDays(2)->format('Y-m-d H:i:s'));
    $make($a, $now->subDays(9)->format('Y-m-d H:i:s'));   // older than 7 days: not counted

    $check('two sent in the last 7 days (the third, 9 days ago, is out)', $limits->sentInLastWeek($tenant, $a, $now), 2);
    $check('the address is matched without capitals and outer spaces', $limits->sentInLastWeek($tenant, '  MS.Proof.One@Contacts.invalid ', $now), 2);
    $check('another address has 1', $limits->sentInLastWeek($tenant, $b, $now), 1);
    $check('another organisation has none of them', $limits->sentInLastWeek($tenant + 1000000, $a, $now), 0);

    $tz = \App\Domain\MasterSetup\TenantClock::timezone($tenant);
    $day = $now->setTimezone($tz)->setTime(12, 0);
    $check('at noon the address with 2 in the week is refused for the contact cap', ($limits->refusal($tenant, $a, $day) ?? [])['code'] ?? null, 'contact_cap');
    $check('at noon the address with 1 is allowed', $limits->refusal($tenant, $b, $day), null);
    $check('at 22:00 even a fresh address is refused for the quiet hours', ($limits->refusal($tenant, 'fresh@contacts.invalid', $day->setTime(22, 0)) ?? [])['code'] ?? null, 'quiet_hours');
    $check('at 07:59 it is still quiet, at 08:00 it is not', [($limits->refusal($tenant, 'fresh@contacts.invalid', $day->setTime(7, 59)) ?? [])['code'] ?? null, $limits->refusal($tenant, 'fresh@contacts.invalid', $day->setTime(8, 0))], ['quiet_hours', null]);
    $check('a refusal says HTTP 429', ($limits->refusal($tenant, $a, $day) ?? [])['http'] ?? null, 429);
    echo '      refusal text: ' . json_encode($limits->refusal($tenant, $a, $day)['message'] ?? null) . PHP_EOL;
    echo $failures ? 'FAILED: ' . implode(', ', $failures) . PHP_EOL : 'ALL PASS' . PHP_EOL;
    exit($failures ? 1 : 0);
}

fwrite(STDERR, "usage: ms_outreach_check.php schema | oracle | sentinel <tenant>\n");
exit(2);
