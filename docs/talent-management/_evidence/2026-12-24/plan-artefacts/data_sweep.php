<?php
/*
 * TALENT DATA-QUALITY SWEEP (plan, phase P1; 24 Dec 2026). READ ONLY: a READ ONLY transaction, SELECT COUNT(*) only, a time limit per statement. It prints COUNTS, never a row, a name or an e-mail.
 * It asks the questions the September audit and the plan raised: hires with nothing behind them, accepted offers whose employee is missing, journeys that point nowhere, ids that are text,
 * placeholder rows, duplicates.
 *
 *   php data_sweep.php <mysql|live>        (NO e2e env: the repository's own .env; `mysql` is dev 202.47.117.220, `live` is db3 128.199.17.97)
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$name = $argv[1] ?? '';
if (!in_array($name, ['mysql', 'live'], true)) {
    fwrite(STDERR, "usage: php data_sweep.php <mysql|live>\n");
    exit(2);
}
$cfg = config("database.connections.$name");
$db = DB::connection($name);
echo "host {$cfg['host']}:{$cfg['port']}, database {$cfg['database']}, server " . $db->selectOne('select version() as v')->v . "\n";
$db->statement('SET SESSION max_statement_time = 30');
$db->unprepared('START TRANSACTION READ ONLY');

$A = 'talent_job_applications';
$checks = [
    '1. HIRES' => null,
    'applications with status Hired (not deleted)' => "SELECT COUNT(*) AS n FROM $A a WHERE a.deleted_at IS NULL AND a.status = 'Hired'",
    '  ... with an ACCEPTED offer behind them' => "SELECT COUNT(DISTINCT a.id) AS n FROM $A a JOIN talent_offer_acceptances o ON o.application_id = a.id AND o.deleted_at IS NULL AND o.decision = 'accepted' WHERE a.deleted_at IS NULL AND a.status = 'Hired'",
    '  ... with an employee that exists (accepted_employee_id in tbluser)' => "SELECT COUNT(DISTINCT a.id) AS n FROM $A a JOIN talent_offer_acceptances o ON o.application_id = a.id AND o.deleted_at IS NULL AND o.decision = 'accepted' JOIN tbluser u ON u.id = o.accepted_employee_id WHERE a.deleted_at IS NULL AND a.status = 'Hired'",
    '  ... with an onboarding journey' => "SELECT COUNT(DISTINCT a.id) AS n FROM $A a JOIN talent_onboarding_journeys j ON j.application_id = a.id AND j.deleted_at IS NULL WHERE a.deleted_at IS NULL AND a.status = 'Hired'",
    '  ... with NO accepted offer (the legacy hires the owner kept as they are, D6)' => "SELECT COUNT(*) AS n FROM $A a WHERE a.deleted_at IS NULL AND a.status = 'Hired' AND NOT EXISTS (SELECT 1 FROM talent_offer_acceptances o WHERE o.application_id = a.id AND o.deleted_at IS NULL AND o.decision = 'accepted')",
    '2. ACCEPTED OFFERS' => null,
    'accepted acceptances (not deleted)' => "SELECT COUNT(*) AS n FROM talent_offer_acceptances o WHERE o.deleted_at IS NULL AND o.decision = 'accepted'",
    '  ... whose employee id is empty or missing from tbluser' => "SELECT COUNT(*) AS n FROM talent_offer_acceptances o LEFT JOIN tbluser u ON u.id = o.accepted_employee_id WHERE o.deleted_at IS NULL AND o.decision = 'accepted' AND u.id IS NULL",
    '  ... whose application is deleted or missing' => "SELECT COUNT(*) AS n FROM talent_offer_acceptances o LEFT JOIN $A a ON a.id = o.application_id AND a.deleted_at IS NULL WHERE o.deleted_at IS NULL AND o.decision = 'accepted' AND a.id IS NULL",
    '  ... without any onboarding journey' => "SELECT COUNT(*) AS n FROM talent_offer_acceptances o WHERE o.deleted_at IS NULL AND o.decision = 'accepted' AND NOT EXISTS (SELECT 1 FROM talent_onboarding_journeys j WHERE j.deleted_at IS NULL AND (j.offer_id = o.offer_id OR j.application_id = o.application_id))",
    '3. ONBOARDING JOURNEYS' => null,
    'journeys (not deleted)' => 'SELECT COUNT(*) AS n FROM talent_onboarding_journeys j WHERE j.deleted_at IS NULL',
    '  ... with no employee (employee_id empty)' => 'SELECT COUNT(*) AS n FROM talent_onboarding_journeys j WHERE j.deleted_at IS NULL AND (j.employee_id IS NULL OR j.employee_id = 0)',
    '  ... whose employee is missing from tbluser' => 'SELECT COUNT(*) AS n FROM talent_onboarding_journeys j LEFT JOIN tbluser u ON u.id = j.employee_id WHERE j.deleted_at IS NULL AND j.employee_id > 0 AND u.id IS NULL',
    '  ... naming an offer that does not exist' => 'SELECT COUNT(*) AS n FROM talent_onboarding_journeys j LEFT JOIN talent_offers f ON f.id = j.offer_id WHERE j.deleted_at IS NULL AND j.offer_id > 0 AND f.id IS NULL',
    '  ... naming an application that does not exist' => "SELECT COUNT(*) AS n FROM talent_onboarding_journeys j LEFT JOIN $A a ON a.id = j.application_id WHERE j.deleted_at IS NULL AND j.application_id > 0 AND a.id IS NULL",
    '  employees with MORE THAN ONE journey (T-C23: no unique key)' => 'SELECT COUNT(*) AS n FROM (SELECT j.employee_id FROM talent_onboarding_journeys j WHERE j.deleted_at IS NULL AND j.employee_id > 0 GROUP BY j.employee_id HAVING COUNT(*) > 1) x',
    '  offers used by MORE THAN ONE journey' => 'SELECT COUNT(*) AS n FROM (SELECT j.offer_id FROM talent_onboarding_journeys j WHERE j.deleted_at IS NULL AND j.offer_id > 0 GROUP BY j.offer_id HAVING COUNT(*) > 1) x',
    '  ids that are TEXT in a journey (department, manager, buddy, employee)' => "SELECT COUNT(*) AS n FROM talent_onboarding_journeys j WHERE j.deleted_at IS NULL AND ((j.department_id IS NOT NULL AND CAST(j.department_id AS CHAR) NOT REGEXP '^[0-9]+$') OR (j.manager_id IS NOT NULL AND CAST(j.manager_id AS CHAR) NOT REGEXP '^[0-9]+$') OR (j.buddy_id IS NOT NULL AND CAST(j.buddy_id AS CHAR) NOT REGEXP '^[0-9]+$') OR (j.employee_id IS NOT NULL AND CAST(j.employee_id AS CHAR) NOT REGEXP '^[0-9]+$'))",
    '4. OFFERS' => null,
    'offers' => 'SELECT COUNT(*) AS n FROM talent_offers f',
    '  ... whose application is missing or deleted' => "SELECT COUNT(*) AS n FROM talent_offers f LEFT JOIN $A a ON a.id = f.application_id AND a.deleted_at IS NULL WHERE a.id IS NULL",
    '  ... for an application that is already Rejected or Hired (T-C7)' => "SELECT COUNT(*) AS n FROM talent_offers f JOIN $A a ON a.id = f.application_id AND a.deleted_at IS NULL WHERE a.status IN ('Rejected','Hired')",
    '  ... whose job posting is missing' => 'SELECT COUNT(*) AS n FROM talent_offers f LEFT JOIN talent_job_postings p ON p.id = f.job_id WHERE f.job_id > 0 AND p.id IS NULL',
    '5. APPLICATIONS AND CANDIDATES' => null,
    'applications (not deleted)' => "SELECT COUNT(*) AS n FROM $A a WHERE a.deleted_at IS NULL",
    '  ... without a candidate id (legacy rows)' => "SELECT COUNT(*) AS n FROM $A a WHERE a.deleted_at IS NULL AND (a.candidate_id IS NULL OR a.candidate_id = 0)",
    '  ... (applications) whose job posting is missing' => "SELECT COUNT(*) AS n FROM $A a LEFT JOIN talent_job_postings p ON p.id = a.job_id WHERE a.deleted_at IS NULL AND a.job_id > 0 AND p.id IS NULL",
    '  ... a duplicate of another (same candidate, same job)' => "SELECT COUNT(*) AS n FROM (SELECT a.candidate_id, a.job_id FROM $A a WHERE a.deleted_at IS NULL AND a.candidate_id > 0 GROUP BY a.candidate_id, a.job_id HAVING COUNT(*) > 1) x",
    '  ... with a PLACEHOLDER e-mail (example, invalid, test)' => "SELECT COUNT(*) AS n FROM $A a WHERE a.deleted_at IS NULL AND (a.email LIKE '%@example.%' OR a.email LIKE '%.invalid' OR a.email LIKE 'test%@%' OR a.email LIKE '%@test.%')",
    '  ... a status that is NOT in the vocabulary' => "SELECT COUNT(*) AS n FROM $A a WHERE a.deleted_at IS NULL AND a.status NOT IN ('Pending Review','Under Review','Shortlisted','Assessment','Interview Scheduled','Offered','Hired','Rejected','Completed')",
    'candidates (not deleted)' => 'SELECT COUNT(*) AS n FROM talent_candidates c WHERE c.deleted_at IS NULL',
    '  ... with a PLACEHOLDER e-mail' => "SELECT COUNT(*) AS n FROM talent_candidates c WHERE c.deleted_at IS NULL AND (c.email LIKE '%@example.%' OR c.email LIKE '%.invalid' OR c.email LIKE 'test%@%' OR c.email LIKE '%@test.%')",
    '  ... without the consent to retain' => 'SELECT COUNT(*) AS n FROM talent_candidates c WHERE c.deleted_at IS NULL AND (c.consent_to_retain IS NULL OR c.consent_to_retain = 0)',
    '6. OFFBOARDING' => null,
    'cases (not deleted)' => 'SELECT COUNT(*) AS n FROM talent_offboarding_cases o WHERE o.deleted_at IS NULL',
    '  ... (cases) whose employee is missing from tbluser' => 'SELECT COUNT(*) AS n FROM talent_offboarding_cases o LEFT JOIN tbluser u ON u.id = o.employee_id WHERE o.deleted_at IS NULL AND u.id IS NULL',
    '  ... open, for an employee who is already disabled (status 0)' => "SELECT COUNT(*) AS n FROM talent_offboarding_cases o JOIN tbluser u ON u.id = o.employee_id WHERE o.deleted_at IS NULL AND o.status NOT IN ('Completed','Closed','Withdrawn','Rejected') AND u.status = 0",
];

foreach ($checks as $label => $sql) {
    if ($sql === null) {
        echo "\n$label\n";
        continue;
    }
    try {
        printf("  %-110s %s\n", $label, $db->selectOne($sql)->n);
    } catch (Throwable $e) {
        printf("  %-110s n/a (%s)\n", $label, preg_replace('/\s+/', ' ', substr($e->getMessage(), 0, 90)));
    }
}
$db->unprepared('ROLLBACK');
