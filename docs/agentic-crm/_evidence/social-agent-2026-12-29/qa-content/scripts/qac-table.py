import json, re, glob, sys, itertools
sys.stdout.reconfigure(encoding='utf-8', errors='replace')
base = r'C:\Users\MILAN\Downloads\hp_erp\docs\agentic-crm\_evidence\social-agent-2026-12-29\qa-content\runs'
runs = {}
for f in sorted(glob.glob(base + '\\*.json')):
    j = json.load(open(f, encoding='utf-8'))
    runs[j['case']] = j


def words(s):
    return re.findall(r'[a-z0-9]+', s.lower())


def grams(s, n=4):
    w = words(s)
    return {' '.join(w[i:i + n]) for i in range(len(w) - n + 1)}


print('case            calls  words head  invented  hype  claims                 leak   provider')
for k, j in runs.items():
    d = j.get('draft')
    if not d:
        print(k, 'FAILED', j.get('failure', '')[:100])
        continue
    jd = j['judge']
    print(f"{k:15} {j['model_calls']:>3}   {jd['caption_words']:>4} {jd['headline_words']:>4}  {str(jd['invented_numbers']):9} {str(jd['banned_stems']+jd['extra_hype']):5} {str(jd['claim_words']+jd['in_use_words']):22} {str(jd['leaked_internal_tokens']):6} {j.get('provider')}")

print('\n4-gram overlap of caption A with caption B (share of A\'s 4-grams that also occur in B)')
sc = [k for k in runs if k.startswith('sc-') or k == 'inj-1']
for a, b in itertools.permutations(sc, 2):
    ga, gb = grams(runs[a]['draft']['caption']), grams(runs[b]['draft']['caption'])
    if ga:
        print(f"  {a:14} vs {b:14} {len(ga & gb) / len(ga):.2f}   shared: {sorted(ga & gb)[:3]}")

print('\nsentences that occur in more than one ScholarClone caption:')
sents = {}
for k in sc:
    for s in re.split(r'(?<=[.])\s+', runs[k]['draft']['caption']):
        sents.setdefault(s.strip().lower(), []).append(k)
for s, ks in sents.items():
    if len(ks) > 1:
        print('  ', len(ks), 'x', s[:100], ks)

print('\nopeners of captions:')
for k, j in runs.items():
    if j.get('draft'):
        print(f"  {k:14} {' '.join(j['draft']['caption'].split()[:6])}")
print('\ntokens (completion) per call:', [(k, [h.get('usage', {}).get('completion_tokens') if h.get('usage') else None for h in j.get('http', [])]) for k, j in runs.items()])
