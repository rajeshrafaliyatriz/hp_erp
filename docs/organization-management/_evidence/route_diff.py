"""route_diff.py: what changed in the route table between two `php artisan route:list --json` files.

usage: python -I -X utf8 route_diff.py <before.json> <after.json> [expected-new.txt]

Prints the routes only in `after` (added), only in `before` (removed), and routes whose middleware changed.
A route is identified by its method list and uri. When a third file is given (one `METHOD uri` per line) the
added routes must equal that list exactly; exit code 1 on any removed route, any unexpected added route or
any expected route that is missing.
"""
import json
import sys


def load(path):
    out = {}
    for r in json.load(open(path, encoding='utf-8')):
        methods = tuple(sorted(m for m in str(r['method']).split('|') if m != 'HEAD'))
        key = (methods, str(r['uri']).lstrip('/'))
        out[key] = sorted(r.get('middleware') or [])
    return out


def fmt(key):
    return f"{'|'.join(key[0]):<12} {key[1]}"


def main():
    before, after = load(sys.argv[1]), load(sys.argv[2])
    added = sorted(set(after) - set(before), key=lambda k: k[1])
    removed = sorted(set(before) - set(after), key=lambda k: k[1])
    changed = sorted((k for k in set(before) & set(after) if before[k] != after[k]), key=lambda k: k[1])
    print(f'before {len(before)} routes, after {len(after)} routes')
    print(f'\nADDED ({len(added)})')
    for k in added:
        print('  ', fmt(k), ' [' + ','.join(m for m in after[k] if m.startswith(('profile', 'api.token', 'throttle'))) + ']')
    print(f'\nREMOVED ({len(removed)})')
    for k in removed:
        print('  ', fmt(k))
    print(f'\nMIDDLEWARE CHANGED ({len(changed)})')
    for k in changed:
        print('  ', fmt(k), before[k], '->', after[k])
    bad = bool(removed) or bool(changed)
    if len(sys.argv) > 3:
        want = set()
        for line in open(sys.argv[3], encoding='utf-8'):
            line = line.strip()
            if line and not line.startswith('#'):
                method, uri = line.split(None, 1)
                want.add((method.upper(), uri.lstrip('/')))
        # an added route is expected when any of its verbs is listed for its uri (a PUT|PATCH route counts for PUT)
        unexpected = [k for k in added if not any((m, k[1]) in want for m in k[0])]
        missing = sorted(w for w in want if not any(k[1] == w[1] and w[0] in k[0] for k in added))
        print(f'\nEXPECTED NEW but not added ({len(missing)})')
        for w in missing:
            print('  ', *w)
        print(f'UNEXPECTED NEW ({len(unexpected)})')
        for k in unexpected:
            print('  ', fmt(k))
        bad = bad or bool(missing) or bool(unexpected)
    sys.exit(1 if bad else 0)


main()
