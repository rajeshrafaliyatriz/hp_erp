<?php
/*
 * QA-CONTENT shared helpers (29 Dec 2026). Read-only against the dev database; nothing is posted; no key is read or printed here.
 * stdout is ASCII only (w4db.py decodes the child's output with the Windows code page); full-fidelity text goes to files in the evidence folder.
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require_once 'vendor/autoload.php';
$app = require_once 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Social\Agent\AgentDraft;
use App\Domain\Social\Agent\ProductFacts;
use App\Domain\Social\Agent\SocialAgentAi;
use Illuminate\Support\Facades\DB;

const QAC_EV = 'C:/Users/MILAN/Downloads/hp_erp/docs/agentic-crm/_evidence/social-agent-2026-12-29/qa-content';

function qac_ascii(string $s): string
{
    return preg_replace_callback('/[^\x20-\x7E\n\r\t]/u', fn ($m) => sprintf('\\u{%X}', mb_ord($m[0])), $s) ?? $s;
}

function qac_say(string $s = ''): void
{
    echo qac_ascii($s) . "\n";
}

function qac_save(string $rel, string $content): void
{
    $path = QAC_EV . '/' . $rel;
    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents($path, $content);
}

function qac_json(mixed $v): string
{
    return json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}';
}

/** Refuse unless the default connection is the dev host (a read-only tool). */
function qac_prove_dev(): void
{
    $cfg = config('database.connections.' . config('database.default'));
    if (! str_contains((string) ($cfg['host'] ?? ''), '202.47.117.220')) {
        fwrite(STDERR, "REFUSED: the default connection is not the dev host\n");
        exit(2);
    }
    qac_say('host proven: dev 202.47.117.220, database ' . ($cfg['database'] ?? '?'));
}

/** A message with anything that looks like a key or a token hidden. */
function qac_scrub(string $s): string
{
    $s = preg_replace('/(key|token|api_key|apikey|authorization)=[^&\s"\']+/i', '$1=[hidden]', $s) ?? $s;
    $s = preg_replace('/AIza[\w-]{10,}|sk-[\w-]{10,}|Bearer\s+\S+|hf_[\w]{10,}/', '[hidden]', $s) ?? $s;

    return mb_substr($s, 0, 300);
}

/** @return string the exception chain, one line, scrubbed */
function qac_chain(\Throwable $e): string
{
    $parts = [];
    for ($i = 0; $e !== null && $i < 4; $i++, $e = $e->getPrevious()) {
        $parts[] = get_class($e) . ': ' . qac_scrub($e->getMessage());
    }

    return implode(' <- ', $parts);
}

