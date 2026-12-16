# Process builder: શું કર્યું, શું મળ્યું (સરળ ગુજરાતીમાં)

> **16 ડિસેમ્બર 2026નું live અંતિમ પરિણામ (ચકાસેલું):** db3 પર `zz_probe_` rehearsal પછી ચારેય migration એક પછી એક સફળ થઈ. Tenant 6નો જૂનો data dry run પછી migrate થયો: 3 process, 18 step, 15 edge, 1 version, 1 run, 5 run-step અને 5 task-link લખાયા; read-back difference 0 રહ્યો. ફરી applyમાં 0 નવા row આવ્યા. જૂના process/task row અને task 3686 અસ્પર્શિત રહ્યા. પાંચ school-year mismatch report થયા; D7 માટે restamp થયો નથી અને D8ના organisation 16ના ચાર task પણ અસ્પર્શિત છે. પુરાવો: `_evidence/db/live-migrations-20261216.txt`, `_evidence/db/live-legacy-{dry,apply,apply-again}-summary-20261216.json`, અને `D:/dev/pb-live-images/`ના before-images.

> **અંતિમ ચકાસણી, ૧૬ ડિસેમ્બર ૨૦૨૬.** S2 થી S5 સુધીના browser, API, backend અને design gates પૂર્ણ થયા છે. Live databaseનાં safeguards, ચાર migration અને tenant 6નો legacy-data move પણ પૂર્ણ અને ચકાસાયેલ છે; નીચે D7/D8 તથા બાકી business decisions સ્પષ્ટ લખ્યાં છે.

દરેક વાક્ય પાછળ એક ચિહ્ન છે: **ચકાસેલું** (મેં ચલાવીને જોયું), **કોડમાં વાંચેલું**, **અનુમાન**, **ચકાસ્યું નથી**.

## ૧. એક નજરમાં

- **પહેલાં:** "Process" ની બે અલગ સિસ્ટમ હતી, એકબીજા સાથે જોડાયેલી નહિ. Task પૂરું થાય તો process ને ખબર પડતી નહોતી, અને process માં step પૂરું કરો તો task પૂરું થતું નહોતું (ચકાસેલું: live પર એક ચાલુ process નું task ૫ ઑક્ટોબરથી એમ જ બાકી હતું).
- **હવે:** એક જ સિસ્ટમ. દરેક step એક સામાન્ય task છે, જે Task Management, My Tasks અને Task Calendar માં દેખાય છે. ત્યાં પૂરું કરો તો process આગળ વધે; process માં પૂરું કરો તો task પૂરું થાય (ચકાસેલું: અસલી back end પર, task સ્વિચ બંધ અને ચાલુ બંને સ્થિતિમાં).
- **તમારા જવાબ પ્રમાણે:** process એક સાથે બને, પણ દરેક step નું task તેના માણસને ત્યારે જ મળે જ્યારે આગળનું step પૂરું થાય (ચકાસેલું).
- **જૂનો ડેટા:** dev પર ચાર migration એક પછી એક ચલાવી, માળખું ચકાસી, rollback અને ફરી apply કર્યું. Live db3 પર `zz_probe_` rehearsal પછી એ જ ચાર migration એક પછી એક ચાલી; tenant 6નો dry run/apply/re-apply થયો અને જૂના row/task અસ્પર્શિત રહ્યા. પાંચ school-year mismatch report થયા; restamp થયો નથી.
- **ચકાસણી:** links બંધ 123/123 અને links ચાલુ 124/124 API checks, backend ProcessBuilder 464 tests/10,583 assertions, Unit/Process 24/127, Automation 250/1,944, અને browser journey 17/17 — console, page અને request errors શૂન્ય.
- **ચકાસ્યું નથી:** live સર્વર પર આ screen (deploy તમે કરશો), live પર cron/ઘડિયાળ, અસલી માણસો સાથે સમય માપવો.

## ૨. તમારા સવાલોના જવાબ: બંને જૂની સિસ્ટમ શું હતી

