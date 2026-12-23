<?php
require 'C:/Users/MILAN/Downloads/hp_erp/vendor/autoload.php';
use App\Services\Talent\OfferLetterMarkup as M;

mt_srand(1234);
$alpha = ['<', '>', '"', "'", '&', '&amp;', '&lt;', '&#60;', '&#x3c;', '{', '}', '{candidate_name}', '{company_name}', '_', '*', '**', '-', '#', '## ', '1. ', '- ', '---', "\n", "\n\n", ' ', 'a', 'b', 'script', '<script>', '</script>', '<img src=x onerror=1>', '<a href="javascript:1">', '<!--', '-->', '<?php', "\0", "\u{2028}", 'é', '日本', "\xF0\x9F\x98\x80", "\xC3\x28", '<p', '</p', '<br/>', '<li>', '<ul>', '</ul>', 'javascript:', 'url(http://x)', '@import', "\r"];
$bad = 0; $maxMs = 0;
$allowed = '/<(?!\/?(?:p|br|strong|em|h2|h3|ul|ol|li|hr)>)/';
for ($i = 0; $i < 20000; $i++) {
    $s = '';
    $n = mt_rand(1, 60);
    for ($k = 0; $k < $n; $k++) { $s .= $alpha[mt_rand(0, count($alpha) - 1)]; }
    $t0 = microtime(true);
    $html = M::toHtml($s);
    $clean = M::sanitize($html);
    $values = ['candidate_name' => $s, 'company_name' => "x<script>{company_name}</script>&amp;\"'"];
    $merged = M::sanitize(M::merge($clean, $values));
    $ms = (microtime(true) - $t0) * 1000; $maxMs = max($maxMs, $ms);
    foreach ([$html, $clean, $merged] as $out) {
        if (preg_match($allowed, $out) || preg_match('/<[a-z0-9]+\s/i', $out) || stripos($out, 'javascript') !== false && preg_match('/<a\b/i', $out)) { $bad++; echo "BAD: ", json_encode($s), " => ", json_encode($out), "\n"; break; }
    }
    // body round trip stability
    $again = M::toHtml(M::toBody($html));
    if ($again !== $html && $i < 2000) { /* not an error for hostile text, just note */ }
}
echo "done bad=$bad maxMs=", round($maxMs, 2), "\n";

// pathological sizes
foreach ([str_repeat('_', 20000), str_repeat('**', 10000), str_repeat('{', 20000), str_repeat('<a "', 5000), str_repeat("- x\n", 5000), str_repeat('<p>', 10000)] as $idx => $s) {
    $t0 = microtime(true);
    $h = M::toHtml($s); $c = M::sanitize($h); $d = M::sanitize($s);
    echo "case $idx: ", round((microtime(true) - $t0) * 1000), " ms, out ", strlen($h), "/", strlen($d), "\n";
}
