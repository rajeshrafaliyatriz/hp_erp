<?php
// SELECT/SHOW only
/**
 * Audit Log, track P1-A. JSON shape analysis for g2g_event.payload and g2g_audit_log.detail. Pure functions: they read a
 * string and return counts, key names and classes. They keep no raw value (only the caller's scratchpad sample file does).
 *
 * "Bare ID" is defined here, once, so that the number in the report means exactly this:
 *
 *   Flatten the JSON to its leaf values. Classify every leaf by its KEY NAME and its VALUE:
 *     id_ref    an integer or all-digit string under a key that names an id (user_id, entity_id, employee_ids, userId ...);
 *               any UUID; any hexadecimal string of 16+ characters; a code such as EMP-0042 or INV/2026/0042
 *     number    any other number or all-digit string (amounts, counts, years)
 *     flag      true / false           null    null           empty   an empty string
 *     datetime  an ISO date or datetime ("2026-12-14", "2026-12-14 10:15:09")
 *     token     a machine word: lower-case ASCII letters and digits, separated by . _ : - /, no spaces ("approved", "leave.requested")
 *     word      one word with a capital letter or a non-ASCII letter ("Asha", "HR", "Approved")
 *     phrase    text with a space between letters, or an e-mail address ("Annual Leave", "Asha Patel", "a@b.c")
 *   A leaf is HUMAN-READABLE when it is a word or a phrase. A token is not (it is a status code, not a name).
 *
 *   A row is a BARE-ID row when its detail holds NO human-readable leaf: it is empty, or it holds only numbers, ids, flags,
 *   nulls, dates and status tokens. A person reading it sees codes and numbers, not names. The row's own columns
 *   entity_type + entity_id then name the subject by id alone. A bare-ID row is one of three kinds:
 *     ids_only    : at least one id reference and nothing readable
 *     values_only : leaves exist, no id reference, nothing readable (e.g. {"from":"draft","to":"active"})
 *     empty       : no leaves at all (NULL, {}, [], null)
 *   Rows with at least one readable leaf are "has_readable". Two sensitivity variants are reported beside the primary one:
 *     tokens_count : a token also counts as readable (the literal reading "any string value") -> the LOWEST bare-ID share
 *     phrases_only : only a phrase counts as readable (names and sentences only)             -> the HIGHEST bare-ID share
 */

const AU_ID_KEY_RE = '/(^|_)ids?$|[a-z]Ids?$|^ids?$/';
const AU_BEFORE_AFTER_RE = '/^(old|new|before|after|from|to|previous|prev|current|changes?|diff|old_values?|new_values?|from_[a-z_]+|to_[a-z_]+|old_[a-z_]+|new_[a-z_]+|prev_[a-z_]+|before_[a-z_]+|after_[a-z_]+)$/i';

function au_vtype(mixed $v): string
{
    if ($v === null) {
        return 'null';
    }
    if (is_bool($v)) {
        return 'bool';
    }
    if (is_int($v)) {
        return 'int';
    }
    if (is_float($v)) {
        return 'float';
    }
    if (is_string($v)) {
        return 'string';
    }

    return array_is_list($v) ? 'list' : 'object';
}

/** A key name safe to put in a report: numeric keys become "#", e-mail-like or very long keys are shortened. */
function au_key_name(string|int $k): string
{
    $k = (string) $k;
    if (preg_match('/^\d+$/', $k)) {
        return '#';
    }
    if (str_contains($k, '@')) {
        return '<email-key>';
    }

    return mb_substr($k, 0, 64);
}

function au_leaf_class(string $key, mixed $v): string
{
    $idKey = (bool) preg_match(AU_ID_KEY_RE, $key);
    if ($v === null) {
        return 'null';
    }
    if (is_bool($v)) {
        return 'flag';
    }
    if (is_int($v) || is_float($v)) {
        return $idKey ? 'id_ref' : 'number';
    }
    if (!is_string($v)) {
        return 'number';
    }
    $s = trim($v);
    if ($s === '') {
        return 'empty';
    }
    if (preg_match('/^\d{1,20}$/', $s)) {
        return $idKey ? 'id_ref' : 'number';
    }
    if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $s) || preg_match('/^[0-9a-f]{16,}$/i', $s)) {
        return 'id_ref';
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?)?$/', $s)) {
        return 'datetime';
    }
    if (preg_match('/^[A-Za-z]{1,8}[-_\/#]?\d+([-_\/]\d+)*$/', $s)) {
        return 'id_ref';
    }
    if (!preg_match('/\p{L}/u', $s)) {
        return 'number';
    }
    if (preg_match('/^[a-z0-9]+(?:[._:\-\/][a-z0-9]+)*$/', $s)) {
        return 'token';
    }
    if (preg_match('/\S\s+\S/u', $s) || preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $s)) {
        return 'phrase';
    }

    return 'word';
}

/**
 * Flatten to leaves: [key (last path segment), dotted path, value]. Bounded: depth 6, 400 leaves.
 *
 * @param list<array{0:string,1:string,2:mixed}> $out
 */
function au_leaves(mixed $v, string $key, string $path, array &$out, int $depth = 0): void
{
    if (count($out) >= 400) {
        return;
    }
    if (is_array($v)) {
        if ($depth >= 6) {
            return;
        }
        $isList = array_is_list($v);
        foreach ($v as $k => $x) {
            if ($isList) {
                au_leaves($x, $key, $path . '[]', $out, $depth + 1);
            } else {
                $name = au_key_name($k);
                au_leaves($x, $name, $path === '' ? $name : $path . '.' . $name, $out, $depth + 1);
            }
        }

        return;
    }
    $out[] = [$key, $path, $v];
}

