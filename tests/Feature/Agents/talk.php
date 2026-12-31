<?php

/*
| php tests/Feature/Agents/talk.php [module ...] : everyday questions, each answered by the right lookup or form from its
| words alone. The model's side is scripted and says "(model)", so a question that would have needed it shows up here.
| Read only. Prints questions, tool names and arguments, never an answer and never a name.
*/
require __DIR__.'/boot.php';

foreach (require __DIR__.'/questions.php' as $module => $set) {
    if (! part($module)) {
        continue;
    }
    [$org, $role] = $set['as'];
    actAs($me = someone($org, $role));
    [$id, $name] = colleague($org, $me);
    [$slow, $which] = [0, ''];
    foreach ($set['ask'] as $case) {
        [$question, $tool] = $case;
        $started = microtime(true);
        $r = chat(strtr($question, ['@name' => $name]), [['says' => '(model)']]);
        [$slow, $which] = max([$slow, $which], [round(microtime(true) - $started, 1), $question]);
        [$got, $args] = made($r);
        $wrong = wrong($args, $case[2] ?? [], ['@me' => $me, '@name' => $id]);
        $right = in_array($got, explode('|', $tool), true) && ! $wrong && ($got === '(model)' || ! TestModel::$asked) && ! array_filter($r['events'], fn ($e) => $e['type'] === 'error');
        check("{$module}: {$question}", $right, $right ? '' : "{$got} ".json_encode(array_diff_key($args, ['person' => 1]), JSON_UNESCAPED_UNICODE).", wanted {$tool} ".json_encode($case[2] ?? [], JSON_UNESCAPED_UNICODE).(TestModel::$asked ? ', the model was asked' : ''));
    }
    echo "NOTE  {$module}: the slowest answer took {$slow}s ({$which})\n";
}
// what the model says when it calls nothing: "I have no access" is not believed of somebody's own records, anything else is an answer
if (part('leave')) {
    actAs(someone(7, 'administrator'));
    foreach ([
        ['did the boss say yes to my Goa trip', 'I do not have access to personal messages about your trip.', 'leave_list'], ['mari Goa ni raja nu shu thayu', 'મારી પાસે તમારી રજા વિશે કોઈ માહિતી નથી.', 'leave_list'],
        ['how much salary is cut for my leave', 'I cannot see payroll: it is not connected yet.', 'words'], ['what does casual leave mean in India', 'Casual leave is a short leave for personal needs.', 'words'],
        ['is it fair to refuse leave in the notice period', 'I cannot decide that for you, but many companies allow it.', 'words'],
    ] as [$question, $says, $tool]) {
        $r = chat($question, [['says' => $says]]);
        [$got] = made($r);
        check("The model's words: {$question}", $got === $tool && str_contains($r['text'], $says) === ($tool === 'words'), $got);
    }
}
finish('talk');
