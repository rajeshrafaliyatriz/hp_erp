"""Applies the migrations of the interviewer programme on ONE host, in order, one at a time, with `w4_apply.php` (host proof, before-image, `--pretend`, the one file, after-image, the migrations row),
and stops at the first one that does not finish.  The owner's word, 28 Dec 2026: "haa db3 ane dev bane per live kr database changes".
    python w4_apply_all.py <dev|live> [--with-round2]
Writes apply_<migration>.txt into ../live/<host>/.  THE MENU ROW (2027_02_04_080000) IS NOT IN THIS LIST ON PURPOSE: it makes a "My Interviews" entry appear in the menu of every profile that can open
Talent Management, and until the new front end is deployed that entry leads to a page that does not exist (DEPLOY-AND-APPLY.md section 4: LAST, after the code). It is applied with `python w4_apply_all.py <host> --menu-only`
when the owner says the code is deployed."""
import os
import sys
import time

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import w4db  # noqa: E402

HERE = os.path.dirname(os.path.abspath(__file__))

ROUND2 = [
    ('2027_02_03_100000_create_talent_team_roles_and_member_role_id.php', ['talent_team_roles', 'talent_team_members']),
    ('2027_02_03_110000_add_candidate_assessment_competency_scores.php', ['talent_candidate_competency_scores', 'talent_candidate_assessments']),
]
PROGRAMME = [
    ('2027_02_04_090000_add_shortlist_verdict_to_talent_job_applications.php', ['talent_job_applications']),
    ('2027_02_04_100000_add_rounds_to_talent_assessments.php', ['talent_assessment_blueprints', 'talent_candidate_assessments']),
    ('2027_02_04_110000_create_talent_interview_interviewers.php', ['talent_interview_interviewers']),
    ('2027_02_04_120000_add_scorecard_and_meeting_columns.php', ['talent_evaluation_form', 'talent_interview_schedules']),
    ('2027_02_04_130000_add_assessment_integrity.php', ['talent_candidate_assessments']),
    ('2027_02_04_140000_add_interview_notice_templates.php', ['g2g_notification_template']),
    ('2027_02_04_150000_add_erasure_marker_to_talent_job_applications.php', ['talent_job_applications']),
]
MENU = [
    ('2027_02_04_080000_add_my_interviews_menu_and_rights.php', ['tblmenumaster_g2g', 'tblgroupwise_rights_g2g']),
]


def main():
    host = sys.argv[1]
    if '--menu-only' in sys.argv:
        plan = MENU
    else:
        plan = (ROUND2 if '--with-round2' in sys.argv else []) + PROGRAMME
    out_dir = os.path.join(HERE, '..', 'live', host)
    os.makedirs(out_dir, exist_ok=True)
    for migration, tables in plan:
        started = time.time()
        code, text = w4db.run(host, ['php', os.path.join(HERE, 'w4_apply.php'), host, migration] + tables, timeout=420)
        name = migration[:-4]
        open(os.path.join(out_dir, f'apply_{name}.txt'), 'w', encoding='utf-8').write(text)
        applied = 'ALREADY APPLIED' not in text
        verdict = 'APPLIED' if code == 0 and applied else ('ALREADY THERE' if code == 0 else 'FAILED')
        print(f'{verdict:13} {round(time.time() - started):3d}s  {name}', flush=True)
        if verdict == 'FAILED':
            print(text[-2200:])
            raise SystemExit(f'stopped at {name}: nothing after it was applied')


main()
