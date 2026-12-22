<?php
/**
 * SELECT/SHOW only.
 *
 * Audit Log, track P1-C: the mutation universe and the coverage matrix.
 *
 *   php docs/platform-services/audit-log/_evidence/coverage/au_route_universe.php [--seed=N] [--out=DIR] [--skip-oob] [--no-db]
 *
 * Boots the app (like docs/platform-services/roles-permissions/_evidence/rp_e2e_seed.php), reads the Illuminate Router's table, keeps every route whose methods include POST, PUT, PATCH or DELETE,
 * and for each one reads the controller method (Reflection for file and lines, php-parser for the body, see au_analyzer.php) to count raw writes, Eloquent writes and recorder calls, following ONE
 * level of delegation. The only database access is one SELECT on tblmenumaster_g2g (for menu_guess) and one SHOW TABLES LIKE per audit table (to say whether it exists on dev).
 *
 * Writes (all in --out, default this folder):
 *   route-universe-dev.json         one object per mutating route (a JSON array, one object per line)
 *   route-universe-dev.meta.json    provenance, the pattern lists, totals, unresolved summary, audit-table candidates
 *   coverage-matrix.md              module x routes x writes x classification, totals, the 15 largest unrecorded-writes modules, facts, sensitivity
 *   get-routes-with-writes.json     extra: GET routes whose method body writes (a method-based capture would miss them)
 *   validation-picks-seed<N>.json   the 10 random routes for the by-hand validation (see validation-sample.md)
 * and, unless --skip-oob, runs au_out_of_band.php (out-of-band-writers.md).
 */

declare(strict_types=1);

ini_set('memory_limit', '2048M');
set_time_limit(0);

$opts = getopt('', ['seed::', 'out::', 'skip-oob', 'no-db']);
$outDir = isset($opts['out']) ? rtrim(str_replace('\\', '/', (string) $opts['out']), '/') : str_replace('\\', '/', __DIR__);
if (! is_dir($outDir)) {
    fwrite(STDERR, "output folder does not exist: $outDir\n");
    exit(2);
}
$seed = isset($opts['seed']) ? (int) $opts['seed'] : random_int(1, 2147483646);

// ---- boot (the five .. is the depth of this folder below the repository root) -------------------------------------------------------------------------------------
$repo = str_replace('\\', '/', (string) realpath(__DIR__ . '/../../../../..'));
try {
    require $repo . '/vendor/autoload.php';
    $app = require_once $repo . '/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $routeList = app('router')->getRoutes()->getRoutes();
} catch (Throwable $e) {
    // Route registration runs while the app boots. If another session is mid-edit on a route file this is where it shows.
    fwrite(STDERR, "BOOT / ROUTE REGISTRATION FAILED in " . $e->getFile() . ':' . $e->getLine() . "\n  " . get_class($e) . ': ' . $e->getMessage() . "\n"
        . "  Do not edit that file (another session may own it); retry later.\n");
    exit(4);
}

require __DIR__ . '/au_analyzer.php';

use Illuminate\Support\Facades\DB;

$an = new AuAnalyzer($repo);
$startedAt = microtime(true);

// ---- menu rows (SELECT only) ---------------------------------------------------------------------------------------------------------------------------------------
final class AuMenu
{
    public array $rows = [];
    public array $byLink = [];
    public bool $available = false;
    public string $note = '';

    public function __construct(bool $useDb)
    {
        if (! $useDb) {
            $this->note = 'skipped (--no-db)';

            return;
        }
        try {
            $rows = DB::table('tblmenumaster_g2g')->select('id', 'menu_name', 'parent_id', 'access_link', 'status', 'deleted_at')->orderBy('id')->get();
            foreach ($rows as $r) {
                $row = ['id' => (int) $r->id, 'name' => (string) $r->menu_name, 'parent' => (int) $r->parent_id, 'link' => (string) $r->access_link, 'status' => (int) $r->status, 'deleted' => $r->deleted_at !== null];
                $this->rows[$row['id']] = $row;
                $n = self::norm($row['link']);
                if ($n !== '' && str_starts_with($n, '/')) {
                    $this->byLink[$n][] = $row['id'];
                }
            }
            $this->available = true;
            $this->note = count($this->rows) . ' rows read from tblmenumaster_g2g on the dev connection';
        } catch (Throwable $e) {
            $this->note = 'tblmenumaster_g2g unreadable: ' . substr($e->getMessage(), 0, 120);
        }
    }

    public static function norm(string $link): string
    {
        $l = strtolower(trim($link));
        $l = explode('?', $l)[0];

        return rtrim($l, '/');
    }

    public function top(int $id): string
    {
        $seen = 0;
        $r = $this->rows[$id] ?? null;
        while ($r && $r['parent'] > 0 && isset($this->rows[$r['parent']]) && $seen++ < 8) {
            $r = $this->rows[$r['parent']];
        }

        return $r ? $r['name'] : '';
    }

    private function pick(array $ids): ?array
    {
        $best = null;
        foreach ($ids as $id) {
            $r = $this->rows[$id];
            $rank = ($r['deleted'] ? 0 : 2) + ($r['status'] === 1 ? 1 : 0);
            if ($best === null || $rank > $best[0] || ($rank === $best[0] && $id < $best[1]['id'])) {
                $best = [$rank, $r];
            }
        }

        return $best ? $best[1] : null;
    }

    private function out(array $r, string $how, string $conf, $extra = []): array
    {
        return ['status' => 'mapped', 'id' => $r['id'], 'name' => $r['name'], 'access_link' => $r['link'], 'top' => $this->top($r['id']), 'active' => $r['status'] === 1 && ! $r['deleted'], 'how' => $how, 'confidence' => $conf] + $extra;
    }

