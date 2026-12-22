<?php
/**
 * SELECT/SHOW only. Static reading of the repository; the only database use is none at all (the route universe file it reads was written by au_route_universe.php).
 *
 * Audit Log, track P1-C, deliverable out-of-band-writers.md: everything that writes data WITHOUT a user request going through a controller route being the cause:
 * artisan commands (scheduled and manual), queue jobs, scheduled closures in routes/console.php, event-bus projectors and reactors, framework listeners, observers and model hooks,
 * middleware that writes, importers, database triggers, and public routes with no actor.
 *
 *   php docs/platform-services/audit-log/_evidence/coverage/au_out_of_band.php [--out=DIR]      (also run by au_route_universe.php unless --skip-oob)
 *
 * Uses the same analyser as the route universe (au_analyzer.php): the body of handle() (or of each public method) plus same-class helpers, plus ONE level of calls into other
 * application classes; a recorder is one of the primitives in AuAnalyzer::RECORDER_*; a direct insert into an audit table counts as a recorder (named "direct-insert").
 */

declare(strict_types=1);

use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;

if (! function_exists('au_md_table')) {
    function au_md_table(array $head, array $rows): string
    {
        $o = '| ' . implode(' | ', array_map(fn ($c) => str_replace('|', '\\|', (string) $c), $head)) . " |\n|" . str_repeat(' --- |', count($head)) . "\n";
        foreach ($rows as $r) {
            $o .= '| ' . implode(' | ', array_map(fn ($c) => str_replace('|', '\\|', (string) $c), $r)) . " |\n";
        }

        return $o;
    }
}
if (! function_exists('au_git_state')) {
    function au_git_state(string $repo): array
    {
        $o = @shell_exec('git -C ' . escapeshellarg($repo) . ' status --porcelain -uall 2>&1');
        $map = [];
        foreach (explode("\n", (string) $o) as $line) {
            if (strlen($line) < 4) {
                continue;
            }
            $code = substr($line, 0, 2);
            $path = substr($line, 3);
            if (str_contains($path, ' -> ')) {
                $path = substr($path, strrpos($path, ' -> ') + 4);
            }
            $path = trim(trim($path), '"');
            $map[$path] = $code === '??' ? 'untracked' : (str_contains($code, 'A') ? 'added' : 'modified');
        }

        return $map;
    }
}

/** one row of facts for Class::method (own body + same-class helpers + one level of callees) */
function au_oob_row(AuAnalyzer $an, string $class, string $method): array
{
    $u = $an->ownUnit($class, $method);
    if ($u['missing']) {
        return ['missing' => $u['missing']];
    }
    $f = $an->follow($u, 1);
    $tables = $an->tablesOf($u);
    $aud = $an->auditTableWrites($u);
    $recOwn = array_map(fn ($r) => $r['recorder'], $u['rec']);
    $recVia = $f['recorders'];
    foreach ($f['followed'] as $x) {
        $tables = array_merge($tables, $x['tables']);
        $aud = array_merge($aud, $x['audit_table_writes']);
    }
    $writes = count($u['raw']) + count($u['eloq']);
    $viaW = $f['writes'];
    $verdict = 'no-writes-found';
    if ($recOwn || $an->auditTableWrites($u)) {
        $verdict = 'recorded';
    } elseif ($recVia || array_filter($f['followed'], fn ($x) => $x['audit_table_writes'])) {
        $verdict = 'delegated';
    } elseif ($writes + $viaW > 0) {
        $verdict = 'unrecorded-writes';
    }

    return [
        'file' => $u['file'], 'start' => $u['start'], 'end' => $u['end'], 'raw' => count($u['raw']), 'eloq' => count($u['eloq']), 'via' => $viaW,
        'tables' => array_values(array_unique($tables)), 'recorders' => array_values(array_unique(array_merge($recOwn, array_map(fn ($r) => $r . ' (callee)', $recVia)))),
        'audit_direct' => array_values(array_unique($aud)), 'class' => $verdict, 'side' => array_keys(array_filter($u['side'], fn ($v, $k) => ! str_starts_with((string) $k, 'ident:'), ARRAY_FILTER_USE_BOTH)),
    ];
}

