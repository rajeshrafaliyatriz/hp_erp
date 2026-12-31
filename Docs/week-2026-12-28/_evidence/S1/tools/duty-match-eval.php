<?php
/**
 * S1 / DUTY MATCHER: how often does the matcher find the duty a person ALREADY linked a task to? READ-ONLY on the development database; nothing is written and nothing is sent.
 *
 *   python -I docs/talent-management/_evidence/2026-12-26-interviewer/w4-review/live-tools/w4db.py dev -- php <absolute path of this file> <org> [--out=<file>]
 *
 * WHAT IT DOES. For every task of the organisation that is already linked to a duty (`task.jobrole_task_id`) it hands `DutyMatcher::rank` the task TITLE and the candidate duties of the
 * task's assignee, and looks at where the linked ("true") duty lands. The matcher never sees the link. Candidate duties = the alive duties of the organisation whose `jobrole_id` is the
 * assignee's `tbluser.jobtitle_id` (when above 0) or one of the numbers of the comma list `tbluser.allocated_standards`. Then it asks the same of the tasks that have no link yet.
 *
 * WHAT IT PRINTS: ids and numbers only. No task title, duty text, name or e-mail is ever written to the screen or to the file.
 */
$root = dirname(__DIR__, 5);
require_once $root . '/app/Services/TaskManagement/DutyMatcher.php';

use App\Services\TaskManagement\DutyMatcher;

/** The role ids of one person: `jobtitle_id` when above 0, plus every positive whole number in the comma list `allocated_standards`. */
function duty_eval_roles(array $user): array
{
    $ids = [];
    if ((int) ($user['jobtitle_id'] ?? 0) > 0) {
        $ids[(int) $user['jobtitle_id']] = true;
    }
    foreach (explode(',', (string) ($user['allocated_standards'] ?? '')) as $part) {
        $part = trim($part);
        if ($part !== '' && ctype_digit($part) && (int) $part > 0) {
            $ids[(int) $part] = true;
        }
    }

    return array_keys($ids);
}

function duty_eval_pct(int|float $part, int|float $whole): string
{
    return $whole > 0 ? sprintf('%.1f%%', 100 * $part / $whole) : '-';
}

/** The table of section (b): one row per threshold, over the given records. */
function duty_eval_table(array $recs, array $thresholds): array
{
    $total = \count($recs);
    $lines = [sprintf('%-9s %6s %7s | %6s %9s | %6s %9s | %9s %9s', 'threshold', 'shown', 'shown%', 'top1', 'top1 prec', 'top3', 'top3 prec', 'top1 rec', 'top3 rec')];
    foreach ($thresholds as $t) {
        $shown = $top1 = $top3 = 0;
        foreach ($recs as $r) {
            if ($r['topScore'] >= $t) {
                $shown++;
                $top1 += $r['topId'] === $r['true'] ? 1 : 0;
            }
            if ($r['truePos'] !== null && $r['truePos'] <= 3 && $r['trueScore'] >= $t) {
                $top3++;
            }
        }
        $lines[] = sprintf('%-9s %6d %7s | %6d %9s | %6d %9s | %9s %9s', number_format($t, 2), $shown, duty_eval_pct($shown, $total), $top1, duty_eval_pct($top1, $shown), $top3, duty_eval_pct($top3, $shown), duty_eval_pct($top1, $total), duty_eval_pct($top3, $total));
    }

    return $lines;
}

/**
 * Everything the report says, as a list of lines.
 *
 * @param  list<array<string, mixed>>  $duties  alive duties of the organisation: id, task, jobrole_id
 * @param  list<array<string, mixed>>  $tasks  alive tasks of the organisation: id, task_title, task_allocated_to, jobrole_task_id
 * @param  array<int, array<string, mixed>>  $users  by user id: jobtitle_id, allocated_standards
 * @return list<string>
 */
