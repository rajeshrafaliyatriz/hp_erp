<?php

// php tests/Feature/Agents/dates.php : the days and periods a message names, in English, Gujarati and Gujarati typed in English letters. No
// database, no model.
require dirname(__DIR__, 3).'/vendor/autoload.php';

use App\Support\Agents\When;
use App\Support\Agents\Words;

$bad = $n = 0;
$same = function (string $what, string $q, mixed $got, mixed $want) use (&$n, &$bad) {
    $n++;
    if ($got !== $want) {
        $bad++;
        echo "{$what} {$q}  got ".json_encode($got, 256).'  want '.json_encode($want, 256)."\n";
    }
};
$on = fn (string $day) => Carbon\CarbonImmutable::setTestNow(Carbon\CarbonImmutable::parse("{$day} 11:00:00", 'Asia/Kolkata'));
// "2026-04-01 > 2026-06-30", "2026-08-01 >" since then, "> 2026-08-31" until then, one day alone, or the name of a period
$read = function (string $q, float $ahead) {
    [$p, $rest] = Words::read($q, $ahead);
    [$from, $to] = [$p['from_date'] ?? '', $p['to_date'] ?? ''];

    return [match (true) {
        ! isset($p['period']) => '', $p['period'] !== 'custom' => trim($p['period'].($to ? " > {$to}" : '')), $from === $to => $from, default => trim("{$from} > {$to}"),
    }, $rest];
};
// message => what it says to records that lie in the past (attendance), and to those that may lie ahead (leave) when that differs. Nothing may be left of it.
$on('2026-12-31'); // a Thursday
foreach ([
    // two months, whichever way they are joined; the year is that of a period that has begun
    'April to June' => ['2026-04-01 > 2026-06-30'], 'April thi June' => ['2026-04-01 > 2026-06-30'], 'April thi June sudhi' => ['2026-04-01 > 2026-06-30'], 'એપ્રિલ થી જૂન' => ['2026-04-01 > 2026-06-30'], 'એપ્રિલથી જૂન સુધી' => ['2026-04-01 > 2026-06-30'], 'April to June 2026' => ['2026-04-01 > 2026-06-30'], 'April 2026 to June' => ['2026-04-01 > 2026-06-30'],
    'between April and June' => ['2026-04-01 > 2026-06-30'], 'from April till June' => ['2026-04-01 > 2026-06-30'], 'January to March' => ['2026-01-01 > 2026-03-31', '2027-01-01 > 2027-03-31'], 'November to February' => ['2026-11-01 > 2027-02-28'], 'June to April' => ['2026-06-01 > 2027-04-30'], 'April 2025 to March 2026' => ['2025-04-01 > 2026-03-31'],
    // days
    '5 to 7 January' => ['2026-01-05 > 2026-01-07', '2027-01-05 > 2027-01-07'], '5 thi 7 January sudhi' => ['2026-01-05 > 2026-01-07', '2027-01-05 > 2027-01-07'], '5-7 january 2026' => ['2026-01-05 > 2026-01-07'], 'from 5 to 7 January 2027' => ['2027-01-05 > 2027-01-07'], '5, 6 ane 7 January' => ['2026-01-05 > 2026-01-07', '2027-01-05 > 2027-01-07'], '15 થી 20 જુલાઈ' => ['2026-07-15 > 2026-07-20'], 'January 5 to 7' => ['2026-01-05 > 2026-01-07', '2027-01-05 > 2027-01-07'],
    '28 December to 3 January' => ['2026-12-28 > 2027-01-03'], '28 thi 3 January' => ['2026-12-28 > 2027-01-03'], '1 December to 15 December' => ['2026-12-01 > 2026-12-15'], '15 July to 20 July 2026' => ['2026-07-15 > 2026-07-20'], '20 July to 15 July' => ['2026-07-15 > 2026-07-20'], '7/1/2027 to 5/1/2027' => ['2027-01-05 > 2027-01-07'], '1 January to 31 December' => ['2026-01-01 > 2026-12-31'],
    '15th of July' => ['2026-07-15'], 'July 15, 2026' => ['2026-07-15'], '15/7/26' => ['2026-07-15'], '15.7.2026' => ['2026-07-15'], '2026-07-15' => ['2026-07-15'], '26 જાન્યુઆરીએ' => ['2026-01-26', '2027-01-26'], '5/1 thi 7/1' => ['2026-01-05 > 2026-01-07', '2027-01-05 > 2027-01-07'], 'January ni 5 tarikhe' => ['2026-01-05', '2027-01-05'],
    // from, until, before and after
    'since August' => ['2026-08-01 >'], 'August thi' => ['2026-08-01 >'], 'ઓગસ્ટથી' => ['2026-08-01 >'], 'from 1 July' => ['2026-07-01 >'], '1 July thi' => ['2026-07-01 >'], 'since January' => ['2026-01-01 >'], 'till August' => ['> 2026-08-31'], 'August sudhi' => ['> 2026-08-31'], 'ઓગસ્ટ સુધી' => ['> 2026-08-31'], 'before August' => ['> 2026-07-31'], 'after June' => ['2026-07-01 >'], 'June pachi' => ['2026-07-01 >'],
    'since yesterday' => ['2026-12-30 >'], 'aaj thi' => ['2026-12-31 >'], 'aajthi' => ['2026-12-31 >'], 'aaj sudhi' => ['> 2026-12-31'], 'આજ સુધીમાં' => ['> 2026-12-31'], 'till now' => ['> 2026-12-31'], 'by Friday' => ['> 2026-12-25', '> 2027-01-01'], 'since Monday' => ['2026-12-28 >'], 'somvarthi' => ['2026-12-28 >', '2027-01-04 >'], 'સોમવારથી' => ['2026-12-28 >', '2027-01-04 >'],
    '1 June thi aaj sudhi' => ['2026-06-01 > 2026-12-31'], 'January till today' => ['2026-01-01 > 2026-12-31'], 'aaj thi 5 January' => ['2026-12-31 > 2027-01-05'], 'aa varshe aaj sudhi' => ['all_year > 2026-12-31'], 'yesterday and today' => ['2026-12-30 > 2026-12-31'],
    // the days around today
    'kal' => ['yesterday', 'tomorrow'], 'kale' => ['yesterday', 'tomorrow'], 'kal ni' => ['yesterday', 'tomorrow'], 'કાલે' => ['yesterday', 'tomorrow'], 'gai kal' => ['yesterday'], 'ગઈકાલે' => ['yesterday'], 'aavti kale' => ['tomorrow'], 'આવતીકાલે' => ['tomorrow'], 'aaje' => ['today'], 'આજની' => ['today'], 'this morning' => ['today'],
    'day after tomorrow' => ['2027-01-02'], 'day before yesterday' => ['2026-12-29'], 'param divase' => ['2026-12-29', '2027-01-02'], '2 days ago' => ['2026-12-29'], '2 divas pehla' => ['2026-12-29'], '2 દિવસ પહેલા' => ['2026-12-29'], 'last two weeks' => ['2026-12-18 > 2026-12-31'], 'chhella 3 mahina' => ['2026-10-01 > 2026-12-31'],
    '15 tarikhe' => ['2026-12-15', '2027-01-15'], '15 તારીખે' => ['2026-12-15', '2027-01-15'], 'gaya mahina ni 15 tarikhe' => ['2026-11-15'], '5th of next month' => ['2027-01-05'], 'from 5th to 7th' => ['2026-12-05 > 2026-12-07', '2027-01-05 > 2027-01-07'],
    'Thursday' => ['2026-12-31', '2027-01-07'], 'on monday' => ['2026-12-28', '2027-01-04'], 'somvarni' => ['2026-12-28', '2027-01-04'], 'gaya budhvare' => ['2026-12-30'], 'next friday' => ['2027-01-01'], 'Monday to Wednesday' => ['2026-12-28 > 2026-12-30', '2027-01-04 > 2027-01-06'], 'next week monday' => ['2027-01-04'], 'aavta athvadiye somvare' => ['2027-01-04'], 'tuesday of last week' => ['2026-12-22'],
    // months and years
    'in January' => ['2026-01-01 > 2026-01-31', '2027-01-01 > 2027-01-31'], 'juneni' => ['2026-06-01 > 2026-06-30'], 'જુલાઈમાં' => ['2026-07-01 > 2026-07-31'], 'may mahina ma' => ['2026-05-01 > 2026-05-31'], 'for may' => ['2026-05-01 > 2026-05-31'], 'મે મહિનામાં' => ['2026-05-01 > 2026-05-31'], 'last december' => ['2025-12-01 > 2025-12-31'], 'next june' => ['2027-06-01 > 2027-06-30'], 'June of 2025' => ['2025-06-01 > 2025-06-30'], 'in 2026' => ['2026-01-01 > 2026-12-31'],
    "this month's" => ['this_month'], 'chalu mahine' => ['this_month'], 'gaya mahine' => ['last_month'], 'last year' => ['last_year'], 'whole year' => ['all_year'],
] as $q => $want) {
    $same('BACK ', $q, $read($q, INF), [$want[0], '']);
    $same('AHEAD', $q, $read($q, 3), [$want[1] ?? $want[0], '']);
}
// the year said beside a month or date belongs to it; which day a year begins with is the module's to say
foreach ([
    'in June last year' => ['2025-06-01 > 2025-06-30'], 'last year June' => ['2025-06-01 > 2025-06-30'], 'gaya varshe June ma' => ['2025-06-01 > 2025-06-30'], 'gaya varsh na June ni' => ['2025-06-01 > 2025-06-30'], 'ગયા વર્ષે જૂનમાં' => ['2025-06-01 > 2025-06-30'], '2025 na June ma' => ['2025-06-01 > 2025-06-30'],
    'aa varshe June ma' => ['2026-06-01 > 2026-06-30'], 'January last year' => ['2025-01-01 > 2025-01-31'], 'aavta varshe January ma' => ['2027-01-01 > 2027-01-31'], 'last year 5 June' => ['2025-06-05'], 'June 5 last year' => ['2025-06-05'], '5 to 7 June last year' => ['2025-06-05 > 2025-06-07'], 'gaya varshe 5 thi 7 June' => ['2025-06-05 > 2025-06-07'],
    'April to June last year' => ['2025-04-01 > 2025-06-30'], 'last year April to June' => ['2025-04-01 > 2025-06-30'], 'this year since June' => ['2026-06-01 >'], 'aa varshe June thi atyar sudhi' => ['2026-06-01 > 2026-12-31'], 'June last year to June this year' => ['2025-06-01 > 2026-06-30'], 'from June to this year' => ['2026-06-01 > 2026-12-31'],
    'this year till August' => ['all_year > 2026-08-31'], 'aa varshe June sudhi' => ['all_year > 2026-06-30'], 'this year till March' => ['all_year > 2026-03-31', 'all_year > 2027-03-31'], 'last year till December' => ['last_year > 2025-12-31'], 'gaya varshe August sudhi' => ['last_year > 2025-08-31'],
    'gaya varsh thi aaj sudhi' => ['last_year > 2026-12-31'], 'from last year to this year' => ['last_year > 2026-12-31'], 'since last year' => ['last_year > 2026-12-31'], 'next year' => ['next_year'], 'aavta varsh ni' => ['next_year'],
] as $q => $want) {
    $same('BACK ', $q, $read($q, INF), [$want[0], '']);
    $same('AHEAD', $q, $read($q, 3), [$want[1] ?? $want[0], '']);
}
// what the verb says counts for both, and "I need" says nothing of the time
foreach (['kale kon gerhajar hatu' => 'yesterday', 'kale kon raja par hase' => 'tomorrow', 'who came kal' => 'yesterday', 'કાલે કોણ આવશે' => 'tomorrow', 'કાલે કોણ આવ્યું હતું' => 'yesterday', 'who was on leave in January' => '2026-01-01 > 2026-01-31', 'who will be on leave in January' => '2027-01-01 > 2027-01-31', 'tasks completed in January' => '2026-01-01 > 2026-01-31',
    'leave report January to March' => '2026-01-01 > 2026-03-31', 'leave to be taken in January' => '2027-01-01 > 2027-01-31', 'who was away on Friday' => '2026-12-25', 'who will be away on Monday' => '2027-01-04', 'leave taken in the last 3 months' => '2026-10-01 > 2026-12-31', 'aaje mane June ni hajri batavo' => '2026-06-01 > 2026-06-30'] as $q => $want) {
    $same('VERB ', $q, [$read($q, INF)[0], $read($q, 3)[0]], [$want, $want]);
}
foreach (['mane kal ni hajri joiye che' => ['yesterday', 'tomorrow'], 'મારે કાલની હાજરી જોઈએ' => ['yesterday', 'tomorrow'], 'requests of January' => ['2026-01-01 > 2026-01-31', '2027-01-01 > 2027-01-31'], 'upcoming' => ['2026-12-31 >', '2026-12-31 >'], 'aavnari raja' => ['2026-12-31 >', '2026-12-31 >']] as $q => $want) {
    $same('WANT ', $q, [$read($q, INF)[0], $read($q, 3)[0]], $want);
}
foreach (['may I see the report', 'every Monday', 'dar somvare', 'mare raja joiye che', 'ravi ni hajri', 'guru patel', 'summary', 'jane smith', 'mayur ni raja', 'decision', 'ketla jan raja par che', '5 divas ni raja', '1/2 day leave', '2025-26', 'half', 'marks', 'mari raja', 'sanjay', 'kalpesh ni hajri', 'aajit'] as $q) {
    $same('NONE ', $q, $read($q, 3)[0], '');
}
// forms: a leave is asked for ahead, or some weeks back; a due date only ahead; a correction only back
foreach (['5 to 7 January' => ['2027-01-05', '2027-01-07'], '28 December' => ['2026-12-28'], '28 December to 3 January' => ['2026-12-28', '2027-01-03'], '1 August' => ['2027-08-01'], '28 June to 3 July' => ['2027-06-28', '2027-07-03'], 'kale raja joiye che' => ['2027-01-01'], 'somvare raja joiye che' => ['2027-01-04'], '15 tarikhe raja joiye che' => ['2027-01-15'], 'no date here' => [], 'next week' => [],
    'kale raja joiye che karan ke mane taav aavyo che' => ['2027-01-01'], 'kal hu bimar hato, raja muki do' => ['2026-12-30'], 'I was ill on Monday, apply sick leave' => ['2026-12-28'], 'gai kale' => ['2026-12-30'], 'day after tomorrow' => ['2027-01-02'], '15 ane 16 January' => ['2027-01-15', '2027-01-16'], 'today and tomorrow' => ['2026-12-31', '2027-01-01'], '31 February 2027' => []] as $q => $want) {
    $same('LEAVE', $q, When::days($q, 0.1), $want);
}
foreach (['by 1 August' => ['2027-08-01'], 'on 31 December' => ['2026-12-31'], 'by Friday' => ['2027-01-01'], 'due kal' => ['2027-01-01'], '30 December' => ['2027-12-30']] as $q => $want) {
    $same('DUE  ', $q, When::days($q, 0), $want);
}
foreach (['kal ni hajri sudharo' => ['2026-12-30'], 'monday' => ['2026-12-28'], '28 December' => ['2026-12-28'], '5 January' => ['2026-01-05'], 'aaj ni' => ['2026-12-31']] as $q => $want) {
    $same('PUNCH', $q, When::days($q, INF), $want);
}
// the same words on other days of the year
foreach (['2027-01-10' => ['last year December' => '2026-12-01 > 2026-12-31', 'who was away in June this year' => '2026-06-01 > 2026-06-30', 'leave in June this year' => '2027-06-01 > 2027-06-30'], '2027-01-01' => ['December' => '2026-12-01 > 2026-12-31', '28 December to 3 January' => '2026-12-28 > 2027-01-03', 'November to February' => '2026-11-01 > 2027-02-28', 'gaya mahine' => 'last_month', '5 to 7 January' => '2027-01-05 > 2027-01-07', 'since December' => '2026-12-01 >'],
    '2026-06-15' => ['April to June' => '2026-04-01 > 2026-06-30', 'January to March' => '2026-01-01 > 2026-03-31', 'July' => '2026-07-01 > 2026-07-31', 'since January' => '2026-01-01 >', 'till August' => '> 2026-08-31', '20 thi 5 July' => '2026-06-20 > 2026-07-05'],
    '2028-02-29' => ['29 February' => '2028-02-29', 'last month' => 'last_month', 'February' => '2028-02-01 > 2028-02-29', 'next 2 months' => '2028-02-29 > 2028-04-28']] as $day => $list) {
    $on($day);
    foreach ($list as $q => $want) {
        $same("{$day}", $q, $read($q, 3)[0], $want);
    }
}
echo 'dates: '.($n - $bad)."/{$n}\n";
exit($bad ? 1 : 0);
