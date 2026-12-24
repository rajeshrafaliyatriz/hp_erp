<?php
// READ-ONLY: every table each step's proof reads (no database access beyond the class autoload; describe() is static metadata, except people/ratings which ask the schema once).
use App\Domain\Onboarding\Catalogue\CatalogueRegistry;
$byTable = [];
foreach (CatalogueRegistry::default()->steps() as $step) {
    $p = $step->proof;
    $type = $p->type() . ($p instanceof \App\Domain\Onboarding\Proof\CustomProofAdapter ? ':' . class_basename($p->customClass()) : '');
    foreach (array_keys($p->describe()) as $table) {
        $byTable[$table][] = $step->key . ' (' . $type . ', ' . $step->scope . ')';
    }
}
ksort($byTable);
foreach ($byTable as $table => $steps) { echo str_pad($table, 34), implode('; ', $steps), "\n"; }
