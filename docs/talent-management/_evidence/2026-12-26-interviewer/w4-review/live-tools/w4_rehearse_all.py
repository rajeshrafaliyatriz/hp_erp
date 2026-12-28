"""Runs the scratch-table rehearsal (zz_probe_*) of every migration of the interviewer programme that is to be applied, on ONE host, and stops at the first one that is not OK.
    python w4_rehearse_all.py <dev|live> [--with-round2]
Writes one evidence file per migration into ../live/<host>/ (rehearsal_<migration>.txt). A real table is only READ (for its structure); the scratch tables are dropped at the end of each run.
The menu row (2027_02_04_080000) is NOT in this list: it waits for the deploy of the code (DEPLOY-AND-APPLY.md section 4), but it is rehearsed here too, on its own, because a rehearsal changes nothing."""
import os
import sys
import time

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import w4db  # noqa: E402

HERE = os.path.dirname(os.path.abspath(__file__))

ROUND2 = [
    ('2027_02_03_100000_create_talent_team_roles_and_member_role_id.php', 'multi', ['ROLES=talent_team_roles:create', 'TEAM=talent_team_members:copy']),
    ('2027_02_03_110000_add_candidate_assessment_competency_scores.php', 'multi', ['SCORES=talent_candidate_competency_scores:create', 'SITTINGS=talent_candidate_assessments:copy']),
]
PROGRAMME = [
    ('2027_02_04_090000_add_shortlist_verdict_to_talent_job_applications.php', 'multi', ['TABLE=talent_job_applications:copy']),
    ('2027_02_04_100000_add_rounds_to_talent_assessments.php', 'multi', ['BLUEPRINTS=talent_assessment_blueprints:copy', 'SITTINGS=talent_candidate_assessments:copy']),
    ('2027_02_04_110000_create_talent_interview_interviewers.php', 'multi', ['TABLE=talent_interview_interviewers:create']),
    ('2027_02_04_120000_add_scorecard_and_meeting_columns.php', 'multi', ['SCORECARDS=talent_evaluation_form:copy', 'SCHEDULES=talent_interview_schedules:copy']),
    ('2027_02_04_130000_add_assessment_integrity.php', 'multi', ['SITTINGS=talent_candidate_assessments:copy']),
    ('2027_02_04_140000_add_interview_notice_templates.php', 'data', ['g2g_notification_template']),
    ('2027_02_04_150000_add_erasure_marker_to_talent_job_applications.php', 'multi', ['TABLE=talent_job_applications:copy']),
    ('2027_02_04_080000_add_my_interviews_menu_and_rights.php', 'data', ['tblmenumaster_g2g', 'tblgroupwise_rights_g2g']),
]


def main():
    host = sys.argv[1]
    with_round2 = '--with-round2' in sys.argv
    out_dir = os.path.join(HERE, '..', 'live', host)
    os.makedirs(out_dir, exist_ok=True)
    plan = (ROUND2 if with_round2 else []) + PROGRAMME
    if '--from' in sys.argv:
        start = sys.argv[sys.argv.index('--from') + 1]
        plan = [item for item in plan if item[0] >= start]
    for migration, kind, args in plan:
        tool = os.path.join(HERE, 'w4_rehearse_multi.php' if kind == 'multi' else 'w4_rehearse_data.php')
        started = time.time()
        # 140000 writes two rows with updateOrInsert, so a second up() moves their updated_at (nothing else): the check ignores the two timestamp columns for it and says so in the file
        extra = {'W4_IGNORE_TIMESTAMPS': '1'} if migration.startswith('2027_02_04_140000') else None
        code, text = w4db.run(host, ['php', tool, host, migration] + args, timeout=420, extra_env=extra)
        name = migration[:-4]
        open(os.path.join(out_dir, f'rehearsal_{name}.txt'), 'w', encoding='utf-8').write(text)
        verdict = 'REHEARSAL OK' if 'REHEARSAL OK' in text and code == 0 else 'NOT OK'
        print(f'{verdict:13} {round(time.time() - started):3d}s  {name}', flush=True)
        if verdict != 'REHEARSAL OK':
            print(text[-1800:])
            raise SystemExit(f'stopped at {name}: nothing was applied')


main()
