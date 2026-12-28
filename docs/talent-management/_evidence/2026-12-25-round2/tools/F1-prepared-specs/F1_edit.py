"""F1 helper: apply exact-string edits to files that may be CRLF, byte-safely.

Spec file format (plain text, no escaping):

    @@@ FILE relative/or/absolute/path
    @@@ OLD
    ...old text, LF line endings...
    @@@ NEW
    ...new text, LF line endings...
    @@@ COUNT 1        (optional, default 1: how many times OLD must occur)
    @@@ END

Several OLD/NEW blocks may follow one FILE line; start a new FILE line for another file.
If the target file is CRLF (every newline is CRLF), OLD and NEW are converted to CRLF before matching, so the
file stays CRLF. Every OLD must occur exactly COUNT times at the moment it is applied (edits apply in order);
if anything fails nothing is written for that file. After writing, the helper prints crlf / bare-LF counts.
"""
import sys

ROOT = 'C:/Users/MILAN/Downloads/g2gv0/'


def parse(path):
    edits = []
    cur = None
    mode = None
    buf = []
    with open(path, 'r', encoding='utf-8', newline='') as fh:
        raw = fh.read().replace('\r\n', '\n')
    file_name = None
    for line in raw.split('\n'):
        if line.startswith('@@@ FILE '):
            file_name = line[len('@@@ FILE '):].strip()
            continue
        if line == '@@@ OLD':
            cur = {'file': file_name, 'old': None, 'new': None, 'count': 1}
            mode = 'old'
            buf = []
            continue
        if line == '@@@ NEW':
            cur['old'] = '\n'.join(buf)
            mode = 'new'
            buf = []
            continue
        if line.startswith('@@@ COUNT '):
            cur['new'] = '\n'.join(buf)
            cur['count'] = int(line.split()[2])
            mode = 'after'
            continue
        if line == '@@@ END':
            if mode == 'new':
                cur['new'] = '\n'.join(buf)
            edits.append(cur)
            cur = None
            mode = None
            buf = []
            continue
        if mode in ('old', 'new'):
            buf.append(line)
    return edits


def main(spec):
    edits = parse(spec)
    by_file = {}
    for e in edits:
        by_file.setdefault(e['file'], []).append(e)
    ok = True
    pending = {}
    for name, items in by_file.items():
        full = name if (':' in name or name.startswith('/')) else ROOT + name
        data = open(full, 'rb').read()
        text = data.decode('utf-8')
        crlf = text.count('\r\n')
        lf_total = text.count('\n')
        is_crlf = crlf > 0 and crlf == lf_total
        mixed = crlf > 0 and crlf != lf_total
        if mixed:
            print(f'WARNING {name}: mixed line endings (crlf={crlf}, lf={lf_total}); matching as is')
        for i, e in enumerate(items, 1):
            old = e['old'].replace('\n', '\r\n') if is_crlf else e['old']
            new = e['new'].replace('\n', '\r\n') if is_crlf else e['new']
            found = text.count(old)
            if found != e['count']:
                print(f'FAIL {name} edit #{i}: expected {e["count"]} occurrence(s), found {found}: {e["old"][:90]!r}')
                ok = False
                break
            text = text.replace(old, new)
        pending[full] = (text, is_crlf, name)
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
            print(f'  !! bare LF in a CRLF file: {name}')
            return 2
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1]))
