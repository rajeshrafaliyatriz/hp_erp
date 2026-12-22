<?php
declare(strict_types=1);

/**
 * ss_gen_compliance_config.php - writes `config/shift_compliance.php` from `_evidence/stage0/D-compliance-rules.json`.
 *
 *   php ss_gen_compliance_config.php            write the config
 *   php ss_gen_compliance_config.php --check    exit 1 when the committed config is not what the generator would write (no write)
 *
 * What it does, and what it deliberately does NOT do:
 *  - every rule of the JSON (`rules`, `informational_rules_not_default`, `unsettled`) is copied across with ALL its fields: statute, section, scope, value, unit,
 *    citation_text, source_url, confidence, default_enabled, needs_legal_review, composed_from, notes, status. Nothing is shortened or dropped.
 *  - on top of each rule it adds three derived fields that the code needs and the JSON does not hold: `short_statute`, `short_section` and `evaluator` (which of the
 *    six pure checks of ShiftCompliance evaluates it; `null` = needs actual hours, not a weekly pattern, so it is carried but not evaluated).
 *  - packs: `gujarat_shops` = the Gujarat Shops Act rules whose `default_enabled` is true (the default pack); `osh_code` = the OSH Code rules that are default_enabled,
 *    plus OSH-DAILY-8 which the JSON marks default_enabled=false and which the pack lists explicitly, because choosing this pack is the owner's choice to see the 8 hour
 *    figure; `off` = nothing.
 *  - it never encodes which statute governs when two disagree: no precedence key, no ordering that means priority. The two packs are alternatives the owner picks.
 */

$root = dirname(__DIR__, 5);
$json = $root . '/Docs/platform-services/shift-schedule/_evidence/stage0/D-compliance-rules.json';
$target = $root . '/config/shift_compliance.php';

$data = json_decode((string) file_get_contents($json), true, 512, JSON_THROW_ON_ERROR);

// id => [short statute, short section, "as amended 2026" applies]
$short = [
    'GJ-SEA-DAILY-10' => ['gs', 's.12', true],
    'GJ-SEA-WEEKLY-48' => ['gs', 's.12', false],
    'GJ-SEA-REST-6H' => ['gs', 's.12', true],
    'GJ-SEA-SPREAD-10.5' => ['gs', 's.14', false],
    'GJ-SEA-SPREAD-12' => ['gs', 's.14', false],
    'GJ-SEA-WEEKLY-REST-24H' => ['gs', 's.16(2) and s.18(1)', false],
    'GJ-SEA-COMPOFF-2M' => ['gs', 's.16(3) and s.16(5)', false],
    'GJ-SEA-OT-DAILY-10' => ['gs', 's.15', true],
    'GJ-SEA-OT-RATE-2X' => ['gs', 's.15', false],
    'GJ-SEA-OT-QTR-144' => ['gs', 's.15', true],
    'GJ-SEA-NIGHT-WOMEN' => ['gs', 's.13', true],
    'OSH-DAILY-8' => ['osh', 's.25(1)(a)', false],
    'OSH-WEEKLY-DAYS-6' => ['osh', 's.26(1)', false],
    'OSH-OT-RATE-CONSENT' => ['osh', 's.27', false],
    'OSH-NIGHT-WOMEN' => ['osh', 's.43', false],
    'GJ-OSH-NIGHT-WOMEN' => ['gosh', 'r.45', false],
];
$statutes = [
    'gs' => 'Gujarat Shops and Establishments Act 2019',
    'osh' => 'Occupational Safety, Health and Working Conditions Code 2020',
    'gosh' => 'Gujarat Occupational Safety, Health and Working Conditions Rules 2025',
];
$evaluators = [
    'daily_hours' => 'daily_hours',
    'weekly_hours' => 'weekly_hours',
    'spread_over' => 'spread_over',
    'rest_interval_after' => 'rest_interval_after',
    'night_work' => 'night_work',
];

$rules = [];
foreach ($data['rules'] as $r) {
    $id = $r['id'];
    if (!isset($short[$id])) { fwrite(STDERR, "rule $id has no short citation in the generator\n"); exit(2); }
    [$st, $sec, $amended] = $short[$id];
    $r['short_statute'] = $statutes[$st];
    $r['short_section'] = $sec;
    $r['citation'] = $statutes[$st] . ' ' . $sec . ($amended ? ' (as amended 2026)' : '');
    $r['evaluator'] = $evaluators[$r['metric']] ?? null;
    if ($r['metric'] === 'weekly_rest') $r['evaluator'] = $id === 'OSH-WEEKLY-DAYS-6' ? 'max_working_days' : 'weekly_rest_gap';
    $rules[$id] = $r;
}

$gujarat = array_values(array_filter(array_keys($rules), fn($id) => str_starts_with($id, 'GJ-SEA-')));
$osh = array_values(array_filter(array_keys($rules), fn($id) => str_starts_with($id, 'OSH-') || $id === 'GJ-OSH-NIGHT-WOMEN'));

