import json, re
r = json.load(open('route-list-full.json', encoding='utf-8'))
BS = chr(92)
rows = []
for x in r:
    mw = x.get('middleware') or []
    for m in mw:
        if 'RequireAnyAccess' in m and ('lms' in x['uri'].lower() or 'lms' in m.lower() or 'enroll' in x['uri']):
            rows.append((x['method'].replace('|HEAD', ''), x['uri'], x['action'].rsplit(BS, 1)[-1] if isinstance(x['action'], str) else '', m))
for row in sorted(rows, key=lambda z: z[1]):
    print(' | '.join(row))
print(len(rows), 'LMS routes behind anyaccess')
