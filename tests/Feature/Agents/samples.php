<?php

/*
| AGENT_SAMPLES=<folder> php tests/Feature/Agents/<module>.php : keeps every answer of the checks there, for
| hyper_agents/tests/browser.mjs to show in the real app. Names, numbers and addresses are replaced by x and 9 first.
*/

/** Headings, field names and labels under which something personal stands, or free text that may name somebody. */
const PERSONAL = '/name|student|mobile|phone|e-?mail|father|mother|parent|address|applicant|employee|staff|teacher|lecturer|faculty|mentor|visitor|contact|enrol|\bcode\b|member|borrower|warden|driver|conductor|coming.from|author|person|candidate|user|who|meet|\bby\b|counsell?or|guide|incharge|in-charge|\bhead\b|city|birth|dob|doctor|vendor|supplier|account|pan\b|aadh?ar|vehicle|remark|reason|\bnotes?\b|comment|narration|purpose|complaint|message|description|subject line|\btask\b|title|project|\bfor\b/i';

function hidden(string $value): string
{
    return (string) preg_replace(['/\p{Lu}/u', '/[\p{Ll}\p{Lo}\p{M}]/u', '/\d/'], ['X', 'x', '9'], $value);
}

/** Personal words of an answer: what stands in a personal column, field or detail. @return array<int,string> */
function personal(array $blocks): array
{
    $values = [];
    foreach ($blocks as $b) {
        foreach ($b['rows'] ?? [] as $row) {
            foreach ($b['kind'] === 'table' ? array_values($row) : [] as $i => $v) {
                // "Detail | Value": the heading is in the row itself
                preg_match(PERSONAL, (string) $b['columns'][$i].' '.($b['columns'][0] === 'Detail' && $i ? $row[0] : '')) && $values[] = (string) $v;
            }
        }
        foreach ($b['details'] ?? [] as [$label, $v]) {
            preg_match(PERSONAL, $label) && $values[] = (string) $v;
        }
        foreach ($b['fields'] ?? [] as $f) {
            preg_match(PERSONAL, $f['name'].' '.$f['label']) && $values[] = (string) $f['value'];
            foreach ($f['rows'] ?? [] as $r) {
                array_push($values, (string) $r['label'], (string) ($r['note'] ?? ''));
            }
            foreach (preg_match(PERSONAL, $f['name'].' '.$f['label']) ? $f['options'] ?? [] : [] as $o) {
                $values[] = (string) (is_array($o) ? $o['label'] : $o);
            }
        }
    }
    preg_match_all('/[\p{L}\p{M}]{3,}/u', implode("\n", $values), $m);

    return array_values(array_unique($m[0]));
}

/** An answer without anything personal: whole personal values, and their words wherever else they stand. */
function masked(array $events, array $words): array
{
    $list = implode('|', array_map(fn ($w) => preg_quote($w, '/'), array_slice($words, 0, 3000)));
    $plain = function (string $s) use ($list) {
        $s = preg_replace_callback('/[^\n]*\((?:enquiry no\. ?)?[^()\s]*\d[^()\s]*\)/u', fn ($m) => hidden($m[0]), $s);
        $s = preg_replace_callback('/\d{5,}|[\w.+-]+@[\w.-]+/', fn ($m) => hidden($m[0]), $s);

        return $list === '' ? $s : preg_replace_callback('/(?<![\p{L}\p{M}])(?:'.$list.')(?![\p{L}\p{M}])/iu', fn ($m) => hidden($m[0]), $s);
    };
    $all = function ($v) use (&$all, $plain) {
        return is_string($v) ? $plain($v) : (is_array($v) ? array_map($all, $v) : $v);
    };
    foreach ($events as &$e) {
        if ($e['type'] !== 'block') {
            $e = $all(json_decode(json_encode($e), true));

            continue;
        }
        $b = $e['block'];
        foreach ($b['rows'] ?? [] as $n => $row) {
            foreach ($b['kind'] === 'table' ? array_values($row) : [] as $i => $v) {
                $own = preg_match(PERSONAL, (string) $b['columns'][$i].' '.($b['columns'][0] === 'Detail' && $i ? $row[0] : ''));
                $b['rows'][$n][$i] = is_string($v) ? ($own ? hidden($v) : $plain($v)) : ($own && is_int($v) && $v > 9999 ? 99999 : $v);
            }
        }
        $b['kind'] === 'table' || $b = $all($b);
        $b['kind'] === 'document' && $b['html'] = '<!doctype html><p>The printed page is not kept in a sample.</p>';
        $e['block'] = $b;
    }

    return $events;
}

function sample(string $folder, string $question, array $events): void
{
    static $n = 0;
    $blocks = array_column(array_filter($events, fn ($e) => $e['type'] === 'block'), 'block');
    // names that stand only in a sentence: "Name (number), class", and what was searched for
    $said = implode("\n", array_map(fn ($e) => $e['delta'] ?? ($e['type'] === 'step' ? $e['label'] : ''), $events));
    preg_match_all('/^[^\n(]*(?=\([^()\n]*\d[^()\n]*\))|^Searched [^\n]*?«([^»\n]*)»|(?:by|of|called|named|matches) «([^»\n]*)»/mu', $said, $m);
    // somebody without a number: "Name, department" on a line of its own, and who is not free
    preg_match_all('/^[^·,()\d\n]{4,60}(?=, [^·\n]{2,60}\n)|[^\n.]*(?=(?: is not free| ત્યારે free નથી))/mu', $said, $also);
    // "my attendance": the answer opens with the name of whoever is signed in
    $mine = App\Support\Agents\Words::mine($question) ? array_map(fn ($e) => (string) strtok($e['delta'] ?? '', "\n"), $events) : [];
    preg_match_all('/[\p{L}\p{M}]{3,}/u', implode("\n", array_filter([...array_filter($m[0], fn ($l) => ! str_contains($l, '«')), ...$m[1], ...$m[2], ...$also[0], ...array_filter($mine, fn ($l) => ! str_contains($l, '·')),
        ...array_map(fn ($e) => (string) (((array) ($e['args'] ?? []))['search'] ?? ''), $events)])), $m);
    // and everybody of the organisation by name: a sentence may begin with one
    static $staff = [];
    $org = scope()->org;
    $staff[$org] ??= Illuminate\Support\Facades\DB::table('tbluser')->where('sub_institute_id', $org)->get(['first_name', 'middle_name', 'last_name'])->flatMap(fn ($p) => preg_split('/[^\p{L}\p{M}]+/u', implode(' ', (array) $p)))->filter(fn ($w) => mb_strlen($w) >= 3)->unique()->values()->all();
    $words = array_values(array_unique([...$staff[$org], ...personal($blocks), ...$m[0]]));
    @mkdir($folder, 0775, true);
    file_put_contents(sprintf('%s/%s-%s-%03d.json', $folder, basename($_SERVER['argv'][0], '.php'), getmypid(), ++$n), json_encode(['question' => masked([['type' => 'text', 'delta' => $question]], $words)[0]['delta'], 'events' => masked($events, $words)], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
}
