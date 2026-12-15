<?php
// SELECT/SHOW only
/**
 * Audit Log, track P1-A. A small, honest parser for the text of SHOW CREATE TABLE (MariaDB 10.1 and 10.11 spellings).
 * Used only by au_schema_truth.php to compare the dev schema with a saved live dump. It reads text; it touches no database.
 *
 * Normalisation (so that a different PRINTING of the same column is not reported as a difference):
 *   - the collation of a text column is its EFFECTIVE one (column setting, else the table default): MariaDB 10.1 spells
 *     "COLLATE utf8mb4_unicode_ci" on every column, 10.11 only where it differs from the table default;
 *   - a nullable column with no DEFAULT is "DEFAULT NULL" (10.1 omits it on text columns);
 *   - DEFAULT '1' and DEFAULT 1 are the same on a numeric column; current_timestamp() = CURRENT_TIMESTAMP;
 *   - the AUTO_INCREMENT counter of the table is not structure and is ignored;
 *   - CHECK (json_valid(col)) is kept as its own attribute (dev's `json` columns are longtext + that check; live has no check).
 */

/** Split a definition into tokens at top-level whitespace; (...) groups, '...' strings and `...` names stay whole. */
function au_tokens(string $s): array
{
    $tokens = [];
    $cur = '';
    $depth = 0;
    $q = null;
    $n = strlen($s);
    for ($i = 0; $i < $n; $i++) {
        $c = $s[$i];
        if ($q !== null) {
            $cur .= $c;
            if ($c === '\\' && $q === "'" && $i + 1 < $n) {
                $cur .= $s[++$i];
                continue;
            }
            if ($c === $q) {
                if ($i + 1 < $n && $s[$i + 1] === $q) {
                    $cur .= $s[++$i];
                    continue;
                }
                $q = null;
            }
            continue;
        }
        if ($c === "'" || $c === '`' || $c === '"') {
            $q = $c;
            $cur .= $c;
            continue;
        }
        if ($c === '(') {
            $depth++;
            $cur .= $c;
            continue;
        }
        if ($c === ')') {
            $depth--;
            $cur .= $c;
            continue;
        }
        if ($depth === 0 && ctype_space($c)) {
            if ($cur !== '') {
                $tokens[] = $cur;
                $cur = '';
            }
            continue;
        }
        $cur .= $c;
    }
    if ($cur !== '') {
        $tokens[] = $cur;
    }

    return $tokens;
}

function au_unq(string $s): string
{
    $s = trim($s);
    if ($s !== '' && ($s[0] === '`' || $s[0] === "'") && substr($s, -1) === $s[0]) {
        return str_replace($s[0] . $s[0], $s[0], substr($s, 1, -1));
    }

    return $s;
}

/** Split "a, b(10), c DESC" at top-level commas. */
function au_split_commas(string $s): array
{
    $parts = [];
    $cur = '';
    $depth = 0;
    $q = null;
    $n = strlen($s);
    for ($i = 0; $i < $n; $i++) {
        $c = $s[$i];
        if ($q !== null) {
            $cur .= $c;
            if ($c === $q) {
                $q = null;
            }
            continue;
        }
        if ($c === "'" || $c === '`') {
            $q = $c;
            $cur .= $c;
            continue;
        }
        if ($c === '(') {
            $depth++;
        } elseif ($c === ')') {
            $depth--;
        }
        if ($c === ',' && $depth === 0) {
            $parts[] = trim($cur);
            $cur = '';
            continue;
        }
        $cur .= $c;
    }
    if (trim($cur) !== '') {
        $parts[] = trim($cur);
    }

    return $parts;
}

const AU_COLUMN_KEYWORDS = ['CHARACTER', 'CHARSET', 'COLLATE', 'NOT', 'NULL', 'DEFAULT', 'AUTO_INCREMENT', 'COMMENT', 'CHECK', 'ON', 'GENERATED', 'AS', 'VIRTUAL', 'PERSISTENT', 'STORED', 'INVISIBLE', 'WITH', 'WITHOUT', 'REFERENCES'];

