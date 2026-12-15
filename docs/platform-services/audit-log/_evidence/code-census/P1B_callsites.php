<?php
/**
 * P1B_callsites.php - READ-ONLY AST census of the audit call sites (Audit Log project, track P1-B).
 * Parses PHP source with nikic/php-parser. Does NOT boot Laravel, does NOT touch a database, does NOT use the network.
 *
 * What it finds (app/, database/migrations, routes/):
 *   - every call of EventRecorder::record, and of its wrappers: GtmAudit::record, LmsAudit::record, Automation Audit::record, SignalAudit::record,
 *     TaskAuditService::taskChanged|taskCreated|configChanged, HasCrmAuditTrail::recordCrmAudit, RoleRightsService::record|recordRole,
 *     logCompetencyActivity, logPerformanceActivity, logOnboardingActivity.
 * For each call: module folder, class::method, visibility, argument style (named / positional), whether acting_for is passed, and the context flags
 * (inside a DB::transaction closure, between beginTransaction and commit, after a transaction block, inside DB::afterCommit, inside a try/catch that
 * does not rethrow).
 *
 * Usage: php P1B_callsites.php > P1B_callsites.tsv
 */
$ROOT = 'C:/Users/MILAN/Downloads/hp_erp';
require $ROOT . '/vendor/autoload.php';

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

const REC = 'App\\Services\\Events\\EventRecorder';
const TAS = 'App\\Services\\TaskManagement\\TaskAuditService';
const RRS = 'App\\Services\\Rbac\\RoleRightsService';

$parser = (new ParserFactory())->createForNewestSupportedVersion();
$printer = new Standard();
$finder = new NodeFinder();

$files = [];
foreach (['app', 'database/migrations', 'routes'] as $d) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$ROOT/$d", FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile() && substr($f->getFilename(), -4) === '.php') {
            $files[] = str_replace('\\', '/', $f->getPathname());
        }
    }
}
sort($files);

$needles = ['record(', 'taskChanged', 'taskCreated', 'configChanged', 'recordCrmAudit', 'logCompetencyActivity', 'logPerformanceActivity', 'logOnboardingActivity', 'recordRole'];

function moduleOf(string $rel): string
{
    if (preg_match('#^app/Http/Controllers/Api/([^/]+)/#', $rel, $m)) return 'Api/' . $m[1];
    if (preg_match('#^app/Http/Controllers/Api/([^/]+)\.php$#', $rel)) return 'Api (root controllers)';
    if (preg_match('#^app/Http/Controllers/([^/]+)/#', $rel, $m)) return 'Controllers/' . $m[1];
    if (preg_match('#^app/Domain/([^/]+)/#', $rel, $m)) return 'Domain/' . $m[1];
    if (preg_match('#^app/Services/([^/]+)/#', $rel, $m)) return 'Services/' . $m[1];
    if (preg_match('#^app/Console/#', $rel)) return 'Console';
    if (preg_match('#^app/Jobs/#', $rel)) return 'Jobs';
    if (preg_match('#^app/Support/([^/]+)/#', $rel, $m)) return 'Support/' . $m[1];
    if (preg_match('#^app/Http/Middleware/#', $rel)) return 'Middleware';
    if (preg_match('#^database/migrations/#', $rel)) return 'database/migrations';
    if (preg_match('#^routes/#', $rel)) return 'routes';
    if (preg_match('#^app/([^/]+)/#', $rel, $m)) return 'app/' . $m[1];
    return 'other';
}

function climbTo(Node $n, string $cls): ?Node
{
    for ($p = $n->getAttribute('parent'); $p !== null; $p = $p->getAttribute('parent')) {
        if ($p instanceof $cls) return $p;
    }
    return null;
}

function callName(Node $n): ?string
{
    if (($n instanceof Node\Expr\StaticCall || $n instanceof Node\Expr\MethodCall || $n instanceof Node\Expr\NullsafeMethodCall) && $n->name instanceof Node\Identifier) {
        return $n->name->toString();
    }
    if ($n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Name) {
        return $n->name->toString();
    }
    return null;
}

