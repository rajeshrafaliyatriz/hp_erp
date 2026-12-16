# Process builder: જાતે ચકાસવાની સરળ માર્ગદર્શિકા

> **અંતિમ ચકાસણી, ૧૬ ડિસેમ્બર ૨૦૨૬.** આ માર્ગદર્શિકાના મુખ્ય પગલાં અસલી Chromium journeyમાં ચલાવ્યાં છે. Live deployment, Firefox/Safari અને screen reader અહીં ચકાસ્યાં નથી.

આ માર્ગદર્શિકા પ્રમાણે લગભગ ૩૦ મિનિટમાં તમે જાતે જોઈ શકશો કે process બને છે, ચાલે છે, અને તેનું દરેક step Task Management ના task સાથે બંને તરફ સરખું રહે છે.

## ૧. આ શું છે (એક વાક્યમાં)

Process builder એ જગ્યા છે જ્યાં તમે કોઈ કામ કેવી રીતે થાય છે તે **steps** માં લખો છો (કોણ કરશે, ક્યાં સુધી), પછી તેને **ચલાવો** (run) એટલે દરેક step તે માણસના My Tasks માં task બનીને આવે, એક પછી એક.

## ૨. ક્યાં ખોલવું (સરનામાં)

| શું | સરનામું |
|---|---|
| બધા process (મુખ્ય screen) | `/platform-services/add-process` |
| ફક્ત એક module ના process | `/platform-services/add-process?module=hrms` (બીજા: `organization`, `talent`, `lms`, `competency`, `task`, `crm`) |
| એક process (ટેબ: Steps, Map, Runs, History) | `/platform-services/add-process/<નંબર>` |
| એક run (ચાલુ થયેલો process) | `/platform-services/add-process/runs/<નંબર>` |
| My Tasks | `/module/task-management/my-tasks` |
| Department માં | Organization → Department Management → department ની હરોળમાં આંખ જેવું icon → **Process** ટેબ |

Launcher (Platform Services) માં આ tile નું નામ હવે **Process builder** છે (પહેલાં "Add process").

## ૩. પહેલાં તૈયારી

- **Administrator** તરીકે login કરો. નવો અધિકાર "Process builder" શરૂઆતમાં ફક્ત Administrator પાસે છે.
- એક બીજો કર્મચારી તૈયાર રાખો (તેના login થી My Tasks જોવાનું છે).
- બીજા role ને અધિકાર આપવો હોય તો: Roles & Permissions → Platform Services → **Process builder** (View / Add / Edit / Delete અલગ અલગ).

## ૪. આઠ કામ, એક પછી એક

### કામ ૧: નવો process બનાવો

1. `/platform-services/add-process` ખોલો. પહેલી વાર ખાલી હોય તો ત્રણ તૈયાર નમૂના (template) દેખાશે.
2. **New process** દબાવો.
3. **Name** માં નામ લખો (ઉદાહરણ: "નવા કર્મચારીનું onboarding").
4. **Where it belongs**: "One module" પસંદ કરો → **Module** માંથી (ઉદાહરણ: HRIT Management) → **Part of the module** માંથી એક ભાગ. આ યાદી એપના મેનુમાંથી જ આવે છે, કોડમાં લખેલી નથી.
5. **Group**: યાદીમાં તમારો group ન હોય તો **Create a group** → નામ લખો → **Create group**. તમારો નવો group બને છે અને તરત પસંદ થઈ જાય છે.
6. **Start from**: "A template" → એક template પસંદ કરો. (બીજા વિકલ્પ: "A blank process", "Paste a list", "A copy of one".)
7. **Create and edit steps** દબાવો.

*શું દેખાવું જોઈએ:* steps ની યાદી ખુલે છે; ઉપર process નું નામ, "Draft" ચિહ્ન, "In HRIT Management …" અને તમારો group. જે steps પર હજી કોઈ વ્યક્તિ નક્કી નથી તેના પર "Nobody yet", અને ઉપર "4 things to fix before you can publish" નામની યાદી, દરેક સામે "Go to step N".

### કામ ૨: કોણ કરશે અને ક્યાં સુધી

1. યાદીમાં કોઈ step પર ક્લિક કરો (બીજું step). બાજુમાં ખાનું ખુલે છે.
2. **Who does this step**: "A named person" → **Person** માંથી કર્મચારી પસંદ કરો. (બીજા વિકલ્પ: "Anyone with a role", "The person who starts the process", "Whoever did the step before", "The manager of the person it is about"; Department ના process માં "The head of the department" પણ.)
3. **Due after the step starts**: આંકડો લખો (ઉદાહરણ: 3) અને એકમ (hours / days) પસંદ કરો.
4. બંધ કરો. સ્ક્રીન પર step ઉપર કે નીચે ખસેડવા માટે દરેક step ની બાજુમાં **Move step up / down** બટન છે (ખેંચવાની જરૂર નથી).
5. **Save** દબાવો.

*શું દેખાવું જોઈએ:* step ની હરોળમાં તે કર્મચારીનું નામ અને "3 days" જેવું સમય.

### કામ ૩: Publish કરો

1. જ્યાં સુધી કોઈ step પર "Nobody yet" હોય, **Publish** દબાવતાં ખાનું ખુલતું નથી; ઉપર યાદી દેખાય છે કે કયા step ને કોણ કરશે તે નક્કી કરવાનું બાકી છે.
2. બધા step માટે વ્યક્તિ નક્કી કરો → **Save** → **Publish**.
3. ખાનામાં "Since version … / This will be the first version" અને શું બદલાયું તેની યાદી દેખાય છે. ફરી **Publish** દબાવો.

