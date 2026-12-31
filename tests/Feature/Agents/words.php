<?php

// php tests/Feature/Agents/words.php : what is read straight from a message (period, state, grouping, date, time, sound of a name). No database, no model.
require dirname(__DIR__, 3).'/vendor/autoload.php';

use App\Support\Agents\Modules;
use App\Support\Agents\SmallTalk;
use App\Support\Agents\When;
use App\Support\Agents\Words;

Carbon\Carbon::setTestNow(Carbon\Carbon::parse('2026-12-30 11:00:00', 'Asia/Kolkata')); // a Wednesday
$bad = $n = 0;
$same = function (string $what, string $q, mixed $got, mixed $want) use (&$n, &$bad) {
    $n++;
    if ($got !== $want) {
        $bad++;
        echo "{$what} {$q}  got ".json_encode($got, 256).'  want '.json_encode($want, 256)."\n";
    }
};
$states = ['pending' => 'pending|baki|બાકી', 'approved' => 'approved|manjur|મંજૂર'];
$day = fn (string $from, ?string $to = null) => ['period' => 'custom', 'from_date' => $from, 'to_date' => $to ?? $from];
// everything the message says; what is not listed here must not come out
$read = [
    'today' => ['period' => 'today'], 'aaje' => ['period' => 'today'], 'આજે' => ['period' => 'today'], 'yesterday' => ['period' => 'yesterday'], 'gai kale' => ['period' => 'yesterday'], 'aavti kale' => ['period' => 'tomorrow'], 'kale kon hase' => ['period' => 'tomorrow'], 'kale kon hatu' => ['period' => 'yesterday'],
    'this week' => ['period' => 'this_week'], 'next week' => ['period' => 'next_week'], 'aa mahine' => ['period' => 'this_month'], 'gaya mahine' => ['period' => 'last_month'], 'આ મહિને' => ['period' => 'this_month'], 'ગયા મહિને' => ['period' => 'last_month'], 'aa varshe' => ['period' => 'all_year'],
    'last week' => $day('2026-12-21', '2026-12-27'), 'last 7 days' => $day('2026-12-24', '2026-12-30'), 'next 3 days' => $day('2026-12-30', '2027-01-01'), 'upcoming' => ['period' => 'custom', 'from_date' => '2026-12-30'],
    '15 january' => $day('2027-01-15'), '15/7/2026' => $day('2026-07-15'), '2026-07-15' => $day('2026-07-15'), 'june' => $day('2026-06-01', '2026-06-30'), 'june 2025' => $day('2025-06-01', '2025-06-30'), 'in 2026' => $day('2026-01-01', '2026-12-31'), '1 june to 5 june' => $day('2026-06-01', '2026-06-05'), 'since 10 december' => ['period' => 'custom', 'from_date' => '2026-12-10'], 'until 10 december' => ['period' => 'custom', 'to_date' => '2026-12-10'],
    'may i come in' => [], 'in may' => $day('2026-05-01', '2026-05-31'), 'ઓગસ્ટમાં' => $day('2026-08-01', '2026-08-31'), 'જૂનની' => $day('2026-06-01', '2026-06-30'), 'મેમાં' => $day('2026-05-01', '2026-05-31'), '20 ઓગસ્ટે' => $day('2026-08-20'),
    'on monday' => $day('2027-01-04'), 'who was here on monday' => $day('2026-12-28'), 'gaya somvare' => $day('2026-12-28'), 'next friday' => $day('2027-01-01'), 'last friday' => $day('2026-12-25'), 'શુક્રવારે' => $day('2027-01-01'), 'monday to wednesday' => $day('2027-01-04', '2027-01-06'),
    'which department has the most' => ['group_by' => 'department'], 'kaya mahina ma sauthi vadhare' => ['group_by' => 'month'], 'કયા વિભાગમાં સૌથી વધુ' => ['group_by' => 'department'], 'which department is this' => [],
    'department wise' => ['group_by' => 'department'], 'vibhag pramane' => ['group_by' => 'department'], 'વિભાગ પ્રમાણે' => ['group_by' => 'department'], 'by month' => ['group_by' => 'month'], 'karmachari wise' => ['group_by' => 'employee'], 'type wise' => ['group_by' => 'type'], 'top 5' => ['limit' => 5],
    'only pending' => ['status' => 'pending'], 'baki' => ['status' => 'pending'], 'મંજૂર' => ['status' => 'approved'], 'approved last month' => ['status' => 'approved', 'period' => 'last_month'], 'pending department wise this week' => ['status' => 'pending', 'group_by' => 'department', 'period' => 'this_week'],
];
foreach ($read as $q => $want) {
    [$got] = Words::read($q, 3, $states);
    ksort($got);
    ksort($want);
    $same('READ', $q, array_map('strval', $got), array_map('strval', $want));
}
// a day of attendance is a past one
foreach (['20 august' => '2026-08-20', '1 february' => '2026-02-01', '15 january' => '2026-01-15', 'monday' => '2026-12-28', 'friday' => '2026-12-25', 'wednesday' => '2026-12-30', 'last wednesday' => '2026-12-23', 'somvar thi budhvar' => '2026-12-28'] as $q => $want) {
    $same('PAST', $q, Words::read($q, INF)[0]['from_date'] ?? null, $want);
}
foreach (['only approved' => '', 'show me the pending ones please' => '', 'aa mahine ketla che' => '', 'why pending' => 'why', 'pending salary' => 'salary'] as $q => $want) {
    $same('LEFT', $q, Words::read($q, 3, $states)[1], $want);
}
foreach (['show all the records' => true, 'badha karmachari ni yadi aapo' => true, 'why' => false, 'Rahul' => false, 'કયા કર્મચારી' => true, 'ketla divas thaya' => true] as $q => $want) {
    $same('NOTHING ELSE', $q, Words::nothing($q), $want);
}
foreach ([
    'tomorrow' => ['2026-12-31'], '5 to 7 january' => ['2027-01-05', '2027-01-07'], '5 thi 7 january' => ['2027-01-05', '2027-01-07'], '15 ane 16 january' => ['2027-01-15', '2027-01-16'], 'monday' => ['2027-01-04'], 'somvare' => ['2027-01-04'], 'day after tomorrow' => ['2027-01-01'], 'param divase' => ['2027-01-01'], 'kal thi' => ['2026-12-31'],
    'today and tomorrow' => ['2026-12-30', '2026-12-31'], 'from 1/2/2027 to 3/2/2027' => ['2027-02-01', '2027-02-03'], 'કાલે' => ['2026-12-31'], 'no date here' => [], '31 february 2027' => [], 'january 5' => ['2027-01-05'],
] as $q => $want) {
    $same('DATES', $q, When::days($q, 1), $want);
}
foreach (['in 9:30 out 6:30' => ['09:30', '06:30'], 'sanje 5 vage' => ['17:00'], '4 pm' => ['16:00'], '10.15 am' => ['10:15'], 'savare 9 vagye' => ['09:00'], '12 am' => ['00:00'], 'bapore 2 vage' => ['14:00'], 'room 12' => [], '15/7/2026' => [], '9:30 thi 18:45' => ['09:30', '18:45'], 'સાંજે 6 વાગ્યે' => ['18:00']] as $q => $want) {
    $same('TIMES', $q, Words::times($q), $want);
}
foreach (['below 75%' => ['below' => 75.0], '75% thi ochhi' => ['below' => 75.0], 'more than 5 days' => ['above' => 5.0], 'above 95' => ['above' => 95.0], '90% karta vadhare' => ['above' => 90.0], '20 august' => []] as $q => $want) {
    $same('LIMIT', $q, Words::limit($q), $want);
}
// a question never changes anything; an order may speak of a report or a list
foreach (['show my tasks' => true, 'who is absent' => true, 'kon raja par che' => true, 'કોણ રજા પર છે' => true, 'task report' => true, 'give me the list' => true, 'assign the salary report to Rahul' => false, 'mark the report task as done' => false, 'add a task' => false, 'tell Rahul to finish the stock list' => false, 'did anybody take leave' => true, 'is anybody away' => true, 'can I take Friday off' => false, 'tell me about leave' => false, 'Rahul ne report banavvanu kaam sopo' => false, 'approve leave' => false] as $q => $want) {
    $same('QUESTION', $q, Words::question($q), $want);
}
foreach (['approve leave' => true, 'cancel my leave' => true, 'cancel thayeli leave' => false, 'raja manjur karo' => true, 'pending leave' => false, 'who is present' => false] as $q => $want) {
    $same('CHANGE', $q, Words::change($q), $want);
}
foreach (['everyone except HR' => ['hr', true], 'aaje HR sivay kon raja par che' => ['aaje hr', true], 'tasks other than mine' => ['mine', true], 'employees not in accounts' => ['accounts', false], 'who is not in today' => ['', false], 'who is not in the office' => ['', false], 'who is absent' => ['', false],
    'tasks which are not high priority' => ['high priority', false], 'HR સિવાય બધાની હાજરી' => ['hr', true]] as $q => $want) {
    $same('LEFT OUT', $q, Words::without($q), $want);
}
// a change that is not wanted; a fact, a question or somebody else's work is none
foreach (["don't approve pending leaves" => true, 'Please do not cancel my leave' => true, 'do not punch me in' => true, "I don't want to approve this leave" => true, 'never approve the leave of Rahul' => true, 'no need to assign this task' => true, 'leave manjur na karo' => true,
    'Rahul ni raja manjur nathi karvi' => true, 'mare raja nathi levi' => true, 'raja levi nathi' => true, 'raja cancel nahi karta' => true, 'Rahul ne raja na aapo' => true, 'task complete na karsho' => true, 'રજા મંજૂર ન કરો' => true, 'મંજૂર નહીં કરતા' => true, 'મારે રજા નથી લેવી' => true,
    'this leave should not be approved' => true, "don't forget to approve the leave" => false, "don't give me the list" => false, 'who did not punch' => false, 'punch nathi karyu' => false, 'મેં punch નથી કર્યું' => false, 'leave manjur nathi thai' => false, 'kem raja manjur na karo?' => false,
    'raja manjur na karo to su thay' => false, 'Rahul ne kaho ke raja manjur na karo' => false, 'approve the leave of Rahul' => false, 'badha karmachari na aapo' => false, 'aaje kona kaam nathi thaya' => false, 'who is not on leave' => false, 'મારી રજા મંજૂર કરો' => false,
    'add a task: do not approve any leave' => false, 'I did not punch yesterday' => false, 'leave not approved' => false] as $q => $want) {
    $same('DECLINED', $q, Words::declined($q), $want);
}
foreach (['my leave' => true, 'mari raja' => true, 'મારી રજા' => true, 'show me the list' => false, 'who is absent' => false, 'tell me about leave' => false,
    'I want to see the leave of all employees' => false, 'can I get the attendance report' => false, 'I need the list of managers' => false, 'I would like to know my balance' => true, 'when did I come' => true, 'can I see my tasks' => true, 'hu kale nahi aavu' => true,
    'hu badha ni hajri jova mangu chhu' => false, 'mare badha ni hajri jovi che' => false, 'mare mari hajri jovi che' => true, 'mare ketli raja baki che' => true, 'મારે બધાની હાજરી જોવી છે' => false, 'હું કાલે આવ્યો હતો' => true] as $q => $want) {
    $same('MINE', $q, Words::mine($q), $want);
}
foreach (['eni raja' => true, 'his attendance' => true, 'aa karmachari ni hajri' => true, 'rahul ni raja' => false, 'pending leave' => false] as $q => $want) {
    $same('PRONOUN', $q, Words::pronoun($q), $want);
}
// one name in two scripts
foreach (['રાહુલ' => 'rahul', 'દર્શના' => 'Darshna', 'પૂજા' => 'Pooja', 'અમિત' => 'Amit', 'જિગ્નેશ' => 'Jignesh', 'કિરણ' => 'Kiran', 'ભાવના' => 'Bhavna', 'હર્ષ' => 'Harsh', 'સંજય' => 'Sanjay'] as $gu => $en) {
    $same('SOUND', $gu, Words::sounds($gu), Words::sounds($en));
}
$same('SOUND', 'Rahul is not Rohit', Words::sounds('Rahul') === Words::sounds('Rohit'), false);
// which records a question is about
foreach (['who is on leave today' => ['leave'], 'aaje kon hajar che' => ['attendance'], 'pending tasks' => ['tasks'], 'late tasks' => ['tasks'], 'department wise employees' => ['employees'], 'attendance and leave of Rahul' => ['attendance', 'leave'], 'department wise leave' => ['leave'], 'raja for some kaam' => ['leave'],
    'how many people were off in September' => ['leave'], 'is anybody away on Monday' => ['leave'], 'how many days did the staff take off in June' => ['leave'], 'send it right away' => [], 'did everybody come to work on 20 August' => ['attendance'], 'how many hours did Rahul work' => ['attendance'], 'ketla kalak kaam karyu' => ['attendance'], 'aaje office kon nathi aavyu' => ['attendance'],
    'tell Rahul to finish the stock list' => ['tasks'], 'which department has the most pending work' => ['tasks'], 'how much work is left' => ['tasks'], 'which department has the most employees' => ['employees'], 'tell me that again' => [], 'what is the capital of India' => [], 'મારી રજા' => ['leave'], 'મારું કામ' => ['tasks'], 'please leave it' => []] as $q => $want) {
    $same('MODULE', $q, array_map(fn ($m) => $m::KEY, Modules::named($q)), $want);
}
foreach (['hi' => true, 'kem cho?' => true, 'thanks' => true, 'hi, who is on leave today' => false, 'leave' => false] as $q => $want) {
    $same('SMALL TALK', $q, SmallTalk::reply($q, false) !== null, $want);
}
// the language of the answer: Hindi in English letters is not taken for Gujarati
$gu = new ReflectionMethod(App\Http\Controllers\Platform\Agents\AgentChatController::class, 'gujarati');
foreach (['mari ketli raja baki che' => true, 'aaje kon raja par che' => true, 'મારી કેટલી રજા બાકી છે' => true, 'meri kitni chutti baki hai' => false, 'who is on leave today' => false, 'show my pending tasks' => false] as $q => $want) {
    $same('LANGUAGE', $q, $gu->invoke(null, $q), $want);
}
echo 'words: '.($n - $bad)."/{$n}\n";
exit($bad ? 1 : 0);
