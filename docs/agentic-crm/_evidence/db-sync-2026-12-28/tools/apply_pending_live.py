"""Apply the SAFE pending migrations on LIVE (db3, 128.199.17.97, MariaDB 10.1.48), ONE AT A TIME, with the safeguards of w4_apply.php (host proof, before-image, --pretend, the single file with --path, after-image, the migrations row).
The owner's word of 28 Dec 2026: "ane database live ane development per live kr". Only: the five baseline files (they do nothing on a host that has the table: ledger rows only) and 2027_02_01_090700_add_customer_products_menu
(the chain's menu row; its rule: after the code is deployed, which was proved with harmless no-login probes; rehearsed on live's own server first).
HELD ON PURPOSE (each needs the owner's word for that item): 2026_12_28_110000_drop_g2g_partners_table (a DROP, only after the back end that no longer reads it is deployed), the Knowledge Graph files (2026_12_04_000000, 2026_12_21_000001..4,
2026_12_22_000001: they create / re-create database objects and a menu), 2027_01_21_000002_seed_design_template_samples and 2027_01_27_110000_reorder_organisation_sidebar_rows (they change what every user sees).
usage: python apply_pending_live.py [--dry]"""
import os
import subprocess
import sys

TOOLS = 'D:/dev/w1-scratch/hp_erp/docs/talent-management/_evidence/2026-12-26-interviewer/w4-review/live-tools'
EVID = 'D:/dev/w1-scratch/hp_erp/docs/agentic-crm/_evidence/db-sync-2026-12-28/live'
PLAN = [
    ('2025_12_27_120000_create_baseline_talent_job_postings_table', ['talent_job_postings']),
    ('2025_12_27_120001_create_baseline_talent_job_applications_table', ['talent_job_applications']),
    ('2025_12_27_120002_create_baseline_talent_interview_panel_table', ['talent_interview_panel']),
    ('2025_12_27_120003_create_baseline_talent_interview_schedules_table', ['talent_interview_schedules']),
    ('2025_12_27_120004_create_baseline_talent_evaluation_form_table', ['talent_evaluation_form']),
    ('2027_02_01_090700_add_customer_products_menu', ['tblmenumaster_g2g', 'tblgroupwise_rights_g2g']),
]

dry = '--dry' in sys.argv
os.makedirs(EVID, exist_ok=True)
for i, (name, tables) in enumerate(PLAN, 1):
    cmd = [sys.executable, 'w4db.py', 'live', '--', 'php', TOOLS + '/w4_apply.php', 'live', name + '.php'] + tables
    if dry:
        print(i, name, tables)
        continue
    res = subprocess.run(cmd, cwd=TOOLS, capture_output=True, text=True, encoding='utf-8', errors='replace')
    out = (res.stdout or '') + (res.stderr or '')
    with open(os.path.join(EVID, name + '.txt'), 'w', encoding='utf-8', newline='\n') as f:
        f.write(out)
    last = [ln for ln in out.splitlines() if ln.startswith('--- migrations table') or ln.startswith('ALREADY APPLIED') or ln.startswith('REFUSED')]
    print('%2d/%d exit %d  %s  %s' % (i, len(PLAN), res.returncode, name, last[-1] if last else '(no summary line)'), flush=True)
    if res.returncode != 0:
        print('STOPPED: this migration did not complete; read', os.path.join(EVID, name + '.txt'))
        sys.exit(1)
print('all done' if not dry else 'dry run')
