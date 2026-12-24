<?php
/*
 * READ ONLY. The facts the cold reviewer of the Talent closure run (24 Dec 2026) asked for, as COUNTS (no names, no addresses, no ids of people):
 *   php cr1_facts.php <mysql|live>        (mysql = dev 202.47.117.220, live = 128.199.17.97). Only SELECT. Run it in a shell WITHOUT the local-clone environment.
 * S1 half-deleted postings left by the old delete; S2 requisitions with a Hired label and no accepted answer behind it; S3 panels naming a person who is deleted or not enabled;
 * S4 the values of tbluser.status; S5 duplicate live journeys for one employee; S6 how often a hire would notify nobody; S7 the backlog the first events:react would see;
 * S8 candidates whose e-mail address belongs to a deleted employee (a re-hire would meet the unique key).
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$name = $argv[1] ?? '';
if (!in_array($name, ['mysql', 'live'], true)) {
    fwrite(STDERR, "usage: php cr1_facts.php <mysql|live>\n");
    exit(2);
}
$cfg = config("database.connections.$name");
echo "connection $name -> host {$cfg['host']}:{$cfg['port']}, database {$cfg['database']}\n";
$db = DB::connection($name);
echo 'server: ' . $db->selectOne('select version() as v')->v . "\n";

function show(string $label, $value): void
{
    echo str_pad($label, 92) . ' ' . (is_scalar($value) || $value === null ? var_export($value, true) : json_encode($value)) . "\n";
}

// S1
$s1 = $db->select("SELECT p.id, SUM(a.deleted_at IS NOT NULL) AS deleted_apps, SUM(o.status = 'sent') AS sent_offers FROM talent_job_postings p JOIN talent_job_applications a ON a.job_id = p.id LEFT JOIN talent_offers o ON o.application_id = a.id WHERE p.deleted_at IS NULL GROUP BY p.id HAVING deleted_apps > 0");
show('S1 live postings that have deleted applications (half-deleted by the old delete)', count($s1));
show('S1   of them with at least one SENT offer', count(array_filter($s1, fn ($r) => (int) $r->sent_offers > 0)));

// S2
$s2 = $db->select("SELECT a.job_id, COUNT(*) AS hired_labels, SUM(EXISTS (SELECT 1 FROM talent_offer_acceptances x WHERE x.application_id = a.id AND x.decision = 'accepted' AND x.deleted_at IS NULL)) AS with_accepted FROM talent_job_applications a JOIN talent_job_postings p ON p.id = a.job_id WHERE p.deleted_at IS NULL AND LOWER(a.status) = 'hired' GROUP BY a.job_id");
show('S2 live postings with a Hired label', count($s2));
show('S2   of them with NO accepted answer behind any Hired label (could never be deleted)', count(array_filter($s2, fn ($r) => (int) $r->with_accepted === 0)));

// S3
$gone = $db->table('tbluser')->where(fn ($q) => $q->whereNotNull('deleted_at')->orWhere('status', '<>', 1)->orWhereNull('status'))->pluck('id')->flip()->all();
$panels = $db->table('talent_interview_panel')->whereNull('deleted_at')->get(['id', 'available_interviewers']);
$naming = 0;
foreach ($panels as $panel) {
    $ids = json_decode((string) $panel->available_interviewers, true);
    $ids = is_array($ids) ? $ids : array_filter(array_map('trim', explode(',', (string) $panel->available_interviewers)));
    foreach ($ids as $id) {
        if (is_numeric($id) && isset($gone[(int) $id])) {
            $naming++;
            break;
        }
    }
}
show('S3 live panels', $panels->count());
show('S3   of them naming somebody who is deleted or not enabled (the new check refuses to schedule with them)', $naming);
show('S3 deleted people whose status is still 1 (the picker lists them), per organisation', $db->table('tbluser')->whereNotNull('deleted_at')->where('status', 1)->selectRaw('sub_institute_id, count(*) n')->groupBy('sub_institute_id')->pluck('n', 'sub_institute_id')->all());

// S4
show('S4 tbluser.status values', $db->table('tbluser')->selectRaw('status, count(*) n')->groupBy('status')->pluck('n', 'status')->all());

// S5
$s5 = $db->select('SELECT sub_institute_id, employee_id, COUNT(*) AS n FROM talent_onboarding_journeys WHERE deleted_at IS NULL AND employee_id IS NOT NULL GROUP BY sub_institute_id, employee_id HAVING n > 1');
show('S5 employees with more than one live onboarding journey', count($s5));

// S6
$apps = $db->selectOne('SELECT COUNT(*) AS applications, SUM(recruiter_id IS NULL) AS no_recruiter FROM talent_job_applications WHERE deleted_at IS NULL');
show('S6 live applications / without a recruiter', [(int) $apps->applications, (int) $apps->no_recruiter]);
$hires = $db->selectOne("SELECT COUNT(*) AS hires, SUM(u.reporting_manager_id IS NULL) AS no_manager FROM talent_offer_acceptances x JOIN tbluser u ON u.id = x.accepted_employee_id WHERE x.decision = 'accepted' AND x.deleted_at IS NULL");
show('S6 accepted hires / whose employee has no reporting manager', [(int) $hires->hires, (int) $hires->no_manager]);

// S7
show('S7 events of the last 7 days the first events:react would meet (by type)', $db->table('g2g_event')->whereIn('type', ['employee.hired', 'performance.self_review_sent'])->whereRaw('occurred_at >= NOW() - INTERVAL 7 DAY')->selectRaw('type, count(*) n')->groupBy('type')->pluck('n', 'type')->all());
show('S7 the same events EVER recorded (by type)', $db->table('g2g_event')->whereIn('type', ['employee.hired', 'performance.self_review_sent'])->selectRaw('type, count(*) n')->groupBy('type')->pluck('n', 'type')->all());

// S8
$s8 = $db->selectOne('SELECT COUNT(*) AS n FROM tbluser u JOIN talent_job_applications a ON a.email = u.email AND a.sub_institute_id = u.sub_institute_id WHERE u.deleted_at IS NOT NULL AND a.deleted_at IS NULL');
show('S8 live applications whose e-mail address belongs to a DELETED employee', (int) $s8->n);
