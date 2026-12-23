"""Cold-reader lesson (d): say what a reader sees first when the sidebar is collapsed. Rewrites step 1 of a guide, sets it back to draft (it becomes published again only after a replay passes).
Usage: python hg_sidebar_sentence.py <slug>  (idempotent: does nothing if the sentence is already there)"""
import os, sys
ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..'))
ICON_ORG = 'The sidebar shows only icons at first. Select the building icon (Organizational Management), '
ICON_TASK = 'The sidebar shows only icons at first. Select the clipboard icon (Task Management), '
EDITS = {
  'org-roles-permissions': ('1. In the sidebar open **User Management**, then select **Role & Permissions**.', '1. ' + ICON_ORG + 'open **User Management**, then select **Role & Permissions**.'),
  'org-centers': ('1. In the sidebar open **Organization Setup**, then select **Centers**.', '1. ' + ICON_ORG + 'open **Organization Setup**, then select **Centers**.'),
  'org-employees': ('1. In the sidebar open **User Management**, then select **Employee Directory**.', '1. ' + ICON_ORG + 'open **User Management**, then select **Employee Directory**.'),
  'org-start-here': ('1. In the sidebar select **Organizational Management**. It lists', '1. The sidebar shows only icons at first. Select the building icon, **Organizational Management**. It lists'),
  'task-start-here': ('1. In the sidebar select **Task Management**. It lists', '1. The sidebar shows only icons at first. Select the clipboard icon, **Task Management**. It lists'),
  'task-create-assign': ('1. In the sidebar open **Task Management**, then select **Task Management Dashboard**.', '1. ' + ICON_TASK + 'then select **Task Management Dashboard**.'),
  'task-projects': ('1. In the sidebar open **Task Management**, then select **Projects & Workstreams**.', '1. ' + ICON_TASK + 'then select **Projects & Workstreams**.'),
  'task-calendar': ('1. In the sidebar open **Task Management**, then select **Task Calendar**.', '1. ' + ICON_TASK + 'then select **Task Calendar**.'),
}
slug = sys.argv[1]
if slug not in EDITS:
    print(f'{slug}: no sidebar edit needed'); sys.exit(0)
for d, _, files in os.walk(os.path.join(ROOT, 'guides')):
    if slug + '.md' in files:
        p = os.path.join(d, slug + '.md')
        s = open(p, encoding='utf8').read()
        old, new = EDITS[slug]
        if 'The sidebar shows only icons at first' in s:
            print(f'{slug}: already has the sentence'); break
        assert old in s, (slug, 'step 1 text not found')
        s = s.replace(old, new, 1).replace('status: published', 'status: draft', 1)
        open(p, 'w', encoding='utf8').write(s)
        print(f'{slug}: step 1 rewritten, status draft until the replay passes')
        break
