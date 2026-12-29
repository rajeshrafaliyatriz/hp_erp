<?php
/*
 * QA-CONTENT A/B: ONE real model call (the 12th and last). The same user message the writer built for the G2G case (saved prompt file), with the RECOMMENDED system prompt instead of the shipped one.
 *   QAC_MAXTOK=3000 python w4db.py dev -- php qac-ab.php dev g2g-plain
 */
require __DIR__ . '/qac-lib.php';

use App\Domain\Signals\Products\ProductCatalog;
use App\Domain\Social\Agent\AgentDraft;
use App\Domain\Social\Agent\Card\CardRenderer;
use App\Domain\Social\Agent\PostWriter;
use App\Domain\Social\Agent\ProductContext;
use Illuminate\Support\Carbon;

qac_prove_dev();
$counterFile = QAC_EV . '/calls-used.txt';
QacAi::$calls = (int) trim((string) file_get_contents($counterFile));
QacAi::$cap = 12;
QacAi::$counterFile = $counterFile;
QacAi::install();
config(['social_agent.llm.max_tokens' => 3000]);
qac_say('real model POSTs counted so far: ' . QacAi::$calls . ' of 12');

$case = $argv[3] ?? 'g2g-plain';
$prompt = (string) file_get_contents(QAC_EV . "/prompts/{$case}-prompt.txt");
$user = substr($prompt, strpos($prompt, "=== USER (attempt 1) ===\n") + strlen("=== USER (attempt 1) ===\n"));
$system = strtr((string) file_get_contents(QAC_EV . '/recommended-system-prompt.txt'), [
    '%ICONS%' => implode(', ', AgentDraft::ICONS), '%MOTIFS%' => implode(', ', AgentDraft::MOTIFS), '%THEMES%' => implode(', ', AgentDraft::THEMES),
]);
$product = json_decode((string) file_get_contents(QAC_EV . "/runs/{$case}.json"), true)['product'];
$ctx = new ProductContext(new ProductCatalog());
$facts = $ctx->describe(6, $product);
$brief = json_decode((string) file_get_contents(QAC_EV . "/runs/{$case}.json"), true)['brief_after_clean'];

$ai = new QacAi();
$out = $ai->json([['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => rtrim($user)]], 6, null);
$writer = new PostWriter($ai);
$now = Carbon::now('Asia/Kolkata');
$result = ['case' => $case . '-recommended-prompt', 'raw' => $out['data'], 'http' => QacAi::$http];
try {
    $draft = $writer->validate((array) $out['data'], $facts, $brief, $now, 'Asia/Kolkata', false);
    $result['validator'] = 'accepted at the first pass';
} catch (\InvalidArgumentException $e) {
    $result['validator'] = 'would ask for a repair: ' . $e->getMessage();
    try {
        $draft = $writer->validate((array) $out['data'], $facts, $brief, $now, 'Asia/Kolkata', true);
    } catch (\Throwable $e2) {
        $draft = null;
        $result['validator'] .= ' / and then fails: ' . $e2->getMessage();
    }
}
if ($draft !== null) {
    $result['draft'] = $draft->toArray();
    $result['judge'] = qac_judge($draft, $facts, '');
    $r = new CardRenderer();
    foreach (['headline', 'cta'] as $v) {
        $p = $r->render($draft, $v);
        copy($p, QAC_EV . "/cards/{$case}-recommended-{$v}.jpg");
        @unlink($p);
    }
}
qac_save("runs/{$case}-recommended-prompt.json", qac_json($result));
qac_say('validator: ' . $result['validator']);
if ($draft !== null) {
    $d = $result['draft'];
    qac_say('headline : ' . $d['headline']);
    qac_say('kicker   : ' . $d['kicker'] . ' | cta: ' . $d['cta'] . ' | ' . $d['icon'] . '/' . $d['motif'] . '/' . $d['theme']);
    qac_say('caption  : ' . $d['caption']);
    qac_say('hashtags : ' . implode(' ', $d['hashtags']));
    qac_say('image    : ' . $d['image_prompt']);
    $j = $result['judge'];
    qac_say('judge    : words=' . $j['caption_words'] . ' head=' . $j['headline_words'] . ' banned=' . json_encode($j['banned_stems']) . ' extra=' . json_encode($j['extra_hype']) . ' numbers=' . json_encode($j['invented_numbers']) . ' claims=' . json_encode($j['claim_words']) . ' in_use=' . json_encode($j['in_use_words']));
}
qac_say('http: ' . json_encode(QacAi::$http));
qac_say('real model POSTs counted in total: ' . QacAi::$calls . ' of 12');
