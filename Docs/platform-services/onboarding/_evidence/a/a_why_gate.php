<?php
/** TRACK A diagnostic, READ-ONLY: for a person and a catalogue step the engine hides although the person holds the right, print the row chain and which row breaks it. */
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Domain\Onboarding\Catalogue\CatalogueRegistry;
use App\Models\tblmenumaster_g2gModel;
use App\Support\MenuRight;
use Illuminate\Support\Facades\DB;

$cases = [[67, 'organization.centers'], [67, 'competency.readiness'], [1362, 'competency.good_looks_like'], [6, 'organization.reporting_line']];
foreach ($cases as [$userId, $stepKey]) {
    $u = DB::table('tbluser')->where('id', $userId)->first(['id', 'sub_institute_id', 'user_profile_id']);
    $step = CatalogueRegistry::current()->step($stepKey);
    $tenant = (int) $u->sub_institute_id; $profile = (int) $u->user_profile_id;
    echo "\n== user $userId tenant $tenant profile $profile step $stepKey gate {$step->gate->right} on {$step->gate->link}\n";
    $rows = tblmenumaster_g2gModel::query()->where('access_link', $step->gate->link)->get(['id', 'parent_id', 'status', 'sub_institute_id', 'menu_name', 'deleted_at']);
    foreach ($rows as $row) {
        echo "  leaf row id={$row->id} status={$row->status} tenant-col=" . var_export($row->sub_institute_id, true) . " parent={$row->parent_id} deleted=" . var_export($row->deleted_at, true) . "\n";
        $cur = $row; $seen = [];
        while ($cur && !isset($seen[$cur->id])) {
            $seen[$cur->id] = true;
            $visible = tblmenumaster_g2gModel::query()->where('id', $cur->id)->visibleToTenant($tenant)->exists();
            $can = count(MenuRight::allowed($profile, $tenant, [(int) $cur->id], 'view')) > 0;
            echo sprintf("    chain: id=%-4s %-34s status=%s visibleToTenant=%s view=%s\n", $cur->id, $cur->menu_name, $cur->status, $visible ? 'yes' : 'NO', $can ? 'yes' : 'NO');
            if ((int) $cur->parent_id === 0) break;
            $cur = tblmenumaster_g2gModel::query()->where('id', $cur->parent_id)->first(['id', 'parent_id', 'status', 'sub_institute_id', 'menu_name', 'deleted_at']);
        }
    }
}