function au_parse_column(string $line): array
{
    $line = preg_replace('/\/\*.*?\*\//s', '', $line);
    $t = au_tokens($line);
    $name = au_unq((string) array_shift($t));
    $n = count($t);
    $i = 0;
    $type = [];
    while ($i < $n && !in_array(strtoupper($t[$i]), AU_COLUMN_KEYWORDS, true)) {
        $type[] = $t[$i++];
    }
    $c = ['name' => $name, 'type_raw' => implode(' ', $type), 'cs' => null, 'co' => null, 'notnull' => false, 'has_default' => false, 'default' => null, 'ai' => false, 'on_update' => null, 'comment' => null, 'check' => null, 'extra' => []];
    while ($i < $n) {
        $k = strtoupper($t[$i]);
        if ($k === 'CHARACTER' && strtoupper($t[$i + 1] ?? '') === 'SET') {
            $c['cs'] = $t[$i + 2] ?? null;
            $i += 3;
        } elseif ($k === 'CHARSET') {
            $c['cs'] = $t[$i + 1] ?? null;
            $i += 2;
        } elseif ($k === 'COLLATE') {
            $c['co'] = $t[$i + 1] ?? null;
            $i += 2;
        } elseif ($k === 'NOT' && strtoupper($t[$i + 1] ?? '') === 'NULL') {
            $c['notnull'] = true;
            $i += 2;
        } elseif ($k === 'NULL') {
            $c['notnull'] = false;
            $i++;
        } elseif ($k === 'DEFAULT') {
            $c['has_default'] = true;
            $c['default'] = $t[$i + 1] ?? '';
            $i += 2;
        } elseif ($k === 'AUTO_INCREMENT') {
            $c['ai'] = true;
            $i++;
        } elseif ($k === 'ON' && strtoupper($t[$i + 1] ?? '') === 'UPDATE') {
            $c['on_update'] = $t[$i + 2] ?? '';
            $i += 3;
        } elseif ($k === 'COMMENT') {
            $c['comment'] = au_unq($t[$i + 1] ?? '');
            $i += 2;
        } elseif ($k === 'CHECK') {
            $c['check'] = $t[$i + 1] ?? '';
            $i += 2;
        } else {
            $c['extra'][] = $t[$i++];
        }
    }

    return $c;
}

/** Parse a key line; returns null when the line is not a key. */
function au_parse_key(string $line): ?array
{
    $line = preg_replace('/\/\*.*?\*\//s', '', $line);
    $t = au_tokens($line);
    if ($t === []) {
        return null;
    }
    $first = strtoupper($t[0]);
    if ($first === 'CONSTRAINT') {
        $name = au_unq($t[1] ?? '');
        $kind = strtoupper($t[2] ?? '');

        return ['kind' => 'CONSTRAINT-' . $kind, 'name' => $name, 'columns' => [], 'text' => preg_replace('/\s+/', ' ', $line)];
    }
    if ($first === 'CHECK') {
        return ['kind' => 'CONSTRAINT-CHECK', 'name' => '(table check)', 'columns' => [], 'text' => preg_replace('/\s+/', ' ', $line)];
    }
    $kind = null;
    $i = 0;
    if ($first === 'PRIMARY' && strtoupper($t[1] ?? '') === 'KEY') {
        $kind = 'PRIMARY';
        $i = 2;
    } elseif ($first === 'UNIQUE') {
        $kind = 'UNIQUE';
        $i = 1;
        if (in_array(strtoupper($t[$i] ?? ''), ['KEY', 'INDEX'], true)) {
            $i++;
        }
    } elseif ($first === 'FULLTEXT' || $first === 'SPATIAL') {
        $kind = $first;
        $i = 1;
        if (in_array(strtoupper($t[$i] ?? ''), ['KEY', 'INDEX'], true)) {
            $i++;
        }
    } elseif ($first === 'KEY' || $first === 'INDEX') {
        $kind = 'KEY';
        $i = 1;
    }
    if ($kind === null) {
        return null;
    }
    $name = $kind === 'PRIMARY' ? 'PRIMARY' : '';
    if (isset($t[$i]) && $t[$i][0] === '`') {
        $name = au_unq($t[$i]);
        $i++;
    }
    $cols = [];
    if (isset($t[$i]) && $t[$i][0] === '(') {
        $inner = substr($t[$i], 1, -1);
        foreach (au_split_commas($inner) as $part) {
            if (preg_match('/^`((?:[^`]|``)+)`(?:\((\d+)\))?(?:\s+(ASC|DESC))?$/i', trim($part), $m)) {
                $cols[] = str_replace('``', '`', $m[1]) . (($m[2] ?? '') !== '' ? '(' . $m[2] . ')' : '') . (strtoupper($m[3] ?? '') === 'DESC' ? ' DESC' : '');
            } else {
                $cols[] = trim($part);
            }
        }
    }

    return ['kind' => $kind, 'name' => $name, 'columns' => $cols, 'text' => preg_replace('/\s+/', ' ', $line)];
}

