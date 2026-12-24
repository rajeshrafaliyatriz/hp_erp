<?php
// READ-ONLY: for every gate link of the real catalogue, does its row have status=1 children, and what is its ancestor chain on dev?
use App\Domain\Onboarding\Catalogue\CatalogueRegistry;
use Illuminate\Support\Facades\DB;

$rows = DB::table('tblmenumaster_g2g')->whereNull('deleted_at')->get(['id', 'parent_id', 'status', 'access_link', 'sub_institute_id'])->keyBy('id');
$children = [];
foreach ($rows as $r) { if ((int) $r->status === 1) { $children[(int) $r->parent_id][] = (int) $r->id; } }
$out = [];
foreach (CatalogueRegistry::default()->steps() as $step) {
    $link = $step->gate->link;
    $hit = $rows->filter(fn ($r) => $r->access_link === $link)->values();
    foreach ($hit as $r) {
        $chain = []; $cur = $r; $guard = 0;
        while ($cur && (int) $cur->parent_id !== 0 && $guard++ < 12) { $cur = $rows[(int) $cur->parent_id] ?? null; $chain[] = $cur ? $cur->id . ':' . $cur->status : 'MISSING'; }
        $out[] = sprintf('%-28s link=%s row=%d status=%d children=%d chain=[%s]', $step->key, $link, $r->id, $r->status, count($children[(int) $r->id] ?? []), implode(' > ', $chain));
    }
    if ($hit->isEmpty()) { $out[] = sprintf('%-28s link=%s NO ROW', $step->key, $link); }
}
echo implode("\n", $out), "\n";
echo "rows status=1: ", count(array_filter($rows->all(), fn ($r) => (int) $r->status === 1)), "\n";
