# Support Projects અને Interactive Gantt — અંતિમ રિપોર્ટ

તારીખ: 16 ડિસેમ્બર 2026

Local verified commits (push કર્યા વગર): hp_erp `83de32bc`; g2gv0 `a7e83959`.

## ટૂંકું પરિણામ

[ચકાસેલું] Support Projectsની list, detail, Timeline, Tasks, Tickets અને interactive Gantt સ્થાનિક real browserમાં કામ કરે છે. અમારા axe findings હવે 0 છે. Browserમાં console, page અને API errors 0 રહ્યા અને બહારના hosts block થયા.

[ચકાસેલું] 14-step real-screen scenario 14/14 PASS થયો. દરેક step પછી 14 invariants ચકાસ્યા અને દરેક વખતે 0 violations આવ્યા.

[ચકાસેલું] Live database પર ત્રણ migration એક પછી એક ચાલી અને verify થઈ: batches 547, 548, 549. Existing 13 projects STANDARD જ રહ્યા; કોઈ customer project data બદલ્યું નથી.

[ચકાસેલું] Live integrity commandનું પરિણામ `ok=true`, findings 0 છે.

## Support Project શું છે?

Support Project એ અલગ project system નથી. તે હાલની `task_management_projects` tableમાં `project_kind=SUPPORT` વાળો project છે. તે એક STANDARD main projectનો child છે અને એક CRM customer organisation સાથે જોડાયેલો છે.

એક main project હેઠળ ઘણા Support Projects હોઈ શકે છે. Main projectનો પોતાનો progress અલગ રહે છે; Support Projectsનો progress તેની બાજુમાં દેખાય છે. આ રીતે જૂના Projects, Workstreams, Tasks, My Tasks અને Calendar સાથે એક જ data રહે છે.

Taskનું એક જ ઘર હોય છે: Support Project. Ticketની copy બનતી નથી; ticket link tableમાં project સાથે જોડાય છે. Ticket delete થતો નથી અને taskમાં ફરીથી મૂકાતો નથી.

Department અને જવાબદારી tenant પ્રમાણે બદલાઈ શકે છે. કોઈ department અથવા roleનું નામ codeમાં hard-code કર્યું નથી. Project બનાવતી વખતે તે tenantના existing department, manager અને teamમાંથી પસંદગી થાય છે.

## Gantt કેવી રીતે કામ કરે છે?

Gantt હાલની task dates વાંચે છે. Bar ખેંચવાથી taskની start/due date બદલાય છે અને databaseમાં save થાય છે. Resize, keyboard move, typed date, dependency state, overdue/complete state અને unscheduled task પણ support થાય છે.

Date write એક જ hardened routeથી થાય છે. જૂની date સાથે કોઈ બીજું save થઈ ગયું હોય તો 409 મળે છે; screen rollback કરે છે અને userને “Use mine” અથવા “Keep theirs” પસંદ કરવા દે છે. Save દરમિયાન bar ગાયબ થતો નથી.

Gantt, Task Calendar અને My Tasks એક જ stored dates વાંચે છે. Asia/Kolkata અને America/Los_Angeles બંને timezoneમાં આ parity ચકાસી છે. 390px screen પર sideways scroll નથી; task names પહેલાં દેખાય છે.

## શું બદલાયું?

### Front end

- Support Projects list અને project detail page ઉમેર્યા.
- Timeline, Tasks અને Tickets tabs ઉમેર્યા.
- Main projectમાં “Customer implementations” અને Support child Timeline ઉમેર્યા.
- Dependencies screenમાં shared Gantt Timeline ઉમેર્યો.
- Ganttમાં drag, resize, keyboard, date input, dependencies, conflict અને rollback ઉમેર્યા.
- Tray button, selected-row contrast અને empty column headerની accessibility સુધારી.

### Back end

- Support Project create/list/detail/update અને ticket link/unlink routes ઉમેર્યા.
- Project visibility એક helperમાં રાખી અને list, search, calendar, dependencies, CRM અને task readersમાં લાગુ કરી.
- Gantt feed, schedule batch, compare-and-set date save, audit અને dependency rules ઉમેર્યા.
- `support-projects:integrity` read-only ચેક ઉમેર્યો.

### Database

- `task_management_projects`માં `project_kind` અને `parent_project_id` ઉમેર્યા.
- `task_management_project_tickets` table ઉમેર્યું.
- Support Projects menu row અને Administratorના View/Add/Edit/Delete rights ઉમેર્યા.
- Live પહેલાં `task_management_projects`નું backup `D:\dev\sp-live-backup-20261216`માં લીધું. Backupમાં 13 rows છે.
- Liveમાં `zz_probe_*` scratch table બાકી નથી.

## Tests અને પુરાવા