    public function guess(string $uri, array $middleware): array
    {
        if (! $this->available) {
            return ['status' => 'unmapped', 'why' => 'menu table not read'];
        }
        // 1. the route's own middleware names a menu id or an access link
        foreach ($middleware as $m) {
            if (preg_match('/^menuright:(\d+)/', $m, $mm) && isset($this->rows[(int) $mm[1]])) {
                return $this->out($this->rows[(int) $mm[1]], 'middleware ' . $m, 'high');
            }
            $colon = strpos($m, ':');
            if ($colon === false) {
                continue;
            }
            $param = substr($m, $colon + 1);
            if (preg_match_all('#(/[A-Za-z0-9_\-]+(?:/[A-Za-z0-9_\-{}.]+)*)#', $param, $all)) {
                foreach ($all[1] as $tok) {
                    $n = self::norm($tok);
                    if (isset($this->byLink[$n])) {
                        $r = $this->pick($this->byLink[$n]);
                        if ($r) {
                            return $this->out($r, 'middleware ' . substr($m, 0, $colon), 'high', count($this->byLink[$n]) > 1 ? ['ambiguous' => count($this->byLink[$n])] : []);
                        }
                    }
                }
            }
        }
        // 2. the URI shares its last path words with an access_link
        $segs = [];
        foreach (explode('/', strtolower($uri)) as $s) {
            $s = str_replace('_', '-', $s);
            if ($s === '' || $s === 'api' || preg_match('/^\{.*\}$/', $s) || ctype_digit($s)) {
                continue;
            }
            $segs[] = $s;
        }
        if (! $segs) {
            return ['status' => 'unmapped', 'why' => 'no usable path words'];
        }
        $best = null;
        foreach ($this->rows as $r) {
            $n = self::norm($r['link']);
            if ($n === '' || $n[0] !== '/' || $r['deleted']) {
                continue;
            }
            $ls = array_values(array_filter(explode('/', $n), fn ($s) => $s !== '' && $s !== 'module'));
            $ls = array_map(fn ($s) => str_replace('_', '-', $s), $ls);
            if (! $ls) {
                continue;
            }
            $leaf = end($ls);
            if (! in_array($leaf, $segs, true)) {
                continue;
            }
            if (count($ls) === 1 && in_array($leaf, ['settings', 'dashboard', 'reports', 'home', 'search', 'users', 'admin'], true)) {
                continue; // a single generic word says nothing about which screen
            }
            $score = 3;
            $c = count($ls);
            if ($c > 1 && in_array($ls[$c - 2], $segs, true)) {
                $score += 2;
            }
            if ($c > 2 && in_array($ls[$c - 3], $segs, true)) {
                $score += 1;
            }
            if (array_diff($ls, $segs) === []) {
                $score += 1;
            }
            $rank = $score * 10 + ($r['status'] === 1 ? 5 : 0);
            if ($best === null || $rank > $best[0] || ($rank === $best[0] && $r['id'] < $best[1]['id'])) {
                $best = [$rank, $r, $score];
            }
        }
        if ($best === null) {
            return ['status' => 'unmapped', 'why' => 'no access_link shares a path word with the uri'];
        }

        return $this->out($best[1], 'uri words', $best[2] >= 6 ? 'medium' : 'low', ['score' => $best[2]]);
    }
}

$menu = new AuMenu(! isset($opts['no-db']));

// ---- helpers -------------------------------------------------------------------------------------------------------------------------------------------------------

function au_mw_names($route): array
{
    $out = [];
    foreach ((array) $route->gatherMiddleware() as $m) {
        $out[] = is_string($m) ? $m : ($m instanceof Closure ? 'Closure' : (is_object($m) ? get_class($m) : (string) $m));
    }

    return $out;
}

/** token | session | role-gated | none, from the middleware names alone */
function au_gate(array $mw): string
{
    $heads = array_map(fn ($m) => strtolower(explode(':', $m, 2)[0]), $mw);
    if (in_array('api.token', $heads, true)) {
        return 'token';
    }
    foreach ($heads as $h) {
        if (in_array($h, ['profile', 'subject', 'hrit.role', 'anyaccess', 'capgate', 'platformright', 'menuright', 'task.permission', 'platform.owner', 'group.admin'], true)
            || str_contains($h, 'aiauth') || str_contains($h, 'requireapitoken') || str_contains($h, 'intelligenceidentity')) {
            return 'role-gated';
        }
    }
    if (in_array('auth', $heads, true)) {
        return 'session';
    }

    return 'none';
}

function au_module(?string $class): string
{
    if ($class === null) {
        return '(closure)';
    }
    $class = ltrim($class, '\\');
    $p = 'App\\Http\\Controllers\\';
    if (str_starts_with($class, $p)) {
        $parts = explode('\\', substr($class, strlen($p)));
        array_pop($parts);

        return $parts ? implode('\\', $parts) : '(root)';
    }

    return '(other) ' . (str_starts_with($class, 'App\\') ? $class : (explode('\\', $class)[0] . '\\...'));
}

/** path => untracked | added | modified, from `git status --porcelain -uall` (read only); a path that is not in the map is clean and tracked */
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

function au_worst_state(?string $a, ?string $b): string
{
    $rank = ['clean' => 0, 'modified' => 1, 'added' => 2, 'untracked' => 3];

    return ($rank[$a ?? 'clean'] ?? 0) >= ($rank[$b ?? 'clean'] ?? 0) ? ($a ?? 'clean') : ($b ?? 'clean');
}

function au_dedupe(array $xs): array
{
    return array_values(array_unique($xs));
}

/**
 * The 4 classes of the brief (+ method-missing, a 5th this track adds: the route points at a method that does not exist).
 * $strict = the brief's recorder list only (no credit for a direct insert into an audit table).
 */
function au_classify(AuAnalyzer $an, array $unit, array $fol, bool $strict): string
{
    if ($unit['missing']) {
        return 'method-missing';
    }
    $aud = fn (array $u) => $strict ? 0 : count($an->auditTableWrites($u));
    $audCallee = 0;
    if (! $strict) {
        foreach ($fol['followed'] as $f) {
            $audCallee += count($f['audit_table_writes']);
        }
    }
    $writes = count($unit['raw']) + count($unit['eloq']) + $fol['writes'];
    if (count($unit['rec']) + $aud($unit) > 0) {
        return 'recorded';
    }
    if (count($fol['recorders']) + $audCallee > 0) {
        return 'delegated';
    }

    return $writes > 0 ? 'unrecorded-writes' : 'no-writes-found';
}

function au_sites(array $list, int $max = 12): array
{
    $out = [];
    foreach (array_slice($list, 0, $max) as $x) {
        $s = 'L' . $x['line'] . ' ' . ($x['expr'] ?? ($x['recorder'] ?? $x['kind']));
        if (isset($x['table']) && $x['table']) {
            $s .= ' [' . $x['table'] . ']';
        }
        if (isset($x['certain']) && $x['certain'] === false) {
            $s .= ' (receiver type unknown)';
        }
        if (isset($x['in']) && isset($x['file'])) {
            $s .= ' in ' . $x['in'];
        }
        $out[] = $s;
    }
    if (count($list) > $max) {
        $out[] = '... +' . (count($list) - $max) . ' more';
    }

    return $out;
}

// ---- walk the route table ------------------------------------------------------------------------------------------------------------------------------------------
$gitState = au_git_state($repo);
// Laravel keeps ONE route per (verb, domain+uri) in its match table, the LAST registered; getRoutes() can still list an earlier one (a different verb set, same path). Such a route cannot serve that verb.
$owner = [];
foreach ($routeList as $oi => $or) {
    foreach ($or->methods() as $om) {
        $owner[$om][$or->getDomain() . $or->uri()] = $oi;
    }
}
$prof = ['unit' => 0.0, 'follow1' => 0.0, 'follow3' => 0.0, 'menu' => 0.0];
$mutating = [];
$getRoutes = [];
$mwHeads = [];
$unresolvedTally = [];
$tableWrites = [];
$kinds = ['controller' => 0, 'closure' => 0, 'vendor-controller' => 0, 'other' => 0];

