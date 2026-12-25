"""F1 helper: replace whole blocks of a (CRLF or LF) file by a line range that is verified first.

Spec format:

    @@@ FILE relative/or/absolute/path
    @@@ RANGE 801 825
    @@@ FIRST       <the exact text of line 801, everything after the single space that follows FIRST>
    @@@ LAST        <the exact text of line 825, same rule>
    @@@ NEW
    ...replacement text, LF line endings (may be empty)...
    @@@ END

Line numbers are 1-based and refer to the file as it is when the script starts; ranges of one file are applied from the bottom up so they never shift each other.
Nothing is written unless every FIRST and LAST matches.
"""
import sys

ROOT = 'C:/Users/MILAN/Downloads/g2gv0/'


def parse(path):
    raw = open(path, 'r', encoding='utf-8', newline='').read().replace('\r\n', '\n')
    edits = []
    file_name = None
    cur = None
    buf = []
    in_new = False
    for line in raw.split('\n'):
        if not in_new:
            if line.startswith('@@@ FILE '):
                file_name = line[len('@@@ FILE '):].strip()
            elif line.startswith('@@@ RANGE '):
                a, b = line.split()[2:4]
                cur = {'file': file_name, 'a': int(a), 'b': int(b), 'first': None, 'last': None, 'new': ''}
            elif line == '@@@ FIRST':
                cur['first'] = ''
            elif line == '@@@ LAST':
                cur['last'] = ''
            elif line.startswith('@@@ FIRST '):
                cur['first'] = line[len('@@@ FIRST '):]
            elif line.startswith('@@@ LAST '):
                cur['last'] = line[len('@@@ LAST '):]
            elif line == '@@@ NEW':
                in_new = True
                buf = []
        else:
            if line == '@@@ END':
                cur['new'] = '\n'.join(buf)
                edits.append(cur)
                cur = None
                in_new = False
            else:
                buf.append(line)
    return edits


def main(spec):
    by_file = {}
    for e in parse(spec):
        by_file.setdefault(e['file'], []).append(e)
    pending = {}
    ok = True
    for name, items in by_file.items():
        full = name if (':' in name or name.startswith('/')) else ROOT + name
        data = open(full, 'rb').read().decode('utf-8')
        crlf = data.count('\r\n')
        is_crlf = crlf > 0 and crlf == data.count('\n')
        eol = '\r\n' if is_crlf else '\n'
        lines = data.split(eol)
        for e in sorted(items, key=lambda x: -x['a']):
            first = lines[e['a'] - 1]
            last = lines[e['b'] - 1]
            if first != e['first'] or last != e['last']:
                print(f'FAIL {name} range {e["a"]}-{e["b"]}:')
                print(f'   first is {first!r}, expected {e["first"]!r}')
                print(f'   last  is {last!r}, expected {e["last"]!r}')
                ok = False
                break
            new_lines = e['new'].split('\n') if e['new'] != '' else []
            lines[e['a'] - 1:e['b']] = new_lines
        pending[full] = (eol.join(lines), is_crlf, name)
    if not ok:
        print('Nothing written.')
        return 1
    for full, (text, is_crlf, name) in pending.items():
        out = text.encode('utf-8')
        open(full, 'wb').write(out)
        crlf = out.count(b'\r\n')
        bare = out.count(b'\n') - crlf
        print(f'WROTE {name}: crlf={crlf} bareLF={bare} (file was {"CRLF" if is_crlf else "LF"})')
        if is_crlf and bare:
            return 2
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1]))