| તમારો સવાલ | જવાબ (ડેટાબેઝ અને કોડ જોઈને) |
|---|---|
| Platform Services → "Add process" નો હેતુ શું હતો? | લખેલી કાર્યપદ્ધતિ પેસ્ટ કરો, સિસ્ટમ તેને steps અને task માં ફેરવે. એક જ વાર બધા task એક સાથે બને. કોઈ ક્રમ નહિ, કોઈ "run" નહિ. (કોડમાં વાંચેલું) |
| Department → Process ટેબનો હેતુ? | department નો ફરી વાપરી શકાય એવો process ચિત્ર તરીકે દોરો, publish કરો (version બને), પછી "run" શરૂ કરો: steps એક પછી એક ચાલે. અસલી એન્જિન આ જ હતું. (કોડમાં વાંચેલું) |
| બંને વચ્ચે ફરક શું? | ફક્ત તે ક્યાં બનાવાય છે. બંને વચ્ચે ડેટા, API કે screen સમાન નહોતા. તમારી ધારણા ("department ના standard procedures, platform ના task assign કરવા") લગભગ સાચી છે, પણ platform વાળું ફક્ત task બનાવનાર હતું, department વાળું જ અસલી એન્જિન. (ચકાસેલું: ડેટાબેઝમાં બંનેનાં ટેબલ અલગ) |
| એક સિસ્ટમ કે બે? | દેખાવમાં બે, અંદરથી બે અલગ. **હવે એક જ.** |
| Process ના કેટલા પ્રકાર? | હવે ત્રણ બાબતો: **ક્યાંનો** (આખી સંસ્થા / એક module અને તેનો ભાગ / એક department), **group** (સિસ્ટમના અને તમે પોતે બનાવેલા), **સ્થિતિ** (draft, active, archived; અને template). |
| બનાવવું, સંભાળવું, assign, કરવું, track? | બનાવવું: ક્યાંનો + group + template પસંદ કરો. Steps: કોણ કરશે, ક્યારે સુધી, સૂચના. કરવું: My Tasks માંથી કે run ના પાનામાંથી, પરિણામ સરખું. Track: દરેક જગ્યાએ એક જ "step rail" અને "Waiting on <નામ>" ની લીટી. |
| Central અને decentralised? | Central: Platform Services માં બધા process. Decentralised: Department ના ટેબમાં અને દરેક module ના ટેબમાં **એ જ screen**, ફક્ત તેના પૂરતું. ડેટા એક જ. |

## ૩. શું ખોટું હતું (મુખ્ય સમસ્યાઓ, કુલ ૩૯ નોંધાઈ)

સંપૂર્ણ યાદી: `00-PROGRESS.md` §૪ (PB-01 થી PB-39). અહીં મુખ્ય:

1. **Task અને process એકબીજા સાથે જોડાયેલા નહોતા** (PB-07). ઉદાહરણ: task My Tasks માં પૂરું કરો, process ના step પર કશું ન બદલાય. (ચકાસેલું, પહેલાં અને પછી)
2. **Process થી બનેલા task કદાચ દેખાતા જ નહોતા** (PB-09). Task માં વર્ષ "૨૦૨૬" લખાતું, પણ સંસ્થાનું school year "૨૦૨૫" હોય તો My Tasks તે બતાવતું નહિ. (ચકાસેલું: અસલી screen પર 0 task દેખાયા)
3. **Module ની યાદી કોડમાં લખેલી હતી** (PB-02, PB-21): ૮ નામ, જ્યારે એપમાં ૧૦ module અને ૬૨ sub-module. યાદી બદલવી હોય તો ૬ ફાઇલમાં ફેરફાર.
4. **Group અને "Procedure" ની યાદી કોડમાં લખેલી** (PB-03, PB-04): નવું ઉમેરી શકાય નહિ. લખાણમાં છેલ્લે એક પૂર્ણવિરામ આવે તો તે step નું task બનતું જ નહિ, ચેતવણી પણ નહિ (PB-26).
5. **કોઈ પણ "View" અધિકારવાળો process બનાવી, publish કરી, delete કરી શકતો** (PB-10, PB-11). જૂના department ના સરનામાં પર તો ફક્ત login જોઈતું (PB-35, હવે બંધ).
6. **Process delete કરો તો તેના task અનાથ રહી જતા** (PB-12). Live પર સંસ્થા ૧૬ ના ૪ task આ રીતે બચેલા છે: તેમનો process નથી રહ્યો, પણ task હજી PENDING છે અને process બનાવનાર વ્યક્તિ (૪૮૦) ના નામે છે (૧૬ ડિસેમ્બરે માપેલું).
7. **Edit કરતી વખતે બીજાનું કામ ભૂંસાઈ જતું** (PB-20): છેલ્લો save જીતે. હવે જૂના પર save કરો તો "Somebody saved this process after you opened it" એમ કહીને રોકે છે.
8. **Process ની ઘટનાઓ નોંધાતી જ નહોતી** (PB-16), અને પછી નોંધાતી ઘટનામાં process નું નામ નહોતું (PB-38, મેં ઠીક કર્યું).
9. **જૂના process નો પાછો લેવાનો રસ્તો અસુરક્ષિત** (PB-39): migration પછી કોઈ run શરૂ કરે અને rollback કરે તો તે run નો process ભૂંસાઈ જાય. હવે rollback ના પાડે છે, કશું ભૂંસતું નથી.