foreach ($routeList as $i => $route) {
    $methods = array_values(array_diff($route->methods(), ['HEAD', 'OPTIONS']));
    $isMut = (bool) array_intersect($methods, ['POST', 'PUT', 'PATCH', 'DELETE']);
    $isGet = ! $isMut && in_array('GET', $methods, true);
    if (! $isMut && ! $isGet) {
        continue;
    }
    $t0 = microtime(true);
    $mw = au_mw_names($route);
    $action = $route->getAction();
    $uses = $action['uses'] ?? null;
    $rec = [
        'index' => $i,
        'methods' => $methods,
        'uri' => $route->uri(),
        'name' => $route->getName(),
        'action' => $route->getActionName(),
        'action_kind' => null,
        'middleware' => $mw,
        'gate' => au_gate($mw),
        'controller' => null,
        'controller_method' => null,
        'controller_file' => null,
        'method_file' => null,
        'start_line' => null,
        'end_line' => null,
        'module' => null,
        'menu_guess' => null,
        'shadowed_verbs' => [],
    ];
    foreach ($methods as $mv) {
        $win = $owner[$mv][$route->getDomain() . $route->uri()] ?? $i;
        if ($win !== $i) {
            $rec['shadowed_verbs'][$mv] = $win;
        }
    }
    foreach ($mw as $m) {
        $h = explode(':', $m, 2)[0];
        $mwHeads[$h] = ($mwHeads[$h] ?? 0) + 1;
    }

    $unit = null;
    $class = null;
    if ($uses instanceof Closure) {
        $rec['action_kind'] = 'closure';
        $unit = $an->ownUnitOfClosure($uses, null);
        $rec['module'] = str_starts_with((string) $unit['file'], 'vendor/') ? '(framework closure)' : '(closure)';
        $rec['controller_file'] = $unit['file'];
        $isMut && $kinds['closure']++;
    } elseif (is_string($uses) && str_contains($uses, '@')) {
        [$class, $meth] = explode('@', ltrim($uses, '\\'), 2);
        $rec['controller'] = $class;
        $rec['controller_method'] = $meth;
        $rec['module'] = au_module($class);
        $rec['action_kind'] = str_starts_with($class, 'App\\') ? ($meth === '__invoke' ? 'invokable' : 'controller') : 'vendor-controller';
        try {
            $rc = class_exists($class) ? new ReflectionClass($class) : null;
            $rec['controller_file'] = $rc && $rc->getFileName() ? $an->rel($rc->getFileName()) : null;
        } catch (Throwable $e) {
            $rec['controller_file'] = null;
        }
        if ($rec['action_kind'] === 'vendor-controller') {
            $isMut && $kinds['vendor-controller']++;
            $unit = $an->ownUnit($class, $meth); // a vendor method comes back as missing=vendor
        } else {
            $isMut && $kinds['controller']++;
            $unit = $an->ownUnit($class, $meth);
        }
    } else {
        $rec['action_kind'] = 'other';
        $rec['module'] = '(other)';
        $isMut && $kinds['other']++;
        $unit = null;
    }
    $prof['unit'] += microtime(true) - $t0;
    $t0 = microtime(true);
    $rec['menu_guess'] = $menu->guess($route->uri(), $mw);
    $prof['menu'] += microtime(true) - $t0;

    if ($unit === null) {
        $unit = ['raw' => [], 'eloq' => [], 'excluded' => [], 'rec' => [], 'side' => [], 'cross' => [], 'unresolved' => [], 'helpers' => [], 'file' => null, 'start' => null, 'end' => null, 'name' => null, 'missing' => 'not-a-controller-action', 'body_lines' => 0, 'untyped' => 0];
    }
    $rec['method_file'] = $unit['file'];
    $rec['start_line'] = $unit['start'];
    $rec['end_line'] = $unit['end'];

    $t0 = microtime(true);
    $f1 = $unit['missing'] ? ['followed' => [], 'unresolved' => [], 'writes' => 0, 'recorders' => []] : $an->follow($unit, 1);
    $prof['follow1'] += microtime(true) - $t0;
    $t0 = microtime(true);
    $f3 = $unit['missing'] ? $f1 : $an->follow($unit, 3);
    $prof['follow3'] += microtime(true) - $t0;

    $uncertain = count(array_filter($unit['eloq'], fn ($e) => $e['certain'] === false)) + count(array_filter($unit['raw'], fn ($e) => ($e['certain'] ?? true) === false));
    $tables = $an->tablesOf($unit);
    foreach ($unit['raw'] as $r) {
        if (! empty($r['table'])) {
            $tableWrites[$r['table']] = ($tableWrites[$r['table']] ?? 0) + 1;
        }
    }
    $models = [];
    foreach ($unit['eloq'] as $e) {
        if (! empty($e['model'])) {
            $models[] = substr((string) $e['model'], (int) strrpos((string) $e['model'], '\\') + (str_contains((string) $e['model'], '\\') ? 1 : 0));
        }
    }

    $identity = [];
    $sideOnly = [];
    foreach (array_keys($unit['side']) as $k) {
        if (str_starts_with($k, 'ident:')) {
            $identity[] = substr($k, 6);
        } else {
            $sideOnly[] = $k;
        }
    }
    foreach ($unit['helpers'] as $h) {
        if (preg_match('/identity|tenantid|userid|actor|context$/i', $h['name'])) {
            $identity[] = 'helper:' . $h['name'];
        }
    }
    $siteTables = [];
    $allLiteral = $unit['raw'] || $unit['eloq'];
    foreach ($unit['raw'] as $r) {
        if (empty($r['table']) || ! in_array($r['table'], AuAnalyzer::AUDIT_TABLES, true)) {
            $allLiteral = false;
        }
    }
    foreach ($unit['eloq'] as $e) {
        $mt = (! empty($e['model']) && $e['model'] !== '(auth-user)') ? $an->tablesOf(['raw' => [], 'eloq' => [$e]]) : [];
        if (! $mt || ! in_array($mt[0], AuAnalyzer::AUDIT_TABLES, true)) {
            $allLiteral = false;
        }
    }
    $sinks = [];
    foreach ($unit['rec'] as $r) {
        $sinks[] = $r['sink'];
    }
    foreach ($an->auditTableWrites($unit) as $t) {
        $sinks[] = 'direct-insert:' . $t;
    }
    $followedUseful = [];
    foreach ($f1['followed'] as $f) {
        if ($f['raw_writes'] + $f['eloquent_writes'] > 0 || $f['recorders'] || $f['audit_table_writes']) {
            $followedUseful[] = $f;
        }
        foreach ($f['sinks'] as $s) {
            $sinks[] = 'via-callee:' . $s;
        }
    }
    $unres = [];
    foreach ($f1['unresolved'] as $u) {
        $unres[] = ['line' => $u['line'], 'expr' => $u['expr'], 'why' => $u['unresolved']];
        $k = $u['unresolved'] . ' | ' . preg_replace('/^\$this->/', '', explode('(', (string) $u['expr'])[0]);
        $unresolvedTally[$k] = ($unresolvedTally[$k] ?? 0) + 1;
    }

    $rec += [
        'raw_writes' => count($unit['raw']),
        'eloquent_writes' => count($unit['eloq']),
        'uncertain_writes' => $uncertain,
        'writes_via_callees' => $f1['writes'],
        'tables' => $tables,
        'models' => au_dedupe($models),
        'write_sites' => au_sites(array_merge($unit['raw'], $unit['eloq'])),
        'recorder_calls' => count($unit['rec']),
        'recorders' => au_dedupe(array_map(fn ($r) => $r['recorder'], $unit['rec'])),
        'recorder_sites' => au_sites($unit['rec']),
        'recorder_sinks' => au_dedupe($sinks),
        'audit_table_writes' => $an->auditTableWrites($unit),
        'same_class_helpers' => au_dedupe(array_map(fn ($h) => $h['name'], $unit['helpers'])),
        'delegation' => [
            'followed' => $followedUseful,
            'resolved_calls' => count($f1['followed']),
            'unresolved' => array_slice($unres, 0, 25),
            'unresolved_total' => count($unres),
            'untyped_variable_calls' => $unit['untyped'],
        ],
        'excluded_write_like_calls' => count($unit['excluded']),
        'side_effects' => $sideOnly,
        'identity_hints' => au_dedupe($identity),
        'audit_only' => (bool) $allLiteral,
        'source_state' => au_worst_state($gitState[$rec['method_file'] ?? ''] ?? null, $gitState[$rec['controller_file'] ?? ''] ?? null),
        'classification' => au_classify($an, $unit, $f1, false),
        'classification_strict' => au_classify($an, $unit, $f1, true),
        'classification_depth3' => au_classify($an, $unit, $f3, false),
        'depth3_extra_writes' => $f3['writes'] - $f1['writes'],
        'depth3_extra_recorders' => count($f3['recorders']) - count($f1['recorders']),
        'unit_note' => $unit['missing'],
    ];
    if ($isMut) {
        $mutating[] = $rec;
    } else {
        $getRoutes[] = $rec;
    }
}