$config = [
    'meta' => [
        'generated_from' => 'Docs/platform-services/shift-schedule/_evidence/stage0/D-compliance-rules.json (produced_on ' . $data['_meta']['produced_on'] . ')',
        'generated_by' => 'Docs/platform-services/shift-schedule/_evidence/parity/ss_gen_compliance_config.php',
        'purpose' => $data['_meta']['purpose'],
        'severity_all' => $data['_meta']['severity_all'],
        'full_readable_table' => $data['_meta']['full_readable_table'],
    ],
    'default_pack' => 'gujarat_shops',
    'packs' => [
        'gujarat_shops' => [
            'label' => 'Gujarat Shops and Establishments Act, 2019 (as amended 2026)',
            'rules' => $gujarat,
            'include_non_default' => [],
        ],
        'osh_code' => [
            'label' => 'Occupational Safety, Health and Working Conditions Code, 2020',
            'rules' => ['OSH-DAILY-8', 'OSH-WEEKLY-DAYS-6', 'OSH-OT-RATE-CONSENT', 'OSH-NIGHT-WOMEN', 'GJ-OSH-NIGHT-WOMEN'],
            'include_non_default' => ['OSH-DAILY-8'],
        ],
        'off' => [
            'label' => 'No compliance hints',
            'rules' => [],
            'include_non_default' => [],
        ],
    ],
    'rules' => $rules,
    'informational_rules' => array_column($data['informational_rules_not_default'], null, 'id'),
    'unsettled' => $data['unsettled'],
];

function ss_export(mixed $v, int $ind = 0): string
{
    $pad = str_repeat('    ', $ind);
    if (is_array($v)) {
        if ($v === []) return '[]';
        $isList = array_is_list($v);
        if ($isList && count(array_filter($v, 'is_scalar')) === count($v) && strlen(implode(', ', array_map(fn($x) => ss_export($x), $v))) < 110) {
            return '[' . implode(', ', array_map(fn($x) => ss_export($x), $v)) . ']';
        }
        $out = "[\n";
        foreach ($v as $k => $x) $out .= $pad . '    ' . ($isList ? '' : ss_export($k) . ' => ') . ss_export($x, $ind + 1) . ",\n";
        return $out . $pad . ']';
    }
    if (is_string($v)) return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $v) . "'";
    if (is_bool($v)) return $v ? 'true' : 'false';
    if ($v === null) return 'null';
    return var_export($v, true);
}

$header = <<<'TXT'
<?php

/**
 * Working-hours hints for shifts, as DATA. Warn only; nothing here blocks a save and nothing here is legal advice.
 *
 * GENERATED by Docs/platform-services/shift-schedule/_evidence/parity/ss_gen_compliance_config.php from
 * Docs/platform-services/shift-schedule/_evidence/stage0/D-compliance-rules.json. Change the JSON (or the generator), then regenerate; do not hand-edit a figure.
 *
 * Read before changing anything:
 *  - Every figure carries its statute, section, quote (`citation_text`) and the primary-text URL (`source_url`). The figures are composed from base Acts plus amending
 *    Acts where no consolidated gazette exists; a lawyer should review before any figure is shown as a legal conclusion (D-statute-limits.md section D).
 *  - WHICH LAW GOVERNS IS UNSETTLED (`unsettled` below, U3): the Gujarat Shops Act says 10 hours a day, the OSH Code says 8, and no primary text read says which one
 *    prevails for an establishment with 20 or more workers. So there is NO precedence anywhere in this file or in the code that reads it. The two packs are alternatives
 *    the owner chooses; the default is the Gujarat Shops pack; neither is described as "the" limit.
 *  - Only rules with `default_enabled` = true run in a pack, unless the pack lists a rule under `include_non_default` (the OSH pack lists OSH-DAILY-8, because choosing
 *    that pack is the owner's choice to see the OSH daily figure).
 *  - `evaluator` says which check of App\Services\Attendance\ShiftCompliance evaluates a rule from a weekly pattern; `null` means it needs actual hours (overtime,
 *    compensatory off) and is carried here for the citation only.
 *  - Scope: the Shops Act hours chapter applies only to establishments with 20 or more workers (s.1(3) as amended); each rule's `scope` says so. The evaluator does not
 *    know a head count; the screen that shows a warning is where the scope belongs.
 */

return
TXT;

$text = $header . ' ' . ss_export($config) . ";\n";

if (in_array('--check', $argv ?? [], true)) {
    $same = is_file($target) && file_get_contents($target) === $text;
    echo $same ? "config/shift_compliance.php is up to date\n" : "config/shift_compliance.php DIFFERS from the generator output\n";
    exit($same ? 0 : 1);
}
file_put_contents($target, $text);
echo 'wrote ' . $target . ' (' . strlen($text) . " bytes, " . count($rules) . " rules, " . count($config['informational_rules']) . " informational, " . count($config['unsettled']) . " unsettled)\n";
