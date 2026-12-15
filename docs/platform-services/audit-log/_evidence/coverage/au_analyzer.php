<?php
/**
 * SELECT/SHOW only. This file is a static analyser: it parses PHP source with nikic/php-parser (already in vendor/) and touches no database.
 *
 * Audit Log track P1-C. Used by au_route_universe.php (routes) and au_out_of_band.php (commands, jobs, listeners).
 *
 * WHAT IT DOES
 *   For one function body (a controller method, a closure, a command's handle()) it finds
 *     - raw writes       DB::table(..)->insert|insertOrIgnore|insertGetId|insertUsing|update|updateOrInsert|upsert|delete|truncate|increment|decrement,
 *                        DB::insert|update|delete|statement|unprepared, Schema::create|table|drop|dropIfExists|rename (kind "ddl")
 *     - eloquent writes  ->save|create|update|delete|forceDelete|restore|sync|attach (the brief's list) plus updateOrCreate, firstOrCreate, forceCreate, destroy, insert,
 *                        insertGetId, upsert, detach, syncWithoutDetaching, toggle, saveQuietly, updateQuietly, deleteQuietly, createMany, saveMany, increment, decrement, truncate, push, touch
 *                        on a receiver that is (or may be) an Eloquent model. A receiver whose type cannot be worked out is counted as "uncertain", never silently dropped.
 *     - recorder calls   the primitives named in the brief (see RECORDER_STATIC / RECORDER_CLASS_METHODS / RECORDER_THIS_METHODS below)
 *     - calls to follow  $this->helper() (same class, followed to depth 4), and calls into other app classes (followed to the depth the caller asks for)
 *
 * HOW A RECEIVER'S TYPE IS WORKED OUT (flow-insensitive, one function at a time)
 *   typed parameters; typed or constructor-assigned properties; `$x = new X`, `$x = app(X::class)`, `$x = Model::...`, `$x = DB::table(..)`; foreach value variables
 *   inherit the element type of the iterated expression. Anything else is "unknown" and is reported as such.
 */

declare(strict_types=1);

use PhpParser\Error as PhpParserError;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

final class AuAnalyzer
{
    // ---- the patterns (documented in coverage-matrix.md; change them here and re-run) -------------------------------------------------------------------------

    /** terminal methods on a DB:: query builder chain that write */
    public const RAW_DB_TERMINALS = ['insert', 'insertOrIgnore', 'insertGetId', 'insertUsing', 'update', 'updateOrInsert', 'upsert', 'delete', 'truncate', 'increment', 'decrement', 'incrementEach', 'decrementEach', 'statement', 'unprepared'];
    /** the subset the brief lists */
    public const RAW_DB_BRIEF = ['insert', 'update', 'delete', 'upsert', 'insertGetId', 'updateOrInsert', 'truncate', 'statement'];
    /** DB::<name>(...) directly */
    public const RAW_DB_STATIC = ['insert', 'update', 'delete', 'statement', 'unprepared'];
    /** Schema::<name>(...) */
    public const DDL_STATIC = ['create', 'table', 'drop', 'dropIfExists', 'rename', 'dropColumns'];
    /** the brief's Eloquent list */
    public const ELOQUENT_CORE = ['save', 'create', 'update', 'delete', 'forceDelete', 'restore', 'sync', 'attach'];
    /** additions of this track (each one is a write on a model or a relation) */
    public const ELOQUENT_EXTRA = ['updateOrCreate', 'firstOrCreate', 'forceCreate', 'destroy', 'insert', 'insertGetId', 'insertOrIgnore', 'upsert', 'detach', 'syncWithoutDetaching', 'toggle', 'saveQuietly',
        'updateQuietly', 'deleteQuietly', 'createMany', 'createQuietly', 'saveMany', 'increment', 'decrement', 'truncate', 'push', 'touch', 'updateExistingPivot', 'forceDeleteQuietly', 'restoreQuietly'];
    /** write-only names that, on an unknown receiver, are far more likely a query builder than a model */
    public const BUILDER_ONLY = ['insertGetId', 'insertOrIgnore', 'insertUsing', 'updateOrInsert', 'upsert', 'truncate', 'incrementEach', 'decrementEach'];

    /** recorder primitives: FQN => methods that record ('*' = any, with an exception list in RECORDER_EXCEPT) */
    public const RECORDER_CLASS_METHODS = [
        'App\\Services\\Events\\EventRecorder' => ['*'],
        'App\\Domain\\Gtm\\GtmAudit' => ['record'],
        'App\\Services\\Lms\\LmsAudit' => ['record'],
        'App\\Domain\\Automation\\Support\\Audit' => ['record'],
        'App\\Services\\TaskManagement\\TaskAuditService' => ['taskCreated', 'taskChanged', 'configChanged'],
        'App\\Services\\Rbac\\RoleRightsService' => ['replace', 'recordRole'],
        // 15 Dec 2026: the Audit Log's own write path (Audit::event(...)->write(); EmployeeChanges::record() is the employee save's wrapper).
        'App\\Domain\\Audit\\Audit' => ['event'],
        'App\\Domain\\Audit\\Adopt\\EmployeeChanges' => ['record'],
    ];
    /** $this->method() recorder primitives (trait / base-class helpers) and the sink they write to */
    public const RECORDER_THIS_METHODS = [
        'recordCrmAudit' => 'event-store',
        'logCompetencyActivity' => 's_competency_activity_log',
        'logPerformanceActivity' => 's_performance_activity_log',
        'logOnboardingActivity' => 'talent_onboarding_activity_log',
    ];
    /** which sink a primitive class writes to */
    public const RECORDER_SINK = [
        'App\\Services\\Events\\EventRecorder' => 'event-store',
        'App\\Domain\\Gtm\\GtmAudit' => 'event-store',
        'App\\Services\\Lms\\LmsAudit' => 'event-store',
        'App\\Domain\\Automation\\Support\\Audit' => 'event-store',
        'App\\Services\\TaskManagement\\TaskAuditService' => 'event-store',
        'App\\Services\\Rbac\\RoleRightsService' => 'event-store',
        'App\\Domain\\Audit\\Audit' => 'event-store',
        'App\\Domain\\Audit\\Adopt\\EmployeeChanges' => 'event-store',
    ];
    /** tables that are audit trails in their own right: a direct write to one of these counts as a recorder ("bespoke-direct"). Filled from the evidence, see audit_table_candidates in the meta file. */
    public const AUDIT_TABLES = [
        'g2g_event', 'g2g_audit_log',
        's_competency_activity_log', 's_performance_activity_log', 'talent_onboarding_activity_log',
        'task_management_audit_logs', 'task_status_history', 'document_library_history', 'group_switch_audit', 'ai_audit_logs',
        'tbl_user_journey_logs', 'g2g_connector_setting_audits', 'document_history',
    ];

    // ---- state ---------------------------------------------------------------------------------------------------------------------------------------------------

    public string $root;
    public array $parseErrors = [];
    public array $loadErrors = [];
    /** audit-ish table names seen as literal DB::table('x') write targets: name => count (for the meta file) */
    public array $tableWrites = [];

    private $parser;
    private NodeFinder $finder;
    private array $files = [];
    private array $unitCache = [];
    private array $modelCache = [];
    private array $propTypeCache = [];
    private array $returnTypeCache = [];
    private array $aliasMap = [];
    private array $varEnvCache = [];
    private array $canon = [];
    private array $classCanonCache = [];
    private string $appDir;