// ---- GET routes that write (extra) ---------------------------------------------------------------------------------------------------------------------------------
$getWrites = [];
foreach ($getRoutes as $g) {
    $certain = $g['raw_writes'] + $g['eloquent_writes'] - $g['uncertain_writes'];
    if ($certain + $g['writes_via_callees'] > 0 || $g['uncertain_writes'] > 0) {
        $getWrites[] = [
            'methods' => $g['methods'], 'uri' => $g['uri'], 'action' => $g['action'], 'module' => $g['module'], 'gate' => $g['gate'],
            'certain_writes_in_body' => $certain, 'uncertain_writes_in_body' => $g['uncertain_writes'], 'writes_via_callees' => $g['writes_via_callees'],
            'tables' => $g['tables'], 'classification' => $g['classification'], 'method_file' => $g['method_file'], 'start_line' => $g['start_line'], 'end_line' => $g['end_line'],
        ];
    }
}

// ---- meta ----------------------------------------------------------------------------------------------------------------------------------------------------------
$git = function (string $args) use ($repo): string {
    $o = @shell_exec('git -C ' . escapeshellarg($repo) . ' ' . $args . ' 2>&1');

    return trim((string) $o);
};
$head = $git('rev-parse HEAD');
$analysedFiles = [];
foreach ($mutating as $r) {
    foreach (['controller_file', 'method_file'] as $k) {
        if ($r[$k]) {
            $analysedFiles[$r[$k]] = true;
        }
    }
}
$dirty = [];
foreach ($gitState as $p => $st) {
    if (isset($analysedFiles[$p]) || str_starts_with($p, 'routes/') || str_starts_with($p, 'bootstrap/')) {
        $dirty[] = $st . ' ' . $p;
    }
}

$auditExist = [];
if ($menu->available) {
    foreach (AuAnalyzer::AUDIT_TABLES as $t) {
        try {
            $auditExist[$t] = count(DB::select('SHOW TABLES LIKE ?', [$t])) > 0;
        } catch (Throwable $e) {
            $auditExist[$t] = null;
        }
    }
}
$candidates = [];
foreach ($tableWrites as $t => $n) {
    if (preg_match('/audit|activity|event|history|(^|_)logs?($|_)|trail|journey|ledger/i', $t)) {
        $candidates[$t] = ['write_sites' => $n, 'in_AUDIT_TABLES' => in_array($t, AuAnalyzer::AUDIT_TABLES, true)];
    }
}
ksort($candidates);
arsort($unresolvedTally);

$shadowed = array_values(array_filter($mutating, function ($r) {
    $mv = array_values(array_intersect($r['methods'], ['POST', 'PUT', 'PATCH', 'DELETE']));

    return $mv && ! array_diff($mv, array_keys($r['shadowed_verbs']));
}));
// ---- aggregate -----------------------------------------------------------------------------------------------------------------------------------------------------
$classes = ['recorded', 'delegated', 'unrecorded-writes', 'no-writes-found', 'method-missing'];
$byModule = [];
$tot = ['routes' => 0, 'raw' => 0, 'eloq' => 0, 'uncertain' => 0, 'via' => 0];
foreach ($classes as $c) {
    $tot[$c] = 0;
}
$totStrict = array_fill_keys($classes, 0);
$tot3 = array_fill_keys($classes, 0);
$byMethod = [];
$byGate = [];
$transition = [];
$sinkCount = ['event-store' => 0, 'bespoke-helper' => 0, 'direct-insert' => 0, 'callee-only' => 0];
foreach ($mutating as $r) {
    $mod = $r['module'];
    $byModule[$mod] ??= ['routes' => 0, 'raw' => 0, 'eloq' => 0, 'via' => 0, 'controllers' => [], 'menus' => []] + array_fill_keys($classes, 0);
    $byModule[$mod]['routes']++;
    $byModule[$mod]['raw'] += $r['raw_writes'];
    $byModule[$mod]['eloq'] += $r['eloquent_writes'];
    $byModule[$mod]['via'] += $r['writes_via_callees'];
    $byModule[$mod][$r['classification']]++;
    if ($r['classification'] === 'unrecorded-writes') {
        $cn = $r['controller'] ? substr($r['controller'], (int) strrpos($r['controller'], '\\') + 1) : '(closure)';
        $byModule[$mod]['controllers'][$cn] = ($byModule[$mod]['controllers'][$cn] ?? 0) + 1;
        if (($r['menu_guess']['status'] ?? '') === 'mapped') {
            $byModule[$mod]['menus'][$r['menu_guess']['top']] = ($byModule[$mod]['menus'][$r['menu_guess']['top']] ?? 0) + 1;
        }
    }
    $tot['routes']++;
    $tot['raw'] += $r['raw_writes'];
    $tot['eloq'] += $r['eloquent_writes'];
    $tot['uncertain'] += $r['uncertain_writes'];
    $tot['via'] += $r['writes_via_callees'];
    $tot[$r['classification']]++;
    $totStrict[$r['classification_strict']]++;
    $tot3[$r['classification_depth3']]++;
    $transition[$r['classification'] . ' -> ' . $r['classification_depth3']] = ($transition[$r['classification'] . ' -> ' . $r['classification_depth3']] ?? 0) + 1;
    foreach ($r['methods'] as $m) {
        $byMethod[$m] = ($byMethod[$m] ?? 0) + 1;
    }
    $byGate[$r['gate']] ??= array_fill_keys($classes, 0) + ['routes' => 0];
    $byGate[$r['gate']]['routes']++;
    $byGate[$r['gate']][$r['classification']]++;
    if ($r['classification'] === 'recorded') {
        $s = $r['recorder_sinks'];
        $hasEvent = (bool) array_filter($s, fn ($x) => $x === 'event-store' || $x === 'direct-insert:g2g_event' || $x === 'direct-insert:g2g_audit_log');
        $hasHelper = (bool) array_filter($s, fn ($x) => str_ends_with($x, '_activity_log'));
        $hasDirect = (bool) array_filter($s, fn ($x) => str_starts_with($x, 'direct-insert:') && ! in_array($x, ['direct-insert:g2g_event', 'direct-insert:g2g_audit_log'], true));
        if ($hasEvent) {
            $sinkCount['event-store']++;
        }
        if ($hasHelper) {
            $sinkCount['bespoke-helper']++;
        }
        if ($hasDirect) {
            $sinkCount['direct-insert']++;
        }
    } elseif ($r['classification'] === 'delegated') {
        $sinkCount['callee-only']++;
    }
}
ksort($byMethod);

