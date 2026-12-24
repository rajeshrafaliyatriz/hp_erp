<?php

namespace App\Services\Talent;

/**
 * The offer letter's text format, and the only door text goes through on its way into a candidate's letter (22 Dec 2026, Offer templates).
 *
 * WHY A TEXT FORMAT AND NOT HTML. A template is written by an administrator or HR and rendered into a PDF a candidate receives, and its text could be pasted from
 * anywhere. No HTML sanitizer library is installed and the front end has no rich-text editor, so letting people write HTML would mean trusting every byte of it. Instead
 * the author writes plain text with a handful of marks (the table in OFFER-TEMPLATES-CONTRACT.md) and THIS class turns it into a fixed HTML subset. There is no HTML
 * input, so there is no script surface to defend; every character the author types is escaped before a mark is applied to it.
 *
 *   toHtml($body)      author text  -> canonical safe HTML (what is stored in talent_offer_templates.html_content)
 *   toBody($html)      stored HTML  -> author text (what the editor shows again). toBody(toHtml(x)) keeps every letter, mark and detail of x.
 *   sanitize($html)    ANY html     -> the subset, nothing else. Runs before every render, so a row written by anything but toHtml() (a seeder, a hand edit in the
 *                                      database) cannot put a script, a link, an image or an attribute into a letter.
 *   placeholdersIn()   the {details} a text mentions;  merge($html, $values) fills them in, escaped, in ONE pass.
 *
 * The subset is: p br strong em h2 h3 ul ol li hr, with no attributes. sanitize() is an allowlist walked token by token (not a regex blacklist): a tag outside the list
 * is dropped and its text stays (as text); script, style, iframe, object, embed, svg and their kin are dropped WITH their content; comments, doctypes and processing
 * instructions are dropped; an unterminated tag becomes plain text. Nothing here ever copies a byte of attribute text, so a `javascript:` or `data:` URL, an
 * `onerror=` handler, an `<img src=http://...>` (a request out of the PDF renderer) and a `<link rel=stylesheet>` or `@import` have nowhere to live.
 */
final class OfferLetterMarkup
{
    /**
     * The details a letter can carry, in the order the editor offers them. Single source: GET /talent/admin/offer-templates/placeholders serves this, the editor's
     * "Insert a detail" list is filled from it, and a body naming anything else is refused on save. `sample` is what the live preview shows.
     *
     * @var array<string, array{label: string, sample: string}>
     */
    public const PLACEHOLDERS = [
        'candidate_name'  => ['label' => 'Candidate name',          'sample' => 'Priya Sharma'],
        'position'        => ['label' => 'Position',                'sample' => 'Senior Accountant'],
        'salary'          => ['label' => 'Salary',                  'sample' => '85,000 per month'],
        'start_date'      => ['label' => 'Start date',              'sample' => 'February 01, 2027'],
        'deadline'        => ['label' => 'Reply-by date',           'sample' => 'January 29, 2027'],
        'offer_expires'   => ['label' => 'Offer expiry date',       'sample' => 'January 31, 2027'],
        'manager_name'    => ['label' => 'Reporting manager',       'sample' => 'Rahul Mehta'],
        'company_name'    => ['label' => 'Company name',            'sample' => 'Example Company Pvt Ltd'],
        'company_address' => ['label' => 'Company address',         'sample' => '12 Business Park, Ahmedabad, Gujarat 380015'],
        'company_phone'   => ['label' => 'Company phone',           'sample' => '+91 79 5550 0100'],
        'company_email'   => ['label' => 'Company email',           'sample' => 'hr@example.com'],
        'company_website' => ['label' => 'Company website',         'sample' => 'www.example.com'],
        'company_cin'     => ['label' => 'Company registration no.', 'sample' => 'U12345GJ2020PTC123456'],
        'signer_name'     => ['label' => 'Signed by',               'sample' => 'Meera Joshi'],
        'today'           => ['label' => "Today's date",            'sample' => 'January 15, 2027'],
        'reference'       => ['label' => 'Offer reference',         'sample' => 'OFF-2027-00042'],
    ];

    /** A detail in curly brackets: {candidate_name}. The same pattern finds it in author text, in stored HTML and when merging. */
    private const TOKEN = '/\{([A-Za-z_][A-Za-z0-9_]*)\}/';

    /** Elements the subset keeps. */
    private const ALLOWED = ['p', 'br', 'strong', 'em', 'h2', 'h3', 'ul', 'ol', 'li', 'hr'];

    /** Elements that cannot hold anything. */
    private const VOID = ['br', 'hr'];

