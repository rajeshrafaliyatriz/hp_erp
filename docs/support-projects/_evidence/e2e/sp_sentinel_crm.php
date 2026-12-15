<?php
/**
 * CRM records for the sentinel organisations (run AFTER sp_sentinel_seed.php). Writes to the DEV database only.
 *
 *   php Docs/support-projects/_evidence/e2e/sp_sentinel_crm.php
 *
 * Customer organisations and tickets so that a Support Project has a customer to pick and tickets to link:
 *   99601 (A)  "Organisation A" and "Organisation B"; four tickets: one unassigned and open, one open and assigned to a_agent1, one for the second organisation, one closed
 *   99602 (B)  "Organisation B1" and one ticket
 *   99603 (C)  "Organisation C1" and one ticket
 * Ticket titles are the real kind of thing an implementation raises (taken from the Future Varsity onboarding): no personal data. Only the columns this host has are written.
 * Ids are appended to sp_sentinel_manifest.json (section "crm"). sp_sentinel_cleanup.php removes these rows with the rest of the sentinel data (every crm_* table carries sub_institute_id).
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

if (DB::connection()->getName() === 'live' || config('database.default') === 'live') {
    fwrite(STDERR, "refusing to run: this writes test records and belongs on dev only.\n");
    exit(2);
}
$manifestFile = __DIR__ . '/sp_sentinel_manifest.json';
$manifest = json_decode((string) @file_get_contents($manifestFile), true);
if (! is_array($manifest) || empty($manifest['users'])) {
    fwrite(STDERR, "run sp_sentinel_seed.php first (no manifest).\n");
    exit(3);
}
if (DB::table('crm_organizations')->whereIn('sub_institute_id', [99601, 99602, 99603])->exists()) {
    fwrite(STDERR, "refusing to run: CRM rows for the sentinel organisations already exist. Run sp_sentinel_cleanup.php and the seed again.\n");
    exit(3);
}

function put(string $table, array $row): int
{
    $columns = array_flip(Schema::getColumnListing($table));

    return (int) DB::table($table)->insertGetId(array_intersect_key($row, $columns));
}

$u = $manifest['users'];
$crm = ['organisations' => [], 'tickets' => []];

DB::transaction(function () use ($u, &$crm) {
    $org = function (int $tenant, string $key, string $name, int $by) use (&$crm) {
        $id = put('crm_organizations', ['account_no' => 'SP-' . $key, 'name' => $name, 'account_type' => 'Customer', 'industry' => 'Education', 'sub_institute_id' => $tenant, 'created_by' => $by, 'assigned_to' => $by, 'created_at' => now(), 'updated_at' => now()]);
        $crm['organisations'][$key] = $id;

        return $id;
    };
    $ticket = function (int $tenant, string $key, string $title, ?int $org, string $status, string $priority, ?int $assignee, int $by) use (&$crm) {
        $id = put('crm_tickets', ['ticket_no' => 'TKT-SP-' . $key, 'title' => $title, 'organization_id' => $org, 'status' => $status, 'priority' => $priority, 'severity' => 'Minor', 'category' => 'Implementation',
            'description' => 'Sentinel ticket for the Support Projects pass.', 'assigned_to' => $assignee, 'sub_institute_id' => $tenant, 'created_by' => $by, 'created_at' => now(), 'updated_at' => now()]);
        $crm['tickets'][$key] = $id;

        return $id;
    };

    $a = $org(99601, 'A', 'Organisation A', $u['a_admin']);
    $b = $org(99601, 'B', 'Organisation B', $u['a_admin']);
    $ticket(99601, 'A1', 'Branch switch says the delegate record is inconsistent', $a, 'Open', 'High', null, $u['a_admin']);
    $ticket(99601, 'A2', 'Placeholder e-mails need real values', $a, 'Open', 'Medium', $u['a_agent1'], $u['a_admin']);
    $ticket(99601, 'A3', 'Employee directory shows the wrong centre', $b, 'Open', 'Low', null, $u['a_admin']);
    $ticket(99601, 'A4', 'Welcome mail template needs the new logo', $a, 'Closed', 'Low', $u['a_agent2'], $u['a_admin']);

    $b1 = $org(99602, 'B1', 'Organisation B1', $u['b_admin']);
    $ticket(99602, 'B1', 'Reporting lines are missing after the import', $b1, 'Open', 'Medium', null, $u['b_admin']);

    $c1 = $org(99603, 'C1', 'Organisation C1', $u['c_admin']);
    $ticket(99603, 'C1', 'Roles for the new profiles are not applied', $c1, 'Open', 'High', null, $u['c_admin']);
});

$manifest['crm'] = $crm;
file_put_contents($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT));
echo json_encode(['status' => 'seeded', 'crm' => $crm]) . "\n";
