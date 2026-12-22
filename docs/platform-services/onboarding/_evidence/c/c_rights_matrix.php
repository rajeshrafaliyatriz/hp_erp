<?php
// Track C. READ-ONLY. For every nine role key (App\Support\RoleKey) and every status-0/1 menu row:
// how many dev profiles of that role hold view / add / edit, by the same precedence as MenuRight::can (stamped row wins, then group flag + individual right).
// Output: JSON lines  {menu_id, access_link, status, per_role: {role: [profiles, view, add, edit]}}
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
use App\Support\RoleKey;

$profiles = DB::table('tbluserprofilemaster')->whereNull('deleted_at')->get(['id','name','role_key','sub_institute_id']);
$role = [];  // profile id => role key
foreach ($profiles as $p) { $role[$p->id] = RoleKey::fromProfile($p) ?? '(unresolved)'; }
$tenantOf = $profiles->pluck('sub_institute_id','id')->all();
$byRole = [];
foreach ($role as $pid => $rk) { $byRole[$rk][] = $pid; }

$menus = DB::table('tblmenumaster_g2g')->whereNull('deleted_at')->get(['id','access_link','status','menu_name']);
$rights = DB::table('tblgroupwise_rights_g2g')->get()->groupBy(fn($r) => $r->menu_id.'|'.$r->profile_id);

function permits($row, $action) {
  if (!$row) return false;
  $ind = $row->{'right_'.$action} ?? null; $grp = (int)($row->{'can_'.$action} ?? 0) === 1;
  if ($ind === 'deny') return false; if (!$grp) return false; return true;
}
$only = $argv[1] ?? null;
foreach ($menus as $m) {
  if ($only && !str_contains($m->access_link ?? '', $only)) continue;
  $out = [];
  foreach ($byRole as $rk => $pids) {
    $v=$a=$e=0;
    foreach ($pids as $pid) {
      $rows = $rights->get($m->id.'|'.$pid);
      if (!$rows) continue;
      $row = $rows->first(fn($c) => (string)$c->sub_institute_id === (string)$tenantOf[$pid]) ?? $rows->first();
      if (permits($row,'view')) $v++; if (permits($row,'add')) $a++; if (permits($row,'edit')) $e++;
    }
    $out[$rk] = [count($pids),$v,$a,$e];
  }
  echo json_encode(['menu_id'=>$m->id,'access_link'=>$m->access_link,'status'=>$m->status,'name'=>$m->menu_name,'roles'=>$out], JSON_UNESCAPED_SLASHES), "\n";
}
