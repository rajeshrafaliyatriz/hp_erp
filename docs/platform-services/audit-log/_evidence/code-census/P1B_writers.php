<?php
/**
 * P1B_writers.php - READ-ONLY AST census of the WRITERS of the audit-ish tables (Audit Log project, track P1-B, brief item 1b).
 * Parses PHP source with nikic/php-parser. No Laravel boot, no database, no network.
 *
 * For every table in $TABLES it finds, in app/ and database/migrations and routes/:
 *   - query-builder chains rooted at DB::table('T') / ->table('T') / ->from('T') that end in insert, insertGetId, insertOrIgnore, upsert, updateOrInsert, update, delete, truncate, increment
 *   - raw SQL strings (INSERT INTO / UPDATE / DELETE FROM / TRUNCATE on T) given to DB::statement / DB::insert / DB::update / DB::delete / DB::unprepared
 *   - Eloquent writes (::create, ::insert, ->save, ::updateOrCreate, ::firstOrCreate, ->update, ->delete) on the models that map to those tables
 * For each write: file:line, class::method, operation, whether it is inside a DB::transaction closure, inside a swallowing try/catch, and the enclosing method's visibility.
 *
 * Usage: php P1B_writers.php > P1B_writers.tsv
 */
$ROOT = 'C:/Users/MILAN/Downloads/hp_erp';
require $ROOT . '/vendor/autoload.php';

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\ParserFactory;

$TABLES = [
    'ai_audit_logs', 'ai_usage_events', 'career_journey', 'competency_rating_history', 'crm_inbound_events', 'crm_invoice_status_history', 'crm_opportunity_stage_history',
    'crm_purchase_order_status_history', 'crm_quote_status_history', 'crm_sales_order_status_history', 'crm_sms_log', 'crm_ticket_status_history', 'department_process_run_events',
    'document_history', 'document_library_history', 'g2g_connector_setting_audits', 'g2g_event_delivery', 'g2g_offer_readiness_log', 'g2g_opportunity_events', 'g2g_signal_scan_log',
    'group_switch_audit', 'gtm_deal_stage_history', 'gtm_inbound_events', 'menu_right_shadow_log', 's_competency_activity_log', 's_performance_activity_log',
    'talent_onboarding_activity_log', 'talent_onboarding_journey_stages', 'talent_onboarding_journeys', 'task_status_history', 'tbl_user_journey_logs',
    'task_management_audit_logs', 'recruiter_performance_history', 'calendar_events', 'task_management_calendar_events', 'g2g_agent_tool_calls', 'g2g_platform_task_runs',
    'hrms_attendance_edits', 'hrms_employee_roster_provenance', 'g2g_terminology',
];
$MODELS = [
    'App\\Models\\TblUserJourneyLog' => 'tbl_user_journey_logs', 'App\\Models\\talent\\OnboardingJourney' => 'talent_onboarding_journeys',
    'App\\Models\\Performance\\PerformanceActivityLog' => 's_performance_activity_log', 'App\\Models\\Onboarding\\OnboardingJourneyStage' => 'talent_onboarding_journey_stages',
    'App\\Models\\Onboarding\\OnboardingJourney' => 'talent_onboarding_journeys', 'App\\Models\\Onboarding\\OnboardingActivityLog' => 'talent_onboarding_activity_log',
    'App\\Models\\Idms\\DocumentHistory' => 'document_history', 'App\\Domain\\Signals\\Market\\ScanLog' => 'g2g_signal_scan_log',
    'App\\Domain\\Signals\\Market\\OpportunityEvent' => 'g2g_opportunity_events', 'App\\Models\\Competency\\CompetencyActivityLog' => 's_competency_activity_log',
];
$WRITE_METHODS = ['insert', 'insertGetId', 'insertOrIgnore', 'insertUsing', 'upsert', 'updateOrInsert', 'update', 'delete', 'truncate', 'increment', 'decrement', 'forceDelete'];
$MODEL_WRITES = ['create', 'insert', 'save', 'updateOrCreate', 'firstOrCreate', 'update', 'delete', 'forceCreate', 'createMany', 'saveMany', 'truncate'];

$parser = (new ParserFactory())->createForNewestSupportedVersion();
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

function climbTo(Node $n, string $cls): ?Node
{
    for ($p = $n->getAttribute('parent'); $p !== null; $p = $p->getAttribute('parent')) {
        if ($p instanceof $cls) return $p;
    }
    return null;
}
function callName(Node $n): ?string
{
    if (($n instanceof Node\Expr\StaticCall || $n instanceof Node\Expr\MethodCall || $n instanceof Node\Expr\NullsafeMethodCall) && $n->name instanceof Node\Identifier) return $n->name->toString();
    if ($n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Name) return $n->name->toString();
    return null;
}
function throwsInside(array $stmts): bool
{
    return (bool) (new NodeFinder())->findFirst($stmts, fn (Node $n) => $n instanceof Node\Stmt\Throw_ || $n instanceof Node\Expr\Throw_);
}
/** the string literal table name of the root of a call chain: DB::table('x') / ->table('x') / ->from('x'), else null */
function chainRootTable(Node $call): ?string
{
    $n = $call;
    for ($i = 0; $i < 40; $i++) {
        if ($n instanceof Node\Expr\MethodCall || $n instanceof Node\Expr\NullsafeMethodCall) {
            $name = $n->name instanceof Node\Identifier ? $n->name->toString() : '';
            if (in_array($name, ['table', 'from'], true) && isset($n->args[0]) && $n->args[0]->value instanceof Node\Scalar\String_) {
                return preg_replace('/\s+as\s+\w+$/i', '', $n->args[0]->value->value);
            }
            $n = $n->var;
            continue;
        }
        if ($n instanceof Node\Expr\StaticCall) {
            $name = $n->name instanceof Node\Identifier ? $n->name->toString() : '';
            if (in_array($name, ['table'], true) && isset($n->args[0]) && $n->args[0]->value instanceof Node\Scalar\String_) {
                return preg_replace('/\s+as\s+\w+$/i', '', $n->args[0]->value->value);
            }
            return null;
        }
        return null;
    }
    return null;
}