/** Parse the whole text of one CREATE TABLE statement. */
function au_parse_create(string $ddl): array
{
    $lines = preg_split('/\r?\n/', trim($ddl));
    $out = ['name' => null, 'columns' => [], 'keys' => [], 'constraints' => [], 'options' => ['engine' => null, 'charset' => null, 'collation' => null, 'row_format' => null, 'comment' => null], 'options_raw' => ''];
    $body = [];
    $closing = '';
    foreach ($lines as $idx => $line) {
        if ($idx === 0) {
            if (preg_match('/^CREATE\s+(?:OR\s+REPLACE\s+)?TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`((?:[^`]|``)+)`/i', $line, $m)) {
                $out['name'] = str_replace('``', '`', $m[1]);
            }
            continue;
        }
        if (preg_match('/^\)\s*(ENGINE|DEFAULT|AUTO_INCREMENT|CHARSET|COMMENT|ROW_FORMAT|COLLATE|PARTITION|;|$)/i', $line) || $line === ')' || str_starts_with($line, ') ')) {
            $closing = $line;
            break;
        }
        $body[] = rtrim(trim($line), ',');
    }
    $out['options_raw'] = $closing;
    if (preg_match('/ENGINE\s*=\s*(\w+)/i', $closing, $m)) {
        $out['options']['engine'] = $m[1];
    }
    if (preg_match('/(?:DEFAULT\s+)?CHARSET\s*=\s*(\w+)/i', $closing, $m)) {
        $out['options']['charset'] = $m[1];
    }
    if (preg_match('/\bCOLLATE\s*=\s*(\w+)/i', $closing, $m)) {
        $out['options']['collation'] = $m[1];
    }
    if (preg_match('/ROW_FORMAT\s*=\s*(\w+)/i', $closing, $m)) {
        $out['options']['row_format'] = $m[1];
    }
    if (preg_match("/COMMENT\s*=\s*'((?:[^']|'')*)'/i", $closing, $m)) {
        $out['options']['comment'] = $m[1];
    }

    $position = 0;
    foreach ($body as $def) {
        if ($def === '') {
            continue;
        }
        if ($def[0] === '`') {
            $col = au_parse_column($def);
            $col['pos'] = $position++;
            $col['raw'] = preg_replace('/\s+/', ' ', $def);
            $out['columns'][$col['name']] = $col;
            continue;
        }
        $key = au_parse_key($def);
        if ($key === null) {
            continue;
        }
        if (str_starts_with($key['kind'], 'CONSTRAINT')) {
            $out['constraints'][$key['name'] . '|' . $key['kind']] = $key;
        } else {
            $out['keys'][$key['name'] !== '' ? $key['name'] : '(unnamed ' . implode(',', $key['columns']) . ')'] = $key;
        }
    }

    return $out;
}

/** Split a dump file (several statements) into [table => ['ddl' => text, 'line' => first line number]]. */
function au_split_dump(string $text): array
{
    $lines = preg_split('/\r?\n/', $text);
    $res = [];
    $cur = null;
    foreach ($lines as $i => $line) {
        if (preg_match('/^CREATE\s+TABLE\s+`((?:[^`]|``)+)`/i', $line, $m)) {
            $cur = str_replace('``', '`', $m[1]);
            $res[$cur] = ['ddl' => $line . "\n", 'line' => $i + 1];
            continue;
        }
        if ($cur !== null) {
            $res[$cur]['ddl'] .= $line . "\n";
            if (str_starts_with($line, ') ') || $line === ');' || $line === ')') {
                $cur = null;
            }
        }
    }

    return $res;
}