// ---- who is the actor, and where the source stands ----------------------------------------------------------------------------------------------------------------------
$idRows = ['token (api.token, resolveApiIdentity or a token lookup)' => array_fill_keys($classes, 0) + ['routes' => 0], 'session (session() / auth alias)' => array_fill_keys($classes, 0) + ['routes' => 0],
    'Auth / request->user()' => array_fill_keys($classes, 0) + ['routes' => 0], 'role-gated middleware only' => array_fill_keys($classes, 0) + ['routes' => 0], 'none found anywhere' => array_fill_keys($classes, 0) + ['routes' => 0]];
$prov = ['clean' => 0, 'modified' => 0, 'added' => 0, 'untracked' => 0];
$auditOnly = 0;
foreach ($mutating as $r) {
    $h = $r['identity_hints'];
    $has = fn (string $needle) => (bool) array_filter($h, fn ($x) => str_contains($x, $needle));
    if ($r['gate'] === 'token' || $has('resolveApiIdentity') || $has('token-lookup')) {
        $k = 'token (api.token, resolveApiIdentity or a token lookup)';
    } elseif ($r['gate'] === 'session' || $has('session()')) {
        $k = 'session (session() / auth alias)';
    } elseif ($has('auth()') || $has('Auth::') || $has('request->user()')) {
        $k = 'Auth / request->user()';
    } elseif ($r['gate'] === 'role-gated') {
        $k = 'role-gated middleware only';
    } else {
        $k = 'none found anywhere';
    }
    $idRows[$k]['routes']++;
    $idRows[$k][$r['classification']]++;
    $prov[$r['source_state']]++;
    if ($r['audit_only']) {
        $auditOnly++;
    }
}

// ---- validation picks ----------------------------------------------------------------------------------------------------------------------------------------------
$pool = array_values(array_filter($mutating, fn ($r) => $r['classification'] !== 'method-missing' && $r['method_file'] !== null));
mt_srand($seed);
for ($i = count($pool) - 1; $i > 0; $i--) {
    $j = mt_rand(0, $i);
    [$pool[$i], $pool[$j]] = [$pool[$j], $pool[$i]];
}
$picks = array_slice($pool, 0, 10);

// ---- write JSON ----------------------------------------------------------------------------------------------------------------------------------------------------
$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR;
$jsonLines = array_map(fn ($r) => json_encode($r, $flags), $mutating);
file_put_contents($outDir . '/route-universe-dev.json', "[\n" . implode(",\n", $jsonLines) . "\n]\n");

$getLines = array_map(fn ($r) => json_encode($r, $flags), $getWrites);
file_put_contents($outDir . '/get-routes-with-writes.json', "[\n" . implode(",\n", $getLines) . "\n]\n");

file_put_contents($outDir . '/validation-picks-seed' . $seed . '.json', json_encode(array_map(fn ($r) => [
    'index' => $r['index'], 'methods' => $r['methods'], 'uri' => $r['uri'], 'action' => $r['action'], 'method_file' => $r['method_file'], 'start_line' => $r['start_line'], 'end_line' => $r['end_line'],
    'classification' => $r['classification'], 'raw_writes' => $r['raw_writes'], 'eloquent_writes' => $r['eloquent_writes'], 'uncertain_writes' => $r['uncertain_writes'], 'writes_via_callees' => $r['writes_via_callees'],
    'write_sites' => $r['write_sites'], 'recorder_sites' => $r['recorder_sites'], 'recorder_sinks' => $r['recorder_sinks'], 'same_class_helpers' => $r['same_class_helpers'],
    'delegation' => $r['delegation'], 'side_effects' => $r['side_effects'],
], $picks), $flags | JSON_PRETTY_PRINT) . "\n");

$meta = [
    'generated_at' => date('c'),
    'seed' => $seed,
    'seconds' => round(microtime(true) - $startedAt, 1),
    'php' => PHP_VERSION,
    'repo_head' => $head,
    'dirty_files_in_scope' => $dirty,
    'dev_database_use' => ['connection' => config('database.default'), 'menu_rows' => $menu->note, 'statements' => 'SELECT on tblmenumaster_g2g, SHOW TABLES LIKE <audit table>'],
    'route_table' => ['all_routes' => count($routeList), 'mutating_routes' => count($mutating), 'get_only_routes' => count($getRoutes), 'by_method' => $byMethod, 'action_kinds' => $kinds],
    'patterns' => [
        'raw_db_terminals' => AuAnalyzer::RAW_DB_TERMINALS, 'raw_db_brief_list' => AuAnalyzer::RAW_DB_BRIEF, 'raw_db_static' => AuAnalyzer::RAW_DB_STATIC, 'ddl_static' => AuAnalyzer::DDL_STATIC,
        'eloquent_brief_list' => AuAnalyzer::ELOQUENT_CORE, 'eloquent_added_by_this_track' => AuAnalyzer::ELOQUENT_EXTRA,
        'recorder_class_methods' => AuAnalyzer::RECORDER_CLASS_METHODS, 'recorder_this_methods' => AuAnalyzer::RECORDER_THIS_METHODS, 'audit_tables_counted_as_direct_recorders' => AuAnalyzer::AUDIT_TABLES,
    ],
    'totals' => ['depth1' => array_intersect_key($tot, array_flip($classes)), 'strict_brief_recorder_list_only' => $totStrict, 'depth3' => $tot3, 'transitions_depth1_to_depth3' => $transition],
    'recorded_by_sink' => $sinkCount,
    'by_gate' => $byGate,
    'get_routes_with_writes' => count($getWrites),
    'mutating_routes_unreachable_because_a_later_route_owns_the_verb_and_path' => array_map(fn ($r) => ['index' => $r['index'], 'methods' => $r['methods'], 'uri' => $r['uri'], 'action' => $r['action'], 'lost_to_index' => $r['shadowed_verbs']], $shadowed),
    'parse_errors' => $an->parseErrors,
    'load_errors' => $an->loadErrors,
    'middleware_heads' => $mwHeads,
    'unresolved_top' => array_slice($unresolvedTally, 0, 40, true),
    'unresolved_distinct' => count($unresolvedTally),
    'audit_tables_exist_on_dev' => $auditExist,
    'audit_table_candidates_seen_as_literal_write_targets' => $candidates,
    'literal_write_target_tables_distinct' => count($tableWrites),
    'validation_pick_seed' => $seed,
];
arsort($meta['middleware_heads']);
file_put_contents($outDir . '/route-universe-dev.meta.json', json_encode($meta, $flags | JSON_PRETTY_PRINT) . "\n");

