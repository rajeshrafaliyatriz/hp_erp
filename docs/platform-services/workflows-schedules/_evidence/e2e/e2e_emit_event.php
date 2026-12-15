<?php
/**
 * Records ONE real event through the product's own EventRecorder for a sentinel organisation (DEV), exactly as the HR code does when a person is hired.
 *
 *   php e2e_emit_event.php employee.hired <tenant 99201|99202> <user_id the event is about>
 *
 * Only the sentinel organisations are accepted. The payload is the one EmployeeFactory records (email, department_id, jobrole_id); the entity is the person.
 */

require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Events\EventRecorder;
use Illuminate\Support\Facades\DB;

[$type, $tenant, $userId] = [$argv[1] ?? '', (int) ($argv[2] ?? 0), (int) ($argv[3] ?? 0)];
if ($type !== 'employee.hired' || ! in_array($tenant, [99201, 99202], true) || $userId <= 0) {
    fwrite(STDERR, "usage: php e2e_emit_event.php employee.hired <99201|99202> <user_id>\n");
    exit(2);
}
if (! DB::table('tbluser')->where('id', $userId)->where('sub_institute_id', $tenant)->exists()) {
    fwrite(STDERR, "that person is not in that sentinel organisation\n");
    exit(3);
}

$id = app(EventRecorder::class)->record('employee.hired', $tenant, 'employee', $userId, null, ['email' => 'wf_e2e@wf-test.invalid', 'department_id' => null, 'jobrole_id' => null]);
echo json_encode(['event_id' => $id, 'type' => $type, 'tenant' => $tenant, 'about' => $userId]), "\n";