function au_oob_cell(array $r): string
{
    if (isset($r['missing'])) {
        return 'n/a (' . $r['missing'] . ')';
    }

    return $r['file'] . ':' . $r['start'] . '-' . $r['end'];
}

function au_oob_tables(array $t, int $n = 4): string
{
    $s = implode(', ', array_slice($t, 0, $n));

    return $s . (count($t) > $n ? ' +' . (count($t) - $n) : '');
}

function au_oob_state(array $git, ?string $file): string
{
    $s = $git[$file ?? ''] ?? 'clean';

    return $s === 'clean' ? '' : ' [' . $s . ']';
}

function au_oob_dir_classes(string $repo, string $relDir, bool $recursive = false): array
{
    $out = [];
    $base = $repo . '/' . $relDir;
    if (! is_dir($base)) {
        return $out;
    }
    $it = $recursive ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)) : new DirectoryIterator($base);
    foreach ($it as $fi) {
        if ($fi->isFile() && $fi->getExtension() === 'php') {
            $path = str_replace('\\', '/', $fi->getPathname());
            $rel = substr($path, strlen($repo) + 1);
            $fq = 'App\\' . str_replace('/', '\\', substr($rel, 4, -4));
            $out[$rel] = $fq;
        }
    }
    ksort($out);

    return $out;
}

/** public methods declared in the class itself, with their rows */
function au_oob_public_methods(AuAnalyzer $an, string $fq): array
{
    $rows = [];
    try {
        if (! class_exists($fq)) {
            return $rows;
        }
        $rc = new ReflectionClass($fq);
        foreach ($rc->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
            if ($m->getDeclaringClass()->getName() !== $fq || $m->isConstructor() || $m->isAbstract()) {
                continue;
            }
            $rows[$m->getName()] = au_oob_row($an, $fq, $m->getName());
        }
    } catch (Throwable $e) {
        $rows['(load error)'] = ['missing' => substr($e->getMessage(), 0, 80)];
    }

    return $rows;
}

