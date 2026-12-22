<?php
/**
 * Projects ONLY the sentinel organisations' events into g2g_audit_log (DEV), so the audit screen can be checked without draining other organisations' pending events.
 * `php artisan events:project` would deliver every pending event of every organisation; this calls the same AuditLogProjector for the events of 99001 and 99002 only.
 *
 *   php Docs/platform-services/roles-permissions/_evidence/rp_e2e_project.php
 */

require __DIR__ . '/../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Events\AuditLogProjector;
use Illuminate\Support\Facades\DB;

$projector = new AuditLogProjector();
$n = 0;

foreach (DB::table('g2g_event')->whereIn('sub_institute_id', [99001, 99002])->orderBy('id')->get() as $event) {
    $projector->project($event);
    $n++;
}

echo json_encode(['projected_events' => $n, 'audit_rows' => DB::table('g2g_audit_log')->whereIn('sub_institute_id', [99001, 99002])->count()]), "\n";