## ૪. હવે કેવું છે

- **એક process = steps ની યાદી**, અને તેની સાથે: **ક્યાંનો** (આખી સંસ્થાનો, કોઈ module અને તેના ભાગનો, અથવા કોઈ department નો), **group** (સિસ્ટમના group, અથવા તમે પોતે બનાવેલો), અને **કોણ શરૂ કરી શકે** ("દરેક સભ્ય" અથવા "ફક્ત process બનાવનારા"; જૂના process માટે "દરેક", નવા માટે "ફક્ત બનાવનારા").
- **એક એન્જિન.** Process "ચલાવો" (run) એટલે દરેક step ક્રમમાં. દરેક step નું task તેના માણસને ત્યારે જ મળે જ્યારે આગળનું step પૂરું થાય (તમારો જવાબ). એકસાથે ચાલતા steps (સમાંતર) સાથે મળે, અને આગળ વધતાં પહેલાં બધી શાખા પૂરી થવી જોઈએ. જે version થી run શરૂ થયો તે જ version પર તે પૂરો થાય; પછી process બદલાય તો ચાલુ run પર અસર નહિ.
- **ત્રણ પાનાં** (Platform Services → "Process builder"): **હબ** (બધા process, શોધ, group, "New process"), **process નું પાનું** (ટેબ: Steps, Map, Runs, History) અને **run નું પાનું** ("Waiting on <નામ>, due <તારીખ>" અને steps ની હરોળ).
- **Department અને module ના ટેબમાં એ જ screen** તેના પૂરતું; અલગ નકલ નથી. Steps બદલવાનું એક જ જગ્યાએ (steps ની યાદી); "Map" ફક્ત ચિત્ર છે.
- **ક્યાં છે:** `/platform-services/add-process` (સરનામું એ જ રાખ્યું જેથી જૂના લિંક ચાલે). Launcher માં નામ હવે "Process builder".

## ૫. Task Management સાથે જોડાણ

- દરેક step જે માણસે કરવાનું છે તે **સામાન્ય task** છે (Task Management ના task ટેબલમાં એક હરોળ), અને તેની સાથે "આ task ફલાણા process ના step નું છે" એવી એક જોડણી. એટલે તે Task Management, **My Tasks** અને **Task Calendar** માં બીજા task ની જેમ દેખાય. **બીજી કોઈ task સિસ્ટમ બનાવી નથી.**
- **બંને તરફ:** My Tasks માં task પૂરું કરો → process નું step પૂરું થાય અને આગળનું step તેના માણસને મળે. Process ના પાનામાં step પૂરું કરો → task પૂરું થાય. (ચકાસેલું: અસલી back end પર, `TASK_LINKS_ENABLED` સ્વિચ બંધ અને ચાલુ બંને સ્થિતિમાં.)
- **સ્વિચ બંધ હોય તો?** કામ એમ જ ચાલે; ફક્ત task પર "Process: …" નું ચિહ્ન દેખાતું નથી.
- **Approval / Decision step:** તેમાં "હા/ના" જેવો નિર્ણય જોઈએ, એટલે My Tasks માંથી "પૂરું" કરવા જાઓ તો ના પાડે છે અને Process ના પાનાની લિંક આપે છે.
- **Task કોણે આપ્યું:** જેણે run શરૂ કર્યો તે. જેને મળ્યું તેને ઘંટડીમાં "નવું task" નું નોટિફિકેશન મળે; email/SMS કશું મોકલાતું નથી.
- **School year:** task માં સંસ્થાનું પોતાનું school year લખાય (કૅલેન્ડર વર્ષ નહિ), એટલે My Tasks માં દેખાય (PB-09 નો ઉકેલ).
- **Run રદ કરો:** તેના બાકી task "process સાથે બંધ" લખીને બંધ થાય. **Process ભૂંસો:** જેના run થયા હોય તે archive થાય, ભૂંસાય નહિ.

## ૬. Screen (પહેલી વાર જોનાર માટે)