    public function __construct(string $root)
    {
        $this->root = rtrim(str_replace('\\', '/', $root), '/');
        $this->appDir = $this->root . '/app/';
        $this->parser = (new ParserFactory())->createForNewestSupportedVersion();
        $this->finder = new NodeFinder();
        // PHP method and class names are case-insensitive: `->Update([..])` is `->update([..])`. Everything compared against the pattern lists goes through canonMethod().
        $names = array_merge(self::RAW_DB_TERMINALS, self::ELOQUENT_CORE, self::ELOQUENT_EXTRA, self::RAW_DB_STATIC, self::DDL_STATIC, self::BUILDER_ONLY, array_keys(self::RECORDER_THIS_METHODS), ['table', 'from', 'user', 'transaction']);
        foreach (self::RECORDER_CLASS_METHODS as $ms) {
            $names = array_merge($names, $ms);
        }
        foreach ($names as $n) {
            $this->canon[strtolower($n)] = $n;
        }
        try {
            foreach (\Illuminate\Support\Facades\Facade::defaultAliases() as $alias => $fq) {
                $this->aliasMap[$alias] = $fq;
            }
        } catch (\Throwable $e) {
            // keep the map empty: names are then used as written
        }
    }

    private function canonMethod(string $m): string
    {
        return $this->canon[strtolower($m)] ?? $m;
    }

    /** the class name as declared (PHP resolves class names case-insensitively, php-parser keeps them as written) */
    private function canonicalClass(string $fq): string
    {
        $k = strtolower($fq);
        if (isset($this->classCanonCache[$k])) {
            return $this->classCanonCache[$k];
        }
        $out = $fq;
        try {
            if (class_exists($fq) || interface_exists($fq) || trait_exists($fq)) {
                $out = (new \ReflectionClass($fq))->getName();
            }
        } catch (\Throwable $e) {
            $this->loadErrors[$fq] = substr($e->getMessage(), 0, 160);
        }

        return $this->classCanonCache[$k] = $out;
    }

    public function rel(string $path): string
    {
        $p = str_replace('\\', '/', $path);

        return str_starts_with($p, $this->root . '/') ? substr($p, strlen($this->root) + 1) : $p;
    }

    // ---- files and nodes -----------------------------------------------------------------------------------------------------------------------------------------

    /** Parse (once) and index a file: methods by lower-case name, closures by start line. */
    public function fileIndex(string $path): array
    {
        $key = str_replace('\\', '/', $path);
        if (isset($this->files[$key])) {
            return $this->files[$key];
        }
        $idx = ['stmts' => [], 'methods' => [], 'closures' => [], 'uses' => [], 'namespace' => '', 'error' => null];
        $code = @file_get_contents($path);
        if ($code === false) {
            $idx['error'] = 'unreadable';
            $this->parseErrors[$this->rel($key)] = 'unreadable';

            return $this->files[$key] = $idx;
        }
        try {
            $stmts = $this->parser->parse($code) ?? [];
            $trav = new NodeTraverser();
            $trav->addVisitor(new NameResolver(null, ['replaceNodes' => true, 'preserveOriginalNames' => true]));
            $stmts = $trav->traverse($stmts);
        } catch (PhpParserError $e) {
            $idx['error'] = $e->getMessage();
            $this->parseErrors[$this->rel($key)] = $e->getMessage();

            return $this->files[$key] = $idx;
        }
        $idx['stmts'] = $stmts;
        foreach ($this->finder->findInstanceOf($stmts, Stmt\Namespace_::class) as $ns) {
            $idx['namespace'] = $ns->name ? $ns->name->toString() : '';
            break;
        }
        foreach ($this->finder->findInstanceOf($stmts, Stmt\UseUse::class) as $u) {
            $idx['uses'][strtolower($u->getAlias()->toString())] = $u->name->toString();
        }
        foreach ($this->finder->findInstanceOf($stmts, Stmt\ClassLike::class) as $cls) {
            $fq = isset($cls->namespacedName) && $cls->namespacedName ? $cls->namespacedName->toString() : ($cls->name ? $cls->name->toString() : '(anonymous)');
            foreach ($cls->getMethods() as $m) {
                $idx['methods'][strtolower($m->name->toString())][] = ['class' => $fq, 'node' => $m];
            }
        }
        foreach ($this->finder->findInstanceOf($stmts, Expr\Closure::class) as $c) {
            $idx['closures'][$c->getStartLine()][] = $c;
        }
        foreach ($this->finder->findInstanceOf($stmts, Expr\ArrowFunction::class) as $c) {
            $idx['closures'][$c->getStartLine()][] = $c;
        }

        return $this->files[$key] = $idx;
    }

    /** The AST node of a reflected method or closure, or null. */
    public function nodeFor(\ReflectionFunctionAbstract $rf): ?Node
    {
        $file = $rf->getFileName();
        if (! $file) {
            return null;
        }
        $idx = $this->fileIndex($file);
        if ($rf instanceof \ReflectionMethod) {
            $best = null;
            $bestD = PHP_INT_MAX;
            foreach ($idx['methods'][strtolower($rf->getName())] ?? [] as $cand) {
                $d = abs($cand['node']->getStartLine() - (int) $rf->getStartLine());
                if ($d < $bestD) {
                    $bestD = $d;
                    $best = $cand['node'];
                }
            }

            return $best;
        }
        $cands = $idx['closures'][(int) $rf->getStartLine()] ?? [];
        foreach ($cands as $c) {
            if ($c->getEndLine() === (int) $rf->getEndLine()) {
                return $c;
            }
        }

        return $cands[0] ?? null;
    }

    private function bodyOf(Node $fn): array
    {
        if ($fn instanceof Expr\ArrowFunction) {
            return [$fn->expr];
        }

        return $fn->stmts ?? [];
    }

    // ---- name and type helpers -----------------------------------------------------------------------------------------------------------------------------------

    private function nameOf($n): ?string
    {
        if ($n instanceof Node\Identifier) {
            return $n->toString();
        }
        if ($n instanceof Name) {
            return $n->toString();
        }
        if (is_string($n)) {
            return $n;
        }

        return null;
    }

    /** The class a Name node refers to: FQN, or 'self'|'static'|'parent'. */
    private function classOfName($n, ?string $ctx): ?string
    {
        if (! $n instanceof Name) {
            return null;
        }
        $s = $n->toString();
        $l = strtolower($s);
        if ($l === 'self' || $l === 'static') {
            return $ctx;
        }
        if ($l === 'parent') {
            if ($ctx && class_exists($ctx)) {
                $p = get_parent_class($ctx);

                return $p ?: null;
            }

            return null;
        }
        $s = ltrim($s, '\\');
        if (! str_contains($s, '\\') && isset($this->aliasMap[$s])) {
            return $this->aliasMap[$s];
        }

        return $this->canonicalClass($s);
    }

    private function isFacade(?string $fq, string $name): bool
    {
        return $fq === 'Illuminate\\Support\\Facades\\' . $name || $fq === $name;
    }

    private function isModel(string $fq): bool
    {
        if (isset($this->modelCache[$fq])) {
            return $this->modelCache[$fq];
        }
        $r = false;
        try {
            $r = $fq === '(auth-user)' || (class_exists($fq) && is_subclass_of($fq, \Illuminate\Database\Eloquent\Model::class));
        } catch (\Throwable $e) {
            $this->loadErrors[$fq] = substr($e->getMessage(), 0, 160);
        }

        return $this->modelCache[$fq] = $r;
    }

    private function isBuilderClass(string $fq): bool
    {
        return in_array($fq, [\Illuminate\Database\Query\Builder::class, \Illuminate\Database\Eloquent\Builder::class, \Illuminate\Database\Eloquent\Relations\Relation::class], true)
            || str_starts_with($fq, 'Illuminate\\Database\\Eloquent\\Relations\\')
            || $fq === \Illuminate\Database\ConnectionInterface::class || $fq === \Illuminate\Database\Connection::class;
    }

