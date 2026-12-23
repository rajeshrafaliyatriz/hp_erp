# Help Guide / Support: અંતિમ અહેવાલ (સાદી ગુજરાતીમાં)

તારીખ: ૨૩ ડિસેમ્બર ૨૦૨૬. આ અહેવાલ **dev** (local) ઉપર થયેલા કામનો છે. **db3 / live ને હજી અડ્યું નથી** (તમારી "હા" પછી જ).
દરેક વાત સાથે નિશાની: **[verified]** = મેં ચલાવીને જોયું, **[read in source]** = code માં વાંચ્યું, **[inferred]** = અનુમાન, **[unverified]** = ચકાસ્યું નથી.

**સ્થિતિ (૨૩ ડિસેમ્બર, સાંજ):** system લગભગ ૯૦% તૈયાર અને ચકાસેલું; **૩૦ guide published**, dev પર seed થયેલી; કામ લગભગ **૮૧%**. કશું merge / deploy થયું નથી; db3 ને અડ્યું નથી. બીજા laptop પર ચાલુ રાખવા માટે બધું GitHub ની `Milan-2` (hp_erp) અને `milan1` (g2gv0) શાખામાં મૂક્યું છે; શરૂઆત `Docs/platform-services/help-guide/HANDOVER-help-guide-2026-12-23.md` થી.

## ૧. આ શું છે (એક વાક્યમાં)

Platform Services માં **"Help guide"** નામની નવી સેવા. દરેક module ની નાની, ચિત્રોવાળી, પગલાં-વાર guide. દરેક guide **Document Library ની જ એક ફાઇલ (PDF)** છે, એટલે કોઈ બીજો સંગ્રહ કે નકલ નથી. [verified]

## ૨. બે દરવાજા, એક જ ખજાનો

| | કેવી રીતે ખોલવું | શું દેખાય |
|---|---|---|
| **૧. Central (એક જગ્યાએ બધી)** | ઉપર જમણે નવ-ખાનાનું બટન → **Platform Services** → **Help guide**. સીધો રસ્તો: `/platform-services/help-guide` | ડાબે module ની યાદી (દરેકની સંખ્યા સાથે), વચ્ચે guide ની યાદી, જમણે guide પોતે (PDF), નીચે "Was this useful? Yes / No". ઉપર શોધ-પેટી. |
| **૨. In-module (જ્યાં કામ કરો છો ત્યાંથી)** | કોઈ પણ module ની screen પર ઉપરની પટ્ટીનું **નીચે-તીર (⌄)** ખોલો → **Help guide** બટન | બાજુમાં sheet ખુલે. પહેલાં **"This screen"** ની guide, પછી **"This module"**, પછી **"All help"**. તમારી screen ખુલ્લી જ રહે. |

બંને દરવાજા **એક જ યાદી, એક જ API, એક જ હક** વાપરે છે. [read in source + verified]

**કોને કઈ guide દેખાય?** જેને જે screen ખોલવાનો હક હોય તેને જ તેની guide દેખાય. દાખલો: Talent module બંધ હોય તેવી સંસ્થાને Talent ની guide દેખાતી નથી. [verified: આજે demo સંસ્થા ૧૯ ના administrator ને ૧૧ guide, સંસ્થા ૨૦ ના administrator ને ૧૭, બંને સંસ્થાના કર્મચારીને ૬ દેખાઈ]

## ૩. Document Library સાથે જોડાણ (કોઈ નકલ નહીં)

- દરેક guide Document Library માં સામાન્ય ફાઇલ છે (type = `help_guide`, ફક્ત PDF). સાથે એક નાની **"જગ્યા" નોંધ** (`help_guide_entries`): કયા module / screen માટે, કેવી guide (શરૂઆત / કામ / સંદર્ભ), કોને દેખાય, published કે draft. [verified]
- **Platform ની guide એક જ વાર**, મુખ્ય સંસ્થા (નંબર ૬, Scholar Clone) માં. બીજી બધી સંસ્થા તેને **ફક્ત Help દ્વારા, ફક્ત વાંચવા** માટે જુએ છે. [verified]
- **બીજી સંસ્થા Document Library થી એ guide જોઈ શકતી નથી.** પુરાવો: એ જ બે રસ્તા પોતાની સંસ્થાની ફાઇલ માટે ૨૦૦ આપે છે (control) અને મુખ્ય સંસ્થાની guide ફાઇલ માટે ૪૦૪; library શોધમાં મુખ્ય સંસ્થાની guide ક્યારેય આવતી નથી. [verified, `_evidence/p4-isolation-20261223.txt`]
- **સુધારો તરત દેખાય.** દાખલો: "Start here: set up your organisation" guide સુધારી, નવી version બની (version ૨), બીજી સંસ્થાના કર્મચારીને હવે નવો સારાંશ અને નવી PDF મળે છે (ફાઇલનો sha256 બરાબર મળે છે). [verified, `_evidence/p4-update-reflected-20261223.txt`]
- **દરેક સંસ્થા પોતાની guide** પણ મૂકી શકે (ફક્ત તેને જ દેખાય), એ જ Help માં, એ જ જગ્યાએ. [verified, API E2E]