    /**
     * Elements removed together with everything inside them. Dropping only the tag would leave their body behind as visible text (a stylesheet, a script's source, an
     * iframe's fallback). Void elements (img, link, meta, input, embed...) need no entry, and must not have one: they never close, so the search for a closing tag would
     * swallow the rest of the letter. Dropping the tag drops all there is.
     */
    private const DROP_WITH_CONTENT = [
        'script', 'style', 'iframe', 'object', 'applet', 'svg', 'math', 'noscript', 'template', 'textarea', 'title', 'head',
        'noembed', 'noframes', 'xmp', 'plaintext', 'frameset',
    ];

    /** How many marks may be open inside one another. A deeper stack is a mistake or an attack on the PDF renderer's recursion, never a letter. */
    private const MAX_MARK_DEPTH = 4;

    /** The same limit for HTML that did not come from toHtml(). */
    private const MAX_INLINE_DEPTH = 8;

    // ── author text -> HTML ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Turns the text an author wrote into the letter's HTML (see the table in OFFER-TEMPLATES-CONTRACT.md).
     *
     * One pass over the lines. A blank line ends a block; `# `, `## `, `- `, `* `, `1. ` and `---` are recognised only at the start of a line and each ends the block
     * before it; everything else joins the paragraph being collected with a line break. Whitespace is tidied (a run of spaces becomes one, lines are trimmed) so that
     * what is stored is the same however the author spaced it.
     */
    public static function toHtml(string $body): string
    {
        $blocks = [];
        $paragraph = [];
        $list = ['tag' => null, 'items' => []];

        $flushParagraph = function () use (&$blocks, &$paragraph): void {
            if ($paragraph !== []) {
                $blocks[] = '<p>' . implode('<br>', $paragraph) . '</p>';
                $paragraph = [];
            }
        };
        $flushList = function () use (&$blocks, &$list): void {
            if ($list['tag'] !== null) {
                $blocks[] = '<' . $list['tag'] . '><li>' . implode('</li><li>', $list['items']) . '</li></' . $list['tag'] . '>';
                $list = ['tag' => null, 'items' => []];
            }
        };

        foreach (explode("\n", self::scrub($body)) as $raw) {
            $line = trim((string) preg_replace('/[ \t]+/', ' ', $raw));

            if ($line === '') {
                $flushParagraph();
                $flushList();
                continue;
            }

            if ($line === '---') {
                $flushParagraph();
                $flushList();
                $blocks[] = '<hr>';
                continue;
            }

            if (preg_match('/^(#{1,2}) (.+)$/u', $line, $m) === 1) {
                $flushParagraph();
                $flushList();
                $tag = strlen($m[1]) === 1 ? 'h2' : 'h3';
                $blocks[] = '<' . $tag . '>' . self::inline($m[2]) . '</' . $tag . '>';
                continue;
            }

            $item = null;
            $tag = null;
            if (preg_match('/^[-*] (.+)$/u', $line, $m) === 1) {
                [$tag, $item] = ['ul', $m[1]];
            } elseif (preg_match('/^\d+\. (.+)$/u', $line, $m) === 1) {
                [$tag, $item] = ['ol', $m[1]];
            }

            if ($tag !== null) {
                $flushParagraph();
                if ($list['tag'] !== null && $list['tag'] !== $tag) {
                    $flushList();
                }
                $list['tag'] = $tag;
                $list['items'][] = self::inline($item);
                continue;
            }

            $flushList();
            $paragraph[] = self::inline($line);
        }

        $flushParagraph();
        $flushList();

        return implode('', $blocks);
    }

