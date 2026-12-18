<?php
// Reads the cases B1's TypeScript edgeState produced and recomputes every one with the producer's DependencyScheduleRules (pure arithmetic: no database, no .env, no server).
// php diff-edgestate.php <cases.json>
require 'C:/Users/MILAN/Downloads/hp_erp/vendor/autoload.php';
require_once 'C:/Users/MILAN/Downloads/hp_erp/app/Services/TaskManagement/DependencyScheduleRules.php';

use App\Services\TaskManagement\DependencyScheduleRules as R;

$cases = json_decode(file_get_contents($argv[1]), true);
$bad = 0;
$byState = ['ok' => 0, 'violated' => 0, 'incomplete' => 0];
foreach ($cases as [$type, $lag, $ps, $pd, $ss, $sd, $tsState, $tsImplied]) {
    $state = R::state($type, $lag, $ps, $pd, $ss, $sd);
    $implied = R::schedule($type, $lag, $ps, $pd, $ss, $sd)['implied_date'];
    $byState[$state]++;
    if ($state !== $tsState || $implied !== $tsImplied) {
        $bad++;
        if ($bad <= 12) {
            echo "MISMATCH $type lag=$lag ps=" . json_encode($ps) . " pd=" . json_encode($pd) . " ss=" . json_encode($ss) . " sd=" . json_encode($sd) . " php=$state/" . json_encode($implied) . " ts=$tsState/" . json_encode($tsImplied) . "\n";
        }
    }
}
echo 'cases=' . count($cases) . ' mismatches=' . $bad . ' php_states=' . json_encode($byState) . "\n";
exit($bad === 0 ? 0 : 1);