/**
 * Analyse one stored JSON string.
 *
 * @return array{status:string, sig:string, keys:list<string>, vtypes:array<string,string>, nested:array<string,list<string>>, len:int, leaf_counts:array<string,int>, id_keys:list<string>, label_keys:list<string>, before_after_keys:list<string>, row_class:string, variants:array<string,string>}
 */
function au_analyse_json(?string $raw): array
{
    $res = ['status' => 'ok', 'sig' => '', 'keys' => [], 'vtypes' => [], 'nested' => [], 'len' => $raw === null ? 0 : strlen($raw), 'leaf_counts' => [], 'id_keys' => [], 'label_keys' => [], 'before_after_keys' => [], 'row_class' => 'empty', 'variants' => ['primary' => 'empty', 'tokens_count' => 'empty', 'phrases_only' => 'empty']];
    if ($raw === null) {
        $res['status'] = 'null';
        $res['sig'] = '(NULL)';

        return $res;
    }
    $s = trim($raw);
    if ($s === '') {
        $res['status'] = 'empty-string';
        $res['sig'] = '(empty string)';

        return $res;
    }
    $v = json_decode($s, true, 512, JSON_BIGINT_AS_STRING);
    if (json_last_error() !== JSON_ERROR_NONE) {
        $res['status'] = 'invalid-json';
        $res['sig'] = '(invalid JSON)';
        $res['row_class'] = 'invalid';
        $res['variants'] = ['primary' => 'invalid', 'tokens_count' => 'invalid', 'phrases_only' => 'invalid'];

        return $res;
    }
    if (!is_array($v)) {
        $res['status'] = 'scalar';
        $res['sig'] = '(scalar ' . au_vtype($v) . ')';
        $v = ['value' => $v];
    } elseif ($v === []) {
        $res['status'] = 'empty-container';
        $res['sig'] = '(empty ' . ($s === '[]' ? '[]' : '{}') . ')';

        return $res;
    } elseif (array_is_list($v)) {
        $res['status'] = 'list';
        $res['sig'] = '(top-level list)';
        $v = ['items' => $v];
    }

    if ($res['status'] === 'ok') {
        $keys = [];
        foreach ($v as $k => $x) {
            $name = au_key_name($k);
            $keys[$name] = true;
            $t = au_vtype($x);
            $res['vtypes'][$name] = $t;
            if ($t === 'object' || $t === 'list') {
                $inner = [];
                if ($t === 'object') {
                    foreach (array_keys($x) as $ik) {
                        $inner[au_key_name($ik)] = true;
                    }
                } else {
                    foreach (array_slice($x, 0, 5) as $item) {
                        if (is_array($item) && !array_is_list($item)) {
                            foreach (array_keys($item) as $ik) {
                                $inner[au_key_name($ik)] = true;
                            }
                        }
                    }
                }
                $res['nested'][$name] = array_slice(array_keys($inner), 0, 24);
            }
        }
        $names = array_keys($keys);
        sort($names);
        $res['keys'] = $names;
        $res['sig'] = implode(',', $names);
    } else {
        $res['keys'] = array_keys($v);
        $res['vtypes'] = ['(value)' => au_vtype($v['value'] ?? $v['items'] ?? null)];
    }

    // leaves and classes
    $leaves = [];
    au_leaves($v, '', '', $leaves);
    $counts = ['id_ref' => 0, 'number' => 0, 'flag' => 0, 'null' => 0, 'empty' => 0, 'datetime' => 0, 'token' => 0, 'word' => 0, 'phrase' => 0];
    $idKeys = [];
    $labelKeys = [];
    foreach ($leaves as [$key, $path, $val]) {
        $c = au_leaf_class($key, $val);
        $counts[$c]++;
        if ($c === 'id_ref' && $key !== '') {
            $idKeys[$key] = true;
        }
        if ($c === 'word' || $c === 'phrase') {
            $labelKeys[$key !== '' ? $key : '(unnamed)'] = true;
        }
    }
    $res['leaf_counts'] = $counts;
    $res['id_keys'] = array_keys($idKeys);
    $res['label_keys'] = array_keys($labelKeys);

    // before/after style keys, at depth 1 and 2
    $ba = [];
    foreach ($v as $k => $x) {
        $kn = au_key_name($k);
        if (preg_match(AU_BEFORE_AFTER_RE, $kn)) {
            $ba[$kn] = true;
        }
        if (is_array($x) && !array_is_list($x)) {
            foreach (array_keys($x) as $ik) {
                $in = au_key_name($ik);
                if (preg_match(AU_BEFORE_AFTER_RE, $in)) {
                    $ba[$kn . '.' . $in] = true;
                }
            }
        }
    }
    $res['before_after_keys'] = array_keys($ba);

    $total = array_sum($counts);
    $readable = $counts['word'] + $counts['phrase'];
    $classOf = function (int $readableCount) use ($total, $counts): string {
        if ($total === 0) {
            return 'empty';
        }
        if ($readableCount > 0) {
            return 'has_readable';
        }

        return $counts['id_ref'] > 0 ? 'ids_only' : 'values_only';
    };
    $res['variants'] = [
        'primary' => $classOf($readable),
        'tokens_count' => $classOf($readable + $counts['token']),
        'phrases_only' => $classOf($counts['phrase']),
    ];
    $res['row_class'] = $res['variants']['primary'];

    return $res;
}
