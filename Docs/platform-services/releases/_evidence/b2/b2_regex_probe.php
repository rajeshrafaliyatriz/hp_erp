<?php

// B2 scratch: no database, no framework. Checks the PCRE behaviour the new ReleaseInput::clean() relies on (the same engine and flags the code uses).
// Run: php Docs/platform-services/releases/_evidence/b2/b2_regex_probe.php

$cases = [
    'NBSP U+00A0' => "\u{00A0}",
    'ideographic space U+3000' => "\u{3000}",
    'line separator U+2028' => "\u{2028}",
    'zero width space U+200B' => "\u{200B}",
    'ZWNJ U+200C' => "\u{200C}",
    'ZWJ U+200D' => "\u{200D}",
    'soft hyphen U+00AD' => "\u{00AD}",
    'BOM U+FEFF' => "\u{FEFF}",
    'word joiner U+2060' => "\u{2060}",
    'letter a' => 'a',
    'Gujarati KA U+0A95' => "\u{0A95}",
    'Gujarati virama U+0ACD' => "\u{0ACD}",
];

printf("%-28s %-8s %-8s\n", 'char', '\\s /u', '\\p{Cf}');
foreach ($cases as $name => $char) {
    printf("%-28s %-8s %-8s\n", $name, preg_match('/\A\s\z/u', $char), preg_match('/\A\p{Cf}\z/u', $char));
}

$blank = '/\A[\s\p{Cf}]*\z/u';
$strip = '/[\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{FEFF}]/u';

echo "\nblank test and strip on whole strings\n";
foreach ([
    'only ZWSP' => "\u{200B}",
    'only joiners' => "\u{200D}\u{200C}",
    'NBSP + ideographic' => "\u{00A0}\u{3000}",
    'Gujarati conjunct' => "\u{0A95}\u{0ACD}\u{0AB7}",
    'Gujarati with ZWJ' => "\u{0AB0}\u{0ACD}\u{200D}\u{0A95}",
] as $name => $text) {
    printf("%-22s blank=%d  stripped_len=%d  (original %d chars)\n", $name, preg_match($blank, $text), mb_strlen((string) preg_replace($strip, '', $text)), mb_strlen($text));
}