- Front end narrow milestone suite: **877/877 pass**.
- Laravel Support Projects suite: **288 tests, 3420 assertions, pass**.
- Browser Support proof: list/detail/Gantt, create, tasks/team repair, ticket link/unlink, main project implementations/timeline અને Dependencies Timeline PASS.
- Real-screen scenario: **14/14 PASS**, દરેક step પછી invariants **0 violations**.
- Gantt proof: resize, typed date, invalid date refusal, keyboard, tray drop, 409 conflict, rollback, slow save અને two timezones PASS.
- Mutation proof: 31 mutantsમાંથી 26 killed; 2 compare-and-set mutantsનું real MariaDB concurrency proof 3/3 rounds; 3 unexpected survivors માટે follow-up 4/4 killed/re-aimed. આને “31/31 killed” તરીકે claim કરેલું નથી.
- Live migration evidence: `Docs/support-projects/_evidence/db/live-after-1-20261216.txt`, `live-after-2-20261216.txt`, `live-after-3-20261216.txt`.
- Real-screen evidence: `Docs/support-projects/_evidence/e2e/ui_scenario_result_20261216.md`.

## પોતે કેવી રીતે ચકાસવું?

1. Administrator તરીકે login કરો અને આ URL ખોલો: `/module/crm/support/projects`.
2. `New Support Project` પસંદ કરો. Name, customer organisation, main project, manager, department, team, start date અને due date भरो.
3. Save પછી listમાં project ખોલો. Detailમાં organisation અને main project સાચાં છે તે જુઓ.
4. `Timeline` tabમાં Gantt ખોલો. Task bar drag કરો, resize કરો અને date inputથી date બદલો.
5. `Tasks` tabમાં task બનાવો અથવા existing task જોડો. Assignee, status અને due date બદલો. “Not on the team” હોય તો `Add to team` વાપરો.
6. `Tickets` tabમાં એ જ organisationનું ticket link કરો અને પછી unlink કરીને empty state જુઓ. Ticketને duplicate ન કરશો.
7. Main projectના Task Management detailમાં `Customer implementations` જુઓ અને child Timeline ખોલો.
8. `/module/task-management/dependencies-and-workstreams` પર project filter અને `Timeline` tab જુઓ.
9. `/module/task-management/my-tasks` પર assigned task જુઓ.
10. `/module/task-management/task-calendar` પર એ જ task અને એ જ dates જુઓ.
11. `/module/task-management/projects-and-workstreams` પર main project અને Support Project detail ખોલો.
12. `/module/task-management/task-management-dashboard` પર task દેખાય છે તે જુઓ.
13. ફરી Support Project Gantt ખોલીને drag પછી Calendar અને My Tasksની dates સરખાવો.
14. એક જ main project હેઠળ બીજો Support Project બનાવીને બંને list અને main projectમાં દેખાય છે તે ચકાસો.

Detail URLનું સ્વરૂપ: `/module/crm/support/projects/<id>` અને તેમાં `Timeline`, `Tasks`, `Tickets` tabs છે.

## Verified અને હજુ બાકી

### Verified

- Dev tenant 99601 અને 99605 પર real browser flow અને invariants 0.
- Live schema, menu row, Administrator rights અને integrity 0.
- Liveમાં કોઈ test Support Project અથવા ticket લખ્યું નથી.
- Mail, SMS, message અને બહારના webhook મોકલ્યા નથી.

### બાકી / મર્યાદા

- Live-wide invariant checkમાં tenant 3/6ના બે જૂના dependency rows હજુ મળે છે. તે pre-existing legacy rows છે; customer data જોખમમાં ન મૂકવા માટે તેમને touch કર્યા નથી.
- API scenarioના જૂના evidenceમાં step 14bનું open-ticket count mismatch છે: 49/50 checks pass. Final acceptance real-screen 14/14 flow છે; આ API mismatchને છુપાવ્યું નથી.
- ત્રણ નવા લોકોનો cold usability test થયો નથી, કારણ કે ownerએ હજુ ત્રણ નામ આપવાના છે.
- Code push, merge અને deployment હજુ થયા નથી. Live database તૈયાર છે, પરંતુ નવા routes અને front end live પર દેખાવા માટે બંને verified commits deploy થવા જરૂરી છે.
- કેટલાક mutation cases functional testsથી covered છે, પરંતુ દરેક નવા controller, migration અને batch rollback માટે અલગ mutation run પૂર્ણ થયેલો નથી.

## Design અને researchનો આધાર

[Sourceમાં વાંચેલું અને ચકાસેલું] Existing ERP project/task/ticket data reuse કરવાનું પસંદ કર્યું જેથી duplicate project અથવા task ન બને. Gantt માટે reusable feed અને પોતાનો small component પસંદ કર્યો, કારણ કે approved designને existing data અને date-write contract સાથે સીધું જોડવું જરૂરી હતું. Accessibility માટે axe/WCAG checks, keyboard flow અને mobile layout વાપર્યા. મુખ્ય design decisions `CONTRACT.md`, `02-DECISIONS-GUJARATI.md` અને `_evidence/research/`માં છે.

કોડ અને evidence સ્થાનિક commitsમાં છે; કોઈ push કરવામાં આવ્યો નથી.