    /**
     * Inline marks of ONE line: `**bold**`, `_italic_`, and {details} left whole. Returns escaped HTML.
     *
     * The line is cut into tokens first (a detail, `**`, `*`, `_`, a run of text) and ONLY THEN is anything escaped, so the escaping can never be undone or sidestepped
     * by a mark. Marks pair up the way a stack pairs brackets: a closing mark takes the nearest opening mark of its own kind and anything opened in between that never
     * closed turns back into the plain character it was typed as. A mark that finds no partner is plain text, never an error ("**" alone is two asterisks).
     * `_` only opens at the start of a word and only closes at the end of one, so snake_case and {candidate_name} are never italicised.
     *
     * The pairing keeps every delimiter exactly where the author typed it, which is what lets toBody() write them back unchanged.
     */
    private static function inline(string $text): string
    {
        preg_match_all('/\{[A-Za-z_][A-Za-z0-9_]*\}|\*\*|_|[^{*_]+|[{*]/u', $text, $found);

        /** @var list<array{t: string, v: string, open: bool, close: bool}> $tokens  t: x (text), b (bold mark), i (italic mark) */
        $tokens = [];
        foreach ($found[0] as $piece) {
            $kind = $piece === '**' ? 'b' : ($piece === '_' ? 'i' : 'x');
            $tokens[] = ['t' => $kind, 'v' => $piece, 'open' => false, 'close' => false];
        }

        $count = count($tokens);
        for ($k = 0; $k < $count; $k++) {
            if ($tokens[$k]['t'] === 'x') {
                continue;
            }
            $prev = $k > 0 ? self::lastChar($tokens[$k - 1]['v']) : null;
            $next = $k + 1 < $count ? self::firstChar($tokens[$k + 1]['v']) : null;

            if ($tokens[$k]['t'] === 'b') {
                $tokens[$k]['open'] = $next !== null && !self::isSpace($next);
                $tokens[$k]['close'] = $prev !== null && !self::isSpace($prev);
            } else {
                $tokens[$k]['open'] = ($prev === null || !self::isWord($prev)) && $next !== null && !self::isSpace($next);
                $tokens[$k]['close'] = $prev !== null && !self::isSpace($prev) && ($next === null || !self::isWord($next));
            }
        }

        $stack = [];
        $partner = [];
        foreach ($tokens as $k => $token) {
            if ($token['t'] === 'x') {
                continue;
            }

            if ($token['close']) {
                for ($s = count($stack) - 1; $s >= 0; $s--) {
                    if ($tokens[$stack[$s]]['t'] !== $token['t']) {
                        continue;
                    }
                    // An opening mark straight before its closing one holds nothing: it is not a pair, so it falls through and may still open one of its own.
                    if ($stack[$s] !== $k - 1) {
                        $partner[$stack[$s]] = $k;
                        $partner[$k] = $stack[$s];
                        $stack = array_slice($stack, 0, $s);
                        continue 2;
                    }
                    break;
                }
            }

            if ($token['open'] && count($stack) < self::MAX_MARK_DEPTH) {
                $stack[] = $k;
            }
        }

        $html = '';
        foreach ($tokens as $k => $token) {
            if ($token['t'] === 'x' || !isset($partner[$k])) {
                $html .= self::esc($token['v']);
                continue;
            }
            $tag = $token['t'] === 'b' ? 'strong' : 'em';
            $html .= $partner[$k] > $k ? '<' . $tag . '>' : '</' . $tag . '>';
        }

        return $html;
    }