echo implode("\t", ['table', 'file', 'line', 'class', 'method', 'visibility', 'operation', 'via', 'in_txn_closure', 'swallow_try', 'catch_logs']), "\n";
$tableSet = array_flip($TABLES);

foreach ($files as $path) {
    $code = file_get_contents($path);
    $hit = false;
    foreach ($TABLES as $t) { if (strpos($code, $t) !== false) { $hit = true; break; } }
    if (!$hit) { foreach (array_keys($MODELS) as $m) { $short = substr($m, strrpos($m, '\\') + 1); if (strpos($code, $short) !== false) { $hit = true; break; } } }
    if (!$hit) continue;
    $rel = substr($path, strlen($ROOT) + 1);
    try {
        $stmts = $parser->parse($code);
        $traverser = new NodeTraverser(new NameResolver(), new ParentConnectingVisitor());
        $stmts = $traverser->traverse($stmts);
    } catch (Throwable $e) {
        fwrite(STDERR, "PARSE FAIL $rel\n");
        continue;
    }
    $calls = $finder->find($stmts, fn (Node $n) => $n instanceof Node\Expr\MethodCall || $n instanceof Node\Expr\StaticCall || $n instanceof Node\Expr\NullsafeMethodCall);
    foreach ($calls as $c) {
        $m = callName($c);
        if ($m === null) continue;
        $table = null; $via = null; $op = $m;
        if (in_array($m, $WRITE_METHODS, true)) {
            $root = chainRootTable($c);
            if ($root !== null && isset($tableSet[$root])) { $table = $root; $via = 'query-builder'; }
        }
        // Eloquent on a mapped model
        if ($table === null && in_array($m, $MODEL_WRITES, true) && $c instanceof Node\Expr\StaticCall && $c->class instanceof Node\Name) {
            $cn = $c->class->toString();
            if (isset($MODELS[$cn])) { $table = $MODELS[$cn]; $via = 'model ' . substr($cn, strrpos($cn, '\\') + 1); }
        }
        // raw SQL
        if ($table === null && in_array($m, ['statement', 'insert', 'update', 'delete', 'unprepared', 'affectingStatement'], true) && isset($c->args[0]) && $c->args[0]->value instanceof Node\Scalar\String_) {
            $sql = $c->args[0]->value->value;
            foreach ($TABLES as $t) {
                if (preg_match('/\b(INSERT\s+(IGNORE\s+)?INTO|UPDATE|DELETE\s+FROM|TRUNCATE(\s+TABLE)?|REPLACE\s+INTO)\s+`?' . preg_quote($t, '/') . '`?\b/i', $sql)) {
                    $table = $t; $via = 'raw SQL'; $op = strtoupper(preg_replace('/\s.*/', '', trim($sql)));
                    break;
                }
            }
        }
        if ($table === null) continue;

        $cls = climbTo($c, Node\Stmt\ClassLike::class);
        $fn = climbTo($c, Node\Stmt\ClassMethod::class) ?: climbTo($c, Node\Stmt\Function_::class);
        $clsName = $cls && isset($cls->namespacedName) ? $cls->namespacedName->toString() : ($cls && $cls->name ? $cls->name->toString() : '(file)');
        $inTxn = 0; $swallow = 0; $logs = [];
        $prev = $c;
        for ($p = $c->getAttribute('parent'); $p !== null; $prev = $p, $p = $p->getAttribute('parent')) {
            if ($p instanceof Node\Expr\Closure || $p instanceof Node\Expr\ArrowFunction) {
                $arg = $p->getAttribute('parent');
                $call = $arg instanceof Node\Arg ? $arg->getAttribute('parent') : null;
                if ($call && callName($call) === 'transaction') $inTxn = 1;
            }
            if ($p instanceof Node\Stmt\TryCatch && in_array($prev, $p->stmts, true)) {
                foreach ($p->catches as $ct) {
                    if (!throwsInside($ct->stmts)) {
                        $swallow = 1;
                        $l = $finder->findFirst($ct->stmts, fn (Node $x) => in_array(callName($x), ['warning', 'error', 'info', 'notice', 'critical', 'report', 'logger', 'error_log', 'log'], true));
                        $logs[] = $l ? 'logs' : 'SILENT';
                    }
                }
            }
            if ($p === $fn) break;
        }
        $vis = $fn instanceof Node\Stmt\ClassMethod ? ($fn->isPublic() ? 'public' : ($fn->isProtected() ? 'protected' : 'private')) : ($fn ? 'function' : 'top-level');
        $fname = $fn ? $fn->name->toString() : '-';
        echo implode("\t", [$table, $rel, $c->getStartLine(), $clsName, $fname, $vis, $op, $via, $inTxn, $swallow, implode(';', array_unique($logs))]), "\n";
    }
}