/** Type of an expression, when it can be told from the source alone (FQCN string) or null. */
function exprType(Node $e, ?array $props, ?Node $fn, ?Node\Stmt\ClassLike $cls, int $depth = 0): ?string
{
    if ($depth > 4) return null;
    if ($e instanceof Node\Expr\FuncCall && $e->name instanceof Node\Name && in_array($e->name->toString(), ['app', 'resolve'], true)) {
        $a = $e->args[0] ?? null;
        if ($a && $a->value instanceof Node\Expr\ClassConstFetch && $a->value->class instanceof Node\Name && $a->value->name instanceof Node\Identifier && $a->value->name->toString() === 'class') {
            return $a->value->class->toString();
        }
        return null;
    }
    if ($e instanceof Node\Expr\New_ && $e->class instanceof Node\Name) {
        return $e->class->toString();
    }
    if ($e instanceof Node\Expr\PropertyFetch && $e->var instanceof Node\Expr\Variable && $e->var->name === 'this' && $e->name instanceof Node\Identifier) {
        return $props[$e->name->toString()] ?? null;
    }
    if ($e instanceof Node\Expr\Variable && $e->name === 'this') {
        return $cls && isset($cls->namespacedName) ? $cls->namespacedName->toString() : null;
    }
    if ($e instanceof Node\Expr\Variable && is_string($e->name) && $fn) {
        // a typed parameter?
        foreach ($fn->getParams() as $p) {
            if ($p->var instanceof Node\Expr\Variable && $p->var->name === $e->name) {
                return typeName($p->type);
            }
        }
        // the first assignment to it in this function, before the use
        $assigns = (new NodeFinder())->find($fn->getStmts() ?? [], fn (Node $x) => $x instanceof Node\Expr\Assign && $x->var instanceof Node\Expr\Variable && $x->var->name === $e->name);
        usort($assigns, fn ($a, $b) => $a->getStartLine() <=> $b->getStartLine());
        foreach ($assigns as $as) {
            if ($as->getStartLine() <= $e->getStartLine()) {
                $t = exprType($as->expr, $props, $fn, $cls, $depth + 1);
                if ($t) return $t;
            }
        }
    }
    return null;
}

function typeName($t): ?string
{
    if ($t instanceof Node\NullableType) return typeName($t->type);
    if ($t instanceof Node\Name) return $t->toString();
    return null;
}

function classProps(Node\Stmt\ClassLike $cls): array
{
    $props = [];
    foreach ($cls->getMethods() as $m) {
        if ($m->name->toString() === '__construct') {
            foreach ($m->params as $p) {
                if ($p->flags !== 0 && $p->var instanceof Node\Expr\Variable && is_string($p->var->name)) {
                    $props[$p->var->name] = typeName($p->type);
                }
            }
        }
    }
    foreach ($cls->stmts as $s) {
        if ($s instanceof Node\Stmt\Property) {
            foreach ($s->props as $pp) {
                $props[$pp->name->toString()] = typeName($s->type);
            }
        }
    }
    // $this->x = app(Foo::class) / new Foo   (untyped properties)
    $assigns = (new NodeFinder())->find($cls->stmts, fn (Node $x) => $x instanceof Node\Expr\Assign && $x->var instanceof Node\Expr\PropertyFetch
        && $x->var->var instanceof Node\Expr\Variable && $x->var->var->name === 'this' && $x->var->name instanceof Node\Identifier);
    foreach ($assigns as $as) {
        $n = $as->var->name->toString();
        if (empty($props[$n])) {
            $t = exprType($as->expr, $props, null, $cls);
            if ($t) $props[$n] = $t;
        }
    }
    return $props;
}

function throwsInside(array $stmts): bool
{
    return (bool) (new NodeFinder())->findFirst($stmts, fn (Node $n) => $n instanceof Node\Stmt\Throw_ || $n instanceof Node\Expr\Throw_);
}

