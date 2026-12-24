<?php
// READ-ONLY, raw SQL only (no engine): why does the administrator of dev tenant 3 see no hrms SETUP steps?
use Illuminate\Support\Facades\DB;
$tenant = 3;
$user = DB::table('tbluser')->where('id', 6)->first(['id', 'user_profile_id']);
$profile = (int) $user->user_profile_id;
$rights = DB::table('tblgroupwise_rights_g2g')->where('profile_id', $profile)->get()->groupBy('menu_id');
$show = function ($menuId) use ($rights, $tenant) {
    $rows = $rights->get($menuId);
    if (! $rows) return 'no-rights-row';
    $r = $rows->first(fn ($x) => (string) $x->sub_institute_id === (string) $tenant) ?? $rows->first();
    return sprintf('v%d a%d e%d(%s)', $r->can_view, $r->can_add, $r->can_edit, $r->sub_institute_id ?? 'NULL');
};
foreach (['/module/hrit-solutions/leave-management/leave-configuration', '/module/organizational-management/organization-setup/shift-master', '/module/hrit-solutions/payroll-management/payroll-type', '/module/hrit-solutions/payroll-management/salary-structure', '/module/organizational-management/organization-setup/centers'] as $link) {
    $row = DB::table('tblmenumaster_g2g')->where('access_link', $link)->whereNull('deleted_at')->first(['id', 'parent_id', 'status', 'sub_institute_id']);
    $line = $link . ' row=' . $row->id . ' ' . $show($row->id);
    $cur = $row;
    while ($cur && (int) $cur->parent_id !== 0) {
        $cur = DB::table('tblmenumaster_g2g')->where('id', $cur->parent_id)->first(['id', 'parent_id', 'status', 'sub_institute_id', 'menu_name']);
        $line .= ' > ' . ($cur ? $cur->id . '[st' . $cur->status . ' tenants=' . ($cur->sub_institute_id ?? 'NULL') . '] ' . $show($cur->id) : 'MISSING');
    }
    echo $line, "\n";
}
echo "profile=$profile\n";