    /** Descriptor list for a declared type node. */
    private function typeDescr($t, ?string $ctx): array
    {
        if ($t === null) {
            return [];
        }
        if ($t instanceof Node\NullableType) {
            return $this->typeDescr($t->type, $ctx);
        }
        if ($t instanceof Node\UnionType || $t instanceof Node\IntersectionType) {
            $out = [];
            foreach ($t->types as $x) {
                $out = array_merge($out, $this->typeDescr($x, $ctx));
            }

            return array_values(array_unique($out));
        }
        if ($t instanceof Node\Identifier) {
            return []; // int, string, array, ...
        }
        if ($t instanceof Name) {
            $fq = $this->classOfName($t, $ctx);

            return $fq ? [$this->descrForClass($fq)] : [];
        }

        return [];
    }

    private function descrForClass(string $fq): string
    {
        if ($this->isBuilderClass($fq)) {
            return 'db';
        }
        if ($this->isModel($fq)) {
            return 'model:' . $fq;
        }
        if (str_starts_with($fq, 'Illuminate\\Support\\Facades\\')) {
            return 'facade:' . substr($fq, strrpos($fq, '\\') + 1);
        }

        return 'class:' . $fq;
    }

    private function propDescr(?string $ctx, string $prop): array
    {
        if (! $ctx) {
            return [];
        }
        $k = $ctx . '::$' . $prop;
        if (isset($this->propTypeCache[$k])) {
            return $this->propTypeCache[$k];
        }
        $this->propTypeCache[$k] = []; // breaks any cycle through constructor assignments
        $out = [];
        try {
            if (class_exists($ctx) || trait_exists($ctx)) {
                $rc = new \ReflectionClass($ctx);
                $rp = null;
                for ($c = $rc; $c; $c = $c->getParentClass() ?: null) {
                    if ($c->hasProperty($prop)) {
                        $rp = $c->getProperty($prop);
                        break;
                    }
                }
                if ($rp) {
                    $t = $rp->getType();
                    if ($t instanceof \ReflectionNamedType && ! $t->isBuiltin()) {
                        $n = $t->getName();
                        $out = [$this->descrForClass(strtolower($n) === 'self' ? $rp->getDeclaringClass()->getName() : $n)];
                    } elseif ($t instanceof \ReflectionUnionType) {
                        foreach ($t->getTypes() as $ut) {
                            if ($ut instanceof \ReflectionNamedType && ! $ut->isBuiltin()) {
                                $out[] = $this->descrForClass($ut->getName());
                            }
                        }
                    }
                    if (! $out) {
                        $out = $this->docVarType($rp);
                    }
                    if (! $out) {
                        $out = $this->ctorAssignedType($rc, $prop);
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->loadErrors[$ctx] = substr($e->getMessage(), 0, 160);
        }

        return $this->propTypeCache[$k] = array_values(array_unique($out));
    }

    /** `@var X` on a property docblock, resolved with the file's use statements. */
    private function docVarType(\ReflectionProperty $rp): array
    {
        $doc = $rp->getDocComment();
        if (! $doc || ! preg_match('/@var\s+\??([\\\\A-Za-z0-9_]+)/', $doc, $m)) {
            return [];
        }
        $name = $m[1];
        if (in_array(strtolower($name), ['int', 'string', 'array', 'bool', 'float', 'mixed', 'object', 'callable', 'iterable', 'null'], true)) {
            return [];
        }
        $file = $rp->getDeclaringClass()->getFileName();
        $fq = $this->resolveDocName($name, $file ?: '');

        return $fq ? [$this->descrForClass($fq)] : [];
    }

    private function resolveDocName(string $name, string $file): ?string
    {
        if ($name === '' || $file === '') {
            return null;
        }
        if ($name[0] === '\\') {
            return ltrim($name, '\\');
        }
        $idx = $this->fileIndex($file);
        $first = strtolower(explode('\\', $name)[0]);
        if (isset($idx['uses'][$first])) {
            $rest = strpos($name, '\\') !== false ? substr($name, strpos($name, '\\')) : '';

            return $idx['uses'][$first] . $rest;
        }

        return ($idx['namespace'] !== '' ? $idx['namespace'] . '\\' : '') . $name;
    }

    /** `$this->prop = $param | new X | app(X::class)` in the constructor of the class (or a parent). */
    private function ctorAssignedType(\ReflectionClass $rc, string $prop): array
    {
        for ($c = $rc; $c; $c = $c->getParentClass() ?: null) {
            if (! $c->hasMethod('__construct')) {
                continue;
            }
            $m = $c->getMethod('__construct');
            if (! $m->getFileName() || ! str_starts_with(str_replace('\\', '/', $m->getFileName()), $this->appDir)) {
                continue;
            }
            $node = $this->nodeFor($m);
            if (! $node) {
                continue;
            }
            $env = $this->buildEnv($node, $c->getName());
            $out = [];
            foreach ($this->finder->findInstanceOf($this->bodyOf($node), Expr\Assign::class) as $as) {
                if ($as->var instanceof Expr\PropertyFetch && $as->var->var instanceof Expr\Variable && $as->var->var->name === 'this' && $this->nameOf($as->var->name) === $prop) {
                    $out = array_merge($out, $this->typeOf($as->expr, $env, $c->getName(), true));
                }
            }
            if ($out) {
                return array_values(array_unique($out));
            }
        }

        return [];
    }

    // ---- local variable environment ------------------------------------------------------------------------------------------------------------------------------

    /** variable name => descriptor list, flow-insensitive over the whole function including nested closures. */
    private function buildEnv(Node $fn, ?string $ctx): array
    {
        $env = [];
        $addParams = function (array $params) use (&$env, $ctx) {
            foreach ($params as $p) {
                if ($p->var instanceof Expr\Variable && is_string($p->var->name)) {
                    $env[$p->var->name] = array_values(array_unique(array_merge($env[$p->var->name] ?? [], $this->typeDescr($p->type, $ctx))));
                }
            }
        };
        $addParams($fn->params ?? []);
        $body = $this->bodyOf($fn);
        foreach ($this->finder->find($body, fn (Node $n) => $n instanceof Expr\Closure || $n instanceof Expr\ArrowFunction) as $c) {
            $addParams($c->params);
        }
        $assigns = $this->finder->find($body, fn (Node $n) => $n instanceof Expr\Assign || $n instanceof Stmt\Foreach_);
        for ($pass = 0; $pass < 3; $pass++) {
            foreach ($assigns as $a) {
                if ($a instanceof Expr\Assign && $a->var instanceof Expr\Variable && is_string($a->var->name)) {
                    $t = $this->typeOf($a->expr, $env, $ctx, true);
                    $env[$a->var->name] = array_values(array_unique(array_merge($env[$a->var->name] ?? [], $t)));
                } elseif ($a instanceof Stmt\Foreach_ && $a->valueVar instanceof Expr\Variable && is_string($a->valueVar->name)) {
                    $t = $this->elementOf($this->typeOf($a->expr, $env, $ctx, true));
                    $env[$a->valueVar->name] = array_values(array_unique(array_merge($env[$a->valueVar->name] ?? [], $t)));
                }
            }
        }

        return $env;
    }

    private function elementOf(array $types): array
    {
        $out = [];
        foreach ($types as $t) {
            if (str_starts_with($t, 'model:')) {
                $out[] = $t;
            } elseif ($t === 'db') {
                $out[] = 'row';
            }
        }

        return $out;
    }

    /** Descriptor list for an expression: model:FQN | db | class:FQN | facade:Name | row | unknown (empty list = unknown). */
    private function typeOf($e, array $env, ?string $ctx, bool $quiet = false): array
    {
        if ($e instanceof Expr\Variable) {
            if ($e->name === 'this') {
                return $ctx ? [$this->descrForClass($ctx)] : [];
            }

            return is_string($e->name) ? ($env[$e->name] ?? []) : [];
        }
        if ($e instanceof Expr\New_) {
            $fq = $e->class instanceof Name ? $this->classOfName($e->class, $ctx) : null;

            return $fq ? [$this->descrForClass($fq)] : [];
        }
        if ($e instanceof Expr\Assign) {
            return $this->typeOf($e->expr, $env, $ctx, $quiet);
        }
        if ($e instanceof Expr\Ternary) {
            return array_values(array_unique(array_merge($e->if ? $this->typeOf($e->if, $env, $ctx, $quiet) : $this->typeOf($e->cond, $env, $ctx, $quiet), $this->typeOf($e->else, $env, $ctx, $quiet))));
        }
        if ($e instanceof Expr\BinaryOp\Coalesce) {
            return array_values(array_unique(array_merge($this->typeOf($e->left, $env, $ctx, $quiet), $this->typeOf($e->right, $env, $ctx, $quiet))));
        }
        if ($e instanceof Expr\PropertyFetch || $e instanceof Expr\NullsafePropertyFetch) {
            if ($e->var instanceof Expr\Variable && $e->var->name === 'this' && ($pn = $this->nameOf($e->name))) {
                return $this->propDescr($ctx, $pn);
            }

            return [];
        }
        if ($e instanceof Expr\FuncCall) {
            $fn = $e->name instanceof Name ? strtolower(ltrim($e->name->toString(), '\\')) : '';
            if (($fn === 'app' || $fn === 'resolve') && isset($e->args[0]) && $e->args[0] instanceof Node\Arg) {
                $a = $e->args[0]->value;
                if ($a instanceof Expr\ClassConstFetch && $a->class instanceof Name && strtolower($this->nameOf($a->name) ?? '') === 'class') {
                    $fq = $this->classOfName($a->class, $ctx);

                    return $fq ? [$this->descrForClass($fq)] : [];
                }
            }
            if ($fn === 'auth' || $fn === 'request') {
                return $fn === 'auth' ? ['facade:Auth'] : ['class:Illuminate\\Http\\Request'];
            }

            return [];
        }
        if ($e instanceof Expr\StaticCall) {
            $fq = $e->class instanceof Name ? $this->classOfName($e->class, $ctx) : null;
            $m = $this->nameOf($e->name) ?? '';
            if (! $fq) {
                return [];
            }
            if ($this->isFacade($fq, 'DB')) {
                return in_array(strtolower($m), ['table', 'connection', 'query'], true) ? ['db'] : [];
            }
            if ($this->isFacade($fq, 'Auth') && strtolower($m) === 'user') {
                return ['model:(auth-user)'];
            }
            if ($this->isModel($fq)) {
                return ['model:' . $fq];
            }
            if (str_starts_with($fq, 'Illuminate\\Support\\Facades\\')) {
                return ['facade:' . substr($fq, strrpos($fq, '\\') + 1)];
            }

            return $this->returnDescr($fq, $m);
        }
        if ($e instanceof Expr\MethodCall || $e instanceof Expr\NullsafeMethodCall) {
            $m = $this->nameOf($e->name) ?? '';
            $base = $this->typeOf($e->var, $env, $ctx, $quiet);
            if (strtolower($m) === 'user' && (in_array('facade:Auth', $base, true) || in_array('class:Illuminate\\Http\\Request', $base, true))) {
                return ['model:(auth-user)'];
            }
            $out = [];
            foreach ($base as $t) {
                if ($t === 'db' || str_starts_with($t, 'model:')) {
                    $out[] = $t;
                } elseif (str_starts_with($t, 'class:')) {
                    $out = array_merge($out, $this->returnDescr(substr($t, 6), $m));
                } elseif (str_starts_with($t, 'facade:')) {
                    $out[] = $t;
                }
            }

            return array_values(array_unique($out));
        }

        return [];
    }

    /** Declared return type of Class::method as a descriptor list (when it names a class). */
    private function returnDescr(string $fq, string $m): array
    {
        $k = $fq . '::' . $m;
        if (isset($this->returnTypeCache[$k])) {
            return $this->returnTypeCache[$k];
        }
        $out = [];
        try {
            if ($m !== '' && (class_exists($fq) || interface_exists($fq)) && method_exists($fq, $m)) {
                $t = (new \ReflectionMethod($fq, $m))->getReturnType();
                if ($t instanceof \ReflectionNamedType && ! $t->isBuiltin()) {
                    $n = $t->getName();
                    $out = [$this->descrForClass(in_array(strtolower($n), ['self', 'static'], true) ? $fq : $n)];
                }
            }
        } catch (\Throwable $e) {
        }

        return $this->returnTypeCache[$k] = $out;
    }

    // ---- expression text -----------------------------------------------------------------------------------------------------------------------------------------

    public function text($e, int $depth = 0): string
    {
        if ($depth > 6) {
            return '..';
        }
        if ($e instanceof Expr\Variable) {
            return '$' . (is_string($e->name) ? $e->name : '{expr}');
        }
        if ($e instanceof Expr\PropertyFetch || $e instanceof Expr\NullsafePropertyFetch) {
            return $this->text($e->var, $depth + 1) . '->' . ($this->nameOf($e->name) ?? '{expr}');
        }
        if ($e instanceof Expr\MethodCall || $e instanceof Expr\NullsafeMethodCall) {
            return $this->text($e->var, $depth + 1) . '->' . ($this->nameOf($e->name) ?? '{expr}') . '()';
        }
        if ($e instanceof Expr\StaticCall) {
            $c = $e->class instanceof Name ? (($e->class->getAttribute('originalName') ?? $e->class)->toString()) : '{expr}';

            return $c . '::' . ($this->nameOf($e->name) ?? '{expr}') . '()';
        }
        if ($e instanceof Expr\FuncCall) {
            $n = $e->name instanceof Name ? (($e->name->getAttribute('originalName') ?? $e->name)->toString()) : '{expr}';
            $arg = '';
            if (isset($e->args[0]) && $e->args[0] instanceof Node\Arg && $e->args[0]->value instanceof Expr\ClassConstFetch && $e->args[0]->value->class instanceof Name) {
                $arg = (($e->args[0]->value->class->getAttribute('originalName') ?? $e->args[0]->value->class)->toString()) . '::class';
            }

            return $n . '(' . $arg . ')';
        }
        if ($e instanceof Expr\New_) {
            return 'new ' . ($e->class instanceof Name ? (($e->class->getAttribute('originalName') ?? $e->class)->toString()) : '{expr}');
        }
        if ($e instanceof Expr\ArrayDimFetch) {
            return $this->text($e->var, $depth + 1) . '[..]';
        }

        return '{expr}';
    }

    private ?string $curCtx = null;

    /** First string argument of the call: a literal, or a class constant (self::TABLE) that resolves to a string; else null. */
    private function firstStringArg($call): ?string
    {
        $a = $call->args[0] ?? null;
        if (! $a instanceof Node\Arg) {
            return null;
        }
        if ($a->value instanceof Node\Scalar\String_) {
            return $a->value->value;
        }
        if ($a->value instanceof Expr\ClassConstFetch && $a->value->class instanceof Name && $a->value->name instanceof Node\Identifier) {
            try {
                $cls = $this->classOfName($a->value->class, $this->curCtx);
                $const = $a->value->name->toString();
                if ($cls && class_exists($cls)) {
                    // ReflectionClassConstant reads a private or protected constant too (defined()/constant() would refuse it from outside the class)
                    $rcc = new \ReflectionClassConstant($cls, $const);
                    $v = $rcc->getValue();

                    return is_string($v) ? $v : null;
                }
            } catch (\Throwable $e) {
                return null;
            }
        }

        return null;
    }

    // ---- body facts ----------------------------------------------------------------------------------------------------------------------------------------------

    /**
     * Facts of ONE function body (nested closures included), no following of calls.
     *
     * @return array{raw:array,eloq:array,excluded:array,rec:array,calls:array,side:array}
     */
    public function bodyFacts(Node $fn, ?string $ctx): array
    {
        $env = $this->buildEnv($fn, $ctx);
        $this->curCtx = $ctx;
        $body = $this->bodyOf($fn);
        $f = ['raw' => [], 'eloq' => [], 'excluded' => [], 'rec' => [], 'calls' => [], 'side' => [], 'untyped' => 0];
        $writeNames = array_unique(array_merge(self::RAW_DB_TERMINALS, self::ELOQUENT_CORE, self::ELOQUENT_EXTRA, self::RAW_DB_STATIC, self::DDL_STATIC));

        $nodes = $this->finder->find($body, fn (Node $n) => $n instanceof Expr\MethodCall || $n instanceof Expr\NullsafeMethodCall || $n instanceof Expr\StaticCall || $n instanceof Expr\FuncCall);
        foreach ($nodes as $n) {
            $line = $n->getStartLine();
            $m = $n instanceof Expr\FuncCall ? ($n->name instanceof Name ? strtolower(ltrim($n->name->toString(), '\\')) : '') : $this->canonMethod($this->nameOf($n->name) ?? '');

            // ---- function calls: only side-effect hints ----
            if ($n instanceof Expr\FuncCall) {
                if ($m === 'session') {
                    $f['side']['ident:session()'] = true;
                } elseif ($m === 'auth') {
                    $f['side']['ident:auth()'] = true;
                }
                if ($m === 'dispatch' || $m === 'dispatch_sync') {
                    $f['side']['queue'] = true;
                } elseif ($m === 'event') {
                    $f['side']['event'] = true;
                } elseif ($m === 'mail') {
                    $f['side']['mail'] = true;
                }
                continue;
            }

            // ---- static calls ----
            if ($n instanceof Expr\StaticCall) {
                $fq = $n->class instanceof Name ? $this->classOfName($n->class, $ctx) : null;
                $cls = $n->class instanceof Name ? (($n->class->getAttribute('originalName') ?? $n->class)->toString()) : '{expr}';
                if (! $fq) {
                    continue;
                }
                $short = substr($fq, (int) strrpos($fq, '\\') + ((str_contains($fq, '\\')) ? 1 : 0));

                // recorder primitives
                if (isset(self::RECORDER_CLASS_METHODS[$fq]) && $this->recorderMethod($fq, $m)) {
                    $f['rec'][] = ['line' => $line, 'recorder' => $short . '::' . $m, 'sink' => self::RECORDER_SINK[$fq] ?? 'event-store', 'kind' => 'primitive'];
                    continue;
                }
                if ($this->isFacade($fq, 'DB')) {
                    if (in_array($m, self::RAW_DB_STATIC, true)) {
                        $f['raw'][] = ['line' => $line, 'kind' => $m, 'table' => null, 'expr' => 'DB::' . $m, 'brief' => in_array($m, self::RAW_DB_BRIEF, true)];
                    }
                    continue;
                }
                if ($this->isFacade($fq, 'Schema')) {
                    if (in_array($m, self::DDL_STATIC, true)) {
                        $f['raw'][] = ['line' => $line, 'kind' => 'ddl:' . $m, 'table' => $this->firstStringArg($n), 'expr' => 'Schema::' . $m, 'brief' => false];
                    }
                    continue;
                }
                if (str_starts_with($fq, 'Illuminate\\Support\\Facades\\')) {
                    if (in_array($short, ['Session', 'Auth'], true)) {
                        $f['side']['ident:' . $short . '::'] = true;
                    }
                    $this->sideHint($f, $short, $m);
                    continue;
                }
                if ($this->isModel($fq)) {
                    if (in_array($m, self::ELOQUENT_CORE, true) || in_array($m, self::ELOQUENT_EXTRA, true)) {
                        $f['eloq'][] = ['line' => $line, 'kind' => $m, 'model' => $fq, 'certain' => true, 'expr' => $cls . '::' . $m, 'brief' => in_array($m, self::ELOQUENT_CORE, true)];
                    } elseif ($this->appMethodExists($fq, $m)) {
                        // a static method the application itself added to the model: a call to follow
                        $f['calls'][] = $this->callRecord($line, $cls . '::' . $m, $fq, $m, 'static call on a model', $ctx);
                    }
                    continue;
                }
                if (in_array(strtolower($m), ['dispatch', 'dispatchsync', 'dispatchafterresponse'], true)) {
                    $f['side']['queue'] = true;
                }
                if (strtolower($m) === 'findtoken') {
                    $f['side']['ident:token-lookup'] = true;
                }
                if (! $this->isAppClass($fq)) {
                    continue; // vendor / global-alias class: nothing of ours to follow
                }
                // a static call into another class: a call to follow
                $f['calls'][] = $this->callRecord($line, $cls . '::' . $m, $fq, $m, 'static call', $ctx, $n->class instanceof Name && in_array(strtolower($n->class->toString()), ['self', 'static', 'parent'], true));
                continue;
            }

            // ---- method calls ----
            /** @var Expr\MethodCall $n */
            $recvTypes = $this->typeOf($n->var, $env, $ctx);
            $recvText = $this->text($n->var);
            $exprText = $recvText . '->' . $m . '()';

            // $this->recorderHelper()
            if ($n->var instanceof Expr\Variable && $n->var->name === 'this' && isset(self::RECORDER_THIS_METHODS[$m])) {
                $f['rec'][] = ['line' => $line, 'recorder' => '$this->' . $m, 'sink' => self::RECORDER_THIS_METHODS[$m], 'kind' => 'primitive'];
                continue;
            }
            // recorder primitive by receiver type
            $isRec = false;
            foreach ($recvTypes as $t) {
                if (str_starts_with($t, 'class:')) {
                    $cfq = substr($t, 6);
                    if (isset(self::RECORDER_CLASS_METHODS[$cfq]) && $this->recorderMethod($cfq, $m)) {
                        $short = substr($cfq, (int) strrpos($cfq, '\\') + 1);
                        $f['rec'][] = ['line' => $line, 'recorder' => $short . '->' . $m, 'sink' => self::RECORDER_SINK[$cfq] ?? 'event-store', 'kind' => 'primitive'];
                        $isRec = true;
                        break;
                    }
                }
            }
            if ($isRec) {
                continue;
            }

            // a write-named terminal call?
            if (in_array($m, $writeNames, true)) {
                $this->classifyWriteCall($f, $n, $m, $line, $recvTypes, $recvText, $exprText, $ctx);
                if ($this->lastWasWrite) {
                    continue;
                }
            }

            if (strtolower($m) === 'user' && (in_array('facade:Auth', $recvTypes, true) || in_array('class:Illuminate\\Http\\Request', $recvTypes, true))) {
                $f['side']['ident:request->user()'] = true;
            }
            // side-effect hints on method calls
            if (in_array($m, ['createToken', 'createTokens'], true)) {
                $f['side']['token'] = true;
            }
            if (in_array($m, ['store', 'storeAs', 'move', 'storePublicly'], true)) {
                $f['side']['file-upload'] = true;
            }

            // a call to follow
            $this->collectCall($f, $n, $m, $line, $recvTypes, $recvText, $exprText, $ctx);
        }

        return $f;
    }

    private bool $lastWasWrite = false;

    private function recorderMethod(string $fq, string $m): bool
    {
        $allowed = self::RECORDER_CLASS_METHODS[$fq] ?? [];

        return in_array('*', $allowed, true) || in_array($m, $allowed, true);
    }

    private function sideHint(array &$f, string $facade, string $m): void
    {
        $map = ['Storage' => 'storage', 'File' => 'storage', 'Mail' => 'mail', 'Notification' => 'notification', 'Http' => 'http-out', 'Artisan' => 'artisan', 'Queue' => 'queue', 'Bus' => 'queue', 'Event' => 'event', 'Cache' => 'cache'];
        if (isset($map[$facade]) && ! in_array($m, ['get', 'has', 'exists', 'url', 'path', 'size', 'files', 'allFiles', 'directories', 'missing', 'lastModified', 'mimeType'], true)) {
            $f['side'][$map[$facade]] = true;
        }
    }

    /** sets $this->lastWasWrite; appends to $f['raw'|'eloq'|'excluded'] */
    private function classifyWriteCall(array &$f, $n, string $m, int $line, array $recvTypes, string $recvText, string $exprText, ?string $ctx): void
    {
        $this->lastWasWrite = false;
        $hasModel = null;
        $hasDb = false;
        $hasFacade = null;
        $classes = [];
        foreach ($recvTypes as $t) {
            if (str_starts_with($t, 'model:')) {
                $hasModel = $hasModel ?? substr($t, 6);
            } elseif ($t === 'db') {
                $hasDb = true;
            } elseif (str_starts_with($t, 'facade:')) {
                $hasFacade = substr($t, 7);
            } elseif (str_starts_with($t, 'class:')) {
                $classes[] = substr($t, 6);
            }
        }

        if ($hasModel !== null && (in_array($m, self::ELOQUENT_CORE, true) || in_array($m, self::ELOQUENT_EXTRA, true))) {
            $f['eloq'][] = ['line' => $line, 'kind' => $m, 'model' => $hasModel, 'certain' => true, 'expr' => $exprText, 'brief' => in_array($m, self::ELOQUENT_CORE, true)];
            $this->lastWasWrite = true;

            return;
        }
        if ($hasDb && (in_array($m, self::RAW_DB_TERMINALS, true))) {
            $f['raw'][] = ['line' => $line, 'kind' => $m, 'table' => $this->tableOfChain($n), 'expr' => $exprText, 'brief' => in_array($m, self::RAW_DB_BRIEF, true)];
            $this->lastWasWrite = true;

            return;
        }
        if ($hasDb && $hasModel === null) {
            // a query-builder chain or its result (rows, a collection): the name is a Collection or stdClass method here, not a write
            $this->lastWasWrite = false;

            return;
        }
        if ($hasFacade !== null && ! $hasDb && $hasModel === null) {
            $f['excluded'][] = ['line' => $line, 'kind' => $m, 'why' => 'facade:' . $hasFacade];
            $this->lastWasWrite = true; // consumed: not a write, not a call to follow

            return;
        }
        // a known class that is not a model: app classes are calls to follow, vendor classes are excluded
        if ($classes && $hasModel === null && ! $hasDb) {
            $appOnly = array_filter($classes, fn ($c) => $this->isAppClass($c));
            if (! $appOnly) {
                $f['excluded'][] = ['line' => $line, 'kind' => $m, 'why' => 'class:' . $classes[0]];
                $this->lastWasWrite = true;
            }

            return; // app class: falls through to collectCall()
        }
        if (in_array('row', array_map(fn ($t) => $t, $recvTypes), true) && ! $hasModel) {
            $f['excluded'][] = ['line' => $line, 'kind' => $m, 'why' => 'db-row'];
            $this->lastWasWrite = true;

            return;
        }
        // unknown receiver
        if ($n->var instanceof Expr\Variable && is_string($n->var->name) && preg_match('/^(pdf|dompdf|mpdf|writer|spreadsheet|workbook|excel|image|img|zip|archive|doc|document|handle|stream|csv)/i', $n->var->name)) {
            $f['excluded'][] = ['line' => $line, 'kind' => $m, 'why' => 'file-like variable name'];
            $this->lastWasWrite = true;

            return;
        }
        if (in_array(strtolower($m), ['push', 'touch'], true)) {
            return; // Collection::push and friends: only a certain model receiver makes these a write
        }
        $isThis = $n->var instanceof Expr\Variable && $n->var->name === 'this';
        $isThisProp = $n->var instanceof Expr\PropertyFetch && $n->var->var instanceof Expr\Variable && $n->var->var->name === 'this';
        if ($isThis || $isThisProp) {
            return; // an own-class helper or an untyped collaborator: collectCall() lists it as unresolved
        }
        if (in_array($m, self::BUILDER_ONLY, true)) {
            $f['raw'][] = ['line' => $line, 'kind' => $m, 'table' => $this->tableOfChain($n), 'expr' => $exprText, 'brief' => in_array($m, self::RAW_DB_BRIEF, true), 'certain' => false];
            $this->lastWasWrite = true;

            return;
        }
        if (in_array($m, self::ELOQUENT_CORE, true) || in_array($m, self::ELOQUENT_EXTRA, true)) {
            $f['eloq'][] = ['line' => $line, 'kind' => $m, 'model' => null, 'certain' => false, 'expr' => $exprText, 'brief' => in_array($m, self::ELOQUENT_CORE, true)];
            $this->lastWasWrite = true;
        }
    }

    /** the literal table of a DB::table('x') somewhere down the chain of $call */
    private function tableOfChain($call): ?string
    {
        $n = $call;
        for ($i = 0; $i < 25 && $n; $i++) {
            if (($n instanceof Expr\MethodCall || $n instanceof Expr\StaticCall) && in_array(strtolower((string) $this->nameOf($n->name)), ['table', 'from'], true)) {
                return $this->firstStringArg($n);
            }
            if ($n instanceof Expr\MethodCall || $n instanceof Expr\NullsafeMethodCall) {
                $n = $n->var;
            } else {
                break;
            }
        }

        return null;
    }

    private function isAppClass(string $fq): bool
    {
        return str_starts_with($fq, 'App\\');
    }

    /** true when Class::method exists AND is declared in application code (not the framework's Model/Builder) */
    private function appMethodExists(string $fq, string $m): bool
    {
        try {
            if ($fq === '(auth-user)' || ! method_exists($fq, $m)) {
                return false;
            }
            $file = (new \ReflectionMethod($fq, $m))->getFileName();

            return $file && str_starts_with(str_replace('\\', '/', $file), $this->appDir);
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function callRecord(int $line, string $expr, ?string $class, string $m, string $how, ?string $ctx, bool $sameClassish = false): array
    {
        return ['line' => $line, 'expr' => $expr, 'class' => $class, 'method' => $m, 'how' => $how, 'same' => $sameClassish || ($class !== null && $ctx !== null && $this->isAncestorOrSame($class, $ctx)), 'unresolved' => null];
    }

    private function isAncestorOrSame(string $class, string $ctx): bool
    {
        if (strcasecmp($class, $ctx) === 0) {
            return true;
        }
        try {
            return class_exists($ctx) && is_subclass_of($ctx, $class);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Records a call worth following (or an unresolved receiver worth listing). */
    private function collectCall(array &$f, $n, string $m, int $line, array $recvTypes, string $recvText, string $exprText, ?string $ctx): void
    {
        if ($m === '' || $n->name instanceof Expr) {
            $onThis = ($n->var instanceof Expr\Variable && $n->var->name === 'this') || ($n->var instanceof Expr\PropertyFetch && $n->var->var instanceof Expr\Variable && $n->var->var->name === 'this');
            if ($onThis) {
                $f['calls'][] = ['line' => $line, 'expr' => $recvText . '->{dynamic}', 'class' => null, 'method' => '', 'how' => '', 'same' => false, 'unresolved' => 'dynamic-method-name'];
            } else {
                $f['untyped'] = ($f['untyped'] ?? 0) + 1;
            }

            return;
        }
        $isThis = $n->var instanceof Expr\Variable && $n->var->name === 'this';
        if ($isThis) {
            $f['calls'][] = $this->callRecord($line, '$this->' . $m, $ctx, $m, 'same-class', $ctx, true);

            return;
        }
        $howBase = $this->howResolved($n->var);
        $any = false;
        foreach ($recvTypes as $t) {
            if (str_starts_with($t, 'class:') || str_starts_with($t, 'model:')) {
                $cfq = substr($t, strpos($t, ':') + 1);
                if (! $this->isAppClass($cfq)) {
                    $any = true; // resolved, but to framework / vendor code: not a delegation candidate
                    continue;
                }
                $any = true;
                if (str_starts_with($t, 'model:') && ! $this->appMethodExists($cfq, $m)) {
                    continue; // an Eloquent builder method forwarded by __call: nothing to follow
                }
                $f['calls'][] = $this->callRecord($line, $exprText, $cfq, $m, $howBase, $ctx);
            } elseif ($t === 'db' || str_starts_with($t, 'facade:') || $t === 'row') {
                $any = true;
            }
        }
        if ($any) {
            return;
        }
        // nothing resolved: list it only if the receiver is plausibly a collaborator ($this->prop, app(..)/new X, a plain variable); generic chains on unknown values are only counted
        if ($n->var instanceof Expr\PropertyFetch && $n->var->var instanceof Expr\Variable && $n->var->var->name === 'this') {
            $f['calls'][] = ['line' => $line, 'expr' => $exprText, 'class' => null, 'method' => $m, 'how' => '', 'same' => false, 'unresolved' => 'untyped-property'];
        } elseif ($n->var instanceof Expr\Variable && ! $recvTypes) {
            // a method call on a variable of unknown type is overwhelmingly a collection, a date or a string; list it only when the NAME says collaborator
            if (is_string($n->var->name) && preg_match('/(service|svc|repo|manager|handler|helper|processor|importer|exporter|factory|publisher|dispatcher|engine|client|gateway|audit|recorder|sync|notifier|mailer|writer|builder)/i', $n->var->name)) {
                $f['calls'][] = ['line' => $line, 'expr' => $exprText, 'class' => null, 'method' => $m, 'how' => '', 'same' => false, 'unresolved' => 'untyped-variable'];
            } else {
                $f['untyped'] = ($f['untyped'] ?? 0) + 1;
            }
        } elseif ($n->var instanceof Expr\FuncCall && ! $recvTypes && $n->var->name instanceof Name && in_array(strtolower($n->var->name->toString()), ['app', 'resolve'], true)) {
            $f['calls'][] = ['line' => $line, 'expr' => $exprText, 'class' => null, 'method' => $m, 'how' => '', 'same' => false, 'unresolved' => 'container-string-or-variable'];
        }
    }

    private function howResolved($recv): string
    {
        if ($recv instanceof Expr\PropertyFetch) {
            return 'property type (declared or constructor-assigned)';
        }
        if ($recv instanceof Expr\Variable) {
            return 'variable type (parameter / local assignment)';
        }
        if ($recv instanceof Expr\FuncCall) {
            return 'container: app(X::class)';
        }
        if ($recv instanceof Expr\New_) {
            return 'new X';
        }
        if ($recv instanceof Expr\MethodCall || $recv instanceof Expr\NullsafeMethodCall) {
            return 'declared return type of the inner call';
        }

        return 'expression type';
    }

    // ---- units: body + same-class helpers + callees --------------------------------------------------------------------------------------------------------------

    /** reflect Class::method (or a closure) */
    public function reflectMethod(string $class, string $method): ?\ReflectionMethod
    {
        try {
            if (! class_exists($class) && ! trait_exists($class)) {
                return null;
            }
            if (! method_exists($class, $method)) {
                return null;
            }

            return new \ReflectionMethod($class, $method);
        } catch (\Throwable $e) {
            $this->loadErrors[$class] = substr($e->getMessage(), 0, 160);

            return null;
        }
    }

    /**
     * Own-code facts of Class::method: its body plus the same-class helpers it calls (transitively, depth <= 4, no cycles).
     * Returns the merged facts and the cross-class calls found anywhere in that closure.
     */
    public function ownUnit(string $ctx, string $method, int $helperDepth = 4): array
    {
        $key = $ctx . '::' . strtolower($method) . '#' . $helperDepth;
        if (isset($this->unitCache[$key])) {
            return $this->unitCache[$key];
        }
        // guard against cycles through the cache
        $this->unitCache[$key] = $this->emptyUnit();
        $rm = $this->reflectMethod($ctx, $method);
        if (! $rm || ! $rm->getFileName() || ! str_starts_with(str_replace('\\', '/', $rm->getFileName()), $this->root . '/')) {
            return $this->unitCache[$key] = $this->emptyUnit(['missing' => $rm ? 'outside-repo' : 'method-or-class-not-found']);
        }
        if (str_contains(str_replace('\\', '/', $rm->getFileName()), '/vendor/')) {
            return $this->unitCache[$key] = $this->emptyUnit(['missing' => 'vendor']);
        }
        $node = $this->nodeFor($rm);
        if (! $node) {
            return $this->unitCache[$key] = $this->emptyUnit(['missing' => 'ast-node-not-found', 'file' => $this->rel($rm->getFileName()), 'start' => $rm->getStartLine(), 'end' => $rm->getEndLine()]);
        }

        return $this->unitCache[$key] = $this->unitFromNode($node, $ctx, $helperDepth, [$ctx . '::' . strtolower($method) => true], $this->rel($rm->getFileName()), (int) $rm->getStartLine(), (int) $rm->getEndLine(), $rm->getName());
    }

    public function ownUnitOfClosure(\Closure $c, ?string $ctx = null): array
    {
        $rf = new \ReflectionFunction($c);
        $node = $this->nodeFor($rf);
        if (! $node) {
            return $this->emptyUnit(['missing' => 'ast-node-not-found', 'file' => $this->rel((string) $rf->getFileName()), 'start' => $rf->getStartLine(), 'end' => $rf->getEndLine()]);
        }

        return $this->unitFromNode($node, $ctx, 4, [], $this->rel((string) $rf->getFileName()), (int) $rf->getStartLine(), (int) $rf->getEndLine(), '{closure}');
    }

    private function emptyUnit(array $extra = []): array
    {
        return array_merge(['raw' => [], 'eloq' => [], 'excluded' => [], 'rec' => [], 'side' => [], 'cross' => [], 'unresolved' => [], 'helpers' => [], 'file' => null, 'start' => null, 'end' => null, 'name' => null, 'missing' => null, 'body_lines' => 0, 'untyped' => 0], $extra);
    }

    private function unitFromNode(Node $node, ?string $ctx, int $helperDepth, array $visited, string $file, int $start, int $end, string $name): array
    {
        $facts = $this->bodyFacts($node, $ctx);
        $u = $this->emptyUnit(['file' => $file, 'start' => $start, 'end' => $end, 'name' => $name, 'body_lines' => max(0, $end - $start + 1)]);
        foreach (['raw', 'eloq', 'excluded', 'rec'] as $k) {
            foreach ($facts[$k] as $x) {
                $x['in'] = $name;
                $x['file'] = $file;
                $u[$k][] = $x;
            }
        }
        $u['side'] = $facts['side'];
        $u['untyped'] = (int) ($facts['untyped'] ?? 0);
        foreach ($facts['calls'] as $c) {
            if ($c['unresolved']) {
                $c['in'] = $name;
                $u['unresolved'][] = $c;
                continue;
            }
            if ($c['same'] && $ctx !== null && $helperDepth > 0) {
                // the method is looked up on the class the call names ($this/self/static = the context class, parent::/Ancestor:: = that ancestor) but analysed
                // with the context class as `$this`, so that inherited properties and overrides resolve as they do at run time
                $lookup = $c['class'] ?? $ctx;
                $vk = strtolower($lookup . '::' . $c['method']);
                if (isset($visited[$vk])) {
                    continue;
                }
                if (! method_exists($lookup, $c['method'])) {
                    $c2 = $c;
                    $c2['unresolved'] = 'same-class-method-not-found';
                    $c2['in'] = $name;
                    $u['unresolved'][] = $c2;
                    continue;
                }
                $visited[$vk] = true;
                $rm = $this->reflectMethod($lookup, $c['method']);
                $isRecThis = isset(self::RECORDER_THIS_METHODS[$c['method']]);
                if (! $rm || ! $rm->getFileName() || str_contains(str_replace('\\', '/', $rm->getFileName()), '/vendor/') || $isRecThis) {
                    continue;
                }
                $hnode = $this->nodeFor($rm);
                if (! $hnode) {
                    continue;
                }
                $hu = $this->unitFromNode($hnode, $ctx, $helperDepth - 1, $visited, $this->rel($rm->getFileName()), (int) $rm->getStartLine(), (int) $rm->getEndLine(), $rm->getName());
                foreach (['raw', 'eloq', 'excluded', 'rec', 'cross', 'unresolved'] as $k) {
                    $u[$k] = array_merge($u[$k], $hu[$k]);
                }
                $u['side'] = $u['side'] + $hu['side'];
                $u['untyped'] += $hu['untyped'];
                $u['helpers'][] = ['name' => $rm->getName(), 'line' => $c['line'], 'file' => $this->rel($rm->getFileName()), 'start' => (int) $rm->getStartLine(), 'end' => (int) $rm->getEndLine()] + [];
                $u['helpers'] = array_merge($u['helpers'], $hu['helpers']);
                continue;
            }
            if ($c['same']) {
                continue;
            }
            $c['in'] = $name;
            $u['cross'][] = $c;
        }

        return $u;
    }

    /**
     * Follow cross-class calls from an own-unit down to $depth levels.
     *
     * @return array{followed:array,unresolved:array,writes:int,recorders:array}
     *   followed: one entry per distinct callee: class, method, how, line, expr, writes (raw+eloq in the callee's own unit), rec (list), depth
     */
    public function follow(array $unit, int $depth, array $seen = [], int $level = 1): array
    {
        $out = ['followed' => [], 'unresolved' => $unit['unresolved'], 'writes' => 0, 'recorders' => []];
        if ($depth < 1) {
            return $out;
        }
        $done = [];
        foreach ($unit['cross'] as $c) {
            $ck = strtolower(($c['class'] ?? '') . '::' . $c['method']);
            if (isset($done[$ck]) || isset($seen[$ck])) {
                continue;
            }
            $done[$ck] = true;
            $seen[$ck] = true;
            $cu = $this->ownUnit($c['class'], $c['method']);
            if ($cu['missing']) {
                $c['unresolved'] = ($cu['missing'] === 'method-or-class-not-found' && ! class_exists($c['class']) && ! interface_exists($c['class']) && ! trait_exists($c['class'])) ? 'callee-class-not-found' : 'callee-' . $cu['missing'];
                $c['in'] = $c['in'] ?? '';
                // a call on an app class whose method is simply inherited from the framework (e.g. a model's where()) is noise, not an unresolved delegate
                if (in_array($cu['missing'], ['vendor', 'outside-repo'], true)) {
                    continue;
                }
                $out['unresolved'][] = $c;
                continue;
            }
            $w = count($cu['raw']) + count($cu['eloq']);
            $entry = [
                'line' => $c['line'], 'expr' => $c['expr'], 'callee' => $c['class'] . '::' . $c['method'], 'how' => $c['how'], 'level' => $level,
                'file' => $cu['file'], 'start' => $cu['start'], 'end' => $cu['end'],
                'raw_writes' => count($cu['raw']), 'eloquent_writes' => count($cu['eloq']),
                'recorders' => array_values(array_unique(array_map(fn ($r) => $r['recorder'], $cu['rec']))),
                'sinks' => array_values(array_unique(array_map(fn ($r) => $r['sink'], $cu['rec']))),
                'tables' => $this->tablesOf($cu),
                'audit_table_writes' => $this->auditTableWrites($cu),
                'side' => array_keys($cu['side']),
            ];
            $out['followed'][] = $entry;
            $out['writes'] += $w;
            foreach ($cu['rec'] as $r) {
                $out['recorders'][] = $r['recorder'];
            }
            if ($depth > 1) {
                $deeper = $this->follow($cu, $depth - 1, $seen, $level + 1);
                $out['followed'] = array_merge($out['followed'], $deeper['followed']);
                $out['unresolved'] = array_merge($out['unresolved'], $deeper['unresolved']);
                $out['writes'] += $deeper['writes'];
                $out['recorders'] = array_merge($out['recorders'], $deeper['recorders']);
            }
        }

        return $out;
    }

    public function tablesOf(array $unit): array
    {
        $t = [];
        foreach ($unit['raw'] as $r) {
            if (! empty($r['table'])) {
                $t[$r['table']] = true;
            }
        }
        foreach ($unit['eloq'] as $e) {
            if (! empty($e['model']) && $e['model'] !== '(auth-user)') {
                $tb = $this->tableOfModel($e['model']);
                if ($tb) {
                    $t[$tb] = true;
                }
            }
        }

        return array_keys($t);
    }

    private array $modelTableCache = [];

    private function tableOfModel(string $fq): ?string
    {
        if (array_key_exists($fq, $this->modelTableCache)) {
            return $this->modelTableCache[$fq];
        }
        $t = null;
        try {
            $t = (new $fq())->getTable();
        } catch (\Throwable $e) {
            $t = null;
        }

        return $this->modelTableCache[$fq] = $t;
    }

    /** raw writes whose literal target is one of the audit tables */
    public function auditTableWrites(array $unit): array
    {
        $o = [];
        foreach ($unit['raw'] as $r) {
            if (! empty($r['table']) && in_array($r['table'], self::AUDIT_TABLES, true) && ! in_array($r['kind'], ['delete', 'truncate'], true)) {
                $o[] = $r['table'];
            }
        }
        foreach ($unit['eloq'] as $e) {
            if (! empty($e['model']) && $e['model'] !== '(auth-user)') {
                $tb = $this->tableOfModel($e['model']);
                if ($tb && in_array($tb, self::AUDIT_TABLES, true)) {
                    $o[] = $tb;
                }
            }
        }

        return array_values(array_unique($o));
    }
}
