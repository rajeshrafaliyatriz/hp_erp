<?php
// Track C. Builds the real catalogue and prints one line per step (no database access).
require __DIR__ . '/../../../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Domain\Onboarding\Catalogue\CatalogueRegistry;
$reg = CatalogueRegistry::default();
foreach ($reg->journeys() as $j) {
  printf("== %s (%s): %d steps\n", $j->module, $j->title, count($j->steps));
  foreach ($j->steps as $s) {
    printf("  %-34s %-5s %-4s t=%2d w=%3d d=%2d  %s/%s  aud=%s  after=%s%s\n", $s->key, $s->kind, $s->scope, mb_strlen($s->title), mb_strlen($s->why), mb_strlen($s->doneWhen), $s->gate->right, $s->proof->type(), implode(',', $s->audience), implode(',', $s->after), $s->skippable ? '  [skippable]' : '');
  }
}
