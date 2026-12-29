"""Apply the PENDING, additive migrations on DEV (202.47.117.220), ONE AT A TIME, with the safeguards of w4_apply.php (host proof, before-image, --pretend, the single file with --path, after-image, the migrations row).
The owner's word of 28 Dec 2026: "ane database live ane development per live kr". Dev needs no rehearsal (DB-RULES) and is strict, so a migration that cannot run under strict stops the loop.
HELD ON PURPOSE (not in this list): 2027_02_02_090000_drop_gtm_health_snapshots_and_renewals (a DROP; its rule says: only after the new back end is deployed and `gtm:tick --daily` has run on it).
usage: python apply_pending_dev.py [--dry]   (--dry only prints the plan)"""
import os
import subprocess
import sys

TOOLS = 'D:/dev/w1-scratch/hp_erp/docs/talent-management/_evidence/2026-12-26-interviewer/w4-review/live-tools'
EVID = 'D:/dev/w1-scratch/hp_erp/docs/agentic-crm/_evidence/db-sync-2026-12-28/dev'
PLAN = [
    ('2025_12_27_120000_create_baseline_talent_job_postings_table', ['talent_job_postings']),
    ('2025_12_27_120001_create_baseline_talent_job_applications_table', ['talent_job_applications']),
    ('2025_12_27_120002_create_baseline_talent_interview_panel_table', ['talent_interview_panel']),
    ('2025_12_27_120003_create_baseline_talent_interview_schedules_table', ['talent_interview_schedules']),
    ('2025_12_27_120004_create_baseline_talent_evaluation_form_table', ['talent_evaluation_form']),
    ('2027_01_27_100000_add_talent_hire_and_review_notification_templates', ['g2g_notification_template']),
    ('2027_01_29_110000_add_cancel_columns_and_cancelled_status_to_talent_interview_schedules', ['talent_interview_schedules']),
    ('2027_01_29_110100_add_withdrawal_columns_to_talent_offboarding_cases', ['talent_offboarding_cases']),
    ('2027_01_29_121000_add_task_id_to_talent_onboarding_tasks', ['talent_onboarding_tasks']),
    ('2027_01_29_130000_add_designation_and_grade_to_talent_job_postings', ['talent_job_postings']),
    ('2027_01_29_130100_add_is_critical_to_s_user_jobrole', ['s_user_jobrole']),
    ('2027_01_29_140000_add_employment_type_to_tbluser', ['tbluser']),
    ('2027_01_29_140100_create_hrms_employee_ctc_table', ['hrms_employee_ctc']),
    ('2027_02_01_090000_create_crm_product_projects', ['crm_product_projects']),
    ('2027_02_01_090100_create_crm_customer_products', ['crm_customer_products']),
    ('2027_02_01_090200_create_crm_implementation_tables', ['crm_implementation_steps', 'crm_implementation_items', 'crm_customer_updates']),
    ('2027_02_01_090300_create_crm_task_customers', ['crm_task_customers']),
    ('2027_02_01_090400_create_crm_portal_tables', ['crm_portal_accounts', 'crm_portal_tokens']),
    ('2027_02_01_090500_add_portal_columns_to_crm_tickets', ['crm_tickets', 'crm_ticket_comments', 'crm_ticket_files']),
    ('2027_02_01_090600_add_portal_columns_to_crm_faqs', ['crm_faqs']),
    ('2027_02_01_090700_add_customer_products_menu', ['tblmenumaster_g2g', 'tblgroupwise_rights_g2g']),
]

dry = '--dry' in sys.argv
os.makedirs(EVID, exist_ok=True)
for i, (name, tables) in enumerate(PLAN, 1):
    cmd = [sys.executable, 'w4db.py', 'dev', '--', 'php', TOOLS + '/w4_apply.php', 'dev', name + '.php'] + tables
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
