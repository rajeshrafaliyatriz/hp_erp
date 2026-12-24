<?php
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
use App\Support\RoleKey;
$rows = DB::table('tbluser as u')->join('tbluserprofilemaster as p', 'p.id', '=', 'u.user_profile_id')
  ->where('u.status', 1)->whereNull('u.deleted_at')->whereNull('u.group_home_user_id')
  ->groupBy('u.sub_institute_id', 'p.id', 'p.role_key', 'p.name')
  ->selectRaw('u.sub_institute_id t, p.id pid, p.role_key, p.name, count(*) n, min(u.id) first_user')->get();
$by = [];
foreach ($rows as $r) { $k = RoleKey::fromProfile($r) ?? 'NONE'; $by[$k][] = "t{$r->t}/p{$r->pid}({$r->n}) first=u{$r->first_user}"; }
foreach ($by as $k => $list) { echo str_pad($k, 20), count($list), " profile-tenants: ", implode('; ', array_slice($list, 0, 14)), "\n"; }
echo "\nusers with profile 0 / missing profile: ", DB::table('tbluser')->where('status', 1)->whereNull('deleted_at')->where(fn($q) => $q->whereNull('user_profile_id')->orWhere('user_profile_id', 0))->count(), "\n";
echo "sentinel B 99703 users: ", json_encode(DB::table('tbluser as u')->leftJoin('tbluserprofilemaster as p','p.id','=','u.user_profile_id')->where('u.sub_institute_id', 99703)->get(['u.id','u.user_name','u.user_profile_id','p.name','p.role_key'])->all()), "\n";
echo "tenants with rights rows count by tenant 6 profile 40: ", DB::table('tblgroupwise_rights_g2g')->where('profile_id', 40)->count(), "\n";
echo "profiles with zero view rights among profiles with active users: ";
$z = DB::table('tbluserprofilemaster as p')->join('tbluser as u', 'u.user_profile_id', '=', 'p.id')->leftJoin('tblgroupwise_rights_g2g as r', function($j){ $j->on('r.profile_id','=','p.id')->where('r.can_view',1); })
  ->where('u.status',1)->whereNull('u.deleted_at')->groupBy('p.id','p.sub_institute_id','p.name','p.role_key')->havingRaw('count(r.id)=0')->selectRaw('p.id,p.sub_institute_id t,p.name,p.role_key,count(distinct u.id) users')->get();
echo json_encode($z->all()), "\n";