// ---- coverage-matrix.md --------------------------------------------------------------------------------------------------------------------------------------------
function au_md_table(array $head, array $rows): string
{
    $o = '| ' . implode(' | ', array_map(fn ($c) => str_replace('|', '\\|', (string) $c), $head)) . " |\n|" . str_repeat(' --- |', count($head)) . "\n";
    foreach ($rows as $r) {
        $o .= '| ' . implode(' | ', array_map(fn ($c) => str_replace('|', '\\|', (string) $c), $r)) . " |\n";
    }

    return $o;
}

function au_pct(int $n, int $d): string
{
    return $d > 0 ? number_format(100 * $n / $d, 1) . '%' : '-';
}

uasort($byModule, fn ($a, $b) => $b['routes'] <=> $a['routes']);
$modRows = [];
foreach ($byModule as $name => $m) {
    $modRows[] = [$name, $m['routes'], $m['raw'], $m['eloq'], $m['recorded'], $m['delegated'], $m['unrecorded-writes'], $m['no-writes-found'], $m['method-missing']];
}
$modRows[] = ['**TOTAL**', '**' . $tot['routes'] . '**', '**' . $tot['raw'] . '**', '**' . $tot['eloq'] . '**', '**' . $tot['recorded'] . '**', '**' . $tot['delegated'] . '**', '**' . $tot['unrecorded-writes'] . '**', '**' . $tot['no-writes-found'] . '**', '**' . $tot['method-missing'] . '**'];

$unrec = $byModule;
uasort($unrec, fn ($a, $b) => [$b['unrecorded-writes'], $b['routes']] <=> [$a['unrecorded-writes'], $a['routes']]);
$topRows = [];
foreach (array_slice($unrec, 0, 15, true) as $name => $m) {
    arsort($m['controllers']);
    arsort($m['menus']);
    $ctr = [];
    foreach (array_slice($m['controllers'], 0, 3, true) as $c => $n) {
        $ctr[] = "$c ($n)";
    }
    $mn = [];
    foreach (array_slice($m['menus'], 0, 2, true) as $c => $n) {
        $mn[] = "$c ($n)";
    }
    $topRows[] = [$name, $m['unrecorded-writes'], au_pct($m['unrecorded-writes'], $m['routes']), $m['routes'], $m['raw'], $m['eloq'], implode(', ', $ctr), $mn ? implode(', ', $mn) : 'unmapped'];
}

$strictRows = [];
foreach ($classes as $c) {
    $strictRows[] = [$c, $tot[$c], $totStrict[$c], $tot3[$c]];
}
$transRows = [];
arsort($transition);
foreach ($transition as $k => $n) {
    if (explode(' -> ', $k)[0] !== explode(' -> ', $k)[1]) {
        $transRows[] = [$k, $n];
    }
}
$gateRows = [];
foreach ($byGate as $g => $m) {
    $gateRows[] = [$g, $m['routes'], $m['recorded'], $m['delegated'], $m['unrecorded-writes'], $m['no-writes-found'], $m['method-missing']];
}
$unresRows = [];
foreach (array_slice($unresolvedTally, 0, 15, true) as $k => $n) {
    $unresRows[] = [$k, $n];
}
$getTop = array_slice(array_values(array_filter($getWrites, fn ($g) => $g['certain_writes_in_body'] + $g['writes_via_callees'] > 0)), 0, 15);
$getRows = array_map(fn ($g) => [implode('|', $g['methods']), '`' . $g['uri'] . '`', $g['action'], $g['certain_writes_in_body'], $g['writes_via_callees'], implode(', ', array_slice($g['tables'], 0, 3)), $g['classification']], $getTop);
$getCertain = count(array_filter($getWrites, fn ($g) => $g['certain_writes_in_body'] + $g['writes_via_callees'] > 0));

// facts
$rawSites = $tot['raw'];
$eloqSites = $tot['eloq'];
$onlyRaw = count(array_filter($mutating, fn ($r) => $r['raw_writes'] > 0 && $r['eloquent_writes'] === 0));
$onlyEloq = count(array_filter($mutating, fn ($r) => $r['eloquent_writes'] > 0 && $r['raw_writes'] === 0));
$both = count(array_filter($mutating, fn ($r) => $r['eloquent_writes'] > 0 && $r['raw_writes'] > 0));
$anyWrite = count(array_filter($mutating, fn ($r) => $r['raw_writes'] + $r['eloquent_writes'] + $r['writes_via_callees'] > 0));
$publicNone = $byGate['none'] ?? ['routes' => 0];

$md = "# Coverage matrix: the mutation universe of the dev route table (Audit Log, track P1-C)\n\n";
$md .= "Generated `" . date('c') . "` by `docs/platform-services/audit-log/_evidence/coverage/au_route_universe.php` (seed `$seed`, " . round(microtime(true) - $startedAt, 1) . " s). Repo HEAD `" . substr($head, 0, 10) . "`. ";
$md .= "Source is the WORKING TREE, not HEAD" . ($dirty ? ' (uncommitted changes under `routes/`, `bootstrap/` or in an analysed file: ' . count($dirty) . ' listed in the meta file)' : '') . ". Tags: every number below is `verified` (the script ran and printed it) unless a line says otherwise; what the script *infers* is named as such.\n\n";
$md .= "**Re-run:** `php docs/platform-services/audit-log/_evidence/coverage/au_route_universe.php` (add `--seed=$seed` to get the same 10 validation picks).\n\n";
$md .= "## 1. What was counted\n\n";
$md .= "- Route table: `Route::getRoutes()`, **" . count($routeList) . "** routes registered, **" . count($mutating) . "** with POST, PUT, PATCH or DELETE (by method: " . implode(', ', array_map(fn ($k, $v) => "$k $v", array_keys($byMethod), $byMethod)) . "; a `match()` route counts once and shows in each method). "
    . "Action kinds: " . implode(', ', array_map(fn ($k, $v) => "$k $v", array_keys($kinds), $kinds)) . ".\n";
