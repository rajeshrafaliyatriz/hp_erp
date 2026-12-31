<?php

// php tests/Feature/Agents/advice.php : what the model may say under the records, and when it is asked. No database, no model.
require dirname(__DIR__, 3).'/vendor/autoload.php';

use App\Support\Agents\Advises;

$agent = new class
{
    use Advises;

    public array $sent = [];

    protected function send(array $event): void
    {
        $this->sent[] = $event;
    }

    public function call(string $method, mixed ...$args): mixed
    {
        return $this->{$method}(...$args);
    }

    public function held(): array
    {
        return $this->shown;
    }
};
$bad = $n = 0;
$same = function (string $what, mixed $got, mixed $want) use (&$n, &$bad) {
    $n++;
    if ($got !== $want) {
        $bad++;
        echo "FAIL  {$what}: got ".json_encode($got, 256).', want '.json_encode($want, 256)."\n";
    }
};

$facts = "3 requests are waiting.\nTotal: 1,250; Paid: 40%; Fees: ₹12,500.00; Date: 2026-12-31; Days: 7\nSales = 18";
foreach ([
    ['3 requests are still waiting.', true],
    ['About 1250 in all, of which 40 % is paid.', true],
    ['The fees of 12500 may need a follow-up.', true],
    ['1. Call the three people first.', true],
    ['- Look at the 7 days again.', true],
    ['Nothing stands out here.', true],
    ['There are 25 requests.', false],
    ['That is a rise of 12%.', false],
    ['Only 18% of the staff answered.', false],
    ['૯ અરજી બાકી છે.', false],
    ['૩ અરજી બાકી છે.', true],
] as [$sentence, $want]) {
    $same($sentence, $agent->call('grounded', $sentence, $facts), $want);
}

$table = ['kind' => 'table', 'title' => 'List', 'columns' => ['Name', 'Days'], 'rows' => array_map(fn ($i) => ["Row {$i}", $i], range(1, 60))];
$agent->call('noted', 'X', ['text' => 'x', 'ask' => 'search'], [$table]);
$agent->call('noted', 'X', ['text' => 'x'], [['kind' => 'action']]);
$agent->call('noted', 'X', ['text' => 'x'], [['kind' => 'table', 'rows' => []] + $table]);
$same('a question back, a form and an empty table are not talked about', $agent->held(), []);
$agent->call('noted', 'X', ['text' => '**60** rows'], [$table, ['kind' => 'document']]);
$written = $agent->call('facts', $agent->held());
$same('a long table is said to be cut', str_contains($written, 'only the first 40 of 60 rows'), true);
$same('rows past the cut are not written', str_contains($written, 'Row 41'), false);
$same('no bold marks', str_contains($written, '**'), false);

foreach ([
    ['how can a manager reduce overdue work?', true],
    ['how to improve attendance in school', true],
    ['tips for parent meetings', true],
    ['how can we motivate teachers', true],
    ['hajri vadharva mate upay aapo', true],
    ['hajri kevi rite vadharvi', true],
    ['how can we improve our attendance', false],
    ['how do I take attendance?', false],
    ['how do I reduce the fees of a student?', false],
    ['show overdue tasks', false],
    ['how can we reduce pending fees?', true],
    ['show pending fees', false],
    ['which students have low attendance', false],
] as [$question, $want]) {
    $same($question, $agent->call('advice', $question), $want);
}

echo 'advice: '.($n - $bad)."/{$n}\n";
exit($bad ? 1 : 0);
