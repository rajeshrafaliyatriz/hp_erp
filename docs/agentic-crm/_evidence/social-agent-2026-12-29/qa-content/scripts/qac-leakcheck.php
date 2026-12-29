<?php
/*
 * QA-CONTENT: does ANY internal string (notes, proof points, pricing model, deal band, delivery owner) of a dev portfolio row appear in the facts block the model is given?
 * Read-only SELECT on dev; prints only the offer id and the column name of a hit, never the text.
 */
require __DIR__ . '/qac-lib.php';

use Illuminate\Support\Facades\DB;

qac_prove_dev();
$factsAll = '';
foreach (['scholarclone', 'g2g', 'enterprise_brain'] as $k) {
    $factsAll .= "\n" . (string) file_get_contents(QAC_EV . "/facts/facts-{$k}.txt");
}
$norm = static fn (string $s): string => mb_strtolower(trim(preg_replace('/\s+/u', ' ', strip_tags($s)) ?? ''));
$haystack = $norm($factsAll);
$rows = DB::table('g2g_product_offers')->where('sub_institute_id', 6)->get(['offer_id', 'parent_product', 'notes', 'proof_points', 'pricing_model', 'typical_deal_band', 'delivery_owner', 'implementation_effort', 'deployment_model', 'bundles_with']);
$hits = 0;
$checked = 0;
foreach ($rows as $r) {
    foreach (['notes', 'proof_points', 'pricing_model', 'typical_deal_band', 'delivery_owner', 'implementation_effort'] as $col) {
        $v = $norm((string) ($r->$col ?? ''));
        if (mb_strlen($v) < 10 || in_array($v, ['to fill', 'null'], true)) {
            continue;
        }
        $checked++;
        // the whole value, or any run of 8 words of it
        $words = explode(' ', $v);
        $found = str_contains($haystack, $v);
        for ($i = 0; ! $found && $i + 6 <= count($words); $i++) {
            $found = str_contains($haystack, implode(' ', array_slice($words, $i, 6)));
        }
        if ($found) {
            $hits++;
            qac_say("HIT: offer {$r->offer_id} column {$col}");
        }
    }
}
qac_say("rows: " . count($rows) . ", internal values checked: {$checked}, found in the facts of the three products: {$hits}");
// the ten most numeric internal strings: do any digits-with-units appear in the facts?
qac_say('facts files checked: scholarclone, g2g, enterprise_brain');
