<?php
/*
 * LOCAL CLONE ONLY, READ ONLY. What the Audit store holds after a real-route run.
 *   php audit_events_since.php max                      the newest event id (take it BEFORE the run)
 *   php audit_events_since.php since <id> [sentinel...] every event after that id: type, words, subject, the handed facts, the changed fields; then a scan of everything stored for each
 *                                                       sentinel (a text that must NEVER reach the log) and for the address and name of the given candidate ids (`cand=1012,1013`)
 * Prints no password and no token; the only values it prints are the ones the Audit log itself shows to its readers.
 */
chdir(dirname(__DIR__, 4));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

if (config('database.connections.mysql.host') !== '127.0.0.1' || (string) config('database.connections.mysql.port') !== '3307') {
    fwrite(STDERR, "REFUSED: not the local clone\n");
    exit(2);
}

$mode = $argv[1] ?? '';

if ($mode === 'max') {
    echo (int) DB::table('g2g_event')->max('id'), "\n";
    exit(0);
}

if ($mode !== 'since') {
    fwrite(STDERR, "usage: max | since <id> [sentinel ...] [cand=1,2]\n");
    exit(2);
}

$after = (int) ($argv[2] ?? 0);
$needles = [];
foreach (array_slice($argv, 3) as $arg) {
    if (str_starts_with($arg, 'cand=')) {
        foreach (DB::table('talent_job_applications')->whereIn('id', array_filter(array_map('intval', explode(',', substr($arg, 5)))))->get(['first_name', 'last_name', 'email']) as $c) {
            foreach ([$c->email, trim($c->first_name . ' ' . $c->last_name)] as $n) {
                if (is_string($n) && strlen($n) >= 4) {
                    $needles[] = $n;
                }
            }
        }
    } else {
        $needles[] = $arg;
    }
}

$events = DB::table('g2g_event')->where('id', '>', $after)->orderBy('id')->get();
$changeColumns = array_map(fn ($c) => $c->Field, DB::select('SHOW COLUMNS FROM g2g_audit_change'));
$eventColumn = in_array('event_id', $changeColumns, true) ? 'event_id' : null;

echo 'events after id ', $after, ': ', count($events), "\n";
$everything = '';
foreach ($events as $e) {
    $payload = json_decode((string) $e->payload, true) ?: [];
    $with = $payload['with'] ?? [];
    $changes = $eventColumn ? DB::table('g2g_audit_change')->where($eventColumn, $e->id)->get() : collect();
    $changeText = $changes->map(fn ($c) => json_encode((array) $c))->implode(' | ');
    $everything .= json_encode((array) $e) . $changeText;

    echo "\n#{$e->id} {$e->type} [{$e->module} / {$e->sub_module}, tier {$e->tier}, quality {$e->data_quality}, outcome {$e->outcome}]\n";
    echo '  actor ', $e->actor_id, ' (', $e->actor_label, ') | subject ', var_export($e->subject_label, true), ' | entity ', $e->entity_type, ' #', var_export($e->entity_id, true), "\n";
    echo '  words: ', $e->summary, "\n";
    echo '  handed facts: ', json_encode($with, JSON_UNESCAPED_UNICODE), "\n";
    foreach ($changes as $c) {
        $a = (array) $c;
        $field = $a['field'] ?? $a['field_key'] ?? $a['column'] ?? '?';
        $old = $a['old_display'] ?? $a['old_value'] ?? $a['before'] ?? null;
        $new = $a['new_display'] ?? $a['new_value'] ?? $a['after'] ?? null;
        echo '  change: ', $field, ' ', var_export($old, true), ' -> ', var_export($new, true), ' (', $a['value_class'] ?? $a['class'] ?? '', ")\n";
    }
}

echo "\n== scan for what must never be stored\n";
$leaks = 0;
foreach ($needles as $needle) {
    $found = stripos($everything, $needle) !== false || stripos(str_replace('\\/', '/', $everything), $needle) !== false;
    echo '  ', $found ? 'LEAK ' : 'clean', ' : ', preg_replace('/^(.{3}).*(@.*)$/', '$1***$2', $needle), "\n";
    $leaks += $found ? 1 : 0;
}
echo 'leaks: ', $leaks, "\n";
echo 'generic http.change rows among them: ', $events->where('type', 'http.change')->count(), "\n";