function duty_eval_report(int $org, array $duties, array $tasks, array $users): array
{
    $thresholds = [];
    for ($p = 20; $p <= 90; $p += 5) {
        $thresholds[] = $p / 100;
    }

    $dutyById = [];
    $byRole = [];
    foreach ($duties as $d) {
        $dutyById[(int) $d['id']] = (string) $d['task'];
        $byRole[(int) $d['jobrole_id']][(int) $d['id']] = ['id' => (int) $d['id'], 'task' => (string) $d['task']];
    }
    $candidates = [];
    foreach ($users as $uid => $u) {
        $list = [];
        foreach (duty_eval_roles($u) as $roleId) {
            foreach ($byRole[$roleId] ?? [] as $id => $row) {
                $list[$id] = $row;
            }
        }
        ksort($list);
        $candidates[(int) $uid] = array_values($list);
    }

    $linkedAll = 0;
    $measured = [];
    $unlinked = [];
    foreach ($tasks as $t) {
        $link = (int) ($t['jobrole_task_id'] ?? 0);
        $who = (int) ($t['task_allocated_to'] ?? 0);
        $title = (string) $t['task_title'];
        if ($link > 0) {
            $linkedAll++;
            if (! isset($dutyById[$link])) {
                continue;
            }
            $cand = $candidates[$who] ?? [];
            $ranked = DutyMatcher::rank($title, $cand);
            $pos = null;
            $trueScore = 0.0;
            foreach ($ranked as $i => $row) {
                if ($row['id'] === $link) {
                    $pos = $i + 1;
                    $trueScore = $row['score'];
                    break;
                }
            }
            $inCand = false;
            foreach ($cand as $row) {
                if ($row['id'] === $link) {
                    $inCand = true;
                    break;
                }
            }
            $measured[] = [
                'id' => (int) $t['id'], 'who' => $who, 'true' => $link, 'exactTitle' => DutyMatcher::normalise($title) === DutyMatcher::normalise($dutyById[$link]),
                'inCand' => $inCand, 'nCand' => \count($cand), 'topId' => $ranked[0]['id'] ?? null, 'topScore' => $ranked[0]['score'] ?? 0.0, 'truePos' => $pos, 'trueScore' => $trueScore,
                'ranked' => $ranked, 'title' => $title,
            ];
        } elseif ($who > 0) {
            $cand = $candidates[$who] ?? [];
            $ranked = DutyMatcher::rank($title, $cand);
            $unlinked[] = ['id' => (int) $t['id'], 'nCand' => \count($cand), 'topId' => $ranked[0]['id'] ?? null, 'topScore' => $ranked[0]['score'] ?? 0.0];
        }
    }

    $exactOnes = array_values(array_filter($measured, static fn (array $r): bool => $r['exactTitle']));
    $others = array_values(array_filter($measured, static fn (array $r): bool => ! $r['exactTitle']));
    $nm = \count($measured);
    $inCand = \count(array_filter($measured, static fn (array $r): bool => $r['inCand']));
    $anyWord = \count(array_filter($measured, static fn (array $r): bool => $r['truePos'] !== null));
    $nCands = array_column($measured, 'nCand');
    sort($nCands);

    $L = [];
    $L[] = "DUTY MATCHER EVALUATION - organisation $org, development database, read-only. Ids and numbers only: no task or duty text is printed.";
    $L[] = 'The matcher is DutyMatcher::rank (title in, candidate duties of the assignee in); it never sees the existing links.';
    $matcherFile = (string) (new ReflectionClass(DutyMatcher::class))->getFileName();
    $L[] = sprintf('Matcher file sha256 (first 16): %s ; weight of a title word no candidate duty uses: %s of the heaviest duty word', substr((string) hash_file('sha256', $matcherFile), 0, 16), (new ReflectionClassConstant(DutyMatcher::class, 'UNUSED_WORD_SHARE'))->getValue());
    $L[] = '';
    $L[] = '(a) COVERAGE';
    $L[] = sprintf('  duties (alive, this organisation) ................... %d', \count($duties));
    $L[] = sprintf('  tasks (alive) ....................................... %d', \count($tasks));
    $L[] = sprintf('  tasks linked to a duty (jobrole_task_id above 0) .... %d', $linkedAll);
    $L[] = sprintf('  MEASURED (the link points to an alive duty of the same organisation) .. %d', $nm);
    $L[] = sprintf('    title equals the duty text (after lower case + one space) ........... %d', \count($exactOnes));
    $L[] = sprintf('    title differs from the duty text ................................... %d', \count($others));
    $L[] = sprintf('  linked duty is among the assignee\'s candidate duties (the ceiling of ANY matcher) . %d of %d (%s)', $inCand, $nm, duty_eval_pct($inCand, $nm));
    $L[] = sprintf('  linked duty shares at least one word with the title (the ceiling of THIS matcher) .. %d of %d (%s)', $anyWord, $nm, duty_eval_pct($anyWord, $nm));
    $L[] = sprintf('  candidate duties per measured task: average %.1f, median %d, min %d, max %d', $nm > 0 ? array_sum($nCands) / $nm : 0, $nm > 0 ? $nCands[intdiv($nm, 2)] : 0, $nm > 0 ? min($nCands) : 0, $nm > 0 ? max($nCands) : 0);
    $L[] = '';
    $L[] = '(b) THRESHOLDS. Columns: shown = tasks with at least one suggestion at or above the threshold; top1 / top3 = tasks where the linked duty is the first suggestion / among the first three;';
    $L[] = '    "prec" = of the shown ones, "rec" = of ALL the tasks in the table (a task that gets no suggestion counts as a miss).';
    foreach ([['ALL MEASURED TASKS', $measured], ['TITLE EQUALS THE DUTY TEXT', $exactOnes], ['TITLE DIFFERS FROM THE DUTY TEXT', $others]] as [$name, $set]) {
        $L[] = '';
        $L[] = "  $name (" . \count($set) . ' tasks)';
        foreach (duty_eval_table($set, $thresholds) as $line) {
            $L[] = '  ' . $line;
        }
    }

    // does suggest() hand out exactly the head of rank()? (one threshold, every measured task)
    $agree = 0;
    foreach ($measured as $r) {
        $want = \array_slice(array_values(array_filter($r['ranked'], static fn (array $row): bool => $row['score'] >= 0.5)), 0, 3);
        $agree += DutyMatcher::suggest($r['title'], $candidates[$r['who']] ?? [], 0.5, 3) === $want ? 1 : 0;
    }
    $L[] = '';
    $L[] = sprintf('  check: suggest(threshold 0.50, limit 3) equals the head of rank() for %d of %d measured tasks', $agree, $nm);

    $L[] = '';
    $L[] = '(c) TASKS WITH NO LINK AND AN ASSIGNEE (no ground truth: how many would get a suggestion)';
    $nu = \count($unlinked);
    $none = \count(array_filter($unlinked, static fn (array $r): bool => $r['nCand'] === 0));
    $L[] = sprintf('  tasks: %d ; of which the assignee has no candidate duty at all: %d', $nu, $none);
    $L[] = sprintf('  %-9s %6s %7s', 'threshold', 'shown', 'shown%');
    foreach ($thresholds as $t) {
        $shown = \count(array_filter($unlinked, static fn (array $r): bool => $r['topScore'] >= $t));
        $L[] = sprintf('  %-9s %6d %7s', number_format($t, 2), $shown, duty_eval_pct($shown, $nu));
    }
    $above = array_values(array_filter($unlinked, static fn (array $r): bool => $r['topScore'] >= 0.5));
    usort($above, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
    $k = max(1, intdiv(\count($above), 20));
    $L[] = '';
    $L[] = sprintf('  sample: every k-th task id in id order (k = %d) of the %d with a first suggestion at 0.50 or more, at most 20; line = task id -> suggested duty id (score)', $k, \count($above));
    for ($i = 0, $shownLines = 0; $i < \count($above) && $shownLines < 20; $i += $k, $shownLines++) {
        $L[] = sprintf('    %d -> %d (%.4f)', $above[$i]['id'], $above[$i]['topId'], $above[$i]['topScore']);
    }

    $L[] = '';
    $L[] = '(d) THE 10 WORST MISSES among the tasks whose title differs from the duty text: the matcher\'s first suggestion is a different duty, ranked by (its score - the score of the linked duty)';
    $miss = array_values(array_filter($others, static fn (array $r): bool => $r['topId'] !== null && $r['topId'] !== $r['true']));
    usort($miss, static fn (array $a, array $b): int => [round($b['topScore'] - $b['trueScore'], 4), $a['id']] <=> [round($a['topScore'] - $a['trueScore'], 4), $b['id']]);
    $L[] = sprintf('  %-8s %-10s %-11s %-9s %-10s %-9s', 'task', 'true duty', 'true score', 'true rank', 'top duty', 'top score');
    foreach (\array_slice($miss, 0, 10) as $r) {
        $L[] = sprintf('  %-8d %-10d %-11.4f %-9s %-10d %-9.4f', $r['id'], $r['true'], $r['trueScore'], $r['truePos'] === null ? 'none' : (string) $r['truePos'], $r['topId'], $r['topScore']);
    }

    // context: how concentrated are the links, and what would "the duty this person links most often" have scored (leave one out: the task itself is not counted)?
    $L[] = '';
    $L[] = '(e) CONTEXT (not the matcher): how concentrated the existing links are';
    $perDuty = [];
    $perPerson = [];
    foreach ($measured as $r) {
        $perDuty[$r['true']] = ($perDuty[$r['true']] ?? 0) + 1;
        $perPerson[$r['who']][$r['true']] = ($perPerson[$r['who']][$r['true']] ?? 0) + 1;
    }
    arsort($perDuty);
    $L[] = sprintf('  %d measured links point to %d different duties', $nm, \count($perDuty));
    $run = 0;
    $i = 0;
    $cover = [];
    foreach ($perDuty as $c) {
        $run += $c;
        $i++;
        if (\in_array($i, [1, 3, 5, 10, 20], true)) {
            $cover[] = "top $i duties $run (" . duty_eval_pct($run, $nm) . ')';
        }
    }
    $L[] = '  most linked duties cover: ' . implode(', ', $cover);
    $made = $hit1 = $hit3 = 0;
    foreach ($measured as $r) {
        $mine = $perPerson[$r['who']] ?? [];
        $mine[$r['true']]--;
        $mine = array_filter($mine, static fn (int $c): bool => $c > 0);
        if ($mine === []) {
            continue;
        }
        $made++;
        uksort($mine, static fn (int $a, int $b): int => [$mine[$b], $a] <=> [$mine[$a], $b]);
        $top = \array_slice(array_keys($mine), 0, 3);
        $hit1 += ($top[0] ?? null) === $r['true'] ? 1 : 0;
        $hit3 += \in_array($r['true'], $top, true) ? 1 : 0;
    }
    $L[] = sprintf('  baseline "the duty(ies) this person has linked most often, leaving the task itself out": a guess for %d of %d tasks; first guess right %d (%s of all), among the first three %d (%s of all)', $made, $nm, $hit1, duty_eval_pct($hit1, $nm), $hit3, duty_eval_pct($hit3, $nm));

    return $L;
}

if (! \defined('DUTY_EVAL_AS_LIBRARY')) {
    $host = getenv('DB_HOST');
    if (! str_contains((string) $host, '202.47.117.220')) {
        fwrite(STDERR, "WRONG HOST: this tool only reads the development database\n");
        exit(1);
    }
    $org = (int) ($argv[1] ?? 6);
    $out = null;
    foreach ($argv as $a) {
        if (str_starts_with($a, '--out=')) {
            $out = substr($a, 6);
        }
    }
    if ($org <= 0) {
        fwrite(STDERR, "usage: php duty-match-eval.php <organisation id> [--out=file]\n");
        exit(2);
    }
    $pdo = new PDO('mysql:host=' . $host . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_DATABASE') . ';charset=utf8mb4', getenv('DB_USERNAME'), getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('SET SESSION TRANSACTION READ ONLY');

    $ask = static function (string $sql) use ($pdo, $org): array {
        $stmt = $pdo->prepare($sql);
        $stmt->execute(['org' => $org]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    };
    $duties = $ask('SELECT id, task, jobrole_id FROM s_user_jobrole_task WHERE sub_institute_id = :org AND deleted_at IS NULL ORDER BY id');
    $tasks = $ask('SELECT id, task_title, task_allocated_to, jobrole_task_id FROM task WHERE sub_institute_id = :org AND deleted_at IS NULL ORDER BY id');
    $users = [];
    foreach ($ask('SELECT id, jobtitle_id, allocated_standards FROM tbluser WHERE id IN (SELECT DISTINCT task_allocated_to FROM task WHERE sub_institute_id = :org AND deleted_at IS NULL AND task_allocated_to IS NOT NULL)') as $row) {
        $users[(int) $row['id']] = $row;
    }

    $report = implode("\n", array_map('rtrim', duty_eval_report($org, $duties, $tasks, $users))) . "\n";
    echo $report;
    if ($out !== null) {
        file_put_contents($out, $report);
    }
}