*શું દેખાવું જોઈએ:* "Published as version 1." અને નામ નીચે લીલું "Published" ચિહ્ન અને "Version 1". હવે "Publish" બટન શાંત (outline) રહે છે, કારણ કે publish કરવા જેવું કંઈ બાકી નથી; અને "Start a run" બટન દેખાય છે.

### કામ ૪: Run શરૂ કરો

1. **Start a run** દબાવો.
2. **What or who is it about?** માં લખો (ઉદાહરણ: "આશા વર્મા ૪ જાન્યુઆરીએ જોડાય છે"). ખાલી પણ ચાલે.
3. **Start** દબાવો.

*શું દેખાવું જોઈએ:* run નું પાનું ખુલે છે. ઉપર "Waiting on <નામ>, due <તારીખ>" અને steps ની હરોળ: પહેલું step "now", બાકીના "next" / "upcoming". **ફક્ત પહેલા step નું task બન્યું છે.** બાકીના steps નું task તેની આગળનું પૂરું થાય ત્યારે જ બનશે (આ તમારો જવાબ છે).

### કામ ૫: જેનો વારો છે તે My Tasks માં જુએ અને ત્યાં પૂરું કરે

1. તે કર્મચારી તરીકે login કરો → `/module/task-management/my-tasks`.
2. step નું નામ ધરાવતું task દેખાય છે (Task Calendar માં પણ તેની તારીખે). `TASK_LINKS_ENABLED` સ્વિચ ચાલુ હોય તો task નીચે "Process: <નામ> · step 1 of 4" લખેલું અને "From process: <નામ> · Open" ચિહ્ન પણ દેખાય (ચિહ્ન દબાવો તો run ખુલે). સ્વિચ બંધ હોય તો ચિહ્ન નથી દેખાતું, પણ બાકીનું બધું સરખું ચાલે છે.
3. task ખોલો → માથે status ના ચિહ્ન પર ક્લિક કરો → **Completed** → કારણ લખો → confirm કરો.
4. હવે Administrator તરીકે run નું પાનું ફરી ખોલો.

*શું દેખાવું જોઈએ:* પહેલું step "Done"; બીજા કર્મચારીને હવે નવું task મળ્યું છે અને તેને ઘંટડીમાં "નવું task" નું નોટિફિકેશન.

### કામ ૬: run ના પાનામાં પૂરું કરો, task પણ પૂરું થાય

1. run ના પાનામાં જે step "now" છે તેની બાજુમાં **Complete** (અથવા જો તે બીજાનું હોય તો **Complete for them**, કારણ લખવું પડશે) દબાવો → **Complete step**.
2. જેનું task હતું તેના My Tasks માં તે task હવે **Completed** દેખાય છે.

### કામ ૭: લખેલી યાદી પેસ્ટ કરો (જૂની "Procedure" ની જગ્યાએ)

1. New process → "Start from": **Paste a list** → **Paste a list** બટન.
2. એક લીટીમાં એક step લખો; છેલ્લે કૌંસમાં કોણ કરશે: `1. કરાર ફાઇલ કરો (HR)`. સહીના step માટે `[approval]`.
3. ઇરાદાપૂર્વક એક ખોટી લીટી પણ લખો (જેમ કે કોઈ વાક્ય જેની આગળ નંબર નથી).

*શું દેખાવું જોઈએ:* "N steps read, M lines not read"; જે લીટી વાંચી ન શકાઈ તેના પર "Line 2 “…”: …" એમ કારણ સાથે. **કશું સાચવાતું નથી** જ્યાં સુધી તમે **Open in the editor** ન દબાવો.

### કામ ૮: એ જ process Department અને module ના ટેબમાંથી

1. Organization → Department Management → department ની આંખ → **Process** ટેબ. તે department ના process અહીં એ જ screen માં દેખાય છે (અલગ રૂપ નથી).
2. **New process** દબાવતાં "Where it belongs" માં તે department પહેલેથી નક્કી છે.
3. module ના tab માટે `/platform-services/add-process?module=hrms`.

## ૫. કોને શું દેખાય

| વ્યક્તિ | શું દેખાય |
|---|---|
| Administrator, અથવા જેને "Process builder" નો અધિકાર છે | બધા process; New process, Save, Publish, Start |
| module નો અધિકાર ધરાવનાર | ફક્ત તે module ના process બનાવી/બદલી શકે |
| ફક્ત જોવાનો અધિકાર | બધું વાંચી શકે; "New process", "Save", "Publish" નથી; ઉપર "View only" |
| કર્મચારી જેના step નો વારો છે | તેનું task My Tasks માં; run નું પાનું ખોલી શકે |
| બીજી સંસ્થાનો માણસ | કશું જ નહિ (નંબર ખબર હોય તો પણ "not found") |

## ૬. જો કંઈ બરાબર ન લાગે

- "Publish" દબાતું નથી → ઉપરની યાદી વાંચો, કોઈ step પર વ્યક્તિ બાકી છે.
- task My Tasks માં નથી દેખાતું → તે step નો વારો હજી નથી આવ્યો (આગળનું step પૂરું થયું નથી), અથવા તે માણસ અલગ સંસ્થાનો છે.
- live પર "Due soon" ની ચેતવણી નથી આવતી → live પર cron (ઘડિયાળ) ચાલે છે કે નહિ તે મેં ચકાસ્યું નથી.

## ૭. જે મેં ચકાસ્યું નથી

- live સર્વર પર આ screen (deploy તમે કરશો); ફક્ત dev પર અસલી browser માં ચકાસ્યું.
- live પર cron/scheduler ચાલે છે કે નહિ.
- અસલી લોકો સાથે "પહેલી વાર વાપરનાર" નો સમય (હું ફક્ત screenshot જોઈને સમજનાર એક અલગ reader થી ચકાસી શક્યો; માણસો પાસે નહિ).
