#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""Track C validator for seed-1.0.0.json (and its evidence file). Standard library only; reads two files, writes nothing.

    python c-validate-seed.py [seed.json] [evidence.md]

Checks (CONTRACT sections 0, 4, 7, 8, 10): shape, kinds, module links, lengths, refs, banned and hype words, exclamation marks,
non-ASCII characters, secrets, the doc (slug, length, markdown subset), and that the evidence file has one block per line.
Exit code 0 when nothing failed.
"""
import io
import json
import os
import re
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
seed_path = sys.argv[1] if len(sys.argv) > 1 else os.path.join(HERE, 'seed-1.0.0.json')
evid_path = sys.argv[2] if len(sys.argv) > 2 else os.path.join(HERE, 'seed-1.0.0.evidence.md')
sys.stdout = io.TextIOWrapper(sys.stdout.buffer, encoding='utf-8', newline='\n')

KINDS = ['new', 'improved', 'fixed', 'security', 'deprecated', 'removed']
MODULES = {
    '/dashboard', '/module/organizational-management', '/module/crm', '/module/capability-intelligence',
    '/module/talent-management', '/module/lms', '/module/hrit-solutions', '/module/task-management',
    '/module/agentic-ai', '/platform-services',
}
BANNED = ['cron', 'utc', 'payload', 'endpoint', 'json', 'slug', 'enum', 'scope', 'trigger', 'tenant', 'token', 'entity', 'entities']
HYPE = ['seamless', 'powerful', 'robust', 'revolutionary', 'supercharge', 'unlock', 'effortless', 'cutting-edge', 'game-chang',
        'world-class', 'next-gen', 'blazing', 'magical', 'delight', 'leverage', 'empower', 'streamline', 'best-in-class', 'state-of-the-art']
VERSION_RE = re.compile(r'^(0|[1-9][0-9]{0,5})\.(0|[1-9][0-9]{0,5})\.(0|[1-9][0-9]{0,5})$')
REFS_RE = re.compile(r'^(?:(?:hp_erp|g2gv0)#[0-9]{1,6})(?: (?:hp_erp|g2gv0)#[0-9]{1,6})*$')
SLUG_RE = re.compile(r'^[a-z0-9-]+$')
DATE_RE = re.compile(r'^\d{4}-\d{2}-\d{2}$')

results = []   # (status, name, detail)


def ok(name, detail=''):
    results.append(('PASS', name, detail))


def bad(name, detail):
    results.append(('FAIL', name, detail))


def warn(name, detail):
    results.append(('WARN', name, detail))


def words_hit(text, words, prefix=True):
    hits = []
    for w in words:
        pat = r'\b' + re.escape(w) + (r'\w*' if prefix else r'\b')
        for m in re.finditer(pat, text, flags=re.I):
            hits.append(m.group(0))
    return hits


def check_text(label, text, allow_nonascii=False):
    """banned words, hype words, exclamation, non-ASCII, secrets, owner"""
    problems = []
    if text is None:
        return problems
    b = words_hit(text, BANNED)
    if b:
        problems.append('banned word(s) %s' % sorted(set(x.lower() for x in b)))
    h = words_hit(text, HYPE)
    if h:
        problems.append('hype word(s) %s' % sorted(set(x.lower() for x in h)))
    if '!' in text:
        problems.append('exclamation mark')
    if not allow_nonascii and any(ord(c) > 126 for c in text):
        problems.append('non-ASCII character(s) %s' % sorted(set(c for c in text if ord(c) > 126)))
    if any(ord(c) < 32 and c not in '\n\t' for c in text):
        problems.append('control character')
    if re.search(r'[?&]token=|\bbearer\s+[A-Za-z0-9]|\b[0-9a-f]{32,}\b|\b\d+\|[A-Za-z0-9]{20,}', text, flags=re.I):
        problems.append('looks like a token or secret')
    for m in re.finditer(r'\bowners?\b', text, flags=re.I):
        before = text[max(0, m.start() - 9):m.start()].lower()
        if not before.endswith('platform '):
            problems.append('"owner" used outside "platform owner"')
            break
    return problems


# ---------------------------------------------------------------- load
try:
    raw = open(seed_path, encoding='utf-8').read()
    seed = json.loads(raw)
    ok('JSON parses', '%s (%d bytes, %d file lines)' % (os.path.basename(seed_path), len(raw.encode('utf-8')), raw.count('\n')))
except Exception as e:  # noqa
    print('FAIL cannot read the seed: %s' % e)
    sys.exit(1)

rels = seed.get('releases') if isinstance(seed, dict) else None
if not isinstance(rels, list) or len(rels) != 1:
    bad('one release', 'releases must be a list of exactly one release')
    rel = {}
else:
    ok('one release')
    rel = rels[0]

# ---------------------------------------------------------------- release fields
expected_keys = ['version', 'title', 'summary', 'release_date', 'status', 'source', 'items', 'docs']
if list(rel.keys()) == expected_keys:
    ok('release keys in the shape of CONTRACT section 7', ', '.join(expected_keys))
else:
    bad('release keys', 'got %s' % list(rel.keys()))
if rel.get('version') == '1.0.0' and VERSION_RE.match(rel.get('version', '')):
    ok('version is 1.0.0 and matches the version pattern')
else:
    bad('version', repr(rel.get('version')))
(ok if rel.get('status') == 'published' else bad)('status is published', repr(rel.get('status')))
(ok if rel.get('source') == 'github' else bad)('source is github', repr(rel.get('source')))
(ok if rel.get('release_date') == '2026-12-23' and DATE_RE.match(rel.get('release_date', '')) else bad)('release_date is 2026-12-23', repr(rel.get('release_date')))
t = rel.get('title', '')
(ok if 0 < len(t) <= 160 else bad)('release title length <= 160', '%d characters: %s' % (len(t), t))
sm = rel.get('summary', '')
sentences = [x for x in re.split(r'(?<=[.])\s+', sm.strip()) if x]
(ok if 0 < len(sm) <= 500 else bad)('summary length <= 500', '%d characters' % len(sm))
(ok if len(sentences) == 2 else bad)('summary is two sentences', '%d sentence(s)' % len(sentences))
(ok if re.search(r'first numbered release', sm, re.I) and re.search(r'not itemised', sm, re.I) else bad)('summary says first numbered release and earlier work not itemised')
for lab, txt in (('release title', t), ('summary', sm)):
    p = check_text(lab, txt)
    (ok if not p else bad)('%s: banned words, hype, "!", non-ASCII, secrets' % lab, '; '.join(p))

# ---------------------------------------------------------------- items
items = rel.get('items', [])
(ok if 18 <= len(items) <= 30 else bad)('18 to 30 lines', '%d lines' % len(items))
item_keys = ['kind', 'module_link', 'title', 'detail', 'admin_action', 'refs']
seen_titles = set()
kind_tally = {k: 0 for k in KINDS}
module_tally = {}
title_lens, detail_lens, n_admin = [], [], 0
per_line_fail = 0
for i, it in enumerate(items, 1):
    problems = []
    if list(it.keys()) != item_keys:
        problems.append('keys %s' % list(it.keys()))
    k = it.get('kind')
    if k not in KINDS:
        problems.append('kind %r not valid' % k)
    else:
        kind_tally[k] += 1
    ml = it.get('module_link')
    if ml is not None and ml not in MODULES:
        problems.append('module_link %r not allowed' % ml)
    module_tally[ml] = module_tally.get(ml, 0) + 1
    ti, de, ad, rf = it.get('title'), it.get('detail'), it.get('admin_action'), it.get('refs')
    if not isinstance(ti, str) or not (1 <= len(ti) <= 200):
        problems.append('title length')
    else:
        title_lens.append(len(ti))
        if ti.endswith('.') or ti != ti.strip() or '  ' in ti:
            problems.append('title: trailing period or stray spaces')
        if not ti[0].isupper():
            problems.append('title does not start with a capital letter')
        if ti.lower() in seen_titles:
            problems.append('duplicate title')
        seen_titles.add(ti.lower())
    if not isinstance(de, str) or not (1 <= len(de) <= 600):
        problems.append('detail length %s' % (len(de) if isinstance(de, str) else 'n/a'))
    else:
        detail_lens.append(len(de))
        if de != de.strip() or '  ' in de:
            problems.append('detail: stray spaces')
    if ad is not None:
        n_admin += 1
        if not isinstance(ad, str) or not (1 <= len(ad) <= 255):
            problems.append('admin_action length')
    if not isinstance(rf, str) or len(rf) > 255 or not REFS_RE.match(rf):
        problems.append('refs %r not in the form "hp_erp#1 g2gv0#2"' % rf)
    elif len(set(rf.split(' '))) != len(rf.split(' ')):
        problems.append('duplicate ref')
    for lab, txt in (('title', ti), ('detail', de), ('admin_action', ad)):
        if isinstance(txt, str):
            for p in check_text(lab, txt):
                problems.append('%s: %s' % (lab, p))
    if problems:
        per_line_fail += 1
        bad('line %d (%s)' % (i, (ti or '')[:50]), '; '.join(problems))
if per_line_fail == 0:
    ok('every line: keys, kind, module_link, lengths, refs pattern, banned and hype words, no "!", ASCII only, no secrets', '%d lines checked' % len(items))
ok('kinds tally', ', '.join('%s %d' % (k, kind_tally[k]) for k in KINDS))
ok('module_link tally', ', '.join('%s %d' % (m if m else 'null', c) for m, c in sorted(module_tally.items(), key=lambda x: (x[0] is None, x[0] or ''))))
ok('lengths', 'title max %d (mean %.0f), detail max %d (mean %.0f), %d lines carry an admin_action' % (max(title_lens), sum(title_lens) / len(title_lens), max(detail_lens), sum(detail_lens) / len(detail_lens), n_admin))
long_titles = [ti for ti in (it.get('title') for it in items) if isinstance(ti, str) and len(ti) > 100]
if long_titles:
    warn('titles above 100 characters (aim is 80)', '%d: %s' % (len(long_titles), ' | '.join(x[:40] + '...' for x in long_titles)))

# ---------------------------------------------------------------- docs
docs = rel.get('docs', [])
slugs = [d.get('slug') for d in docs]
(ok if len(docs) >= 1 and len(set(slugs)) == len(slugs) else bad)('doc slugs unique', ', '.join(map(str, slugs)))
for d in docs:
    pr = []
    if list(d.keys()) != ['slug', 'title', 'module_link', 'body']:
        pr.append('keys %s' % list(d.keys()))
    if not SLUG_RE.match(d.get('slug', '')) or len(d.get('slug', '')) > 120:
        pr.append('slug pattern or length')
    if not (1 <= len(d.get('title', '')) <= 200):
        pr.append('title length')
    if d.get('module_link') is not None and d.get('module_link') not in MODULES:
        pr.append('module_link')
    body = d.get('body', '')
    if not (1 <= len(body) <= 200000):
        pr.append('body length')
    lines = body.split('\n')
    if len(lines) > 60:
        pr.append('%d markdown lines (> 60)' % len(lines))
    if re.search(r'</?[A-Za-z][^>]*>', body):
        pr.append('raw HTML')
    if re.search(r'!\[', body):
        pr.append('image syntax')
    for m in re.finditer(r'(?<!!)\[([^\]]*)\]\(([^)]*)\)', body):
        href = m.group(2).strip()
        if not (href.startswith('https://') or href.startswith('/')):
            pr.append('link not https or / path: %r' % href)
    fence = [ln for ln in lines if ln.strip().startswith('```')]
    if len(fence) % 2:
        pr.append('unbalanced code fence')
    in_fence = False
    for n, ln in enumerate(lines, 1):
        if ln.strip().startswith('```'):
            in_fence = not in_fence
            continue
        if in_fence:
            continue
        if re.match(r'^#{5,}\s', ln):
            pr.append('line %d: heading deeper than ####' % n)
        if re.match(r'^ {4,}\S', ln) and not re.match(r'^\s*(?:[-*]|\d+\.)\s', ln):
            pr.append('line %d: indented code is not in the subset' % n)
        if re.match(r'^#+\S', ln):
            pr.append('line %d: heading needs a space after #' % n)
    # tables: a block of lines starting with | needs a separator row second
    blocks, cur = [], []
    for ln in lines:
        if ln.strip().startswith('|'):
            cur.append(ln.strip())
        else:
            if cur:
                blocks.append(cur)
            cur = []
    if cur:
        blocks.append(cur)
    for blk in blocks:
        if len(blk) < 2 or not re.match(r'^\|[\s:|-]+\|$', blk[1]):
            pr.append('table without a separator row')
        else:
            cols = len(blk[0].strip('|').split('|'))
            if any(len(r.strip('|').split('|')) != cols for r in blk):
                pr.append('table rows with different column counts')
    for p in check_text('doc body', body):
        pr.append(p)
    for p in check_text('doc title', d.get('title', '')):
        pr.append('title: ' + p)
    (ok if not pr else bad)('doc %s: shape, length, markdown subset, banned words' % d.get('slug'), '%d lines, %d characters%s' % (len(lines), len(body), ('; ' + '; '.join(pr)) if pr else ''))

# ---------------------------------------------------------------- evidence file
if os.path.exists(evid_path):
    ev = open(evid_path, encoding='utf-8').read()
    blocks = re.findall(r'^### (\d+)\. (.+)$', ev, flags=re.M)
    (ok if len(blocks) == len(items) else bad)('evidence has one block per line', '%d blocks for %d lines' % (len(blocks), len(items)))
    title_mismatch = [n for (n, tt), it in zip(blocks, items) if tt != it.get('title')]
    (ok if not title_mismatch else bad)('evidence block titles equal the line titles', 'mismatch at %s' % title_mismatch if title_mismatch else '')
    missing_refs = []
    for it in items:
        for ref in (it.get('refs') or '').split(' '):
            if ref and ref not in ev:
                missing_refs.append(ref)
    (ok if not missing_refs else bad)('every ref appears in the evidence file', ', '.join(missing_refs))
    n_quotes = len(re.findall(r'^- \*\*Quote\*\*', ev, flags=re.M))
    (ok if n_quotes == len(items) else bad)('every block has a Quote', '%d quotes' % n_quotes)
else:
    warn('evidence file', 'not found: %s' % evid_path)

# ---------------------------------------------------------------- report
width = max(len(r[1]) for r in results)
for status, name, detail in results:
    print('%-4s %s%s' % (status, name, (' : ' + detail) if detail else ''))
fails = sum(1 for r in results if r[0] == 'FAIL')
warns = sum(1 for r in results if r[0] == 'WARN')
print('\nRESULT: %d checks, %d passed, %d warnings, %d failed' % (len(results), len(results) - fails - warns, warns, fails))
sys.exit(1 if fails else 0)