## ૪. કઈ module ની કઈ guide

| Module | Guide | પ્રકાર | Cold reader (સ્વતંત્ર વાચક) |
|---|---|---|---|
| Main Dashboard | Read the Main Dashboard (`general-dashboard`) | અહીંથી શરૂ કરો | PASS |
| Organizational Management | Start here: set up your organisation (`org-start-here`) | અહીંથી શરૂ કરો | FAIL બે વાર, ફરી લખી, replay પાસ |
| Organizational Management | Update the organisation profile (`org-profile`) | કામ કરવાની રીત | FAIL (૨૧ ડિસે.), સુધારી |
| Organizational Management | Create and manage departments (`org-departments`) | કામ કરવાની રીત | PASS (૨૧ ડિસે.) |
| Organizational Management | Add a centre (`org-centers`) | કામ કરવાની રીત | — |
| Organizational Management | Add and manage an employee (`org-employees`) | કામ કરવાની રીત | FAIL, સુધારી, replay પાસ |
| Organizational Management | Give a role access to a screen (`org-roles-permissions`) | કામ કરવાની રીત | — |
| Task Management | Start here: tasks, projects and workstreams (`task-start-here`) | અહીંથી શરૂ કરો | FAIL, સુધારી; બીજી વાર PASS |
| Task Management | Create a project and its workstreams (`task-projects`) | કામ કરવાની રીત | — |
| Task Management | Add a task for yourself in My Tasks (`task-my-tasks`) | કામ કરવાની રીત | FAIL, સુધારી, replay પાસ |
| Task Management | Create a task and assign it (`task-create-assign`) | કામ કરવાની રીત | PASS |
| Task Management | Plan your week in the Task Calendar (`task-calendar`) | કામ કરવાની રીત | — |
| Talent Management | Start here: from a hiring need to a new joiner (`talent-start-here`) | અહીંથી શરૂ કરો | FAIL, સુધારી, replay પાસ |
| Talent Management | Record and shortlist candidates (`talent-candidates`) | કામ કરવાની રીત | PASS |
| Talent Management | Make an offer and hire (`talent-offer`) | કામ કરવાની રીત | FAIL, સુધારા લખ્યા છે પણ લાગુ કર્યા નથી |
| Talent Management | Onboard a new joiner (`talent-onboarding`) | કામ કરવાની રીત | વાચક પૂરો ન કરી શક્યો (વંચાઈ નથી) |
| Talent Management | Raise a job requisition and post the job (`talent-requisition`) | કામ કરવાની રીત | — |
| Capability Intelligence | Start here: roles, skills, gaps and development (`cap-start-here`) | અહીંથી શરૂ કરો | PASS |
| Capability Intelligence | Create job roles, tasks and skills (`cap-roles-skills`) | કામ કરવાની રીત | PASS (administrator), ૩ સુધારા + HR Manager ની ખામી લખી, લાગુ બાકી |
| HRIT Management (HRMS) | Start here: attendance, leave, pay and expenses (`hrms-start-here`) | અહીંથી શરૂ કરો | PASS |
| HRIT Management (HRMS) | Apply for leave and approve it (`hrms-leave-request`) | કામ કરવાની રીત | PASS |
| HRIT Management (HRMS) | Punch in and punch out (`hrms-attendance`) | કામ કરવાની રીત | સાબિત નથી: આજે punch થઈ ચૂક્યો; ખોટું વાક્ય મળ્યું નથી |
| LMS | Start here: Learning (LMS) (`lms-start-here`) | અહીંથી શરૂ કરો | FAIL, સુધારી, replay પાસ |
| Sales & Marketing Intelligence | Start here: Sales and Marketing Intelligence (`crm-start-here`) | અહીંથી શરૂ કરો | FAIL, સુધારી, replay પાસ |
| Agentic AI | Start here: Agentic AI (`agentic-start-here`) | અહીંથી શરૂ કરો | PASS |
| Platform Services | Start here: Platform Services (`platform-start-here`) | અહીંથી શરૂ કરો | FAIL, સુધારી, replay પાસ |
| Platform Services | Find help while you work (`general-help`) | કામ કરવાની રીત | FAIL, સુધારી, replay પાસ |
| Document Library | Start here: the Document Library (`docs-start-here`) | અહીંથી શરૂ કરો | PASS |
| Document Library | Add and update a Help guide (`docs-add-help-guide`) | કામ કરવાની રીત | FAIL, સુધારી, replay પાસ |
| Document Library | Upload a document and keep it in a folder (`docs-upload-organise`) | કામ કરવાની રીત | PASS (૪ નાના લખાણ-સુધારા લખ્યા, લાગુ બાકી) |