- **પહેલી વાર ખુલે ત્યારે:** ખાલી યાદીને બદલે એક વાક્ય, એક મુખ્ય બટન ("New process") અને ત્રણ તૈયાર નમૂના. બીજું કશું નહિ.
- **Steps rail:** steps ની પાતળી હરોળ, સૌથી મહત્ત્વની વસ્તુ; યાદીમાં, run ના પાનામાં અને task પર એક જ રૂપ. રંગ ફક્ત અર્થ માટે: પૂરું, હમણાં, આગળ, અટકેલું. કોઈ નવો રંગ કે અક્ષર નથી (GTG ના જ).
- **જેનો વારો છે તેને:** "Waiting on you, due 18 Dec" અને તેના step પર "Your turn". બીજાને નામ દેખાય.
- **જે ફેરફાર ન કરી શકે તેને:** "View only" નું ચિહ્ન, અને બટન જ નથી; સમજૂતીનો કોઈ ફકરો નથી.
- **Publish:** જ્યારે publish કરવા જેવું કંઈ ન હોય ત્યારે શાંત; જ્યારે કંઈ બાકી હોય ત્યારે મુખ્ય બટન. કોઈ step પર "Nobody yet" હોય તો Publish કરતાં ખાનું ખૂલતું નથી, ઉપર યાદી દેખાય છે.
- **ઇતિહાસ:** "3 steps changed" જેવા શબ્દોમાં, અને "Restore this version" કહે છે કે શું થશે (steps working copy તરીકે પાછા આવે, કંઈ publish ન થાય, ચાલુ run ને અસર નહિ).
- **ચકાસ્યું:** અસલી Chromiumમાં hub, New process sheet, module/part/group પસંદગી, assignment અને due time, reorder, Save, Publish, Start a run, Paste a list preview અને view-only path ચલાવ્યાં. છેલ્લી journey 17/17 સફળ છે; પુરાવો `_evidence/browser/results-pass2-journeys.json` અને `D:/dev/pb-browser-2026-12-15/` માં છે.

## ૭. અધિકાર અને સુરક્ષા

- **નવી છુપી લીટી "Process builder"** (Roles & Permissions માં દેખાય) ફક્ત Administrator પાસે છે; View / Add / Edit / Delete અલગ અલગ. કોઈ module નું પોતાનું Platform Services પાનું ધરાવનાર ફક્ત **તે module** ના process; Department Management ધરાવનાર ફક્ત department ના.
- **ફક્ત જોવાનો અધિકાર** ધરાવનાર કંઈ લખી શકતો નથી (ટેસ્ટમાં બતાવ્યું). જે જોવાની રજા ન હોય તે "મળ્યું નથી" કહેવાય, "મનાઈ" નહિ, જેથી નંબર ખબર હોય તો પણ કશું જાણી ન શકાય. **બીજી સંસ્થાનો** માણસ કશું જ ન જુએ.
- **જૂના Department સરનામાં** (`department-processes…`) પર પણ હવે એ જ અધિકાર લાગે છે (પહેલાં ફક્ત login જોઈતું: PB-35). (ચકાસેલું: ૩૧ ટેસ્ટ, દરેક સરનામા અને દરેક માણસના પ્રકાર માટે, અને ૨૧ વખત જાણી જોઈને ખોટું કરીને ટેસ્ટ લાલ થાય છે તે જોયું.)
- **કોઈનું નામ/email/ફોન ઇતિહાસમાં લખાતા નથી**, ફક્ત id.

## ૮. જૂનો ડેટા અને ડેટાબેઝ

જૂનો data કાઢ્યો નથી. Devમાં scope columns, process runs scope, `process_groups` અને છુપાયેલી `Process builder` menu row માટેની ચાર migration લાગુ કરી, rollback/re-apply rehearsal પણ સફળ રહી. Live db3 પર પણ safeguards સાથે આ ચાર migration અને tenant 6નો legacy move પૂર્ણ થયો; બીજી applyમાં 0 નવા row આવ્યા. DB-CHANGELOGમાં આ કામ row 124 છે. D7ના પાંચ school-year-mismatch task restamp કરવાનો નિર્ણય અને D8ના organisation 16ના ચાર task અંગેનો નિર્ણય હજુ માલિકનો છે; બંનેમાં કોઈ ફેરફાર કર્યો નથી.

## ૯. બીજા કામ સાથે સંકલન

