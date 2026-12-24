<?php
/** LEAD probe, READ-ONLY, dev database. Which real profiles to copy rights from, which sentinel ranges are already taken. */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

echo "host: ", config('database.connections.' . config('database.default') . '.host'), " db: ", config('database.connections.' . config('database.default') . '.database'), "\n";
echo "taken sentinel-ish tenants (>=99000 and <1000000): ";
echo json_encode(DB::table('school_setup')->where('id', '>=', 99000)->where('id', '<', 1000000)->pluck('id')->all()), "\n";
echo "max school_setup id: ", DB::table('school_setup')->max('id'), "\n";

echo "\n== best standard profile per role_key (most can_view rows), non-sentinel ==\n";
$rows = DB::table('tbluserprofilemaster as p')
    ->leftJoin('tblgroupwise_rights_g2g as r', function ($j) { $j->on('r.profile_id', '=', 'p.id')->where('r.can_view', 1); })
    ->whereNotNull('p.role_key')->where('p.sub_institute_id', '<', 99000)
    ->groupBy('p.id', 'p.role_key', 'p.sub_institute_id', 'p.name')
    ->selectRaw('p.id, p.role_key, p.sub_institute_id as tenant, p.name, count(r.id) as views')
    ->orderByDesc('views')->get();
$best = [];
foreach ($rows as $r) { if (!isset($best[$r->role_key])) { $best[$r->role_key] = $r; } }
foreach ($best as $k => $r) { echo str_pad($k, 20), " profile ", $r->id, " tenant ", $r->tenant, " views ", $r->views, " (", $r->name, ")\n"; }

echo "\n== CRM menu rows (status 1) ==\n";
foreach (DB::table('tblmenumaster_g2g')->where('status', 1)->where('access_link', 'like', '/module/crm/%')->orderBy('id')->limit(40)->get(['id', 'menu_name', 'access_link']) as $m) { echo $m->id, " ", $m->menu_name, " => ", $m->access_link, "\n"; }

echo "\n== sidebar endpoint route ==\n";