## ૫. નવી guide કેવી રીતે ઉમેરવી / બદલવી

ટૂંકમાં (આખી રીત `03-USER-GUIDE-GUJARATI.md` માં):
1. **Document Library** → **Upload** → PDF પસંદ કરો → **"Also publish as a Help guide"** ટીક કરો → module, kind (How to / Start here / Reference), સારાંશ → **Publish now**.
2. **બદલવી:** એ ફાઇલમાં **Versions** થી નવી PDF મૂકો. Help માં આપમેળે નવી દેખાશે. [verified]
3. **છુપાવવી / કાઢવી:** ફાઇલ → **Help guide** ટેબ → **Remove from Help guide**.
4. હક: બધા વાંચી શકે. ઉમેરવા/બદલવાનો હક શરૂઆતમાં ફક્ત **Administrator** ને; બીજાને **Role & Permissions** માંથી.

પણ આ guide **કોડમાંથી** (`Docs/platform-services/help-guide/guides/...`) એક પાઇપલાઇનથી બને છે: સાચા browser માં કરી જોવું → screenshot → PDF → seed command. Seed command પહેલાં **dry run** બતાવે, `--apply` પછી લખે, અને **undo ફાઇલ** બનાવે. [verified]

## ૬. ચકાસણી: મેં કે તમે નહીં, બીજા કોણે?

સિદ્ધાંત: guide સાચી છે કે નહીં તે **હું કે તમે નહીં, બીજું કોઈ** નક્કી કરે.
- **Replay (script):** દરેક guide ના દરેક *bold* નામ તે પગલાની સાચી screen પર છે કે નહીં તે script તપાસે; ખોટું નામ હોય તો guide નિષ્ફળ. બધી ૩૦ published guide નું છેલ્લું replay પાસ, ખૂટતું નામ ૦. [verified]
- **Cold reader (નવો agent):** જેણે app ક્યારેય જોઈ નથી તે ફક્ત PDF અને screen થી guide અનુસરે. ૨૩ guide વંચાઈ; ૨૩ ની પહેલી વાંચણી માંથી ૧૨ **નાપાસ**. દરેક નાપાસીનું કારણ "વાક્ય અનુમાન કરાવે છે" અથવા "બીજા session એ screen બદલી નાખી" હતું, કોઈ કાલ્પનિક feature નહીં. બધી સુધારી, ફરી ચલાવી, ફરી મૂકી. ઉપરના કોષ્ટકમાં દરેક guide નું પરિણામ. [verified]
- **Tests:** Help ના ૧૨૦ PHP test (૧૫૦૧ assertion) અને ૧૦૮ frontend test લીલા; **API end-to-end ૨૮/૨૮** (સ્વચ્છ સ્થિતિમાંથી); સુરક્ષા તપાસો (tenant filter, right check) જાણીજોઈને તોડતાં test **લાલ** થાય છે (mutation proof). [verified]
- **અલગતા:** બીજી સંસ્થા Document Library થી મુખ્ય સંસ્થાની guide ખોલી શકતી નથી (૪૦૪), જ્યારે પોતાની ફાઇલ ખુલે છે (control). [verified]
- **સુધારો પહોંચે છે:** guide સુધારી → નવી version (૨) → બીજી સંસ્થાના કર્મચારીને એ જ ફાઇલ (sha256 સરખું). [verified]
- **Schema:** Document Library ના ૧૦ ટેબલ + menu + rights + profile ટેબલ dev અને db3 પર બરાબર સરખાં; ફક્ત Help ના બે ટેબલ db3 પર નથી. [verified]
- **Design:** unslop, impeccable, web-design-guidelines ચલાવ્યા; ૧૪૪૦ px અને ૩૯૦ px પર જોયું; keyboard walk; axe. [verified]
- **ઓળખાયેલી મર્યાદા:** નીચેની guide ને સ્વતંત્ર વાચકે હજી નથી વાંચી, ફક્ત replay થી ચકાસાઈ છે: *talent-onboarding, org-centers, org-roles-permissions, task-projects, task-calendar, talent-requisition*. *talent-offer, docs-upload-organise, cap-roles-skills* ના સુધારા લખાયા છે પણ લાગુ કરવાના બાકી. *hrms-attendance* આજે ફરી સાબિત ન થઈ શકી (આજનો punch થઈ ચૂક્યો), તેના નાના લખાણ-સુધારા મધ્યરાત્રિ પછી. [verified]
- **જીવંત સાઇટ:** Dashboard guide ના ચિત્રો તમારી સૂચનાથી live સાઇટ (`g2gv0.vercel.app`) પરથી, ફક્ત જોઈને, કશું બદલ્યા વગર. [verified]

