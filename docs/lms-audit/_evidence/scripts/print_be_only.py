import json
BS = chr(92)
be = json.load(open('diff-be-only.json'))
print('BE-ONLY', len(be))
for b in be:
    a = b['action'] if isinstance(b['action'], str) else str(b['action'])
    print(b['verb'], b['path'], '->', a.rsplit(BS, 1)[-1])
