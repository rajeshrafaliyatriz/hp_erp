<?php
// P1B_explore_record.php - READ-ONLY. Parses PHP files (no Laravel boot, no database, no network).
// Prints every `->record(` / `::record(` call in app/, routes/ and database/ with its receiver text, so the census can decide which receivers are the EventRecorder.
// Usage: php P1B_explore_record.php
require 'C:/Users/MILAN/Downloads/hp_erp/vendor/autoload.php';

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

$root = 'C:/Users/MILAN/Downloads/hp_erp';
$parser = (new ParserFactory())->createForNewestSupportedVersion();
$printer = new Standard();
$finder = new NodeFinder();

$dirs = ['app', 'routes', 'database'];
$counts = [];
$files = [];
foreach ($dirs as $d) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$d", FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile() && substr($f->getFilename(), -4) === '.php') {
            $files[] = str_replace('\\', '/', $f->getPathname());
        }
    }
}
sort($files);

foreach ($files as $path) {
    $code = file_get_contents($path);
    if (stripos($code, 'record') === false) {
        continue;
    }
    try {
        $stmts = $parser->parse($code);
        $traverser = new NodeTraverser(new NameResolver());
        $stmts = $traverser->traverse($stmts);
    } catch (Throwable $e) {
        fwrite(STDERR, "PARSE FAIL $path: " . $e->getMessage() . "\n");
        continue;
    }
    $rel = substr($path, strlen($root) + 1);
    $calls = $finder->find($stmts, fn (Node $n) => ($n instanceof Node\Expr\MethodCall || $n instanceof Node\Expr\NullsafeMethodCall || $n instanceof Node\Expr\StaticCall)
        && $n->name instanceof Node\Identifier && $n->name->toString() === 'record');
    foreach ($calls as $c) {
        if ($c instanceof Node\Expr\StaticCall) {
            $recv = $c->class instanceof Node\Name ? $c->class->toString() : $printer->prettyPrintExpr($c->class);
            $kind = 'static';
        } else {
            $recv = $printer->prettyPrintExpr($c->var);
            $kind = 'method';
        }
        $recv = preg_replace('/\s+/', ' ', $recv);
        if (strlen($recv) > 90) {
            $recv = substr($recv, 0, 90) . '...';
        }
        $key = "$kind  $recv";
        $counts[$key][] = $rel . ':' . $c->getStartLine();
    }
}
ksort($counts);
foreach ($counts as $k => $v) {
    printf("%4d  %s   e.g. %s\n", count($v), $k, implode(', ', array_slice($v, 0, 2)));
}
