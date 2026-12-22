# Gujarati guide: updates after the 11 Dec 2026 live test (ભાગ F થી J ચકાસાઈ ગયા)

Written for: the owner, to paste into the Gujarati guide Claude Doc (https://claude.ai/artifact/HjwKoUoZamampPEs1xmEud) when the document connector is available again. Parts A to E of the guide are unchanged. Replace parts F, G, H, I and J of the guide with the text below, and add the extra problems at the end of part K. Screen, button and field names stay in English. Passwords are never written here.

---

## સૌથી પહેલા: એક મોટી ચેતવણી [KNOWN PROBLEM]

Employee જ્યારે Assessment **Submit** કરે, તે પછી **My Capability** અને **My Competency Assessment** બંને screen "This screen could not be shown" બતાવે છે (error: `toFixed is not a function`). એટલે:

1. Employee ની બાજુએ **My Capability** માં જે કંઈ ચકાસવું હોય તે Assessment Submit કરવા **પહેલાં** ચકાસી લો.
2. Submit પછી Employee માટે આ screens વાપરો: **Capability Progress** (https://g2gv0.vercel.app/module/talent-management/capability-progress), **My Learning**, **My Certifications**, **Development & Career Paths**.
3. Admin ની screens (Employee Profiles, Capability Dashboard, Capability Progress) બરાબર ચાલે છે.

---

## ભાગ F – Task assign કરવું અને પૂરું કરવું **[VERIFIED 11 Dec]**

### Step F1 – Admin: Assign Task

- **Account:** Admin
- **URL:** https://g2gv0.vercel.app/module/task-management/task-management-dashboard
- **Click:** ઉપર જમણે **Assign Task**
- **ભરો ("New Assignment" dialog):**

| Field | Value |
| --- | --- |
| Department * | Development |
| Job Role | Full Stack Developer |
| Assign To * | ફક્ત **Milan Baldaniya** પર tick (Scholar Clone અને Uma . saroj પર નહીં) |
| Observer * | Milan ને tick કર્યા પછી અહીં આપોઆપ **Rajesh Rafaliya** (supervisor) આવી જાય છે. તે button પર click કરો અને **Scholar Clone** પસંદ કરો |
| Task Title * | "From job role" માં `Write unit tests` લખો અને યાદીમાંથી **Write unit tests for delivered codes** પસંદ કરો (બીજા testing tasks પણ છે: Specify test cases…, Perform integration testing… વગેરે, કુલ 7) |
| Task Description | [TEST 10 Dec] Development task for Software Testing and Quality |
| Repeat | Once |
| Start date * | આજની તારીખ |
| Task priority * | Medium |

- **Click (Submit):** **Assign task**
- **અપેક્ષિત પરિણામ:** "Added successfully" અને task નંબર (દા.ત. #4967) બને. DB માં status PENDING.
- **ચકાસણી:** Employee તરીકે https://g2gv0.vercel.app/module/task-management/my-tasks ખોલો → tab **Today** → task દેખાય છે.
- **[KNOWN PROBLEM]** Submit પછી screen એક notification માટે `send-notification` call કરે છે જે 404 આપે છે. કોઈ message જતો નથી.

### Step F2 – Admin: Task ને competency સાથે જોડો (પુરાવો)

- **Account:** Admin · **URL:** Task Management Dashboard
- **Click:** list માં task શોધો (search box માં `Write unit tests for delivered`) → **View Write unit tests for delivered codes** → **Edit / Reassign** → **Capability & measurement** ખોલો.
- **ભરો:** "What finishing this task shows" માં **Add Software Testing and Quality** button દબાવો → તે જ box ની **Save** દબાવો (નીચેનું "Save changes" નહીં) → **Cancel** થી dialog બંધ કરો.
- **અપેક્ષિત પરિણામ:** "Competencies saved". Screen લખે છે: "It does not change anyone's level."
- **[KNOWN PROBLEM]** "What this task builds" માં catalogue task હોવા છતાં "A custom task has no catalogue entry…" લખે છે.

### Step F3 – Employee: Task પૂરું કરો

- **Account:** Employee · **URL:** https://g2gv0.vercel.app/module/task-management/my-tasks
- **Click:** tab **Today** → task પર click → ઉપર **PENDING** button → **COMPLETED** પસંદ કરો → **Remarks (required)** માં `[TEST 10 Dec] Unit tests written …` લખો → **Confirm**.
- **અપેક્ષિત પરિણામ:** "Task status updated successfully", status COMPLETED.

### Step F4 – Admin: Task Approve કરો

- **Account:** Admin · **URL:** Task Management Dashboard → tab **Approvals**
- **સાવચેતી:** આ યાદીમાં તમારા બીજા સાચા tasks પણ છે. ફક્ત **Approve Write unit tests for delivered codes** જ દબાવો.
- **અપેક્ષિત પરિણામ:** "Task approved." Evidence verified બને.
- **ચકાસણી:** Employee ની **Capability Progress** માં Software Testing and Quality નીચે "**1 verified task**" દેખાય છે.
- **મહત્વનું:** Task approve થવાથી **level બદલાતો નથી** (organisation નો rule બંધ છે, એને ચાલુ કરવાની કોઈ screen નથી).

---

## ભાગ G – Development Plan **[VERIFIED 11 Dec]**

- **Account:** Admin · **URL:** https://g2gv0.vercel.app/module/talent-management/development-and-career-paths
- **Click:** **Create development plan**
- **ભરો:** Plan name = `[TEST 10 Dec] Close the Software Testing and Quality gap`; Employee = Milan Baldaniya — Full Stack Developer; Approver = Scholar Clone; Start date = આજે; Due date = 2027-01-09; Competency = Software Testing and Quality; Objective = `Raise Software Testing and Quality from level 2 to at least level 3`; Key focus areas = `Unit testing, Test design, Defect reporting`.
- **Click (Save):** **Create plan** → "Development plan created successfully". Plan માં "Level when the plan was made 2, Level to reach 3" નોંધાય છે.
- **Approve:** list માં plan ની "Actions for …" → **View details** → **Approve** → "Plan approved".
- **Actions ઉમેરો:** View details → tab **Actions** → **Add action** → Title, Type (Milestone / Training / Mentoring / Project / Reading / Other), Due date, notes → **Add action**. અમે બે actions બનાવ્યા: Training = course પૂરો કરવો, Milestone = assessment પાસ કરવી.
- **Employee:** Development & Career Paths → plan → **View details** → tab **Actions** → action નું **Status** dropdown → **Completed**. Progress 0% → 50% → 100% થાય છે.
- **[KNOWN PROBLEM]** Plan નો progress હાથે tick કરવાથી જ ચાલે છે; course કે task પૂરો થવાથી આપોઆપ ટિક થતો નથી, અને plan બનાવવા/approve કરવાથી કોઈ event નોંધાતો નથી. Plan 100% Completed થઈ શકે છે, ભલે level ન વધ્યો હોય.

---

## ભાગ H – Employee: Course અને Quiz **[VERIFIED 11 Dec]**

- **Account:** Employee · **URL:** https://g2gv0.vercel.app/module/lms/learning/my-learning
- **Click:** course card **[TEST 10 Dec] Software Testing in Practice** → **Open lesson** (નવા tab માં link ખુલે) → **Mark as complete** → quiz page ખુલે (અથવા સીધું https://g2gv0.vercel.app/module/lms/learning/my-learning/quiz?course_id=211) → **Start quiz**.
- **જવાબો (સાચા):** Q1 Fast unit tests that check small pieces of code · Q2 To confirm that a change has not broken behaviour that already worked · Q3 Because lines can run during a test without any check that would catch a wrong result · Q4 Record it with steps to reproduce and tell the team now, including that you introduced it. (અમે Q4 ખોટો આપ્યો: 3 of 4 = 75%, pass mark 70%.)
- **Click (Submit):** quiz નું Submit.
- **અપેક્ષિત પરિણામ:** "Quiz passed. You scored 3 of 4 — 75%… **1 rating change is waiting for review before it takes effect.** Your certificate is now available." Course Completed 100%, assignment Completed.
- **ચકાસણી:** **My Certifications** (https://g2gv0.vercel.app/module/talent-management/my-certifications) માં "Course certificates" નીચે certificate અને **Download PDF**.
- **Admin Approve:** https://g2gv0.vercel.app/module/lms/assessments → **Rating proposals** → Milan ની લાઇન (Software Testing and Quality, "2 → 4") → **Approve** → "Rating 4 recorded".
- **[KNOWN PROBLEM – મહત્વનું]** આ Approve પછી પણ **level બદલાતો નથી** (Software Testing and Quality હજી Gap). કારણ: Builder થી બનેલા course ના mapping માં "level" હોતો નથી અને proposal competency ના સ્તરે બને છે, જે system વાપરતું નથી. "Update capability records when a learner passes" નું tick પણ તેથી કામ કરતું નથી.

---

## ભાગ I – Competency Assessment **[VERIFIED 11 Dec]**

- **Admin માટે assessment બનાવવો:** Screen પર "Generate" paid AI વાપરે છે. હાથે લખવાની કોઈ screen નથી, એટલે અમે developer તરીકે draft સીધું database માં એ જ ઢાંચામાં મૂક્યું (8 MCQ, દરેક capability item ના 2 પ્રશ્નો, કોઈ time limit નહીં). **દરેક item ના ઓછામાં ઓછા 2 પ્રશ્નો** જોઈએ, નહીંતર rating proposal બનતું નથી.
- **Admin Publish:** https://g2gv0.vercel.app/module/lms/assessments → **Assessment console** → test ની લાઇન **Review** → પ્રશ્નો અને સાચા જવાબ (લીલા) તપાસો → **Publish**. Product કહે છે: "1 previously published assessment(s) for this job role were superseded…".
- **Employee:** https://g2gv0.vercel.app/module/lms/learning/my-assessment → 8 પ્રશ્નોના જવાબ → **Submit assessment**. અમારા જવાબ: દરેક item નો પ્રશ્ન 1 સાચો, પ્રશ્ન 2 ખોટો (Reporting defect data item માં બંને સાચા) → 9 of 12 = 75%.
- **અપેક્ષિત પરિણામ:** "Assessment submitted and scored. Any rating it suggests is a proposal… your proficiency is not changed by submitting." 4 proposals.
- **[KNOWN PROBLEM]** જો જૂના test નો timer પૂરો થયેલો attempt હોય તો પહેલો Submit "time_expired" (422) થી નકારાય છે અને જવાબો સચવાતા નથી; બીજી વાર Submit કરો તો ચાલે છે.
- **[KNOWN PROBLEM – ગંભીર]** Submit પછી **My Capability** અને **My Competency Assessment** crash થાય છે (ઉપરની ચેતવણી).
- **Admin Approve (સૌથી મહત્વનું):** **Rating proposals** tab → Milan ની ચારેય લાઇન (Reporting defect data… 100% → 5, Specifying test cases… 67% → 3, Writing unit and integration tests… 67% → 3, Test design techniques… 67% → 3) પર **Approve**. દરેક વખતે "Rating N recorded for <item>".
- **અપેક્ષિત પરિણામ:** Software Testing and Quality **Met (3.4)**. Gap બંધ.

---

## ભાગ J – સુધારો ચકાસવો (11 Dec ના અસલ આંકડા)

| Screen | શું દેખાયું |
| --- | --- |
| Employee, https://g2gv0.vercel.app/module/talent-management/capability-progress | Software Testing and Quality "3.00 → 3.40 MET", "1 verified task", "Capability assessment, approved · Scholar Clone" ની 4 લાઇન (2→3, 2→3, 2→3, 2→5) |
| Admin, Employee Profiles (Viewing = Milan Baldaniya) | "3 of 5 required competencies met · 1 below target · 1 not confirmed"; Competency ratings માં 444 "Mandatory 3, 3.4, Met" |
| Admin, Capability Dashboard | Requirements met 19% → 25% (3 → 4 of 16); assessor/test થી ચકાસેલા ratings 63% → 70% |
| Admin, Capability Progress | improvements 4 → 8 |
| Development & Career Paths | Plan 100% Completed |
| [KNOWN PROBLEM] | Employee Profiles નું "Competency history" tab હજી ખાલી, "Latest assessment: No assessment yet", Dashboard નું "Assessments completed: No data yet", Career path "Not assessed for this role" |

---

## ભાગ K માં ઉમેરો (જાણીતી સમસ્યાઓ, 16 થી આગળ)

| # | શું થાય છે | અસર |
| --- | --- | --- |
| 16 | Assessment Submit પછી My Capability અને My Competency Assessment crash | ગંભીર |
| 17 | જૂના test નો expired attempt નવા test ના પહેલા Submit ને રોકે છે | મોટી |
| 18 | Quiz પાસ કર્યા પછી Approve કરેલું rating level વધારતું નથી પણ "Rating recorded" કહે છે | મોટી |
| 19 | Builder થી બનેલા course માં level સેટ થતો નથી, "Update capability records" tick કામ કરતું નથી | મોટી |
| 20 | Verified task થી level બદલાતો નથી, અને તે નિયમ બદલવાની screen નથી; Evidence profile પર દેખાતો નથી | મધ્યમ |
| 21 | Plan ના actions course/task સાથે જોડાયેલા નથી, plan નો કોઈ event નથી | મધ્યમ |
| 22 | Task assign માં Observer આપોઆપ supervisor થી ભરાય છે; `send-notification` 404 | મધ્યમ |
| 23 | Rating proposals ની યાદીમાં quiz અને test એકસરખા દેખાય છે, બીજા વ્યક્તિના જૂના proposals પણ છે | નાની |
| 24 | My Capability માં બે assigned course માંથી એક જ દેખાય છે | નાની |
