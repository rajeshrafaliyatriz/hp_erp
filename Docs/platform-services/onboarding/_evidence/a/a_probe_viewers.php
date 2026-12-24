<?php
/** TRACK A probe, READ-ONLY, dev database: which tenants, profiles and people exist to characterise the dashboard checklist with. */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
use App\Support\RoleKey;

echo "host: ", config('database.connections.' . config('database.default') . '.host'), " db: ", config('database.connections.' . config('database.default') . '.database'), "\n";
echo "marker column: ", var_export(\App\Services\Group\GroupDelegates::markerColumnExists(), true), "\n";
echo "sentinel orgs: ", json_encode(DB::table('school_setup')->where('SchoolName', 'like', 'ONB TEST ORG%')->get(['id', 'SchoolName'])->all()), "\n";
foreach ([1, 3, 6, 14] as $t) {
    echo "\n== tenant $t: ", DB::table('school_setup')->where('id', $t)->value('SchoolName'), "\n";
    foreach (DB::table('tbluserprofilemaster')->where('sub_institute_id', $t)->get(['id', 'name', 'role_key', 'deleted_at']) as $p) {
        $users = DB::table('tbluser')->where('sub_institute_id', $t)->where('user_profile_id', $p->id)->where('status', 1)->whereNull('deleted_at')->count();
        $views = DB::table('tblgroupwise_rights_g2g')->where('profile_id', $p->id)->where('can_view', 1)->count();
        echo sprintf("  profile %-4s %-28s key=%-18s resolved=%-18s users(active)=%-4s view-rights=%s%s\n", $p->id, $p->name, $p->role_key ?? 'NULL', RoleKey::fromProfile($p) ?? 'NULL', $users, $views, $p->deleted_at ? ' DELETED' : '');
    }
}