$md .= "- For each route the method body was read with php-parser (file and lines from Reflection). **Raw write** = `DB::table(..)->insert|insertOrIgnore|insertGetId|insertUsing|update|updateOrInsert|upsert|delete|truncate|increment|decrement`, `DB::insert|update|delete|statement|unprepared`, `Schema::create|table|drop|dropIfExists|rename` (the brief lists the first seven and `statement`; the rest are additions of this track). "
    . "**Eloquent write** = `->save|create|update|delete|forceDelete|restore|sync|attach` (brief) plus `updateOrCreate|firstOrCreate|forceCreate|destroy|insert|upsert|detach|syncWithoutDetaching|toggle|saveQuietly|createMany|increment|decrement|touch|push` and others (see the meta file) on a receiver that is a model, or whose type could not be worked out (those are counted too and flagged `uncertain`: **" . $tot['uncertain'] . "** of the " . ($tot['raw'] + $tot['eloq']) . " write sites).\n";
$md .= "- **Recorder call** = `EventRecorder->record`, `GtmAudit::record`, `LmsAudit::record`, `Automation Audit::record`, `TaskAuditService` (taskCreated, taskChanged, configChanged), `RoleRightsService` (replace, recordRole), `\$this->recordCrmAudit`, `\$this->logCompetencyActivity`, `\$this->logPerformanceActivity`, `\$this->logOnboardingActivity`. The first six (and `recordCrmAudit`) write `g2g_event` (the platform store); the three `log*Activity` helpers write their own tables. A **direct write to an audit table** (" . implode(', ', AuAnalyzer::AUDIT_TABLES) . ") also counts as a recorder (`direct-insert`); the strict column in section 5 shows the answer without that credit.\n";
$md .= "- **Classes.** `recorded`: a recorder call in the method body or in a same-class helper it calls (followed to depth 4). `delegated`: no recorder there, but ONE call into another application class (`\$this->svc->m()`, `app(X::class)->m()`, `X::m()`) reaches a method whose own body (or its same-class helpers) has a recorder. `unrecorded-writes`: writes found (in the body, its helpers, or the one-level callees) and no recorder anywhere on that path. `no-writes-found`: nothing found; this is NOT proof of no write (see limits). `method-missing` (added): the route names a class or method that does not exist, so it cannot dispatch.\n";
$md .= "- \"recorded\" means at least ONE recorder call on the path; it does not prove every write in the method is covered, and it does not say the call runs on every branch. `unverified`.\n\n";

$md .= "## 2. Totals\n\n";
$tRows = [];
foreach ($classes as $c) {
    $tRows[] = [$c, $tot[$c], au_pct($tot[$c], $tot['routes'])];
}
$md .= au_md_table(['class (primary, depth 1, audit-table credit)', 'routes', 'share'], $tRows);
$md .= "\nWrite sites found in method bodies and same-class helpers: **$rawSites raw**, **$eloqSites Eloquent** (" . $tot['uncertain'] . " of them with an unknown receiver type), plus writes reached only through one-level callees in **" . count(array_filter($mutating, fn ($r) => $r['writes_via_callees'] > 0)) . "** routes. Routes with any write found: **$anyWrite**. Routes writing ONLY through raw `DB::` calls: **$onlyRaw**; ONLY through Eloquent: **$onlyEloq**; both: **$both**.\n\n";
$md .= "Where a `recorded` route's trail goes: event store (`g2g_event`) **" . $sinkCount['event-store'] . "** routes, a bespoke `*_activity_log` helper **" . $sinkCount['bespoke-helper'] . "**, a direct insert into some other audit table **" . $sinkCount['direct-insert'] . "** (a route can be in more than one). `delegated` routes: " . $sinkCount['callee-only'] . ".\n\n";

$md .= "## 3. Module matrix (module = controller namespace under `App\\Http\\Controllers`)\n\n";
$md .= "Raw/Eloquent columns are write SITES in the route's own method and same-class helpers, summed over the module's routes (a method serving two routes counts twice).\n\n";
$md .= au_md_table(['module', 'mutating routes', 'raw writes', 'Eloquent writes', 'recorded', 'delegated', 'unrecorded-writes', 'no-writes-found', 'method-missing'], $modRows);

$md .= "\n## 4. The 15 largest `unrecorded-writes` modules\n\n";
$md .= au_md_table(['module', 'unrecorded-writes routes', 'share of module', 'module routes', 'raw', 'Eloquent', 'top controllers (routes)', 'menu guess (top level, routes)'], $topRows);

$md .= "\n## 5. How much the definition matters (sensitivity)\n\n";
$md .= au_md_table(['class', 'primary (depth 1, audit-table credit)', 'strict: the brief\'s recorder list only', 'depth 3 (follow callees of callees)'], $strictRows);
if ($transRows) {
    $md .= "\nRoutes whose class changes when delegation is followed to depth 3 instead of 1:\n\n" . au_md_table(['depth 1 -> depth 3', 'routes'], $transRows);
}

$md .= "\n## 6. By gate (what the route's middleware says about who can call it)\n\n";
$md .= "`token` = `api.token` present; `role-gated` = a profile/subject/anyaccess/capgate/platformright/menuright/task.permission style gate that resolves the caller itself; `session` = `auth` alias (Blade/web session); `none` = none of those (nothing in the middleware list says who the caller is).\n\n";
$md .= au_md_table(['gate', 'routes', 'recorded', 'delegated', 'unrecorded-writes', 'no-writes-found', 'method-missing'], $gateRows);

$idTab = [];
foreach ($idRows as $k => $m) {
    $idTab[] = [$k, $m['routes'], $m['recorded'], $m['delegated'], $m['unrecorded-writes'], $m['no-writes-found'], $m['method-missing']];
}
$md .= "\n### 6b. Where the actor comes from (first match wins, in the order listed)\n\n" . au_md_table(['actor source', 'routes', 'recorded', 'delegated', 'unrecorded-writes', 'no-writes-found', 'method-missing'], $idTab);
$md .= "\n`identity_hints` per route in the JSON says which: `helper:resolveApiIdentity` (the API trait), `session()`, `auth()`, `Auth::`, `request->user()`, `token-lookup` (PersonalAccessTokenResolver::findToken). A route whose actor cannot be found in the middleware or the method is where a recorder would have to write `actor_id = NULL`.\n";
$md .= "\n**Provenance of the code behind the " . count($mutating) . " routes** (git state of the file that holds the method body or the controller): clean " . $prov['clean'] . ", modified " . $prov['modified'] . ", added " . $prov['added'] . ", untracked " . $prov['untracked'] . ". Anything not clean is another session's work in progress (or this project's own) and can change between runs; `source_state` is in the JSON.\n";
$md .= "\n**Audit-writer routes:** $auditOnly mutating routes write ONLY to audit tables (they are loggers, for example `UserJourneyLogController@store`); they are counted `recorded` through the direct-insert credit.\n";
$md .= "\n## 7. GET routes whose method writes (extra: a capture keyed on the HTTP method would miss them)\n\n";
$md .= "**" . count($getWrites) . "** of " . count($getRoutes) . " GET-only routes have a write site in the body, a same-class helper or a one-level callee; **$getCertain** of them with at least one certain (not uncertain-receiver) write. Full list: `get-routes-with-writes.json`. The first rows with certain writes:\n\n";
$md .= au_md_table(['methods', 'uri', 'action', 'certain writes in body', 'via callees', 'tables', 'class'], $getRows);

