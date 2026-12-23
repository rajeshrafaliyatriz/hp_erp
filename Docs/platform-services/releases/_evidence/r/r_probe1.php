<?php

// Cold-review probe 1: pure PHP, no database, no framework boot. Version parsing and input rules.
require __DIR__ . '/../../../../../vendor/autoload.php';

use App\Domain\Releases\ReleaseInput;
use App\Domain\Releases\ReleaseProblems;
use App\Domain\Releases\ReleaseRefs;
use App\Domain\Releases\ReleaseVersion;

function show(string $label, mixed $v): void
{
    echo str_pad($label, 58) . ' => ' . json_encode($v, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n";
}

echo "== ReleaseVersion::parse\n";
$cases = [
    '1.0.0', "1.0.0\n", "1.0.0\r\n", ' 1.0.0', '1.0.0 ', "1.0.0\0", "\x0B1.0.0", '01.0.0', '1.00.0', '1.0.00', '1.0', '1.0.0.0', '1.0.0-rc.1', '1.a.0', '',
    '999999.999999.999999', '1000000.0.0', '٠.٠.١', '１.０.０', "1.0.0\u{00A0}", '0.0.0', '-1.0.0', '+1.0.0', '1.0.0+build', "1.\n0.0",
];
foreach ($cases as $c) {
    show(json_encode($c), ReleaseVersion::parse($c));
}

echo "\n== ReleaseInput::version (trims)\n";
foreach ([' 1.0.0', "1.0.0\n", "\t1.0.0\0", "1.0.0\u{00A0}", [], true, false, 1, 1.0, null, '', '   '] as $c) {
    $p = new ReleaseProblems();
    $r = ReleaseInput::version($c, 'version', $p);
    show(json_encode($c), [$r, $p->all()]);
}

echo "\n== ReleaseInput::date\n";
foreach (['2026-12-23', "2026-12-23\n", '2026-02-30', '2026-2-3', '0026-12-23', '20266-12-23', 20261223, [], true, '2999-12-31', '3000-01-01', '2000-01-01', '1999-12-31', ' 2026-12-23 '] as $c) {
    $p = new ReleaseProblems();
    $r = ReleaseInput::date($c, 'release_date', $p);
    show(json_encode($c), [$r, $p->all() ? 'ERR' : 'ok']);
}

echo "\n== ReleaseInput::id\n";
foreach ([1, '1', '01', '0', 0, -1, '-1', 1.0, 1.5, '1.0', '9223372036854775807', '99999999999999999', '999999999999999999', '9999999999999999999', true, false, [], '', ' 1', "1\n", null] as $c) {
    $p = new ReleaseProblems();
    $r = ReleaseInput::id($c, 'x', 'change', $p);
    show(json_encode($c), [$r, $p->all() ? 'ERR' : 'ok']);
}

echo "\n== ReleaseInput::text (single line, max 20)\n";
foreach (["Hello\u{00A0}world", "a\u{200B}", "\u{200B}", "\u{202E}abc", "a\x00b", "a\x01b\tc", "line1\nline2", "caf\xC3\xA9", "\xC3\x28", "😀😀😀😀😀😀😀😀😀😀😀😀😀😀😀😀😀😀😀😀", "😀😀😀😀😀😀😀😀😀😀😀😀😀😀😀😀😀😀😀😀😀", [], true, 5, 'x'] as $c) {
    $p = new ReleaseProblems();
    $r = ReleaseInput::text($c, 'title', 'title', 20, true, false, $p);
    show(is_string($c) ? bin2hex(substr($c, 0, 12)) : json_encode($c), [$r, $p->all()]);
}

echo "\n== ReleaseRefs::normalise\n";
foreach (['hp_erp#1', 'hp_erp#1, g2gv0#2', "hp_erp#1\nhp_erp#1", 'HP_ERP#1', 'hp_erp#0001234', 'hp_erp#000123', "hp_erp#1\u{00A0}g2gv0#2", "hp_erp#1\u{2028}g2gv0#2", "hp_erp#1\x0Bg2gv0#2", 'hp_erp#٣', '', '   ', "\xC3\x28"] as $c) {
    try {
        show(json_encode($c, JSON_INVALID_UTF8_SUBSTITUTE), ReleaseRefs::normalise($c));
    } catch (Throwable $e) {
        show(json_encode($c, JSON_INVALID_UTF8_SUBSTITUTE), 'REFUSED ' . $e->getMessage());
    }
}

echo "\n== slugs\n";
foreach (['How releases work', 'ગુજરાતી શીર્ષક', '日本語', '!!!', str_repeat('a', 130), str_repeat('ab-', 60), 'A & B', '@@', "Ünïcödé", '2026', 'ab--cd'] as $c) {
    show(substr($c, 0, 30), ReleaseInput::slugFromTitle($c));
}
foreach (['ok-slug', 'Bad', 'a--b', '-a', 'a-', "ok\n", ' ok ', str_repeat('a', 121), str_repeat('a', 120), 'a_b', "ok\0", '0123'] as $c) {
    $p = new ReleaseProblems();
    $r = ReleaseInput::slug($c, 'slug', $p);
    show(json_encode(substr($c, 0, 20)), [$r, $p->all() ? 'ERR' : 'ok']);
}

echo "\n== huge id into an int parameter\n";
$f = function (int $id) { return $id; };
foreach (['99999999999999999999', '9223372036854775808', '9223372036854775807', '12345678901234567890123'] as $s) {
    try {
        show($s, $f($s));
    } catch (Throwable $e) {
        show($s, get_class($e) . ': ' . $e->getMessage());
    }
}
