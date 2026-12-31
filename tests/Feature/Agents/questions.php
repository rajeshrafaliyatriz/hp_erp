<?php

/*
| What people ask, by module, in English, Gujarati and Gujarati typed in English letters, with the lookup or form that
| answers it: questions/<module key>.php =>
|   as     organisation and role that asks
|   ask    [question, tool ("a|b" when either is right), arguments that must come out so (null: must not be there)]
|          answered from the words alone: talk.php checks this without the model
|   model  the same for questions only the model can place: ask.php puts them to the real one
| `@me` in an argument is the user who asks, `@name` in a question a colleague. No name is written down here.
*/
$sets = [];
foreach (glob(__DIR__.'/questions/*.php') as $file) {
    $sets[basename($file, '.php')] = require $file;
}

return $sets;
