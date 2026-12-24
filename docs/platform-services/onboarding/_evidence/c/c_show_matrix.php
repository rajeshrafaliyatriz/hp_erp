<?php
// Track C. Compact view of rights-matrix-by-role.jsonl for chosen menu ids: role => view/add/edit (of N profiles).
$ids = array_map('intval', array_slice($argv, 1));
$short = ['administrator'=>'adm','hr_manager'=>'hrm','hr_executive'=>'hre','department_head'=>'dep','reporting_manager'=>'rep','employee'=>'emp','recruiter'=>'rec','executive'=>'exe','auditor'=>'aud','(unresolved)'=>'unr'];
foreach (file(__DIR__.'/rights-matrix-by-role.jsonl') as $l) {
  $r = json_decode($l, true);
  if ($ids && !in_array($r['menu_id'], $ids, true)) continue;
  $cells = [];
  foreach ($short as $k=>$s) { $v = $r['roles'][$k] ?? [0,0,0,0]; $cells[] = sprintf('%s %d/%d/%d(%d)', $s, $v[1],$v[2],$v[3],$v[0]); }
  printf("%4d s%d %-48s %s\n", $r['menu_id'], $r['status'], substr($r['name'],0,48), implode('  ', $cells));
}
