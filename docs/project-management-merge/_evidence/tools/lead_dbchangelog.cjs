// Insert the PM-1 row at the end of the changelog table. usage: node lead_dbchangelog.js <in> <out>
const fs = require('fs');
const [inFile, outFile] = process.argv.slice(2);
const s = fs.readFileSync(inFile, 'utf8');
const eol = s.includes('\r\n') ? '\r\n' : '\n';
const lines = s.split(/\r?\n/);
const row = '| PM-1 | Task Management / Support Projects removal (NOT CRM) | command `support-projects:retire-menu` (menu row), then migration `2027_01_24_090000_drop_support_projects_objects` (run alone with `--path`) | DROPPED `task_management_projects.project_kind` and `.parent_project_id` with their keys `tm_projects_tenant_kind_idx` and `tm_projects_parent_idx`; DROPPED table `task_management_project_tickets`; DELETED menu row `/module/crm/support/projects` (live id 515) and its 1 rights row (id 14922, profile 16, organisation 6). No other table or row touched. | 2026-12-22 (dev 202.47.117.220: migration batch 570, 55 projects intact) | 2026-12-22 (live: menu retire 10:59Z with before-image `D:/dev/pm-backups/retire-menu-live-20261222.json`; `zz_probe_` rehearsal on 10.1.48 passed; migration batch 564, 11:00Z) | before: `docs/project-management-merge/_evidence/live-snapshot-before-20261222.json`, `live-schema-before-phase2-20261222.json`, `live-support-rows-before-20261222.json`; after: `live-snapshot-after-20261222.json`, `live-schema-after-phase2-20261222.json`, `live-drop-rehearsal-20261222.json`. Every count equal except project 14, which the owner (user 28) deleted with the new "Delete permanently" option at 10:52Z (audit event 19583: 1 task kept, 4 records deleted): projects 14 to 13, project-task links 260 to 259, tasks 4,509 unchanged | migration `down()` recreates the two columns, the two keys and the EMPTY ticket table (the rows are not recoverable; they are in the before-snapshot); menu row: `php artisan support-projects:retire-menu --connection=live --restore=D:/dev/pm-backups/retire-menu-live-20261222.json` | Owner, in the chat of 22 Dec 2026: remove Support Projects from the backend, the frontend and the database |';
let i = lines.findIndex((l) => l.startsWith('| SS-1 |'));
if (i < 0) { console.error('SS-1 row not found'); process.exit(1); }
while (i + 1 < lines.length && lines[i + 1].startsWith('| ')) i++;
if (lines.some((l) => l.startsWith('| PM-1 |'))) { console.error('PM-1 already there'); process.exit(2); }
lines.splice(i + 1, 0, row);
fs.writeFileSync(outFile, lines.join(eol));
console.log('inserted after line', i + 1);