    // ── HTML -> author text ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Turns stored HTML back into the text the editor shows. Goes through sanitize() first, so whatever is in the row, only the subset is read; the result is the
     * canonical way of writing the same letter (bullets as `- `, numbers counted from 1, blocks one blank line apart).
     */
    public static function toBody(string $html): string
    {
        $clean = self::sanitize($html);
        $parts = preg_split('/(<\/?[a-z0-9]+>)/', $clean, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];

        $blocks = [];
        $items = [];
        $listTag = null;
        $kind = 'p';
        $line = '';

        foreach ($parts as $part) {
            switch ($part) {
                case '<strong>':
                case '</strong>':
                    $line .= '**';
                    break;
                case '<em>':
                case '</em>':
                    $line .= '_';
                    break;
                case '<br>':
                    // a heading or a list item is one line: a break inside one reads as a space
                    $line .= $kind === 'p' ? "\n" : ' ';
                    break;
                case '<p>':
                case '<h2>':
                case '<h3>':
                case '<li>':
                    $kind = substr($part, 1, -1);
                    $line = '';
                    break;
                case '</p>':
                    $lines = array_values(array_filter(array_map('trim', explode("\n", $line)), fn ($l) => $l !== ''));
                    if ($lines !== []) {
                        $blocks[] = implode("\n", $lines);
                    }
                    $line = '';
                    break;
                case '</h2>':
                case '</h3>':
                    $text = trim($line);
                    if ($text !== '') {
                        $blocks[] = ($part === '</h2>' ? '# ' : '## ') . $text;
                    }
                    $line = '';
                    break;
                case '<ul>':
                case '<ol>':
                    $listTag = substr($part, 1, 2);
                    $items = [];
                    break;
                case '</li>':
                    $text = trim($line);
                    if ($text !== '') {
                        $items[] = ($listTag === 'ol' ? (count($items) + 1) . '. ' : '- ') . $text;
                    }
                    $line = '';
                    break;
                case '</ul>':
                case '</ol>':
                    if ($items !== []) {
                        $blocks[] = implode("\n", $items);
                    }
                    $items = [];
                    $listTag = null;
                    break;
                case '<hr>':
                    $blocks[] = '---';
                    break;
                default:
                    // text. sanitize() leaves no raw "<" in it, so a part that is not one of the tags above is text.
                    $line .= html_entity_decode($part, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        return implode("\n\n", $blocks);
    }

    // ── sanitizer ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Reduces ANY html to the subset. The output is balanced, has no attributes, and every character of text in it is escaped.
     *
     * The walk is token by token. Text is decoded once and escaped again (so `&lt;script&gt;` stays the TEXT "<script>", shown, never run). A tag is kept only when
     * its name is on the allowlist, and is written back as a bare `<name>`: nothing of the original tag after its name is ever copied. Block elements may only sit at the
     * top of the letter and a list item only in a list, so a stray or misnested tag is closed or opened implicitly instead of producing markup the PDF renderer and the
     * browser read differently.
     */
    public static function sanitize(string $html): string
    {
        $html = self::scrub($html);
        $length = strlen($html);
        $offset = 0;
        $buffer = '';
        $events = [];

        $flush = function () use (&$buffer, &$events): void {
            if ($buffer !== '') {
                $events[] = ['text', $buffer];
                $buffer = '';
            }
        };

        while ($offset < $length) {
            $lt = strpos($html, '<', $offset);
            if ($lt === false) {
                $buffer .= substr($html, $offset);
                break;
            }
            $buffer .= substr($html, $offset, $lt - $offset);
            $offset = $lt;

            if (substr($html, $offset, 4) === '<!--') {
                $end = strpos($html, '-->', $offset + 4);
                $offset = $end === false ? $length : $end + 3;
                continue;
            }

            $after = $html[$offset + 1] ?? '';
            if ($after === '!' || $after === '?') {
                $end = strpos($html, '>', $offset + 2);
                $offset = $end === false ? $length : $end + 1;
                continue;
            }

            if ($after === '/') {
                if (preg_match('/\G<\/([A-Za-z][A-Za-z0-9]*)[^>]*>/A', $html, $m, 0, $offset) === 1) {
                    $flush();
                    $events[] = ['close', strtolower($m[1])];
                    $offset += strlen($m[0]);
                    continue;
                }
                $buffer .= '<';
                $offset++;
                continue;
            }

            // an opening tag: its name, then anything up to the first ">" that is not inside quotes
            if (preg_match('/\G<([A-Za-z][A-Za-z0-9]*)(?>[^>"\']+|"[^"]*"|\'[^\']*\')*+>/A', $html, $m, 0, $offset) !== 1) {
                $buffer .= '<';
                $offset++;
                continue;
            }

            $name = strtolower($m[1]);
            $offset += strlen($m[0]);

            if (in_array($name, self::DROP_WITH_CONTENT, true)) {
                $end = preg_match('/<\/' . $name . '(?![A-Za-z0-9])[^>]*>/i', $html, $mm, PREG_OFFSET_CAPTURE, $offset) === 1
                    ? $mm[0][1] + strlen($mm[0][0])
                    : $length;
                $offset = $end;
                continue;
            }

            if (in_array($name, self::ALLOWED, true)) {
                $flush();
                $events[] = ['open', $name];
            }
            // any other tag: dropped, its text stays
        }
        $flush();

        return self::assemble($events);
    }

    /**
     * Writes the events out as balanced, well-placed HTML. `$stack` holds the open elements as [name, written]; a mark opened beyond the depth limit is tracked (so its
     * closing tag still matches) but not written.
     *
     * @param list<array{0: string, 1: string}> $events
     */
    private static function assemble(array $events): string
    {
        $out = '';
        $stack = [];

        $closeTop = function () use (&$out, &$stack): void {
            [$name, $written] = array_pop($stack);
            if ($written) {
                $out .= '</' . $name . '>';
            }
        };
        $closeAll = function () use (&$stack, $closeTop): void {
            while ($stack !== []) {
                $closeTop();
            }
        };
        $top = function () use (&$stack): ?string {
            return $stack === [] ? null : $stack[count($stack) - 1][0];
        };
        $open = function (string $name) use (&$out, &$stack): void {
            $out .= '<' . $name . '>';
            $stack[] = [$name, true];
        };
        // somewhere text may go: a paragraph at the top, a list item in a list
        $room = function () use (&$stack, $top, $open): void {
            if ($stack === []) {
                $open('p');
            } elseif (in_array($top(), ['ul', 'ol'], true)) {
                $open('li');
            }
        };

        foreach ($events as [$kind, $value]) {
            if ($kind === 'text') {
                $text = (string) preg_replace('/[ \t\r\n\f]+/', ' ', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if ($text === '') {
                    continue;
                }
                if (trim($text) === '' && ($stack === [] || in_array($top(), ['ul', 'ol'], true))) {
                    continue;
                }
                $room();
                $out .= self::esc($text);
                continue;
            }

            if ($kind === 'open') {
                switch ($value) {
                    case 'p':
                    case 'h2':
                    case 'h3':
                    case 'ul':
                    case 'ol':
                        $closeAll();
                        $open($value);
                        break;
                    case 'hr':
                        $closeAll();
                        $out .= '<hr>';
                        break;
                    case 'li':
                        while ($stack !== [] && !in_array($top(), ['ul', 'ol'], true)) {
                            $closeTop();
                        }
                        if ($stack === []) {
                            $open('ul');
                        }
                        $open('li');
                        break;
                    case 'br':
                        if ($stack !== [] && !in_array($top(), ['ul', 'ol'], true)) {
                            $out .= '<br>';
                        }
                        break;
                    default: // strong, em
                        $room();
                        $depth = 0;
                        foreach ($stack as [$n]) {
                            $depth += in_array($n, ['strong', 'em'], true) ? 1 : 0;
                        }
                        if ($depth >= self::MAX_INLINE_DEPTH) {
                            $stack[] = [$value, false];
                        } else {
                            $open($value);
                        }
                }
                continue;
            }

            // a closing tag closes the nearest open element of its name, and whatever is open inside it; with none open it is dropped
            if (in_array($value, self::VOID, true)) {
                continue;
            }
            for ($s = count($stack) - 1; $s >= 0; $s--) {
                if ($stack[$s][0] === $value) {
                    while (count($stack) > $s) {
                        $closeTop();
                    }
                    break;
                }
            }
        }
        $closeAll();

        return $out;
    }

    // ── details ({placeholders}) ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The details a text mentions, once each, in the order they first appear. Works on author text and on stored HTML alike. Unknown ones are included: the caller
     * compares them with PLACEHOLDERS (see unknownPlaceholders()).
     *
     * @return list<string>
     */
    public static function placeholdersIn(string $text): array
    {
        preg_match_all(self::TOKEN, $text, $m);

        return array_values(array_unique($m[1]));
    }

    /**
     * The details a text mentions that the letter has no value for.
     *
     * @return list<string>
     */
    public static function unknownPlaceholders(string $text): array
    {
        return array_values(array_diff(self::placeholdersIn($text), array_keys(self::PLACEHOLDERS)));
    }

    /**
     * Fills the details in. ONE pass over the text: each {name} is replaced by its value, ESCAPED, and the replacement is never looked at again, so a value that itself
     * contains "{company_name}" (or "</p><script>") reaches the letter as that text and nothing more. A {name} with no value in `$values` stays as written.
     *
     * @param array<string, scalar|null> $values
     */
    public static function merge(string $html, array $values): string
    {
        return (string) preg_replace_callback(self::TOKEN, function (array $m) use ($values): string {
            if (!array_key_exists($m[1], $values) || $values[$m[1]] === null) {
                return $m[0];
            }

            return self::esc(trim((string) preg_replace('/[ \t\r\n\f]+/', ' ', self::scrub((string) $values[$m[1]]))));
        }, $html);
    }

    // ── small helpers ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** The one escape. Quotes too, so the result is safe wherever it is later placed. */
    private static function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401, 'UTF-8');
    }

    /**
     * Valid UTF-8, one kind of line ending, and none of the characters that are not text (NUL, bell, escape, byte-order mark...). A vertical tab or form feed is a space.
     */
    private static function scrub(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }

        $text = str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}"], "\n", $text);
        $text = str_replace(["\x0B", "\x0C"], ' ', $text);

        return (string) preg_replace('/[\x00-\x08\x0E-\x1F\x7F]|\x{FEFF}/u', '', $text);
    }

    private static function firstChar(string $text): ?string
    {
        return $text === '' ? null : mb_substr($text, 0, 1, 'UTF-8');
    }

    private static function lastChar(string $text): ?string
    {
        return $text === '' ? null : mb_substr($text, -1, 1, 'UTF-8');
    }

    private static function isSpace(string $char): bool
    {
        return preg_match('/^[\s\p{Z}]$/u', $char) === 1;
    }

    private static function isWord(string $char): bool
    {
        return preg_match('/^[\p{L}\p{N}_]$/u', $char) === 1;
    }
}