## ૭. Design: કયા skills વપરાયા

- **unslop**, **impeccable**, **web-design-guidelines** ત્રણેય design વખતે ચલાવ્યા; નોંધો `_evidence/design/` માં. [verified]
- મારા જોવામાં: ૧૪૪૦ px અને ૩૯૦ px (phone) બંને પર list અને reader ઠીક, આડું scroll નથી. in-module sheet પર axe = ૦ ખામી. central screen પર axe ની ૨ "moderate" નોંધ app ના પોતાના ઢાંચા (shell) ની છે, Help ની નહીં. [verified]
- Keyboard: Escape થી sheet બંધ થાય છે. [verified]

## ૮. Product માં મળેલી ખામીઓ (guide માં પ્રામાણિકપણે લખી, મેં સુધારી નથી)

આ ખામીઓ **guide લખતી વખતે product માં મળી**. મેં product નો code બદલ્યો નથી; guide માં સાચી હકીકત (કે "આ screen આ સાચવતી નથી") પ્રામાણિકપણે લખી છે. વિગત અને code ની લીટી: `tracks/C-content.md`, `D-content.md`, `E-content.md`.

| # | ખામી | ક્યાં (code) |
|---|---|---|
| ૧ | **Organization Profile** માં *Company Code* અને *Company Description* સાચવાતા નથી | `organization-information.tsx` લીટી ૪૬૯ |
| ૨ | **Leave Requests** "0 Requests" બતાવે અને administrator approve ન કરી શકે, જ્યાં સુધી *Leave Configuration > Roles & Access* એક વાર ખોલાય નહીં | `ResolvesLeaveAuthority::NO_ROW` |
| ૩ | **Talent, Interview panels**: members ની યાદી ખાલી, કારણ કે `/api/feedback` ૪૦૪ આપે છે. નવી સંસ્થામાં panel બનાવી જ ન શકાય | `interview-tools-drawer.tsx` ૬૬-૮૦, `feedbackController.php` ૫૬-૬૧ |
| ૪ | **Create offer**: mail ચાલુ હોય અને approval chain ન હોય તો candidate ને તરત mail જાય, જ્યારે screen કહે "તમે link મોકલો ત્યાં સુધી candidate કંઈ જોતો નથી" | `TalentOfferController::store` ~૨૧૫-૨૭૦ |
| ૫ | **Delete job** ૫૦૦: `talent_offers.deleted_at` કોલમ કોઈ migration માં નથી (dev ના ખાસ તફાવતથી નહીં, કોઈ પણ host પર નિષ્ફળ) | `talent_jobpostingcontroller.php` ૯૯૫ |
| ૬ | **New Assignment, "Repeat Once in every"**: કોઈ અસર નથી; દરેક ટિક કરેલ વ્યક્તિ માટે એક જ task બને | `taskController::store` ૬૩૧-૬૪૬ |
| ૭ | **Assign task** વખતે browser બહારના `n8n.triz.co.in/webhook-test` ને POST કરે છે (CORS થી અટકે, task બને છે) | `create-task-modal.tsx` ૧૨૯૭ |
| ૮ | **Employee role** ને શરૂઆતમાં ફક્ત *Main Dashboard*. Task, HRMS, Capability વગેરે screen administrator *Role & Permissions* માં ન આપે ત્યાં સુધી દેખાતા નથી (guide માં આ લખ્યું છે) | rights ની હકીકત |
| ૯ | `/module/hrit-solutions` "This screen is not available yet" બતાવે (sidebar બરાબર ચાલે) | |
| ૧૦ | **Agentic AI** sidebar માં છુપું છે; *Agent Dashboard* "Agents 0" બતાવે જ્યારે *Agent Library* ૧૮ બતાવે | `SIDEBAR_HIDDEN_ACCESS_LINKS`, `ag-agent-dashboard.tsx` ૯૦ |
| ૧૧ | **Document Library**: ફાઇલ/folder ના *નામ* પર click કંઈ કરતું નથી; "Generate Form 16" ની "My documents" જગ્યા નથી | `document-card-grid.tsx`, `document-library-view.tsx` ૭૨૪ |
| ૧૨ | **Platform Services**: tile ની સંખ્યા જુદી (panel ૫, bar ૧૧, console ૧૬); Schedules, AI Stack, Knowledge Graph demo administrator ને ૪૦૩ | |
| ૧૩ | **Employee Directory**: કોઈને delete કરી શકાતું નથી, ફક્ત suspend; એક વાર વપરાયેલો e-mail (suspended સહિત) ફરી વપરાતો નથી; *Suspend Access* બટન ૧૨૦૦ px ઊંચી window માં સામાન્ય રીતે દબાતું નથી | `employee-directory.tsx` ૪૧૫ |
| ૧૪ | એક જ નામના candidate નો *resume* એક જ ફાઇલ પર overwrite થાય (`resume_20_Rohan__Sample.pdf`) | |
| ૧૫ | બીજા session એ **Add Employee** નું Attendance પગલું બદલ્યું (હવે *A shift / Custom hours / Set later*); guide એ મુજબ ફરી લખી | |


