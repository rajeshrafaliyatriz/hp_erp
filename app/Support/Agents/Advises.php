<?php

namespace App\Support\Agents;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * What the Agent adds under the records it shows: the offline model says what stands out and what could be done next, and
 * other questions of the same module are offered as buttons. The model is given what is on the screen and nothing else,
 * and a sentence with a figure that is not there is left out. Nothing is changed or sent by it.
 *
 * The events: {type: insight, delta} (the first one is empty: something is coming) and {type: suggest, items}.
 */
trait Advises
{
    /** What this answer showed: {class, text, blocks} for each lookup. */
    private array $shown = [];

    /** A lookup that has put records on the screen. A form, a question back or an empty result has nothing to talk about. */
    private function noted(string $class, array $result, array $blocks): void
    {
        $data = array_filter($blocks, fn ($b) => in_array($b['kind'], ['stats', 'bars', 'table'], true) && ($b['items'] ?? $b['rows'] ?? []));
        if ($data && ! isset($result['ask'])) {
            $this->shown[] = ['class' => $class, 'text' => (string) ($result['text'] ?? ''), 'blocks' => array_values($data)];
        }
    }

    /** @param  string|null  $script  the language and letters to write in */
    private function advise(string $question, string $model, ?string $script, string $place): void
    {
        if (! $this->shown) {
            return;
        }
        $this->suggest($question);
        if (! config('services.ollama.advise', true) || connection_aborted()) {
            return;
        }
        $facts = self::facts($this->shown);
        $language = $script ?: 'the language of the question';
        $system = "You are a sharp, practical advisor inside {$place}. The person has just been shown the records below on their screen, so do not list them again. Write:\n"
            ."First, 2 or 3 sentences: what stands out in these records (the highest, the lowest, anything unusual or out of balance, named as it is written) and what it may mean for the person.\n"
            ."Then 2 or 3 practical things the person could do next about exactly that, each on its own line starting with \"- \". Do not tell them to check or review the list in general.\n"
            .'Use only what is written in the records. Never work out a total, difference, percentage or average yourself, and never write a number that is not there. Do not state a cause as a fact: say "may". If the records are too few to judge, say that in one sentence. '
            .'You cannot send, change or approve anything: suggest, never say you have done it. At most 110 words, no headings, no greeting. '
            ."Write in {$language}.";

        $this->send(['type' => 'insight', 'delta' => '']);
        try {
            $upstream = Http::withOptions(['stream' => true, 'connect_timeout' => 5])->timeout(300)
                ->post(rtrim(config('services.ollama.url'), '/').'/api/chat', [
                    'model' => $model,
                    'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => "Question: {$question}\n\nRecords:\n{$facts}"]],
                    'stream' => true, 'think' => false, 'keep_alive' => '30m',
                    // the same context size as the other turns, or the model is loaded again
                    'options' => ['num_ctx' => 8192, 'num_predict' => 320, 'temperature' => 0.4],
                ]);
            if (! $upstream->successful()) {
                throw new \RuntimeException('Ollama answered '.$upstream->status());
            }
            $body = $upstream->toPsrResponse()->getBody();
            $buffer = $written = '';
            $cut = false;
            // passed on a sentence at a time, so that each is checked before it is seen
            $pass = function (string $piece) use ($facts) {
                if (trim($piece) !== '' && self::grounded($piece, $facts)) {
                    $this->send(['type' => 'insight', 'delta' => $piece]);
                } elseif (str_contains($piece, "\n")) {
                    $this->send(['type' => 'insight', 'delta' => "\n"]);
                }
            };
            while (! $body->eof() && ! connection_aborted()) {
                $buffer .= $body->read(64);
                while (($end = strpos($buffer, "\n")) !== false) {
                    $part = json_decode(substr($buffer, 0, $end), true);
                    $buffer = substr($buffer, $end + 1);
                    $written .= $part['message']['content'] ?? '';
                    $cut = $cut || ($part['done_reason'] ?? '') === 'length';
                    while (preg_match('/^.*?(?:\n+|(?<!\d)[.!?।](?=\s)\s*|(?<=\d)[.!?।](?=\s+\D)\s*)/su', $written, $m)) {
                        $pass($m[0]);
                        $written = substr($written, strlen($m[0]));
                    }
                }
            }
            $body->close();
            // a sentence the model did not finish is not shown
            if (! $cut) {
                $pass($written);
            }
        } catch (\Throwable $e) {
            Log::warning('Agents advice: '.$e->getMessage());
        }
    }

