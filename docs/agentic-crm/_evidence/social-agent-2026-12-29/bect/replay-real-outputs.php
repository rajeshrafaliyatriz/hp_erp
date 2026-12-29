<?php
/*
 * BE-CONTENT: replays the REAL model outputs of QA-CONTENT (runs/*.json) through the new PostWriter::validate(), offline (no model call, no database).
 *   php docs/agentic-crm/_evidence/social-agent-2026-12-29/bect/replay-real-outputs.php
 */
require __DIR__ . '/../../../../../vendor/autoload.php';

use App\Domain\Social\Agent\PostWriter;
use App\Domain\Social\Agent\ProductFacts;
use App\Domain\Social\Agent\SocialAgentAi;
use Illuminate\Support\Carbon;

$ev = __DIR__ . '/../qa-content';
$ai = (new ReflectionClass(SocialAgentAi::class))->newInstanceWithoutConstructor();
$w = new PostWriter($ai);
$now = Carbon::parse('2026-12-29 17:00:00', 'Asia/Kolkata');
foreach (glob($ev . '/runs/*.json') as $f) {
    $j = json_decode((string) file_get_contents($f), true);
    if (empty($j['draft'])) {
        continue;
    }
    $key = $j['product'] ?? 'g2g';
    $factsFile = $ev . "/facts/facts-{$key}.txt";
    $text = is_file($factsFile) ? (string) file_get_contents($factsFile) : 'Product: ' . $key;
    $live = (bool) ($j['live_flag'] ?? false);
    $notLive = preg_match_all('/\(readiness: (?!Live)[^)]*\)/i', $text) > 0 ? ['x'] : [];
    $d = $j['draft'];
    $raw = $d + ['schedule_when' => null, 'publish_without_review' => false];
    $facts = new ProductFacts((string) $key, (string) ucfirst($key), $live, $text, [], [], $notLive);
    $name = basename($f, '.json');
    try {
        $out = $w->validate($raw, $facts, (string) ($j['brief_after_clean'] ?? ''), $now, 'Asia/Kolkata', false);
        printf("%-28s ACCEPTED  (theme %s, motif %s, cta %s)\n", $name, $out->theme, $out->motif, $out->cta);
    } catch (InvalidArgumentException $e) {
        printf("%-28s REPAIR     %s\n", $name, mb_substr($e->getMessage(), 0, 420));
    }
}
