<?php

// php tests/Feature/Agents/guides.php : the written how-to guides and the questions that must find them. Read only, no model.
require __DIR__.'/boot.php';

use App\Support\Agents\Guides;
use App\Support\Agents\Scope;

actAs(someone(3, 'administrator'));
$paths = scope()->paths();
$guides = Guides::all();
check('Every guide has steps in both languages and words to match', $guides && ! array_filter($guides, fn ($g) => count($g['en']['steps'] ?? []) < 1 || count($g['en']['steps']) !== count($g['gu']['steps'] ?? []) || ! ($g['match'] ?? []) || trim((string) $g['link']) === ''), count($guides).' guides');
check('Every intro says where the screen is', ! array_filter($guides, fn ($g) => ! str_contains($g['en']['intro'], '{path}') || ! str_contains($g['gu']['intro'], '{path}')));
$bad = array_filter($guides, fn ($g) => preg_match('/\p{Gujarati}/u', json_encode($g['en'], JSON_UNESCAPED_UNICODE)) || ! preg_match('/\p{Gujarati}/u', json_encode($g['gu'], JSON_UNESCAPED_UNICODE)));
check('English is English and Gujarati is Gujarati', ! $bad, implode(', ', array_column($bad, 'name')));
$lost = array_filter(array_column($guides, 'link'), fn ($l) => ! isset($paths[Scope::link($l)]));
echo 'NOTE  '.count($lost).' of the '.count($guides).' guide links are not in this administrator\'s menu: '.implode(', ', array_unique($lost))."\n";

$files = [];
foreach (glob(resource_path('agent_guides/*.json')) as $file) {
    $files[basename($file, '.json')] = json_decode((string) file_get_contents($file), true);
}
$questions = json_decode((string) file_get_contents(__DIR__.'/questions/guides.json'), true);
$wrong = $seen = [];
foreach ($questions as $q) {
    [$file, $n] = explode(' ', $q['g']);
    $found = Guides::match($q['q']);
    if (! $found || $found[0] !== $files[$file][(int) $n]) {
        $wrong[] = $q['q'].' -> '.($found[0]['name'] ?? 'nothing').(isset($found[0]['menu']) ? ' ('.$found[0]['menu'].')' : '');
    }
    $seen[$q['g']] = true;
}
check('Every question finds its guide', ! $wrong, $wrong ? implode(' | ', $wrong) : count($questions).' questions');
check('Every guide is asked for', count($seen) === count($guides), count($seen).' of '.count($guides));
$unasked = array_filter(array_column($questions, 'q'), fn ($q) => ! Guides::asks($q));
check('Each is understood as a how-to question', ! $unasked, implode(' | ', $unasked));
// a question about records is no how-to question
$records = array_merge(...array_map(fn ($set) => array_column($set['ask'], 0), array_values(require __DIR__.'/questions.php')));
$taken = array_filter($records, fn ($q) => Guides::asks($q) && Guides::match($q));
check('No question about records is answered with steps', ! $taken, $taken ? implode(' | ', $taken) : count($records).' questions');

// through the chat: the steps, in the language asked in, without the model
$r = chat('how do I approve a leave request?', []);
check('Steps come without the model', $r['status'] === 200 && ! TestModel::$asked && preg_match('/^1\. /m', $r['text']) && ! str_contains($r['text'], '{path}'));
$r = chat('raja kevi rite mukvi?', []);
check('Asked in Gujarati, answered in Gujarati', ! TestModel::$asked && preg_match('/\p{Gujarati}/u', $r['text']) && preg_match('/^1\. /m', $r['text']));
// a task nobody has written steps for: pages of this login's own menu, never invented steps
$r = chat('how do I create a quotation?', places('help'));
check('Without a guide the menu pages that fit are named', str_contains($r['text'], 'do not have written steps') && preg_match('/^- \*\*.+\*\*$/m', $r['text']));
$pages = array_filter(['how do I post a job' => 'recruit|talent|job', 'how do I run payroll' => 'payroll|salary', 'pagar kevi rite banavvo' => 'payroll|salary', 'where do I add an invoice' => 'invoice'], fn ($want, $q) => ! preg_match('/'.$want.'/i', implode(' ', Guides::pages($paths, $q))), ARRAY_FILTER_USE_BOTH);
check('The pages named are about what was asked', ! $pages, implode(' | ', array_keys($pages)));
check('No page is named for what the menu does not have', Guides::pages(['a' => 'Leave Management > Leave Requests', 'b' => 'Task Management > My Tasks'], 'how to raise a ticket') === []);
actAs(someone(7, 'recruiter'));
$r = chat('how do I create a shift?', []);
check('A login without the page is told so, and gets no steps', str_contains($r['text'], 'does not have the page') && ! preg_match('/^1\. /m', $r['text']));
finish('guides');