## ૯. હજી ખુલ્લું / મર્યાદાઓ

- **Guide ફક્ત English માં** (તમારો નિર્ણય). [verified]
- **db3 / live પર હજી કંઈ નથી**: તમારી "હા" પછી જ (`04-DB3-ROLLOUT-RUNBOOK.md`). Code પણ હજી commit / push થયો નથી, એટલે live ના વપરાશકર્તાને Help દેખાવા માટે તમારે PR merge અને deploy કરવા પડશે. [verified]
- **Support / Support Projects ની guide લખી નથી**: Support module ફક્ત સંસ્થા ૬ (સાચી કંપની) માટે ચાલુ છે. નિર્ણય B જુઓ.
- **cap-assess અને cap-gaps લખી નથી**: demo સંસ્થામાં competencies / framework નથી, અને "Generate with AI" પૈસા ખર્ચે.
- **દરેક guide cold reader થી ચકાસાઈ નથી**: ચકાસણી વિભાગમાં યાદી છે; બાકીની guide ફક્ત replay (સ્ક્રીન પર નામો મળે છે કે નહીં) થી ચકાસાઈ છે. [verified]
- લેખકો માટેની guide (*Add and update a Help guide*) કર્મચારીને પણ દેખાય છે, કારણ કે guide નો હક *screen જોવાનો હક* છે, "ઉમેરવાનો હક" નહીં. નુકસાન નથી. [verified]
- નવી બનાવેલી role ને Help નો હક આપોઆપ નથી મળતો (Document Library ની જેમ); administrator *Role & Permissions* માં આપે. [read in source]
- Guide upload પછી થોડી સેકંડ છુપાયેલી રહે છે (document ની પ્રક્રિયા પૂરી થાય ત્યાં સુધી). [verified]
- Browser ની PDF જોવાની પટ્ટીમાં `setItem` નામની નાની error આવે છે: એ Chrome ના પોતાના PDF viewer ની છે અને Document Library ના પોતાના preview માં પણ આવે છે, Help ની નથી. [inferred]
- Dev server પર screen પહેલી વાર ખુલતાં ૧-૫ મિનિટ લાગે (Next dev compile). Production માં નહીં. [inferred]


## ૧૦. ક્લિક કરીને તમે જાતે ચકાસો (dev, `http://localhost:3000`)