function au_out_of_band_run(AuAnalyzer $an, string $repo, string $outDir, bool $dbAvailable = false): void
{
    $t0 = microtime(true);
    // some files under app/ print text when they are loaded (app/Http/Middleware/VerifyCsrfToken.php has no <?php tag and no class): swallow it
    ob_start();
    $git = au_git_state($repo);
    $finder = new NodeFinder();

    // ---------------------------------------------------------------- 1. scheduled entries (routes/console.php)
    $schedule = [];            // command name => [line, frequency, hooks]
    $consoleFile = $repo . '/routes/console.php';
    $closureCommands = [];
    $idx = $an->fileIndex($consoleFile);
    if (! $idx['error']) {
        $chains = [];
        foreach ($finder->findInstanceOf($idx['stmts'], Expr\MethodCall::class) as $mc) {
            $steps = [];
            $n = $mc;
            while ($n instanceof Expr\MethodCall) {
                $arg = $n->args[0] ?? null;
                $lit = ($arg instanceof PhpParser\Node\Arg && $arg->value instanceof PhpParser\Node\Scalar) ? (string) ($arg->value->value ?? '') : null;
                array_unshift($steps, [$n->name instanceof PhpParser\Node\Identifier ? $n->name->toString() : '?', $lit, $arg instanceof PhpParser\Node\Arg && ($arg->value instanceof Expr\Closure || $arg->value instanceof Expr\ArrowFunction)]);
                $n = $n->var;
            }
            if ($n instanceof Expr\StaticCall && $n->class instanceof Name && str_ends_with($n->class->toString(), 'Schedule') && ($n->name instanceof PhpParser\Node\Identifier) && $n->name->toString() === 'command') {
                $id = spl_object_id($n);
                if (! isset($chains[$id]) || count($steps) > count($chains[$id]['steps'])) {
                    $chains[$id] = ['root' => $n, 'steps' => $steps];
                }
            }
        }
        foreach ($finder->findInstanceOf($idx['stmts'], Expr\StaticCall::class) as $sc) {
            if ($sc->class instanceof Name && str_ends_with($sc->class->toString(), 'Schedule') && $sc->name instanceof PhpParser\Node\Identifier && $sc->name->toString() === 'command' && ! isset($chains[spl_object_id($sc)])) {
                $chains[spl_object_id($sc)] = ['root' => $sc, 'steps' => []];
            }
            if ($sc->class instanceof Name && str_ends_with($sc->class->toString(), 'Artisan') && $sc->name instanceof PhpParser\Node\Identifier && $sc->name->toString() === 'command') {
                $a0 = $sc->args[0] ?? null;
                $closureCommands[] = ['line' => $sc->getStartLine(), 'name' => ($a0 instanceof PhpParser\Node\Arg && $a0->value instanceof PhpParser\Node\Scalar\String_) ? $a0->value->value : '?'];
            }
        }
        foreach ($chains as $c) {
            $a0 = $c['root']->args[0] ?? null;
            $str = null;
            if ($a0 instanceof PhpParser\Node\Arg) {
                $v = $a0->value;
                while ($v instanceof Expr\BinaryOp\Concat) {
                    $v = $v->left;
                }
                $str = $v instanceof PhpParser\Node\Scalar\String_ ? $v->value : null;
            }
            if ($str === null) {
                continue;
            }
            $name = explode(' ', trim($str))[0];
            $freq = [];
            $hooks = [];
            foreach ($c['steps'] as [$sn, $lit, $isClosure]) {
                if (preg_match('/^(every|hourly|daily|twice|weekly|monthly|quarterly|yearly|cron|at$)/i', $sn)) {
                    $freq[] = $sn . ($lit !== null && $lit !== '' ? '(' . $lit . ')' : '');
                }
                if ($isClosure || in_array($sn, ['when', 'skip', 'onFailure', 'onSuccess', 'after', 'before'], true)) {
                    $hooks[] = $sn;
                }
            }
            $schedule[$name] = ['line' => $c['root']->getStartLine(), 'freq' => implode(' ', $freq) ?: '(see file)', 'hooks' => array_values(array_unique($hooks)), 'full' => $str];
        }
    }

    // ---------------------------------------------------------------- 2. artisan commands
    $cmdRows = [];
    $cmdErrors = [];
    try {
        $kernel = app(Illuminate\Contracts\Console\Kernel::class);
        $all = $kernel->all();
    } catch (Throwable $e) {
        $all = [];
        $cmdErrors[] = 'Artisan::all() failed: ' . substr($e->getMessage(), 0, 120);
    }
    foreach ($all as $name => $cmd) {
        try {
            $rc = new ReflectionClass($cmd);
            $file = $rc->getFileName();
            if (! $file) {
                continue;
            }
            $rel = $an->rel($file);
            if (! str_starts_with($rel, 'app/')) {
                continue; // framework and vendor commands are not ours
            }
            $row = au_oob_row($an, $rc->getName(), 'handle');
            $cmdRows[$name] = ['name' => $name, 'class' => $rc->getName(), 'file' => $rel, 'row' => $row, 'desc' => (string) $cmd->getDescription()];
        } catch (Throwable $e) {
            $cmdErrors[] = $name . ': ' . substr($e->getMessage(), 0, 100);
        }
    }
    ksort($cmdRows);

    // ---------------------------------------------------------------- 3. jobs
    $jobRows = [];
    foreach (au_oob_dir_classes($repo, 'app/Jobs') as $rel => $fq) {
        $jobRows[$fq] = ['file' => $rel, 'row' => au_oob_row($an, $fq, 'handle')];
    }
    // dispatch sites
    $short = array_map(fn ($fq) => substr($fq, (int) strrpos($fq, '\\') + 1), array_keys($jobRows));
    $sites = array_fill_keys($short, []);
    if ($short) {
        $re = '/\b(' . implode('|', array_map('preg_quote', $short)) . ')\s*::\s*dispatch|dispatch(?:_sync)?\s*\(\s*new\s+(' . implode('|', array_map('preg_quote', $short)) . ')\b/';
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/app', FilesystemIterator::SKIP_DOTS));
        $files = [];
        foreach ($it as $fi) {
            if ($fi->isFile() && $fi->getExtension() === 'php') {
                $files[] = str_replace('\\', '/', $fi->getPathname());
            }
        }
        foreach (glob($repo . '/routes/*.php') ?: [] as $rf) {
            $files[] = str_replace('\\', '/', $rf);
        }
        foreach ($files as $path) {
            $code = (string) @file_get_contents($path);
            if ($code === '' || ! preg_match_all($re, $code, $mm, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            foreach ($mm[0] as $i => [$txt, $off]) {
                $jn = $mm[1][$i][0] !== '' ? $mm[1][$i][0] : $mm[2][$i][0];
                $line = substr_count(substr($code, 0, (int) $off), "\n") + 1;
                $sites[$jn][] = substr($path, strlen($repo) + 1) . ':' . $line;
            }
        }
    }

    // ---------------------------------------------------------------- 4. listeners, observers, model hooks, subscribers
    $listenerRows = [];
    foreach (au_oob_dir_classes($repo, 'app/Listeners') as $rel => $fq) {
        $listenerRows[$fq] = ['file' => $rel, 'methods' => au_oob_public_methods($an, $fq)];
    }
    $listenSites = [];
    foreach (['app/Providers/AppServiceProvider.php'] as $pf) {
        $lines = @file($repo . '/' . $pf) ?: [];
        foreach ($lines as $i => $l) {
            if (preg_match('/Event::listen\(/', $l)) {
                $listenSites[] = $pf . ':' . ($i + 1) . '  ' . trim(substr($l, 0, 140));
            }
        }
    }
    $hookSites = [];
    foreach (au_oob_dir_classes($repo, 'app', true) as $rel => $fq) {
        $code = (string) @file_get_contents($repo . '/' . $rel);
        if (preg_match_all('/^[ \t]*+(?!\/\/|\*|#(?!\[))[^\n]*?(static::(?:creating|created|saving|saved|updating|updated|deleting|deleted|restoring|restored|booted)\s*\(|\$dispatchesEvents|::observe\(|#\[ObservedBy)/m', $code, $mm, PREG_OFFSET_CAPTURE)) {
            $codeLines = preg_split('/\R/', $code);
            foreach ($mm[1] as [$txt, $off]) {
                $ln = substr_count(substr($code, 0, (int) $off), "\n") + 1;
                $hookSites[] = $rel . ':' . $ln . '  ' . substr(trim((string) ($codeLines[$ln - 1] ?? '')), 0, 110);
            }
        }
    }

    // ---------------------------------------------------------------- 5. event-bus consumers (projectors and reactors)
    $busRows = [];
    foreach (au_oob_dir_classes($repo, 'app/Services/Events') as $rel => $fq) {
        if (in_array(basename($rel, '.php'), ['EventRecorder', 'EventCatalogue', 'ReplayMode'], true)) {
            continue;
        }
        $busRows[$fq] = ['file' => $rel, 'methods' => au_oob_public_methods($an, $fq)];
    }

    // ---------------------------------------------------------------- 6. middleware that writes
    $mwRows = [];
    foreach (au_oob_dir_classes($repo, 'app/Http/Middleware') as $rel => $fq) {
        $m = [];
        foreach (['handle', 'terminate'] as $mn) {
            if (class_exists($fq) && method_exists($fq, $mn)) {
                $m[$mn] = au_oob_row($an, $fq, $mn);
            }
        }
        $mwRows[$fq] = ['file' => $rel, 'methods' => $m];
    }

    // ---------------------------------------------------------------- 7. importers
    $impRows = [];
    foreach (au_oob_dir_classes($repo, 'app', true) as $rel => $fq) {
        if (! preg_match('/import/i', basename($rel)) || str_starts_with($rel, 'app/Console/Commands/')) {
            continue;
        }
        $impRows[$fq] = ['file' => $rel, 'methods' => au_oob_public_methods($an, $fq)];
    }
    $uni = [];
    $uniFile = $outDir . '/route-universe-dev.json';
    if (is_file($uniFile)) {
        $uni = json_decode((string) file_get_contents($uniFile), true) ?: [];
    }
    $impRoutes = array_values(array_filter($uni, fn ($r) => preg_match('/import|bulk|upload|excel|csv|spreadsheet/i', ($r['controller'] ?? '') . '@' . ($r['controller_method'] ?? '') . ' ' . $r['uri'])));

    // ---------------------------------------------------------------- 8. database triggers
    $trig = [];
    foreach (['database/migrations', 'app', 'routes'] as $d) {
        $base = $repo . '/' . $d;
        if (! is_dir($base)) {
            continue;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)) as $fi) {
            if (! $fi->isFile() || $fi->getExtension() !== 'php') {
                continue;
            }
            $path = str_replace('\\', '/', $fi->getPathname());
            $lines = @file($path) ?: [];
            foreach ($lines as $i => $l) {
                if (preg_match('/CREATE\s+TRIGGER|DROP\s+TRIGGER|triggers?\s+(on|per)|MySQL triggers/i', $l)) {
                    $trig[] = substr($path, strlen($repo) + 1) . ':' . ($i + 1) . '  ' . trim(substr($l, 0, 150));
                }
            }
        }
    }

    // ---------------------------------------------------------------- 9. routes with no gate and no identity (system or public callers)
    $anon = array_values(array_filter($uni, fn ($r) => $r['gate'] === 'none' && ! ($r['identity_hints'] ?? [])));

    // ---------------------------------------------------------------- write the md
    $classCount = fn (array $rows) => array_count_values(array_map(fn ($r) => $r['row']['class'] ?? 'n/a', $rows));
    $md = "# Out-of-band writers: what writes data when no controller route is the cause (Audit Log, track P1-C)\n\n";
    $md .= "Generated `" . date('c') . "` by `docs/platform-services/audit-log/_evidence/coverage/au_out_of_band.php` (" . round(microtime(true) - $t0, 1) . " s). Source = working tree (another session edits it live; files marked `[untracked]`, `[modified]` or `[added]` differ from HEAD, and several `Audit*` files are this project's own work in progress). ";
    $md .= "Tags: counts are `verified` (the script printed them); a recorder verdict is `read in source` by the analyser (one level of delegation); `no-writes-found` is NOT proof of no write. Columns: raw / Eloq = write sites in handle() and its same-class helpers; via = write sites in the one-level callees; recorder = a primitive from the brief's list, or a direct insert into an audit table (`direct-insert`), `(callee)` = found one level down.\n\n";
    $md .= "**Re-run:** `php docs/platform-services/audit-log/_evidence/coverage/au_out_of_band.php`\n\n";

    // 1
    $md .= "## 1. Artisan commands (" . count($cmdRows) . " application commands registered; framework and vendor commands left out)\n\n";
    $cnt = $classCount($cmdRows);
    $md .= "By verdict: " . implode(', ', array_map(fn ($k, $v) => "$k $v", array_keys($cnt), $cnt)) . ". Scheduled entries in `routes/console.php`: **" . count($schedule) . "** (closure commands there: " . (implode(', ', array_map(fn ($c) => $c['name'] . ' at routes/console.php:' . $c['line'], $closureCommands)) ?: 'none') . "; the only one found, `inspire`, writes nothing).\n\n";
    $sched = [];
    $manual = [];
    foreach ($cmdRows as $name => $c) {
        $r = $c['row'];
        $is = isset($schedule[$name]);
        $cells = [
            '`' . $name . '`',
            au_oob_cell($r) . au_oob_state($git, $c['file']),
            $is ? 'routes/console.php:' . $schedule[$name]['line'] . ' ' . $schedule[$name]['freq'] . ($schedule[$name]['hooks'] ? ' (hooks: ' . implode(',', $schedule[$name]['hooks']) . ')' : '') : '-',
            $r['raw'] ?? '-', $r['eloq'] ?? '-', $r['via'] ?? '-',
            isset($r['tables']) ? au_oob_tables($r['tables']) : '-',
            isset($r['recorders']) ? ($r['recorders'] ? implode(', ', array_slice($r['recorders'], 0, 2)) : ($r['audit_direct'] ? 'direct-insert: ' . implode(', ', $r['audit_direct']) : 'none')) : '-',
            $r['class'] ?? 'n/a',
        ];
        if ($is) {
            $sched[] = $cells;
        } elseif (isset($r['class']) && $r['class'] !== 'no-writes-found') {
            $manual[] = $cells;
        }
    }
    $head = ['command', 'handle() file:lines', 'scheduled', 'raw', 'Eloq', 'via', 'tables written (first 4)', 'recorder', 'verdict'];
    $md .= "### 1a. Scheduled (run by the clock, no human)\n\n" . au_md_table($head, $sched);
    $missingSched = array_diff(array_keys($schedule), array_keys($cmdRows));
    if ($missingSched) {
        $md .= "\nScheduled names with no application command class found (framework command, or not registered on this boot): " . implode(', ', array_map(fn ($n) => '`' . $n . '` (routes/console.php:' . $schedule[$n]['line'] . ')', $missingSched)) . ".\n";
    }
    $md .= "\n### 1b. Manual commands that write (run by an operator; " . count($manual) . " of " . count($cmdRows) . ")\n\n" . au_md_table($head, $manual);
    $none = array_keys(array_filter($cmdRows, fn ($c) => ! isset($schedule[$c['name']]) && (($c['row']['class'] ?? '') === 'no-writes-found')));
    $md .= "\n### 1c. Commands with no write found (" . count($none) . "): " . implode(', ', array_map(fn ($n) => '`' . $n . '`', $none)) . "\n";
    $md .= "\n**A gap of static reading, named so nobody trusts the `no-writes-found` of these three scheduled entries:** `events:project` reaches its writers through a constant list resolved at run time (`ProjectEvents::PROJECTORS`, app/Console/Commands/ProjectEvents.php:62, `app(\$class)->catchUp()` at :87), `events:react` the same way (`ReactEvents::REACTORS`, app/Console/Commands/ReactEvents.php:104, `app(\$class)` at :227), and `automations:tick` calls `(new Tick())->run()` (app/Console/Commands/AutomationsTick.php:50), two levels from the tables. Their writers are the classes in section 4 (projectors write `g2g_audit_log`, `task_status_history`, the graph; reactors assign learning, issue certificates, notify). `read in source`.\n";
    if ($cmdErrors) {
        $md .= "\nCommands that could not be loaded: " . implode('; ', $cmdErrors) . "\n";
    }

    // 2
    $md .= "\n## 2. Queue jobs (`app/Jobs`)\n\n";
    $rows = [];
    foreach ($jobRows as $fq => $j) {
        $r = $j['row'];
        $short = substr($fq, (int) strrpos($fq, '\\') + 1);
        $rows[] = [$short, au_oob_cell($r) . au_oob_state($git, $j['file']), $r['raw'] ?? '-', $r['eloq'] ?? '-', $r['via'] ?? '-', isset($r['tables']) ? au_oob_tables($r['tables']) : '-',
            isset($r['recorders']) ? ($r['recorders'] ? implode(', ', array_slice($r['recorders'], 0, 2)) : 'none') : '-', $r['class'] ?? 'n/a', $sites[$short] ? implode(', ', array_slice($sites[$short], 0, 3)) . (count($sites[$short]) > 3 ? ' +' . (count($sites[$short]) - 3) : '') : 'no dispatch site found'];
    }
    $md .= au_md_table(['job', 'handle() file:lines', 'raw', 'Eloq', 'via', 'tables written', 'recorder', 'verdict', 'dispatched from (file:line)'], $rows);

    // 3
    $md .= "\n## 3. Listeners, observers, subscribers and model hooks\n\n";
    $md .= "- **Observers:** `::observe(`, `#[ObservedBy]`, `\$dispatchesEvents` and `static::saved/created/...` hooks searched in `app/`: " . ($hookSites ? count($hookSites) . " hit(s): " . implode('; ', array_slice($hookSites, 0, 6)) : 'none') . ". `read in source` (regex over the file text; a hit in a comment is excluded by the pattern only when the line starts with `//`, `*` or `#`).\n";
    $md .= "- **Framework event listeners** registered with `Event::listen` in `app/Providers/AppServiceProvider.php`: " . ($listenSites ? "\n" . implode("\n", array_map(fn ($s) => '  - `' . $s . '`', $listenSites)) : 'none') . "\n\n";
    foreach ($listenerRows as $fq => $l) {
        $md .= "**`" . $fq . "`** (" . $l['file'] . au_oob_state($git, $l['file']) . "):\n\n";
        $rows = [];
        foreach ($l['methods'] as $mn => $r) {
            $rows[] = [$mn, au_oob_cell($r), $r['raw'] ?? '-', $r['eloq'] ?? '-', $r['via'] ?? '-', isset($r['tables']) ? au_oob_tables($r['tables']) : '-', isset($r['recorders']) ? ($r['recorders'] ? implode(', ', $r['recorders']) : 'none') : '-', $r['class'] ?? 'n/a'];
        }
        $md .= au_md_table(['method', 'file:lines', 'raw', 'Eloq', 'via', 'tables written', 'recorder', 'verdict'], $rows) . "\n";
    }
    $md .= "Its own docblock (RecordScheduledTaskRun.php) calls `g2g_platform_task_runs` a run ledger written by exactly this one listener: it records that a scheduled command ran, not what the command changed.\n";

    // 4
    $md .= "\n## 4. Event-bus projectors and reactors (`app/Services/Events`, run by `events:project` and `events:react`)\n\n";
    $md .= "These consume `g2g_event` rows and write projections or side effects (`AuditLogProjector` writes `g2g_audit_log`). Per class, the sum over its own public methods:\n\n";
    $rows = [];
    foreach ($busRows as $fq => $b) {
        $raw = $eloq = $via = 0;
        $tables = [];
        $rec = [];
        foreach ($b['methods'] as $r) {
            $raw += $r['raw'] ?? 0;
            $eloq += $r['eloq'] ?? 0;
            $via += $r['via'] ?? 0;
            $tables = array_merge($tables, $r['tables'] ?? []);
            $rec = array_merge($rec, $r['recorders'] ?? []);
        }
        $rows[] = [substr($fq, (int) strrpos($fq, '\\') + 1) . au_oob_state($git, $b['file']), $b['file'], count($b['methods']), $raw, $eloq, $via, au_oob_tables(array_values(array_unique($tables)), 5), $rec ? implode(', ', array_slice(array_values(array_unique($rec)), 0, 2)) : 'none'];
    }
    $md .= au_md_table(['class', 'file', 'public methods', 'raw', 'Eloq', 'via', 'tables written', 'recorder'], $rows);

    // 5
    $md .= "\n## 5. Middleware that writes (global or grouped; runs on every matching request)\n\n";
    $rows = [];
    foreach ($mwRows as $fq => $mw) {
        foreach ($mw['methods'] as $mn => $r) {
            if (isset($r['missing']) || ($r['raw'] + $r['eloq'] + $r['via'] === 0 && ! $r['recorders'])) {
                continue;
            }
            $rows[] = [substr($fq, (int) strrpos($fq, '\\') + 1) . au_oob_state($git, $mw['file']), $mn, au_oob_cell($r), $r['raw'], $r['eloq'], $r['via'], au_oob_tables($r['tables']), $r['recorders'] ? implode(', ', $r['recorders']) : 'none'];
        }
    }
    $md .= au_md_table(['middleware', 'method', 'file:lines', 'raw', 'Eloq', 'via', 'tables written', 'recorder'], $rows);
    $md .= "\nThe request pipeline already runs global middleware that decide from the path (`EnforceMenuRights`, appended in `bootstrap/app.php`) and a terminable one (`MirrorCrmAssignments`); a capture middleware has precedent. `read in source`.\n";

    // 6
    $md .= "\n## 6. Importers\n\n";
    $md .= "Classes whose file name contains `import` (outside `app/Console/Commands`), per public method:\n\n";
    $rows = [];
    foreach ($impRows as $fq => $b) {
        foreach ($b['methods'] as $mn => $r) {
            if (isset($r['missing']) || ($r['raw'] + $r['eloq'] + $r['via'] === 0)) {
                continue;
            }
            $rows[] = [substr($fq, (int) strrpos($fq, '\\') + 1) . au_oob_state($git, $b['file']) . '::' . $mn, au_oob_cell($r), $r['raw'], $r['eloq'], $r['via'], au_oob_tables($r['tables']), $r['recorders'] ? implode(', ', array_slice($r['recorders'], 0, 2)) : ($r['audit_direct'] ? 'direct-insert' : 'none'), $r['class']];
        }
    }
    $md .= au_md_table(['class::method', 'file:lines', 'raw', 'Eloq', 'via', 'tables written', 'recorder', 'verdict'], $rows);
    $md .= "\nMutating ROUTES whose controller, method or path says import / bulk / upload / excel / csv (" . count($impRoutes) . "; each is also in `route-universe-dev.json`):\n\n";
    $rows = [];
    foreach (array_slice($impRoutes, 0, 40) as $r) {
        $rows[] = [implode('|', $r['methods']), '`' . $r['uri'] . '`', str_replace('App\\Http\\Controllers\\', '', $r['action']), $r['raw_writes'], $r['eloquent_writes'], $r['writes_via_callees'], au_oob_tables($r['tables']), $r['classification']];
    }
    $md .= au_md_table(['methods', 'uri', 'action', 'raw', 'Eloq', 'via', 'tables', 'verdict'], $rows);

    // 7
    $md .= "\n## 7. Database triggers and trigger mentions (`CREATE TRIGGER` and the like, in `database/migrations`, `app`, `routes`)\n\n";
    $md .= $trig ? implode("\n", array_map(fn ($t) => '- `' . $t . '`', array_slice($trig, 0, 25))) . "\n" : "none found\n";
    $md .= "\n`read in source`: the migration above and the comment in `routes/console.php` describe triggers that feed `g2g_graph_outbox` (capture by trigger already exists in this database for the knowledge graph). Nothing here says whether any trigger exists on the audit tables; that is a database question (track P1-A), `unverified` here.\n";

    // 8
    $md .= "\n## 8. Mutating routes with no middleware gate AND no identity lookup in the method (public or system callers)\n\n";
    $md .= count($anon) . " of " . count($uni) . " mutating routes. These are the writes that have no actor to name. First 25:\n\n";
    $rows = [];
    foreach (array_slice($anon, 0, 25) as $r) {
        $rows[] = [implode('|', $r['methods']), '`' . $r['uri'] . '`', str_replace('App\\Http\\Controllers\\', '', $r['action']), $r['raw_writes'] + $r['eloquent_writes'] + $r['writes_via_callees'], au_oob_tables($r['tables'], 3), $r['classification']];
    }
    $md .= au_md_table(['methods', 'uri', 'action', 'write sites', 'tables', 'verdict'], $rows);

    $md .= "\n## 9. What this file cannot say\n\n";
    $md .= "- Commands built by closures (`Artisan::command`) other than `inspire`, jobs dispatched by string, listeners discovered by Laravel's naming convention (`handle...` methods) beyond the one class in `app/Listeners`, and anything outside `app/` (packages, `database/seeders`, `scripts`) are not read.\n";
    $md .= "- A scheduled name that is not in section 1a may exist under a framework command (for example `schedule:*`); it is listed as missing there.\n";
    $md .= "- `recorder: none` means no primitive from the brief's list and no direct insert into the audit tables were found within one level; some commands record through their own tables (see `tables written`).\n";
    file_put_contents($outDir . '/out-of-band-writers.md', $md);
    $swallowed = trim((string) ob_get_clean());
    echo ($swallowed !== '' ? '(text printed by loaded files and swallowed: ' . strlen($swallowed) . " bytes)\n" : '') . 'out-of-band: commands=' . count($cmdRows) . ' scheduled=' . count($schedule) . ' jobs=' . count($jobRows) . ' middleware-rows=' . count($mwRows) . ' hooks=' . count($hookSites) . ' seconds=' . round(microtime(true) - $t0, 1) . "\n";
}

// ---- standalone ------------------------------------------------------------------------------------------------------------------------------------------------------
if (PHP_SAPI === 'cli' && isset($_SERVER['argv'][0]) && realpath((string) $_SERVER['argv'][0]) === realpath(__FILE__)) {
    ini_set('memory_limit', '2048M');
    set_time_limit(0);
    $opts = getopt('', ['out::']);
    $outDir = isset($opts['out']) ? rtrim(str_replace('\\', '/', (string) $opts['out']), '/') : str_replace('\\', '/', __DIR__);
    $repo = str_replace('\\', '/', (string) realpath(__DIR__ . '/../../../../..'));
    try {
        require $repo . '/vendor/autoload.php';
        $app = require_once $repo . '/bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    } catch (Throwable $e) {
        fwrite(STDERR, 'BOOT FAILED in ' . $e->getFile() . ':' . $e->getLine() . ' ' . $e->getMessage() . "\n");
        exit(4);
    }
    require __DIR__ . '/au_analyzer.php';
    au_out_of_band_run(new AuAnalyzer($repo), $repo, $outDir, false);
}