$md .= "\n## 8. Unresolved delegation (listed, not guessed)\n\n";
$md .= "A call whose receiver's class could not be worked out is listed per route in `route-universe-dev.json` under `delegation.unresolved` (untyped `\$this->property`, a variable named like a service with no known type, `app(<string>)`). Method calls on plain variables of unknown type (collections, dates, strings) are only counted (`untyped_variable_calls`), not listed. **" . $meta['unresolved_distinct'] . "** distinct unresolved receivers across all routes. The most frequent:\n\n";
$md .= au_md_table(['reason | receiver', 'occurrences'], $unresRows);

$md .= "\n## 9. Facts that shape the design (read in the numbers above)\n\n";
$md .= "1. **" . $tot['unrecorded-writes'] . " of " . $tot['routes'] . " mutating routes (" . au_pct($tot['unrecorded-writes'], $tot['routes']) . ") write and record nothing** (primary definition); " . $tot['recorded'] . " are `recorded`, " . $tot['delegated'] . " `delegated`; " . $tot['no-writes-found'] . " found no write.\n";
$md .= "2. **Recording is split three ways**: of the " . $tot['recorded'] . " `recorded` routes, " . $sinkCount['event-store'] . " reach the event store, " . $sinkCount['bespoke-helper'] . " write a bespoke `*_activity_log` table through a trait helper, " . $sinkCount['direct-insert'] . " insert straight into some other audit table.\n";
$md .= "3. **Writes are overwhelmingly raw `DB::`** ($rawSites raw sites against $eloqSites Eloquent; $onlyRaw routes use raw only). A model-event or observer approach would see only the Eloquent share.\n";
$md .= "4. **" . ($publicNone['routes'] ?? 0) . " mutating routes carry no gate in their middleware list**; " . $idRows['none found anywhere']['routes'] . " of all " . count($mutating) . " have no actor source anywhere (section 6b). A capture layer cannot read the actor from one place: it is `api.token`, `resolveApiIdentity`, `session()` or `Auth`, depending on the route.\n";
$md .= "5. **" . $tot['method-missing'] . " routes point at methods that do not exist** (they cannot dispatch; the coverage figure above includes them in the denominator and shows them in their own column).\n";
$md .= "6. **" . count($getWrites) . " GET routes write** (section 7): method-based capture is not enough.\n";
$md .= "7. **" . count($shadowed) . " mutating routes are listed but unreachable** (a later route owns the same verb and path; list in the meta file).\n\n";

$md .= "## 10. Limits (said plainly)\n\n";
$md .= "- Static reading. Dynamic calls (`\$this->{\$name}()`, `call_user_func`, string container keys), writes through `\$model::create()` on a variable class, raw PDO, package-internal writes (for example `createToken()` writes `personal_access_tokens`) and queued jobs are not counted as writes; queue/mail/storage use is listed per route as `side_effects` only.\n";
$md .= "- Receiver types are inferred (typed parameters and properties, `new`, `app(X::class)`, `Model::`, `DB::table`); a receiver that stays unknown is counted as an `uncertain` write rather than dropped, so the write counts lean high, and `no-writes-found` leans low.\n";
$md .= "- One level of delegation, as the brief says: a recorder two classes down is not seen at depth 1 (section 5 shows what depth 3 would change).\n";
$md .= "- Laravel's `RouteCollection::addToCollections()` (vendor/laravel/framework/src/Illuminate/Routing/RouteCollection.php:59-69) keeps one route per exact verb-set+path in `getRoutes()` and one per verb+path in its match table, the LAST registered. A route that lost a verb to a later one is flagged `shadowed_verbs` and counted in fact 7; it stays in the matrix because it is registered.\n";
$md .= "- **The brief's 10-route validation by hand was NOT done** (the run was stopped on the lead's instruction to hand in early). The 10 routes drawn with seed `$seed` are in `validation-picks-seed$seed.json` and have NOT been read against the code, so there is no measured accuracy rate. Checked instead, during development only: about 30 routes sampled from the output (unrecorded-writes, delegated, recorded) by reading the analyser's own summary of each, and four methods read in source (departmentController@Update, leaveEncashmentController@store, OpportunityController@convertToOpportunity, EventBusController@replay). That found and fixed one miss (a capitalised `->Update(` call) and showed two limits: one level of delegation misses a writer two classes down, and writers reached through a constant class list (`app(\$class)`) are invisible. `unverified` beyond that.\n";
$md .= "- Routes it could not classify: " . $tot['method-missing'] . " point at a class or method that does not exist (class `method-missing`); every other route got one of the four classes, but `no-writes-found` (" . $tot['no-writes-found'] . ") includes empty stubs, report endpoints and AI calls AND any write the heuristic cannot see.\n";
$md .= "- Parse errors in analysed files: " . ($an->parseErrors ? json_encode($an->parseErrors) : 'none') . ". Load errors: " . ($an->loadErrors ? count($an->loadErrors) . ' (see meta)' : 'none') . ".\n";
file_put_contents($outDir . '/coverage-matrix.md', $md);

echo 'profile seconds: ' . json_encode(array_map(fn ($x) => round($x, 1), $prof)) . "
";
echo 'routes=' . count($routeList) . ' mutating=' . count($mutating) . ' get-only=' . count($getRoutes) . ' seed=' . $seed . ' seconds=' . round(microtime(true) - $startedAt, 1) . "\n";
echo json_encode(['totals' => array_intersect_key($tot, array_flip($classes)), 'strict' => $totStrict, 'depth3' => $tot3, 'raw_sites' => $rawSites, 'eloq_sites' => $eloqSites, 'uncertain' => $tot['uncertain'], 'get_writes' => count($getWrites), 'parse_errors' => count($an->parseErrors), 'load_errors' => count($an->loadErrors)]) . "\n";

if (! isset($opts['skip-oob']) && is_file(__DIR__ . '/au_out_of_band.php')) {
    require __DIR__ . '/au_out_of_band.php';
    au_out_of_band_run($an, $repo, $outDir, $menu->available);
}
