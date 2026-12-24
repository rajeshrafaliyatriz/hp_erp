<?php
/*
 * The repair of the interview panels that name a person who has been DELETED (24 Dec 2026, the owner: "decide it yourself ... database db3 ma live kr").
 *
 *   php repair_panels.php live            DRY RUN: prints, per affected panel, how many people it names and which ids would be removed (ids only, no names). Writes nothing.
 *   php repair_panels.php live --apply    one transaction: removes ONLY the ids of people whose tbluser row is deleted from `available_interviewers`; a compare-and-set per panel
 *                                         (the UPDATE names the value it read); then reads everything back. Writes the before-image and the undo statements next to this file.
 *
 * Why: BE-1's interviewer check refuses a person who is deleted, and the interview form sends the chosen panel's stored list, so a panel that still names a departed person
 * would answer a refusal on every scheduling with it. 7 of 27 live panels (7 of 33 on dev) are like that. A deleted person cannot attend an interview, so nothing is lost; a
 * person who is only DISABLED (status 0, not deleted) is left alone. Nothing else is touched: not updated_at, not the other columns, not a panel that is itself deleted.
 * Run it in a shell WITHOUT the local-clone environment (read the printed host line). Never prints a name or an address.
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$name = $argv[1] ?? '';
$apply = in_array('--apply', $argv, true);
if (!in_array($name, ['mysql', 'live'], true)) {
    fwrite(STDERR, "usage: php repair_panels.php <mysql|live> [--apply]\n");
    exit(2);
}
$cfg = config("database.connections.$name");
echo "connection $name -> host {$cfg['host']}:{$cfg['port']}, database {$cfg['database']}\n";
$db = DB::connection($name);
echo 'server: ' . $db->selectOne('select version() as v')->v . "\n";
echo $apply ? "MODE: APPLY\n" : "MODE: dry run (nothing is written)\n";

$deleted = $db->table('tbluser')->whereNotNull('deleted_at')->pluck('id')->flip()->all();
$panels = $db->table('talent_interview_panel')->whereNull('deleted_at')->get(['id', 'sub_institute_id', 'available_interviewers']);

$plan = [];
foreach ($panels as $panel) {
    $raw = (string) $panel->available_interviewers;
    $decoded = json_decode($raw, true);
    $isJson = is_array($decoded);
    $list = $isJson ? array_values($decoded) : array_values(array_filter(array_map('trim', explode(',', $raw)), fn ($v) => $v !== ''));
    $keep = [];
    $removed = [];
    foreach ($list as $entry) {
        if (is_numeric($entry) && isset($deleted[(int) $entry])) {
            $removed[] = (int) $entry;
        } else {
            $keep[] = $entry;
        }
    }
    if ($removed === []) {
        continue;
    }
    $new = $isJson ? json_encode($keep) : implode(',', $keep);
    $plan[] = ['id' => (int) $panel->id, 'org' => (int) $panel->sub_institute_id, 'format' => $isJson ? 'json' : 'comma-text', 'before' => $raw, 'after' => $new, 'named' => count($list), 'removed' => $removed];
}

echo 'panels not deleted: ' . $panels->count() . ' | panels that name a deleted person: ' . count($plan) . "\n";
foreach ($plan as $p) {
    echo "  panel {$p['id']} (org {$p['org']}, {$p['format']}): names {$p['named']} people, removes " . count($p['removed']) . ' deleted id(s) [' . implode(',', $p['removed']) . '], leaves ' . ($p['named'] - count($p['removed'])) . "\n";
}
if ($plan === [] || !$apply) {
    exit(0);
}

$dir = 'C:/Users/MILAN/Downloads/hp_erp/Docs/talent-management/_evidence/2026-12-24/closure-audit';
file_put_contents("$dir/panels_before_image_$name.json", json_encode(array_map(fn ($p) => ['panel_id' => $p['id'], 'org' => $p['org'], 'before' => $p['before'], 'after' => $p['after'], 'removed_ids' => $p['removed']], $plan), JSON_PRETTY_PRINT));
$undo = '';
foreach ($plan as $p) {
    $undo .= "UPDATE talent_interview_panel SET available_interviewers = " . $db->getPdo()->quote($p['before']) . " WHERE id = {$p['id']} AND available_interviewers = " . $db->getPdo()->quote($p['after']) . ";\n";
}
file_put_contents("$dir/panels_undo_$name.sql", $undo);

$db->transaction(function () use ($db, $plan) {
    foreach ($plan as $p) {
        $n = $db->table('talent_interview_panel')->where('id', $p['id'])->whereNull('deleted_at')->where('available_interviewers', $p['before'])->update(['available_interviewers' => $p['after']]);
        if ($n !== 1) {
            throw new RuntimeException("panel {$p['id']} changed while reading it: nothing was written");
        }
    }
});

echo "APPLIED in one transaction. Read-back:\n";
$bad = 0;
foreach ($plan as $p) {
    $now = (string) $db->table('talent_interview_panel')->where('id', $p['id'])->value('available_interviewers');
    $ok = $now === $p['after'];
    $bad += $ok ? 0 : 1;
    echo "  panel {$p['id']}: " . ($ok ? 'as planned' : 'DIFFERENT') . "\n";
}
$still = 0;
foreach ($db->table('talent_interview_panel')->whereNull('deleted_at')->get(['id', 'available_interviewers']) as $panel) {
    $decoded = json_decode((string) $panel->available_interviewers, true);
    $list = is_array($decoded) ? $decoded : array_filter(array_map('trim', explode(',', (string) $panel->available_interviewers)));
    foreach ($list as $entry) {
        if (is_numeric($entry) && isset($deleted[(int) $entry])) {
            $still++;
            break;
        }
    }
}
echo "panels that still name a deleted person: $still | read-back mismatches: $bad\n";
