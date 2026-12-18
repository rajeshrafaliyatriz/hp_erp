<?php
/** READ-ONLY read-back of a menu row (generic): php menu_row_verify.php <mysql|live> </access/link> <migration name fragment> */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;
$c = $argv[1] ?? 'live';
$link = $argv[2] ?? '/platform-services/my-workflows';
$fragment = $argv[3] ?? 'my_workflows';
$db = DB::connection($c);
$db->statement('SET SESSION TRANSACTION READ ONLY');
echo "== $c " . gmdate('Y-m-d H:i:s') . " UTC\n";
$row = $db->table('tblmenumaster_g2g')->where('access_link', $link)->get(['id', 'menu_name', 'parent_id', 'level', 'status', 'sort_order', 'sub_institute_id']);
echo 'menu rows for the link: ' . json_encode($row) . "\n";
$id = $row->first()->id ?? null;
if ($id) {
    $grants = $db->table('tblgroupwise_rights_g2g')->where('menu_id', $id)->get();
    $admins = $db->table('tbluserprofilemaster')->get(['id', 'sub_institute_id', 'role_key', 'name'])->filter(fn ($p) => RoleKey::fromProfile($p) === 'administrator')->pluck('id')->all();
    $nonAdmin = $grants->filter(fn ($g) => ! in_array((int) $g->profile_id, array_map('intval', $admins), true))->count();
    echo 'rights rows: ' . $grants->count() . ', administrator profiles on the server: ' . count($admins) . ', rows held by a non-administrator: ' . $nonAdmin . ', duplicate profile pairs: ' . ($grants->count() - $grants->pluck('profile_id')->unique()->count()) . "\n";
    echo 'every row holds view/add/edit/delete: ' . json_encode($grants->every(fn ($g) => $g->can_view == 1 && $g->can_add == 1 && $g->can_edit == 1 && $g->can_delete == 1)) . "\n";
}
echo 'migrations table: ' . json_encode($db->table('migrations')->where('migration', 'like', '%' . $fragment . '%')->get(['migration', 'batch'])->all()) . "\n";
echo 'total menu rows ' . $db->table('tblmenumaster_g2g')->count() . ', total rights rows ' . $db->table('tblgroupwise_rights_g2g')->count() . "\n";
