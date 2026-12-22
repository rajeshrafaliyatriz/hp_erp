import json, collections
BS = chr(92)
bad = json.load(open('dangling-routes.json', encoding='utf-8'))
lms = [b for b in bad if (BS + 'lms' + BS) in b['action'] or 'Lms' in b['action'] or '/lms' in b['uri'].lower() or b['uri'].startswith('api/lms')]
print('all dangling', len(bad), '| LMS-area dangling', len(lms))
by = collections.Counter(b['action'].split('@')[0].rsplit(BS, 1)[-1] for b in lms)
for k, n in by.most_common(): print(' ', n, k)
print('why:', collections.Counter(b['why'] for b in lms))
# any dangling under api/ LMS corporate stack?
print('api/* LMS dangling:', [b['uri'] for b in lms if b['uri'].startswith('api/')][:10])
json.dump(lms, open('dangling-routes-lms.json', 'w'), indent=1)