    /** The other questions of the modules this answer came from. */
    private function suggest(string $question): void
    {
        $asked = mb_strtolower(trim($question, " ?.\n"));
        $items = [];
        foreach (array_unique(array_column($this->shown, 'class')) as $class) {
            // some ERPs show different questions to different logins: the others take no argument and ignore it
            foreach ($class::chips($this->scope ?? null) as $chip) {
                // the question just asked, in other words, is not offered back
                $words = preg_split('/\W+/u', mb_strtolower($chip['text']), -1, PREG_SPLIT_NO_EMPTY);
                $said = array_filter($words, fn ($w) => str_contains($asked, mb_substr($w, 0, 6)));
                if (count($said) < 0.75 * count($words)) {
                    $items[$chip['text']] = $chip;
                }
            }
        }
        if ($items) {
            $this->send(['type' => 'suggest', 'items' => array_slice(array_values($items), 0, 3)]);
        }
    }

    /**
     * "How can we improve attendance?" asks for ideas, not for records or for the steps of a screen: the model answers it
     * from what it knows. A question about one's own records ("our", "my", "this") is looked up, and talked about under them.
     */
    private static function advice(string $message): bool
    {
        $better = 'improv\w*|reduc\w*|increas\w*|boost\w*|raise|lower|cut down|prevent\w*|avoid|sudhar\w*|vadhar\w*|ghatad\w*|રોકવા|સુધાર\S*|વધાર\S*|ઘટાડ\S*';
        $what = 'attendance|performance|results?|engagement|overdue|absentee\w*|drop ?outs?|collections?|recovery|productivity|morale|satisfaction|attrition|quality|participation|discipline|punctuality|pending fees?|outstanding fees?|baki fees?|fees? defaulters?|defaulters|hajri|parinam|હાજરી|પરિણામ|શિસ્ત';
        $who = 'students?|parents?|staff|employees?|teachers?|faculty|team|vidyarthi\w*|vali\w*|વિદ્યાર્થી\S*|વાલી\S*|શિક્ષક\S*';
        $asks = '/\b(?:tips|ideas|advice|best practices?) (?:for|on|to|about)\b'
            .'|\b(?:motivate|encourage|engage|retain)\b.{0,30}(?:'.$who.')/iu';
        // Gujarati says "how" after what it is about, so the three are looked for anywhere
        $how = '/\bhow\b|\bways?\b|\bsuggest\w*|\bwhat (?:can|should)\b|\bkevi rite\b|\bkem karvu\b|કેવી રીતે|\bupay\b|\bsalah\b|ઉપાય|સલાહ/iu';
        $own = '/\b(?:my|our|mar[iaou]|amar[iaou]|this|these|those|his|her|their|erp|system|menu|screen|page|report)\b|\d|મારી|અમારી|અમારા/iu';

        $wanted = preg_match($asks, $message) === 1
            || preg_match($how, $message) && preg_match('/(?:'.$better.')/iu', $message) && preg_match('/(?:'.$what.')/iu', $message);

        return $wanted && ! preg_match($own, $message);
    }

    /** The answer as text, for the model: a long table is cut, and said to be cut. */
    private static function facts(array $shown): string
    {
        $lines = [];
        foreach ($shown as $answer) {
            $lines[] = str_replace('**', '', $answer['text']);
            foreach ($answer['blocks'] as $block) {
                if ($block['kind'] === 'stats') {
                    $lines[] = implode('; ', array_map(fn ($i) => "{$i['label']}: {$i['value']}", $block['items']));
                } elseif ($block['kind'] === 'bars') {
                    $lines[] = $block['title'].': '.implode('; ', array_map(fn ($i) => "{$i['label']} = {$i['display']}", array_slice($block['items'], 0, 40)));
                } else {
                    $rows = count($block['rows']);
                    $lines[] = $block['title'].($rows > 40 ? " (only the first 40 of {$rows} rows are written here)" : '').":\n".implode(' | ', $block['columns'])."\n"
                        .implode("\n", array_map(fn ($r) => implode(' | ', array_map(strval(...), $r)), array_slice($block['rows'], 0, 40)));
                }
            }
        }

        return mb_substr(implode("\n", $lines), 0, 5000);
    }

    /** Is every number of this sentence one that the records have? A percentage must be there as a percentage. */
    private static function grounded(string $sentence, string $facts): bool
    {
        $numbers = function (string $text, string $after = ''): array {
            preg_match_all('/\d+(?:[.,]\d+)*'.$after.'/u', Words::digits($text), $found);

            return array_map(function ($n) {
                $n = str_replace([',', '%', ' '], '', $n);

                return ltrim(str_contains($n, '.') ? rtrim(rtrim($n, '0'), '.') : $n, '0');
            }, $found[0]);
        };
        // "1." at the start of a line numbers the line, it is no figure
        $sentence = (string) preg_replace('/^\s*(?:\d{1,2}[.)]|[-•*])\s+/u', '', $sentence);

        return ! array_diff($numbers($sentence), $numbers($facts)) && ! array_diff($numbers($sentence, '\s?%'), $numbers($facts, '\s?%'));
    }
}