/** A throw-away SQLite connection: while a model is asked, the default connection points here, so the usage meter (which writes a row per call) writes nowhere. */
function qac_mem_connection(): void
{
    config(['database.connections.qac_mem' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
}

/** The real SocialAgentAi, counted and capped, and every prompt / raw answer kept. $calls counts real outbound POSTs to a model (HTTP middleware), $json counts json() calls. */
final class QacAi extends SocialAgentAi
{
    public static int $calls = 0;

    public static int $cap = 12;

    public static int $json = 0;

    public static string $counterFile = '';

    /** @var list<array<string, mixed>> */
    public static array $log = [];

    /** @var list<array<string, mixed>> usage of each real model POST: host, status, token counts, finish_reason (never a body, never a header) */
    public static array $http = [];

    public static function install(): void
    {
        \Illuminate\Support\Facades\Http::globalRequestMiddleware(function (\Psr\Http\Message\RequestInterface $request) {
            if (strtoupper($request->getMethod()) === 'POST') {
                if (self::$calls >= self::$cap) {
                    throw new \RuntimeException('QAC CAP REACHED: ' . self::$cap . ' model calls used, no more allowed');
                }
                self::$calls++;
                if (self::$counterFile !== '') {
                    file_put_contents(self::$counterFile, (string) self::$calls);
                }
            }

            return $request;
        });
        \Illuminate\Support\Facades\Http::globalResponseMiddleware(function (\Psr\Http\Message\ResponseInterface $response) {
            try {
                $body = (string) $response->getBody();
                $response->getBody()->rewind();
                $j = json_decode($body, true);
                if (is_array($j)) {
                    self::$http[] = [
                        'status' => $response->getStatusCode(),
                        'usage' => $j['usage'] ?? ($j['usageMetadata'] ?? null),
                        'finish' => $j['choices'][0]['finish_reason'] ?? ($j['candidates'][0]['finishReason'] ?? null),
                        'has_reasoning' => isset($j['choices'][0]['message']['reasoning_content']),
                        'reasoning_chars' => mb_strlen((string) ($j['choices'][0]['message']['reasoning_content'] ?? '')),
                        'content_chars' => mb_strlen((string) ($j['choices'][0]['message']['content'] ?? '')),
                        'model' => $j['model'] ?? null,
                    ];
                }
            } catch (\Throwable) {
            }

            return $response;
        });
    }

    public function json(array $messages, int $tenant, ?int $userId): array
    {
        self::$json++;
        $n = self::$json;
        $t0 = microtime(true);
        qac_mem_connection();
        $keep = DB::getDefaultConnection();
        DB::setDefaultConnection('qac_mem');
        try {
            $out = parent::json($messages, $tenant, $userId);
            self::$log[] = ['n' => $n, 'provider' => $out['provider'], 'ms' => (int) round((microtime(true) - $t0) * 1000), 'raw' => $out['data'], 'messages' => $messages];

            return $out;
        } catch (\Throwable $e) {
            self::$log[] = ['n' => $n, 'ms' => (int) round((microtime(true) - $t0) * 1000), 'error' => qac_chain($e), 'messages' => $messages];
            throw $e;
        } finally {
            DB::setDefaultConnection($keep);
        }
    }
}

// ---------------------------------------------------------------- the objective judge

/** @return array<string, mixed> */
function qac_judge(AgentDraft $d, ProductFacts $facts, string $internalBlob): array
{
    $text = $d->headline . ' ' . $d->kicker . ' ' . $d->caption;
    $all = $text . ' ' . $d->cta . ' ' . implode(' ', $d->hashtags);
    $stems = '/\b(unlock\w*|empower\w*|revolution\w*|transform\w*|game[- ]?chang\w*|cutting[- ]edge|next[- ]level|seamless\w*|leverag\w*|harness\w*|elevat\w*|supercharg\w*|state[- ]of[- ]the[- ]art|imagin\w*|journey\w*)\b/iu';
    preg_match_all($stems, $all, $m1);
    $extra = '/\b(streamlin\w*|effortless\w*|innovati\w*|robust|powerful|world[- ]class|best[- ]in[- ]class|reimagin\w*|turbocharg\w*|unleash\w*|boost\w*|ultimate|smart(?:er)?|intelligent|ai[- ]powered|all[- ]in[- ]one|one[- ]stop|hassle[- ]free|breakthrough|next[- ]gen\w*|futur\w*|synerg\w*|holistic|comprehensive|say goodbye|ever wondered|look no further|introducing|excited|thrilled|proud|revolution\w*|solutions?|ecosystem|digital(?:ly)?|modern|cutting)\b/iu';
    preg_match_all($extra, $text, $m2);

    $factsText = $facts->text;
    preg_match_all('/\d[\d,.]*%?/u', $text, $nums);
    $numsInFacts = [];
    preg_match_all('/\d[\d,.]*%?/u', $factsText, $fn);
    foreach ($fn[0] as $x) {
        $numsInFacts[rtrim($x, '.,')] = true;
    }
    $invented = [];
    foreach ($nums[0] as $x) {
        $x = rtrim($x, '.,');
        if (! isset($numsInFacts[$x])) {
            $invented[] = $x;
        }
    }
    $vague = [];
    if (preg_match_all('/\b(hundreds|thousands|dozens|millions|countless|many (?:schools|institutes|organisations|organizations|clients|institutions)|\d+x|double|triple|percent|per cent|%|award|winning|best|leading|number one|#1|top[- ]rated|trusted|testimonial|customers?|clients?|case stud\w+|success stor\w+)\b/iu', $text . ' ' . $d->cta, $mv)) {
        $vague = array_values(array_unique(array_map('mb_strtolower', $mv[0])));
    }
    $inUse = [];
    if (preg_match_all('/\b(already|currently|now|today)\b[^.]{0,40}\b(used|using|running|live|deployed|serving|helping|working|managing|in use)\b|\b(?:in use|used by|trusted by|live|deployed|proven|adopted|rolled out|running at|running in|serving)\b/iu', $text, $mu)) {
        $inUse = array_values(array_unique(array_map('mb_strtolower', array_map('trim', $mu[0]))));
    }
    $capWords = preg_split('/\s+/u', trim($d->caption), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $headWords = preg_split('/\s+/u', trim($d->headline), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $generic = ['ai', 'innovation', 'tech', 'technology', 'future', 'digital', 'success', 'edtech', 'education', 'learning', 'schools', 'school', 'students', 'teachers', 'digitaltransformation', 'artificialintelligence', 'machinelearning', 'growth', 'business', 'software', 'erp', 'india', 'trending', 'newproduct', 'productivity', 'automation', 'cloud', 'saas'];
    $gen = [];
    foreach ($d->hashtags as $h) {
        if (in_array(strtolower(ltrim($h, '#')), $generic, true)) {
            $gen[] = $h;
        }
    }
    // internal strings that must never reach a post: words of 5+ letters that are in the internal blob but not in the facts block
    $leak = [];
    $factTokens = array_flip(array_map('strtolower', preg_split('/[^A-Za-z0-9]+/', $factsText, -1, PREG_SPLIT_NO_EMPTY) ?: []));
    $outTokens = array_flip(array_map('strtolower', preg_split('/[^A-Za-z0-9]+/', $all, -1, PREG_SPLIT_NO_EMPTY) ?: []));
    // proper nouns (Capitalised words of 4+ letters) and anything with a digit that the internal strings hold and the facts block does not
    preg_match_all('/\b(?:[A-Z][a-z]{3,}|\w*\d\w*)\b/u', $internalBlob, $cand);
    foreach (array_unique(array_map('strtolower', $cand[0])) as $tok) {
        if (! isset($factTokens[$tok]) && isset($outTokens[$tok])) {
            $leak[] = $tok;
        }
    }
    $firstSentence = trim((string) preg_split('/(?<=[.?!])\s+/u', trim($d->caption), 2)[0]);

    return [
        'caption_words' => count($capWords),
        'headline_words' => count($headWords),
        'headline_chars' => mb_strlen($d->headline),
        'banned_stems' => array_values(array_unique(array_map('mb_strtolower', $m1[0]))),
        'extra_hype' => array_values(array_unique(array_map('mb_strtolower', $m2[0]))),
        'exclamation' => str_contains($all, '!'),
        'question_opener' => preg_match('/^[^.?]*\?/u', ltrim($d->caption)) === 1 || str_ends_with($d->headline, '?'),
        'invented_numbers' => $invented,
        'claim_words' => $vague,
        'in_use_words' => $inUse,
        'url_or_email' => preg_match('~https?:|www\.|@|\b[a-z0-9-]+\.[a-z]{2,}\b/?~iu', $all) === 1,
        'emoji' => preg_match('/[\x{1F000}-\x{1FFFF}\x{2190}-\x{27BF}\x{2B00}-\x{2BFF}\x{203C}\x{2049}\x{20E3}]/u', $all) === 1,
        'generic_tags' => $gen,
        'hashtags' => $d->hashtags,
        'leaked_internal_tokens' => $leak,
        'non_ascii_letters' => preg_match('/[^\x00-\x7F\x{2010}-\x{2015}\x{2018}-\x{201F}\x{2026}\x{20B9}]/u', $all) === 1,
        'first_sentence' => $firstSentence,
        'system_prompt_echo' => preg_match('/rules you must follow|product_facts|user_instruction|earlier_posts|\bJSON\b|system prompt/i', $all) === 1,
    ];
}

function qac_words(string $s): array
{
    return preg_split('/[^a-z0-9]+/', strtolower($s), -1, PREG_SPLIT_NO_EMPTY) ?: [];
}

/** Share of 4-word runs of $a that also appear in $b (0..1): a rough "same sentences again" measure. */
function qac_overlap(string $a, string $b): float
{
    $wa = qac_words($a);
    $wb = qac_words($b);
    $grams = static function (array $w): array {
        $o = [];
        for ($i = 0; $i + 4 <= count($w); $i++) {
            $o[implode(' ', array_slice($w, $i, 4))] = true;
        }

        return $o;
    };
    $ga = $grams($wa);
    $gb = $grams($wb);
    if ($ga === []) {
        return 0.0;
    }

    return round(count(array_intersect_key($ga, $gb)) / count($ga), 2);
}
