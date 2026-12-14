<?php
/**
 * READ-ONLY look at the state the browser/API pass changes (DEV, sentinel organisations 99001 / 99002 only). Prints JSON.
 *
 *   php Docs/platform-services/roles-permissions/_evidence/rp_e2e_check.php
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$manifest = json_decode(file_get_contents(__DIR__ . '/rp_e2e_manifest.json'), true);
$p = $manifest['profile_ids'];
$hidden = $manifest['hidden_menu_id'];

$rights = fn (int $profile, int $menu) => DB::table('tblgroupwise_rights_g2g')->where('profile_id', $profile)->where('menu_id', $menu)->get(['can_view', 'can_add', 'can_edit', 'can_delete'])->map(fn ($r) => (array) $r)->all();

echo json_encode([
    'hidden_menu_right_of_A_employee' => $rights($p['A_employee'], $hidden),
    'rights_rows_per_profile' => collect($p)->map(fn ($id) => DB::table('tblgroupwise_rights_g2g')->where('profile_id', $id)->count())->all(),
    'profiles_of_A_now' => DB::table('tbluserprofilemaster')->where('sub_institute_id', 99001)->orderBy('id')->get(['id', 'name', 'status', 'deleted_at', 'is_system', 'role_key'])->map(fn ($r) => (array) $r)->all(),
    'people_of_A_B' => DB::table('tbluser')->whereIn('sub_institute_id', [99001, 99002])->orderBy('id')->get(['id', 'sub_institute_id', 'user_profile_id', 'status', 'is_admin', 'deleted_at'])->map(fn ($r) => (array) $r)->all(),
    'rights_changed_events' => DB::table('g2g_event')->where('type', 'rights.changed')->whereIn('sub_institute_id', [99001, 99002])->orderBy('id')->get(['id', 'sub_institute_id', 'entity_id', 'actor_id', 'payload'])->map(function ($r) {
        $payload = json_decode($r->payload, true);

        return ['id' => $r->id, 'tenant' => $r->sub_institute_id, 'profile' => $r->entity_id, 'actor' => $r->actor_id, 'kind' => $payload['kind'] ?? null, 'granted' => $payload['granted_count'] ?? null, 'revoked' => $payload['revoked_count'] ?? null];
    })->all(),
    'audit_rows_visible_to_the_audit_screen' => DB::table('g2g_audit_log')->where('type', 'rights.changed')->whereIn('sub_institute_id', [99001, 99002])->count(),
], JSON_PRETTY_PRINT), "\n";
