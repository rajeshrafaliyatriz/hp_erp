<?php

/*
| php tests/Feature/Agents/ask.php [module ...] [model] : the questions only a model can place (the "model" lists of
| questions/) put to the real offline model. Prints which lookup was chosen and its arguments, never an answer and never a
| name. Read only. The computer has RAM for one model, so a run waits until the one before it has finished.
*/
require __DIR__.'/boot.php';

$sets = require __DIR__.'/questions.php';
$model = current(array_filter(array_slice($argv, 1), fn ($a) => str_contains($a, ':'))) ?: null;
$wanted = array_filter(array_slice($argv, 1), fn ($a) => isset($sets[$a])) ?: array_keys($sets);
$turn = fopen(sys_get_temp_dir().'/he-agent-model.lock', 'c+');
if (! flock($turn, LOCK_EX | LOCK_NB)) {
    echo "waiting for another run to finish\n";
    flock($turn, LOCK_EX);
}
// the model's server keeps every prompt it has read, some 100 MB each: after every twelve of them, also over several runs, the model
// is unloaded. How many there have been stands in the file that keeps the turns
$read = (int) stream_get_contents($turn, -1, 0);
$rest = function (int $prompts) use (&$read, $turn, $model) {
    if (($read += $prompts) >= 12) {
        Illuminate\Support\Facades\Http::timeout(60)->post(rtrim(config('services.ollama.url'), '/').'/api/generate', ['model' => $model ?? config('services.ollama.model'), 'keep_alive' => 0]);
        $read = 0;
    }
    ftruncate($turn, 0);
    rewind($turn);
    fwrite($turn, (string) $read);
};
[$seconds, $asked] = [0, 0];
foreach ($wanted as $module) {
    $set = $sets[$module];
    [$org, $role] = $set['as'];
    actAs($me = someone($org, $role));
    [$id, $name] = colleague($org, $me);
    foreach ($set['model'] as $case) {
        [$question, $tool] = $case;
        $started = microtime(true);
        $r = chat(strtr($question, ['@name' => $name]), null, $model ? ['model' => $model] : []);
        $took = microtime(true) - $started;
        $seconds += $took;
        $asked++;
        [$got, $args] = made($r);
        $error = array_filter($r['events'], fn ($e) => $e['type'] === 'error') !== [];
        $wrong = wrong($args, $case[2] ?? [], ['@me' => $me, '@name' => $id]);
        $right = in_array($got, explode('|', $tool), true) && ! $wrong && ! $error;
        check("{$module}: {$question}", $right, sprintf('%s %s, %ds, %d model calls%s', $got, str_replace([$name, strtok($name, ' ')], '@name', json_encode($args, JSON_UNESCAPED_UNICODE)), $took, $prompts = count(TestModel::$asked), $error ? ', ERROR' : ($right ? '' : ", wanted {$tool} ".json_encode($case[2] ?? [], JSON_UNESCAPED_UNICODE))));
        $rest($prompts);
    }
}
echo 'average '.round($seconds / max(1, $asked))."s\n";
finish('ask');