function au_is_stringy(string $type): bool
{
    return (bool) preg_match('/^(char|varchar|tinytext|text|mediumtext|longtext|enum|set)\b/i', $type);
}

function au_norm_type(string $raw): string
{
    $t = trim(preg_replace('/\s+/', ' ', $raw));
    if (preg_match('/^(enum|set)\s*\(/i', $t)) {
        return strtolower(substr($t, 0, strpos($t, '('))) . substr($t, strpos($t, '('));
    }
    $t = strtolower($t);
    $t = preg_replace('/^integer\b/', 'int', $t);

    return $t;
}

function au_norm_default(array $c, string $normType): string
{
    if (!$c['has_default']) {
        // nullable without an explicit DEFAULT is DEFAULT NULL (10.1 omits it on text columns); NOT NULL stays "none"
        return $c['notnull'] || $c['ai'] ? '(none)' : 'NULL';
    }
    $d = trim((string) $c['default']);
    if (strcasecmp($d, 'NULL') === 0) {
        return 'NULL';
    }
    if (preg_match('/^(current_timestamp|now|localtimestamp|localtime)(\(\s*(\d*)\s*\))?$/i', $d, $m)) {
        return 'CURRENT_TIMESTAMP' . (($m[3] ?? '') !== '' ? '(' . $m[3] . ')' : '');
    }
    if (preg_match('/^(tinyint|smallint|mediumint|int|bigint|decimal|numeric|float|double|real|bit|year)\b/', $normType)
        && preg_match("/^'(-?[0-9.]+)'$/", $d, $m)) {
        return $m[1];
    }

    return $d;
}

/** The normalised, comparable form of one parsed column. */
function au_norm_column(array $c, array $table): array
{
    $type = au_norm_type($c['type_raw']);
    $stringy = au_is_stringy($type);
    $tcs = $table['options']['charset'] ?? null;
    $tco = $table['options']['collation'] ?? null;
    $cs = null;
    $co = null;
    if ($stringy) {
        $cs = strtolower((string) ($c['cs'] ?? $tcs ?? ''));
        $co = strtolower((string) ($c['co'] ?? ($c['cs'] === null || $c['cs'] === $tcs ? $tco : '(default of ' . $c['cs'] . ')') ?? ''));
    }
    $check = $c['check'] !== null ? preg_replace('/\s+/', ' ', $c['check']) : null;
    $isJsonCheck = $check !== null && stripos($check, 'json_valid') !== false;

    return [
        'type' => $type,
        'null' => $c['notnull'] ? 'NOT NULL' : 'NULL',
        'default' => au_norm_default($c, $type),
        'charset' => $cs ?? '-',
        'collation' => $co ?? '-',
        'auto_increment' => $c['ai'] ? 'yes' : 'no',
        'on_update' => $c['on_update'] !== null ? strtoupper(preg_replace('/\(\s*\)$/', '', $c['on_update'])) : '-',
        'comment' => $c['comment'] ?? '-',
        'json_check' => $isJsonCheck ? 'json_valid' : ($check !== null ? 'other: ' . $check : '-'),
    ];
}

/** "json-alias" = a longtext/json column that carries CHECK json_valid (how MariaDB 10.2.7+ stores `json`). */
function au_column_kind(array $norm): string
{
    if ($norm['json_check'] === 'json_valid') {
        return 'json-alias';
    }
    if ($norm['type'] === 'json') {
        return 'json';
    }

    return $norm['type'];
}

/** The comparable form of a key: kind + ordered columns. */
function au_key_sig(array $k): string
{
    return $k['kind'] . ' (' . implode(',', $k['columns']) . ')';
}

/**
 * Compare two parsed tables.
 *
 * @return array{diffs: list<array<string,string>>, cosmetic: int, same: bool}
 */