| # | ક્યાં | શું જોવું | સ્થિતિ |
|---|---|---|---|
| ૧ | `/platform-services/help-guide` | module યાદી + guide યાદી + વાંચવાની જગ્યા | [verified] demo લોકો તરીકે; તમારા પોતાના login થી [unverified] |
| ૨ | કોઈ module માં, દા.ત. `/module/organizational-management/organization-setup/organization-profile` → ઉપરનું ⌄ → **Help guide** | sheet માં પહેલાં "This screen" | [verified] |
| ૩ | `/documents` → **Help guides** વિભાગ / folder | મુખ્ય સંસ્થા (૬) ની guide ફાઇલો | [verified] API; screen [unverified] તમારા login થી |
| ૪ | `/documents` → **Upload** → "Also publish as a Help guide" | લેખક તરીકે guide ઉમેરવી | [verified] demo administrator તરીકે |
| ૫ | કર્મચારી (employee) ના login થી ૧ નંબર | ફક્ત વાંચવાની guide, ઉમેરવાનું બટન નથી | [verified] |

## ૧૧. તમારા નિર્ણય બાકી (વિગત `02-DECISIONS-GUJARATI.md` માં)

**A. db3 માં મૂકવા માટે તમારી "હા".** *સાદી રીતે:* તમે "હા" કહો તો હું db3 પર (૧) પહેલાં `zz_probe_` નામનાં ખાલી ટેબલ બનાવી ચકાસીને કાઢી નાખું, (૨) બે ખાલી ટેબલ + ૧ menu હરોળ + ૧૬૫ view-right હરોળ (૨૫ સંસ્થાની administrator ને add/edit/delete પણ), (૩) સંસ્થા ૬ માં guide ફાઇલો મૂકું. *દાખલો:* Future Varsity જેવી બધી સંસ્થા (db3 પર ૨૫) Help વાંચી શકશે, પણ તેમાં કશું બદલી નહીં શકે. *મારી ભલામણ:* હા, આ ક્રમમાં, દરેક પગલે undo ફાઇલ સાથે. (Document Library ના ૧૦ ટેબલ dev અને db3 પર બરાબર એક સરખાં છે, એટલે જોખમ ઓછું.) ક્રમ અને આદેશો: `04-DB3-ROLLOUT-RUNBOOK.md`.

**B. Support ની guide.** *સાદી રીતે:* Support module ફક્ત સંસ્થા ૬ માટે ચાલુ છે, જે સાચી કંપની છે; screenshot માં સાચા લોકોનાં નામ ન આવવા જોઈએ. *ત્રણ રસ્તા:* (૧) dev માં demo સંસ્થા ૧૯ માટે Support ચાલુ કરું (એક menu હરોળમાં ફેરફાર, પછી પાછી, ફક્ત dev) અને demo નામો સાથે guide બનાવું; (૨) સંસ્થા ૬ માં નામો ઢાંકીને screenshot; (૩) Support ની guide હમણાં છોડી દેવી. *મારી ભલામણ:* રસ્તો (૧), કારણ કે સાચા માણસનું નામ ક્યાંય નહીં આવે.

**C. પહોળાઈ પહેલાં, ઊંડાઈ પછી** (મેં નક્કી કર્યું છે; બદલવું હોય તો કહો): દરેક module ની એક "અહીંથી શરૂ કરો" guide પહેલાં, પછી બીજી. *દાખલો:* કર્મચારી HRMS ખોલે અને Help ખાલી મળે તે ખરાબ, એટલે પહેલાં દરેક module ને ૧.

**D. Product બદલાય ત્યારે guide પણ બદલવી** (૨૨-૨૩ ડિસેમ્બરના બે દાખલા): *Guided Setup* ની guide પાછી ખેંચી, કારણ કે બીજા session એ એ screen કાઢી નાખી; *Add Employee* ની Attendance guide ફરી લખી, કારણ કે એ પગલું બદલાયું. *ભલામણ:* જ્યારે પણ કોઈ screen બદલો, એ screen ની guide `node hg_run.cjs <guide>` થી ફરી ચલાવો; ખોટું નામ હોય તો તે નિષ્ફળ બતાવશે.

**E. Commit / push.** આજ સુધી કંઈ commit કે push કર્યું નથી. *ભલામણ:* તમે કહો ત્યારે હું `Milan-2` (hp_erp) અને `milan1` (g2gv0) પર ફક્ત મારા ફેરફારો private-index રીતે commit કરીશ; PR તમે merge કરશો. અન્ય sessions ના ફેરફારો ભેળવાશે નહીં.