- **Workflows & Schedules:** તેમની કોઈ ફાઇલ મેં બદલી નથી. સીમા: તેઓ સ્વયંસંચાલિત કામ (કંઈ થાય તો સિસ્ટમ કરે); Process builder = માણસોનાં કામના steps. તેમને માટે બે વિનંતી તૈયાર છે (એક "Process શરૂ કરો" ક્રિયા, અને બે ઘટનાઓ trigger તરીકે): `REQUEST-TO-WORKFLOWS-SESSION.md`. **હજી મોકલી નથી.**
- **Audit Log:** ૧૬ પ્રકારની ઘટના `EventRecorder` થી નોંધાય; દરેકમાં process, run અને step નું નામ સાથે. તેમની catalogue માં વાક્ય બનવા માટે વિનંતી તૈયાર: `REQUEST-TO-AUDIT-LOG-SESSION.md`. **હજી મોકલી નથી.**
- **Communication:** કશું મોકલાતું નથી.
- **Roles & Permissions:** નવી લીટી તેમાં દેખાય અને save પછી જળવાય; role `RoleKey` થી જ સરખાવાય.
- **બીજા sessions (Field Settings, વગેરે):** તેમની ફાઇલ અડી નથી; port અને test સંસ્થાઓ અલગ (8050/3050, 99401/99402).

## ૧૦. કેવી રીતે ચકાસ્યું (કોણે શું કહ્યું)

"હું કહું છું" એ પુરાવો નથી; પુરાવો એ છે જે મારા કે તમારા સિવાય કોઈ બીજું સાબિત કરે. અહીં તે દરેક, અને કોણે શું કહ્યું:

| કોણ/શું સાબિત કરે | શું મળ્યું |
|---|---|
| **ડેટાબેઝ પોતે** (દરેક પગલા પછી સીધી SELECT) | કરારમાંથી લખેલી independent end-to-end: links બંધ 123/123 અને links ચાલુ 124/124, બંનેમાં failure 0. પુરાવો: `_evidence/e2e/pb-e2e-api-linksOFF-20261216.json` અને `...linksON-20261216.json`. |
| **ટેસ્ટ** | Back end: Process builder ના ૪૪૯ ટેસ્ટ (૧૦,૪૮૧ ચકાસણી), ૨૧ unit, અને જૂના task/calendar ના ટેસ્ટ જે બદલાયા નથી; Workflows ના ૨૧૮. Front end: ૩૯૧ અને ૧૮૯, eslint કશું કહેતું નથી, અને Process builder ની ફાઇલમાં type ની કોઈ ભૂલ નથી |
| **ટેસ્ટ ખરેખર નિષ્ફળ થઈ શકે છે?** | જાણી જોઈને કોડ ખોટો કરીને જોયું: એજન્ટોએ ૧૦૫ વખત, મેં પોતે બીજી ૬૫ વખત (દરેક track નો અંતિમ કોડ વાંચ્યા પછી). દરેક ખોટું ટેસ્ટે પકડ્યું. ૫ વખત પહેલી વાર ન પકડાયું: દરેકે ટેસ્ટમાં છિદ્ર બતાવ્યું, અને તે હવે પુરાયાં |
| **સ્વતંત્ર ગણતરી** | process ના નિયમો (એક શરૂઆત, દરેક step પહોંચાય, દરેક રસ્તો પૂરો થાય) અલગ સાધન (networkx) થી ૫,૨૦૦ અલગ-અલગ આકારો પર ચકાસ્યા: દરેકમાં સરખો જવાબ |
| **અસલી browser** | છેલ્લી full journey 17/17; console errors 0, page errors 0, failed requests 0. |
| **પહેલી વાર જોનાર** | એક અલગ વાચકને ફક્ત screenshot બતાવ્યા (કોડ કે સમજૂતી વગર) અને પૂછ્યું કે શું સમજાતું નથી; તેના જવાબ પ્રમાણે ૬ સુધારા કર્યા. **આ માણસ નથી, એક agent છે;** માણસો સાથે સમય માપવો હજી બાકી છે |
| **ત્રીજો, અજાણ્યો reviewer** | cold reviewએ import-create, Notify, numbering, import wording અને migration read-backની ખામીઓ બતાવી; S2-S4માં તે fixes ફરી ચકાસાયા. બાકી shared/design અને માલિકી નિર્ણયોને decisions fileમાં ખુલ્લા રાખ્યા છે. |
| **તમે પોતે** | `03-USER-GUIDE-GUJARATI.md` ના પગલાં પ્રમાણે |

## ૧૧. જે ચકાસ્યું નથી અથવા બાકી છે

હજી બાકી: D7 Scholar Cloneના પાંચ school-year-mismatch task restamp કરવા કે નહીં, D8 RK Fibergridના ચાર task સાથે શું કરવું, D14 task-link switch, D15 live scheduler, D16 બે requests મોકલવી, અને D18 department merge/delete policy. Live migration અને tenant 6 move પૂર્ણ છે; Firefox/Safari, screen reader, dark theme, live deployment અને અસલી માણસો સાથે સમય માપવો આ passમાં ચકાસ્યાં નથી.