function au_compare_tables(array $dev, array $live): array
{
    $diffs = [];
    $cosmetic = 0;
    $add = function (string $scope, string $object, string $attr, string $a, string $b, string $class) use (&$diffs) {
        $diffs[] = ['scope' => $scope, 'object' => $object, 'attribute' => $attr, 'dev' => $a, 'live' => $b, 'class' => $class];
    };

    foreach (['engine', 'charset', 'collation', 'row_format'] as $o) {
        $a = strtolower((string) ($dev['options'][$o] ?? ''));
        $b = strtolower((string) ($live['options'][$o] ?? ''));
        if ($a !== $b) {
            $add('table', '(options)', $o, $a ?: '-', $b ?: '-', 'REAL');
        }
    }
    if (($dev['options']['comment'] ?? '') !== ($live['options']['comment'] ?? '')) {
        $add('table', '(options)', 'comment', (string) ($dev['options']['comment'] ?? '-'), (string) ($live['options']['comment'] ?? '-'), 'COSMETIC');
    }

    $names = array_values(array_unique(array_merge(array_keys($dev['columns']), array_keys($live['columns']))));
    foreach ($names as $n) {
        if (!isset($live['columns'][$n])) {
            $add('column', $n, 'presence', 'present: ' . $dev['columns'][$n]['type_raw'], 'ABSENT', 'REAL');
            continue;
        }
        if (!isset($dev['columns'][$n])) {
            $add('column', $n, 'presence', 'ABSENT', 'present: ' . $live['columns'][$n]['type_raw'], 'REAL');
            continue;
        }
        $a = au_norm_column($dev['columns'][$n], $dev);
        $b = au_norm_column($live['columns'][$n], $live);
        $differs = false;
        foreach ($a as $attr => $v) {
            if ($v !== $b[$attr]) {
                $differs = true;
                $class = $attr === 'comment' ? 'COSMETIC' : ($attr === 'json_check' ? 'JSON' : 'REAL');
                $add('column', $n, $attr, $v, $b[$attr], $class);
            }
        }
        if (!$differs && $dev['columns'][$n]['raw'] !== $live['columns'][$n]['raw']) {
            $cosmetic++;
        }
    }

    // column order of the columns both sides have
    $oa = array_values(array_intersect(array_keys($dev['columns']), array_keys($live['columns'])));
    $ob = array_values(array_intersect(array_keys($live['columns']), array_keys($dev['columns'])));
    if ($oa !== $ob) {
        $add('table', '(columns)', 'order', implode(',', $oa), implode(',', $ob), 'COSMETIC');
    }

    // keys: by name, then by column signature
    $kn = array_values(array_unique(array_merge(array_keys($dev['keys']), array_keys($live['keys']))));
    foreach ($kn as $k) {
        $a = $dev['keys'][$k] ?? null;
        $b = $live['keys'][$k] ?? null;
        if ($a && $b) {
            if (au_key_sig($a) !== au_key_sig($b)) {
                $add('index', $k, 'definition', au_key_sig($a), au_key_sig($b), 'REAL');
            }
            continue;
        }
        if ($a) {
            $same = null;
            foreach ($live['keys'] as $ln => $lk) {
                if (!isset($dev['keys'][$ln]) && au_key_sig($lk) === au_key_sig($a)) {
                    $same = $ln;
                }
            }
            $add('index', $k, $same ? 'name only' : 'presence', au_key_sig($a), $same ? 'same columns, named ' . $same : 'ABSENT', $same ? 'COSMETIC' : 'REAL');
        } else {
            $same = null;
            foreach ($dev['keys'] as $dn => $dk) {
                if (!isset($live['keys'][$dn]) && au_key_sig($dk) === au_key_sig($b)) {
                    $same = $dn;
                }
            }
            if ($same) {
                continue; // reported from the dev side
            }
            $add('index', $k, 'presence', 'ABSENT', au_key_sig($b), 'REAL');
        }
    }

    // constraints (foreign keys, table-level checks)
    $cn = array_values(array_unique(array_merge(array_keys($dev['constraints']), array_keys($live['constraints']))));
    foreach ($cn as $k) {
        $a = $dev['constraints'][$k]['text'] ?? 'ABSENT';
        $b = $live['constraints'][$k]['text'] ?? 'ABSENT';
        if ($a !== $b) {
            $add('constraint', explode('|', $k)[0], 'definition', $a, $b, 'REAL');
        }
    }

    // "same" = no structural (REAL) difference; a json-check-only difference is reported separately (class JSON)
    $real = array_filter($diffs, fn ($d) => $d['class'] === 'REAL');

    return ['diffs' => $diffs, 'cosmetic' => $cosmetic, 'same' => $real === []];
}
