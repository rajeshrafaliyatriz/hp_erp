<?php
// Track C. READ-ONLY (reads rights-matrix-by-role.jsonl, which c_rights_matrix.php made from dev, plus the catalogue; no database access).
// For every step: the right its gate needs, and for every role key of its audience (or every role when the audience is '*') how many dev profiles of that role hold that right on the gate row.
// A role of the audience with 0 profiles is marked ZERO: on dev, nobody of that role could see the step today (the audience is still relevant, the gate is the safety check).
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Onboarding\Catalogue\CatalogueRegistry;
use App\Support\RoleKey;

$byLink = [];
foreach (file(__DIR__ . '/rights-matrix-by-role.jsonl') as $line) {
    $row = json_decode($line, true);
    if ($row && $row['access_link'] !== null) {
        $byLink[$row['access_link']][] = $row;
    }
}

$index = ['view' => 1, 'add' => 2, 'edit' => 3];
$short = ['administrator' => 'adm', 'hr_manager' => 'hrm', 'hr_executive' => 'hre', 'department_head' => 'dep', 'reporting_manager' => 'rep', 'employee' => 'emp', 'recruiter' => 'rec', 'executive' => 'exe', 'auditor' => 'aud'];

foreach (CatalogueRegistry::default()->steps() as $key => $step) {
    $rows = $byLink[$step->gate->link] ?? [];
    $row = $rows[0] ?? null;
    $roles = $step->isForEveryone() ? RoleKey::ALL : $step->audience;
    $cells = [];

    foreach ($roles as $role) {
        $counts = $row['roles'][$role] ?? [0, 0, 0, 0];
        $have = $counts[$index[$step->gate->right]];
        $cells[] = sprintf('%s %d/%d%s', $short[$role], $have, $counts[0], ($have === 0 && ! $step->isForEveryone()) ? ' ZERO' : '');
    }

    printf("%-32s needs %-4s on menu %-4s | %s\n", $key, $step->gate->right, $row['menu_id'] ?? '?', implode('  ', $cells));
}
