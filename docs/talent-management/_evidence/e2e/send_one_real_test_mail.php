<?php
/*
 * LOCAL CLONE ONLY (refuses anything else). Sends exactly ONE real e-mail, through the REAL bulk e-mail path of the Talent module (BulkApplicationController::sendEmail -> BulkApplicationService
 * -> MailSender -> the company's own smtp.gmail.com profile of organisation 6), to the OWNER'S OWN ADDRESS and to nobody else. 23 Dec 2026, on the owner's explicit word in chat:
 * "Gmail thi sachi delivery mate 1 test mail tamara j address par moklu? : milanbaldaniya29@gmail.com".
 *
 *   COMM_FLOOR=enforce COMM_TEST_ALLOWLIST_EMAIL=milanbaldaniya29@gmail.com php send_one_real_test_mail.php           (with e2e_env.sh sourced)
 *
 * Locks, all checked BEFORE anything is opened: the database is the local clone; the Communication floor is enforcing and its allow-list is EXACTLY the owner's address (so that even a
 * bug could not mail anybody else); the batch holds ONE application and its address is the owner's. The organisation's gate is opened for the length of this one call and closed again
 * in `finally`, the token made for the call is deleted, and the synthetic application is removed afterwards. It makes ONE attempt: it never retries, and it stops after one answer.
 * Prints no password and no address other than the owner's own.
 *
 * RESULT of the one attempt, 23 Dec 2026 evening: `failed`. The Laravel log says `DecryptException: The payload is invalid`: the clone cannot decrypt the profile password it copied from dev
 * (its APP_KEY is not the server's), so the application never opened a connection to Google and nothing left this computer. A real Gmail delivery cannot be proved from the clone; it has
 * to be sent on a server that holds the right key (the deployed screen). The script is kept as the record of the attempt; it was run ONCE and must not be run again.
 */
chdir(dirname(__DIR__, 4));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Http\Controllers\talent\BulkApplicationController;
use App\Models\auth\tbluserModel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

const OWNER = 'milanbaldaniya29@gmail.com';
const TENANT = 6;
const ADMIN = 28;

$stop = function (string $why) {
    fwrite(STDERR, "REFUSED: $why\n");
    exit(2);
};

if (config('database.connections.mysql.host') !== '127.0.0.1' || (string) config('database.connections.mysql.port') !== '3307') {
    $stop('not the local clone');
}
if (env('COMM_FLOOR') !== 'enforce') {
    $stop('the Communication floor is not enforcing (COMM_FLOOR=enforce)');
}
if (env('COMM_TEST_ALLOWLIST_EMAIL') !== OWNER) {
    $stop('the allow-list must be exactly the owner\'s address and nothing else');
}
if ((int) DB::table('school_setup')->where('id', TENANT)->value('outbound_email_enabled') !== 0) {
    $stop('the organisation gate is not closed before the run');
}

// the ONE recipient: a synthetic application that holds the owner's own address (a copy of an existing test row, with a name that reads well in a letter)
$template = DB::table('talent_job_applications')->where('sub_institute_id', TENANT)->where('email', OWNER)->orderBy('id')->first();
if (!$template) {
    $stop('no application of the organisation holds the owner\'s address to copy');
}
$row = (array) $template;
unset($row['id']);
$row = array_merge($row, [
    'first_name' => 'Milan', 'middle_name' => null, 'last_name' => 'Baldaniya (test mail)', 'status' => 'Applied', 'email' => OWNER,
    'created_at' => now(), 'updated_at' => now(), 'deleted_at' => null, 'recruiter_id' => null, 'candidate_id' => null,
]);
$applicationId = (int) DB::table('talent_job_applications')->insertGetId($row);
$batch = (string) Str::uuid();
$token = tbluserModel::findOrFail(ADMIN)->createToken('real-mail-test-2026-12-23');

$subject = 'A test message from G2G Talent: {company_name}';
$body = "Hello {candidate_name},\n\nThis is ONE test message from the Talent module's bulk e-mail, sent on 23 December 2026 through the company's own mail settings, to check that e-mail from the system reaches a real inbox.\n\nThe position on this test record reads: {position}.\n\nNothing needs to be done. You can delete this message.\n";

$count = DB::table('talent_job_applications')->where('id', $applicationId)->where('email', OWNER)->count();
if ($count !== 1) {
    $stop('the batch is not exactly one application with the owner\'s address');
}

echo "locks checked: clone, floor enforcing, allow-list = the owner's address only, one recipient (application $applicationId), gate closed\n";

$answer = null;
try {
    DB::table('school_setup')->where('id', TENANT)->update(['outbound_email_enabled' => 1]);
    echo "gate opened for this one call\n";
    $request = Request::create('/api/talent/applications/bulk/email', 'POST', ['application_ids' => [$applicationId], 'subject' => $subject, 'body' => $body, 'batch_id' => $batch]);
    $request->headers->set('Accept', 'application/json');
    $request->headers->set('Authorization', 'Bearer ' . $token->plainTextToken);
    $response = app(BulkApplicationController::class)->sendEmail($request);
    $answer = ['status' => $response->getStatusCode(), 'json' => json_decode($response->getContent(), true)];
} finally {
    DB::table('school_setup')->where('id', TENANT)->update(['outbound_email_enabled' => 0]);
    $token->accessToken->delete();
    echo 'gate closed again: ', DB::table('school_setup')->where('id', TENANT)->value('outbound_email_enabled') === 0 || (int) DB::table('school_setup')->where('id', TENANT)->value('outbound_email_enabled') === 0 ? 'yes' : 'NO', "; token deleted\n";
}

echo 'HTTP status of the answer: ', $answer['status'], "\n";
echo 'message: ', $answer['json']['message'] ?? '?', "\n";
$data = $answer['json']['data'] ?? [];
echo 'mail_open: ', var_export($data['mail_open'] ?? null, true), ' | counts: ', json_encode($data['counts'] ?? null), "\n";
foreach (($data['results'] ?? []) as $r) {
    echo '  result: ', $r['name'] ?? '?', ' => ', $r['result'] ?? '?', ' | reason: ', var_export($r['reason'] ?? null, true), "\n";
}

echo "log rows of this batch (talent_candidate_messages):\n";
foreach (DB::table('talent_candidate_messages')->where('application_id', $applicationId)->get() as $m) {
    $a = (array) $m;
    echo '  ', json_encode(array_intersect_key($a, array_flip(['id', 'application_id', 'subject', 'result', 'reason', 'sent_at', 'batch_id', 'channel', 'created_at']))), "\n";
}

// put the clone back: the synthetic application and its log row go; the evidence is what is printed above and in the evidence file
DB::table('talent_candidate_messages')->where('application_id', $applicationId)->delete();
DB::table('talent_job_applications')->where('id', $applicationId)->delete();
echo "synthetic application and its log row removed from the clone\n";
