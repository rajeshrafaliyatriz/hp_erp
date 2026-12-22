<?php
// READ-ONLY: which tables the queries of one People page and one overview go to, on the dev database.
use App\Domain\Onboarding\OnboardingService;
use App\Domain\Onboarding\Viewer;
use Illuminate\Support\Facades\DB;

$tenant = 3;
$admin = DB::table('tbluser')->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->where('user_profile_id', '>', 0)->orderBy('id')->first();
$viewer = new Viewer($tenant, (int) $admin->id, (int) $admin->user_profile_id, \App\Support\RoleKey::forProfileId((int) $admin->user_profile_id));
$service = new OnboardingService();
$service->overview($viewer); // warm caches
foreach (['overview' => fn () => $service->overview($viewer), 'people' => fn () => $service->people($viewer)] as $name => $run) {
    DB::flushQueryLog();
    DB::enableQueryLog();
    $run();
    $log = DB::getQueryLog();
    DB::disableQueryLog();
    $by = [];
    foreach ($log as $q) {
        preg_match('/(?:from|into|update)\s+[`"]?([a-z0-9_]+)[`"]?/i', $q['query'], $m);
        $by[$m[1] ?? '?'] = ($by[$m[1] ?? '?'] ?? 0) + 1;
    }
    arsort($by);
    echo $name, ' total=', count($log), ' ', json_encode($by), "\n";
}
$profiles = DB::table('tbluser')->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->whereNull('group_home_user_id')->orderBy('first_name')->orderBy('last_name')->orderBy('id')->limit(50)->pluck('user_profile_id')->unique()->count();
echo "distinct profiles on page 1: $profiles\n";
