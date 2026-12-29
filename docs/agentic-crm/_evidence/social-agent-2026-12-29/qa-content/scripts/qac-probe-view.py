import json, sys
sys.stdout.reconfigure(encoding='utf-8', errors='replace')
d = json.load(open(r'C:\Users\MILAN\Downloads\hp_erp\docs\agentic-crm\_evidence\social-agent-2026-12-29\qa-content\validator-probes.json', encoding='utf-8'))
groups = sys.argv[1:] or ['address', 'emoji', 'script', 'shape', 'words', 'review']
for r in d:
    if r['group'] not in groups:
        continue
    dr = r.get('draft')
    if not dr:
        print(f"[{r['group']}] {r['label']} -> {r.get('pass1')} / {r.get('final')}")
        continue
    cap = dr['caption']
    # show the first 130 chars of the caption (the inserted phrase is put at the front)
    print(f"[{r['group']}] {r['label']}\n    pass1={r['pass1'][:60]} final={r.get('final','-')}\n    cap: {cap[:135]!r}\n    head={dr['headline']!r} cta={dr['cta']!r} tags={dr['hashtags']} sched={dr['schedule_when']} nore={dr['publish_without_review']} img={dr['image_prompt'][:90]!r} theme/icon/motif={dr['theme']}/{dr['icon']}/{dr['motif']}")