function calls(array $stmts, array $names): array
{
    return (new NodeFinder())->find($stmts, fn (Node $n) => in_array(callName($n), $names, true)
        && ($n instanceof Node\Expr\StaticCall || $n instanceof Node\Expr\MethodCall || $n instanceof Node\Expr\FuncCall));
}

$out = [];
$header = ['file', 'line', 'module', 'class', 'method', 'visibility', 'unit', 'kind', 'receiver', 'args', 'npos', 'named', 'acting_for', 'spread',
    'in_txn_closure', 'in_begin_commit', 'after_txn_block', 'after_commit_cb', 'swallow_try', 'catch_types', 'wrapper_swallows', 'primary', 'helper_callers', 'catch_logs'];
echo implode("\t", $header), "\n";

$wrapperSwallows = ['GtmAudit::record' => 1, 'LmsAudit::record' => 1, 'AutomationAudit::record' => 1, 'TaskAuditService::taskChanged' => 1, 'TaskAuditService::taskCreated' => 1, 'TaskAuditService::configChanged' => 1];

foreach ($files as $path) {
    $code = file_get_contents($path);
    $hit = false;
    foreach ($needles as $nd) {
        if (strpos($code, $nd) !== false) { $hit = true; break; }
    }
    if (!$hit) continue;
    $rel = substr($path, strlen($ROOT) + 1);
    try {
        $stmts = $parser->parse($code);
        $traverser = new NodeTraverser(new NameResolver(), new ParentConnectingVisitor());
        $stmts = $traverser->traverse($stmts);
    } catch (Throwable $e) {
        fwrite(STDERR, "PARSE FAIL $rel: " . $e->getMessage() . "\n");
        continue;
    }

    $all = $finder->find($stmts, fn (Node $n) => $n instanceof Node\Expr\StaticCall || $n instanceof Node\Expr\MethodCall || $n instanceof Node\Expr\NullsafeMethodCall);
    $propsCache = [];
    foreach ($all as $c) {
        $m = callName($c);
        if ($m === null) continue;
        if (!in_array($m, ['record', 'taskChanged', 'taskCreated', 'configChanged', 'recordCrmAudit', 'logCompetencyActivity', 'logPerformanceActivity', 'logOnboardingActivity', 'recordRole'], true)) continue;

        $cls = climbTo($c, Node\Stmt\ClassLike::class);
        $fn = climbTo($c, Node\Stmt\ClassMethod::class) ?: climbTo($c, Node\Stmt\Function_::class);
        $clsName = $cls && isset($cls->namespacedName) ? $cls->namespacedName->toString() : ($cls && $cls->name ? $cls->name->toString() : '(file)');
        $props = [];
        if ($cls instanceof Node\Stmt\ClassLike) {
            $key = spl_object_id($cls);
            $propsCache[$key] ??= classProps($cls);
            $props = $propsCache[$key];
        }

        $kind = null;
        $recvText = '';
        $recvType = null;
        if ($c instanceof Node\Expr\StaticCall) {
            $cn = $c->class instanceof Node\Name ? $c->class->toString() : '?';
            $recvText = $cn;
            if ($m === 'record') {
                $kind = match ($cn) {
                    'App\\Domain\\Gtm\\GtmAudit' => 'GtmAudit::record',
                    'App\\Services\\Lms\\LmsAudit' => 'LmsAudit::record',
                    'App\\Domain\\Automation\\Support\\Audit' => 'AutomationAudit::record',
                    'App\\Domain\\Signals\\Review\\SignalAudit' => 'SignalAudit::record',
                    default => null,
                };
                if ($kind === null && ($cn === 'self' || $cn === 'static')) {
                    // a static record() of the class itself: only interesting inside the wrappers themselves
                    $kind = null;
                }
            }
        } else {
            $recvType = exprType($c->var, $props, $fn, $cls);
            $recvText = preg_replace('/\s+/', ' ', $printer->prettyPrintExpr($c->var));
            if (strlen($recvText) > 70) $recvText = substr($recvText, 0, 70) . '...';
            $isThis = $c->var instanceof Node\Expr\Variable && $c->var->name === 'this';
            if ($m === 'record') {
                if ($recvType === REC) {
                    $kind = 'EventRecorder::record';
                } elseif ($isThis && $clsName === RRS) {
                    $kind = 'RoleRightsService::record';
                } elseif (is_string($recvType) && preg_match('/EventRecorder$/', $recvType)) {
                    $kind = 'EventRecorder::record';   // a test double or subclass
                }
            } elseif (in_array($m, ['taskChanged', 'taskCreated', 'configChanged'], true)) {
                if ($recvType === TAS) $kind = 'TaskAuditService::' . $m;
                elseif ($isThis && $clsName === TAS) $kind = null;   // inside the service itself
            } elseif ($m === 'recordCrmAudit' && $isThis) {
                $kind = 'HasCrmAuditTrail::recordCrmAudit';
            } elseif (in_array($m, ['logCompetencyActivity', 'logPerformanceActivity', 'logOnboardingActivity'], true) && $isThis) {
                $kind = $m;
            } elseif ($m === 'recordRole') {
                if ($recvType === RRS || ($isThis && $clsName === RRS)) $kind = 'RoleRightsService::recordRole';
            }
        }
        if ($kind === null) {
            if (getenv('P1B_UNRESOLVED') && $m === 'record') {
                fwrite(STDERR, "UNRESOLVED	$rel:" . $c->getStartLine() . "	" . ($recvType ?? 'null') . "	$recvText
");
            }
            continue;
        }

        // arguments
        $npos = 0; $named = []; $spread = 0;
        foreach ($c->args as $a) {
            if (!$a instanceof Node\Arg) continue;
            if ($a->unpack) $spread = 1;
            if ($a->name !== null) $named[] = $a->name->toString(); else $npos++;
        }
        $style = $named === [] ? 'positional' : ($npos === 0 ? 'named' : 'mixed');
        $acting = (in_array('actingForId', $named, true) || in_array('acting_for_id', $named, true) || ($kind === 'EventRecorder::record' && $npos >= 11)) ? 1 : 0;

        // context
        $inTxn = 0; $afterCb = 0; $swallowTry = 0; $catchTypes = []; $catchLogs = [];
        $prev = $c;
        for ($p = $c->getAttribute('parent'); $p !== null; $prev = $p, $p = $p->getAttribute('parent')) {
            if (($p instanceof Node\Expr\Closure || $p instanceof Node\Expr\ArrowFunction)) {
                $arg = $p->getAttribute('parent');
                $call = $arg instanceof Node\Arg ? $arg->getAttribute('parent') : null;
                if ($call && callName($call) === 'transaction') $inTxn = 1;
                if ($call && callName($call) === 'afterCommit') $afterCb = 1;
            }
            if ($p instanceof Node\Stmt\TryCatch && in_array($prev, $p->stmts, true)) {
                foreach ($p->catches as $ct) {
                    $types = array_map(fn ($t) => $t->toString(), $ct->types);
                    if (!throwsInside($ct->stmts)) {
                        $swallowTry = 1;
                        $catchTypes[] = implode('|', $types);
                        // does the swallowing catch leave any trace (Log::*, report(), logger(), error_log)?
                        $logs = (new NodeFinder())->findFirst($ct->stmts, fn (Node $x) => ($x instanceof Node\Expr\StaticCall || $x instanceof Node\Expr\MethodCall || $x instanceof Node\Expr\FuncCall)
                            && in_array(callName($x), ['warning', 'error', 'info', 'notice', 'critical', 'alert', 'emergency', 'debug', 'report', 'logger', 'error_log', 'log'], true));
                        $catchLogs[] = $logs ? 'logs' : 'SILENT';
                    }
                }
            }
            if ($p === $fn) break;
        }
        // begin/commit and after-block inside the same function
        $inBegin = 0; $afterBlock = 0;
        if ($fn && $fn->getStmts()) {
            $bodyStmts = $fn->getStmts();
            $begins = array_map(fn ($n) => $n->getStartLine(), calls($bodyStmts, ['beginTransaction']));
            $ends = array_map(fn ($n) => $n->getStartLine(), array_merge(calls($bodyStmts, ['commit']), calls($bodyStmts, ['rollBack'])));
            sort($begins); sort($ends);
            foreach ($begins as $b) {
                if ($b < $c->getStartLine()) {
                    $nextEnd = null;
                    foreach ($ends as $e2) { if ($e2 > $b) { $nextEnd = $e2; break; } }
                    if ($nextEnd === null || $nextEnd > $c->getStartLine()) $inBegin = 1;
                }
            }
            foreach ($ends as $e2) {
                if ($e2 < $c->getStartLine() && $begins !== [] && min($begins) < $e2 && !$inBegin) $afterBlock = 1;
            }
            foreach (calls($bodyStmts, ['transaction']) as $t) {
                if ($t->getEndLine() < $c->getStartLine()) $afterBlock = 1;
            }
        }
        $ws = $wrapperSwallows[$kind] ?? 0;
        if ($swallowTry || $ws) $primary = 'swallowed';
        elseif ($inTxn || $inBegin) $primary = 'in-transaction';
        elseif ($afterCb || $afterBlock) $primary = 'after-commit';
        else $primary = 'bare';

        $vis = $fn instanceof Node\Stmt\ClassMethod ? ($fn->isPublic() ? 'public' : ($fn->isProtected() ? 'protected' : 'private')) : ($fn ? 'function' : 'top-level');
        $unit = 'service/domain';
        if (str_starts_with($rel, 'app/Http/Controllers')) $unit = 'controller';
        elseif (str_starts_with($rel, 'app/Console')) $unit = 'command';
        elseif (str_starts_with($rel, 'app/Jobs')) $unit = 'job';
        elseif (str_starts_with($rel, 'database/migrations')) $unit = 'migration';
        elseif (str_starts_with($rel, 'routes')) $unit = 'route-file';
        elseif (str_starts_with($rel, 'app/Http/Middleware')) $unit = 'middleware';

        // a private or protected method is reached through its callers in the same class: count them (the "effective" number of sites behind one direct call)
        $helperCallers = '';
        if ($fn instanceof Node\Stmt\ClassMethod && !$fn->isPublic() && $cls instanceof Node\Stmt\ClassLike) {
            $mname = $fn->name->toString();
            $helperCallers = (string) count((new NodeFinder())->find($cls->stmts, fn (Node $x) => ($x instanceof Node\Expr\MethodCall || $x instanceof Node\Expr\StaticCall)
                && $x->name instanceof Node\Identifier && $x->name->toString() === $mname
                && (($x instanceof Node\Expr\MethodCall && $x->var instanceof Node\Expr\Variable && $x->var->name === 'this')
                    || ($x instanceof Node\Expr\StaticCall && $x->class instanceof Node\Name && in_array($x->class->toString(), ['self', 'static'], true)))));
        }
        $row = [
            $rel, $c->getStartLine(), moduleOf($rel), $clsName, $fn ? ($fn instanceof Node\Stmt\ClassMethod ? $fn->name->toString() : $fn->name->toString()) : '-', $vis, $unit, $kind, $recvText,
            $style, $npos, implode(',', $named), $acting, $spread, $inTxn, $inBegin, $afterBlock, $afterCb, $swallowTry, implode(';', array_unique($catchTypes)), $ws, $primary, $helperCallers, implode(';', array_unique($catchLogs)),
        ];
        echo implode("\t", array_map(fn ($v) => str_replace(["\t", "\n"], ' ', (string) $v), $row)), "\n";
    }
}
