# Workflows અને Schedules: રિપોર્ટ (સરળ ગુજરાતીમાં)

> આ રિપોર્ટ ૧૫ ડિસેમ્બર ૨૦૨૬ ની સાંજ સુધીની અંતિમ સ્થિતિ મુજબ છે. ભાગના મથાળામાં "dev પર ચકાસેલું" લખ્યું હોય તો તેનો અર્થ: મેં તે dev ડેટાબેઝ પર ચલાવીને જોયું છે. **live પર મેં કશું ચલાવ્યું નથી** (ફક્ત વાંચ્યું છે). જે વાત મેં જાતે ચલાવીને જોઈ નથી તે "ચકાસેલું નથી" તરીકે લખી છે. ગુજરાતી લખાણ મૂળ ગુજરાતી વાચકે વાંચ્યું નથી.

---

## ભાગ ૧. શું "Schedule" એ "Workflow" નો જ ભાગ છે? (નિર્ણય અને સમજૂતી લખી છે)

### ટૂંકો જવાબ

**હા. Schedule અને Workflow એક જ કામના બે ભાગ છે.**

- **Workflow** = *શું કરવું* (ક્રિયાઓની યાદી).
- **Schedule** = *ક્યારે કરવું* (ઘડિયાળ).

બંને વગર કામ અધૂરું છે. ઘડિયાળ વાગે પણ શું કરવું તે ખબર ન હોય તો નકામું. અને "શું કરવું" ખબર હોય પણ "ક્યારે" ખબર ન હોય તો કોઈ હાથે શરૂ કરે ત્યાં સુધી કંઈ થાય નહીં.

### રોજિંદા જીવનનાં ઉદાહરણ

**૧. દૂધવાળો.** "દરરોજ સવારે ૭ વાગ્યે દૂધ આપવું."
૭ વાગ્યા = *Schedule* (ક્યારે). દૂધ આપવું = *Workflow* (શું). ૭ વાગ્યાનો સમય કહ્યા વગર દૂધવાળો ક્યારે આવે તે ખબર ન પડે. અને આપવા જેવું દૂધ જ ન હોય તો ૭ વાગ્યાનો કશો અર્થ નથી.

**૨. એલાર્મ ઘડિયાળ.** "સવારે ૬ વાગ્યે ઊઠો, ચા બનાવો, છાપું વાંચો." એલાર્મ = Schedule. ઊઠવું, ચા બનાવવી, છાપું વાંચવું = Workflow (ત્રણ પગલાં, ક્રમમાં).

**૩. ઓફિસમાં.** "દર સોમવારે સવારે ૧૦ વાગ્યે ડિપાર્ટમેન્ટના દરેકને આ અઠવાડિયાનું સ્ટેટસ ભરવાનું ટાસ્ક આપો, અને પછી મને જણાવો કે ટાસ્ક અપાઈ ગયાં."
"દર સોમવારે ૧૦ વાગ્યે" = Schedule. "ટાસ્ક આપો, પછી જણાવો" = Workflow. આ ઉદાહરણ તૈયાર *template* તરીકે સિસ્ટમમાં છે.

**૪. Schedule વગરનો Workflow.** "નવો કર્મચારી જોડાય ત્યારે HR ને ટાસ્ક આપો અને તેના મેનેજરને જણાવો."
અહીં ઘડિયાળ નથી. શરૂઆતનું કારણ છે *"કંઈક બન્યું"* (કર્મચારી જોડાયો). એટલે Workflow શરૂ થવાના **ત્રણ રસ્તા** છે:

| શરૂ કેવી રીતે થાય | ઉદાહરણ |
|---|---|
| **હાથથી** ("Run" દબાવો) | "આજે બધાને યાદ અપાવું" |
| **કંઈક બને ત્યારે** (event) | નવો કર્મચારી જોડાયો; કોઈનો કોર્સ બાકી છે |
| **સમય થાય ત્યારે** (schedule) | દર સોમવારે ૧૦ વાગ્યે; દર મહિનાની ૧ તારીખે |

એટલે Schedule એ Workflow ને શરૂ કરવાનો *એક રસ્તો* છે, કામથી સ્વતંત્ર અર્થવાળી અલગ વસ્તુ નથી.

**બીજાં સાધનો શું કરે છે?** મેં તેમનાં પોતાનાં દસ્તાવેજી પાનાં (એક સહાયક દ્વારા વંચાવીને, તેના અવતરણ સાથે) જોયાં: Power Automate, n8n અને Zapier માં schedule એ flow નું *trigger* છે; Airflow માં તે flow નો *ગુણધર્મ* છે; Temporal માં schedule એક *અલગ વસ્તુ* છે જેનું એકમાત્ર કામ workflow શરૂ કરવાનું છે. એટલે બધે schedule નું કામ "workflow શરૂ કરવું" જ છે. Salesforce અને ServiceNow ના પાના વાંચી શકાયાં નહીં, એટલે તેમના વિશે હું કશું કહેતો નથી. (ચકાસેલું નથી: આ અવતરણ મેં પોતે ફરી ખોલીને જોયાં નથી.) મારી રચના Temporal જેવી છે: ડેટાબેઝમાં schedule અલગ ટેબલ છે (શોધવામાં ઝડપી), પણ વપરાશકર્તાને તે એક જ "workflow" તરીકે દેખાય છે.

### આ સિસ્ટમમાં આજે શું સમસ્યા હતી (પુરાવા સાથે)

મેં dev અને live ડેટાબેઝ **ફક્ત વાંચીને** માપ્યાં (કશું બદલ્યા વગર), અને કોડ ખોલીને જોયો:

| શું જોયું | પરિણામ |
|---|---|
| જૂના "Schedules" મેનુમાં શું હતું? | સર્વરના **૨૫ સિસ્ટમ-કામ** (સફાઈ, ગણતરી વગેરે)ની યાદી. વપરાશકર્તા પોતાનું schedule બનાવી શકતો નહોતો |
| કેટલા કામના સમય બદલી શકાતા? | માત્ર **૨** |
| એક સમય-બદલાવ વાંચતું કોણ હતું? | `readiness.recompute` માટે live પર સેવ કરેલો સમય પડ્યો છે, પણ **કોઈ કોડ તેને વાંચતો જ નથી** (બટન દેખાતું, કશું કરતું નહીં) |
| ઘડિયાળ ચાલુ છે કે નહીં, એ કોઈ સ્ક્રીન કહેતી? | **ના.** dev માં ૨૪ કલાકમાં ૦ રન. live ના crontab માં ૯ ડિસેમ્બરે `schedule:run` ની લાઇન જ નહોતી |
| Workflow જેવી કેટલી જુદી રચનાઓ? | ઓછામાં ઓછી **૮** (approvals, Sales automations, Talent, Agentic, Leave, Competency, Department Process, Add Process) |
| "સમય થયો?" ની ગણતરી કેટલી જગ્યાએ? | લગભગ **૧૧** અલગ અલગ રીતે |
| કર્મચારી પોતાનું રિમાઇન્ડર બનાવી શકે? | **ના.** કોઈ રસ્તો જ નહોતો |

### અમે શું બનાવ્યું (એક વાક્યમાં)

**એક જ એન્જિન.** દરેક Workflow ને ત્રણમાંથી એક રીતે શરૂ કરી શકાય (હાથથી / કંઈક બને ત્યારે / સમય થાય ત્યારે), અને તેનો હિસાબ એક જ જગ્યાએ રહે: ક્યારે ચાલ્યું, કેમ ચાલ્યું, શું કર્યું, શું ખોટું થયું. સર્વરનાં સિસ્ટમ-કામની યાદી હવે એ જ પેજનું **System jobs** ટેબ પણ છે (ફક્ત Platform Services નો right ધરાવનાર માટે). જૂની "Schedules" લૉન્ચર-એન્ટ્રી અને તેનો હેડર-ટેક્સ્ટ **હજુ બદલ્યાં નથી** (ભાગ ૧૦).

### તમારા હાલના ડેટાનું શું થયું?

- જૂના approval chains, Sales automations, Talent/Leave/Competency ના જૂના માર્ગ, system jobs નાં સમય: **જેમના તેમ.** કશું ખસેડ્યું નથી, કશું ડિલીટ કર્યું નથી.
- ફક્ત **છ નવાં, ખાલી ટેબલ** ઉમેર્યાં (dev અને live બંને પર). live પર ઉમેરતાં પહેલાં નકલી (scratch) ટેબલ પર અખતરો કર્યો, અને પછી dev સાથે ક્ષેત્ર-દર-ક્ષેત્ર સરખામણી કરી: **૦ તફાવત**.

---

## ભાગ ૨. નવું આર્કિટેક્ચર (dev પર બનાવ્યું અને ચકાસ્યું; live પર ફક્ત ખાલી ટેબલ)

> **નોંધ:** આ સમજૂતી મેં બનાવ્યા **પછી** લખી છે, પહેલાં નહીં. માલિકે યોજના અને ડેટાબેઝ-મર્યાદા ૧૪ ડિસેમ્બરે મંજૂર કરી હતી.

- **છ નવાં ટેબલ** (`g2g_automation`, `_version`, `_schedule`, `_run`, `_run_step`, `_heartbeat`): dev અને live બંને પર એકસરખાં, live પર અત્યારે ખાલી.
- **એક એન્જિન** (`app/Domain/Automation`, ૫૦ ફાઇલ): Workflow નાં *વર્ઝન* બને છે; ચાલતો રન પોતાનું વર્ઝન પકડી રાખે છે, એટલે Workflow બદલાય તો ચાલુ રનને અસર થતી નથી.
- **ઘડિયાળ**: `php artisan automations:tick` દર મિનિટે ચાલે છે; દરેક સર્વર પોતાનો "ધબકારો" (heartbeat) લખે છે, એટલે ઘડિયાળ બંધ હોય તો સ્ક્રીન પર લાલ ચેતવણી દેખાય છે. બ્રાઉઝર ખુલ્લું હોવું જરૂરી નથી.
- **કોણ શું કરી શકે** (સર્વર નક્કી કરે છે, સ્ક્રીન નહીં): પાંચ વ્યાપ્તિ (scope): ફક્ત હું, મારી ટીમ, એક ડિપાર્ટમેન્ટ, એક role, આખી સંસ્થા. ૧૬ API રૂટ; દરેક ક્રિયા (જોવું, બનાવવું, બદલવું, કાઢવું) માટે અલગ right. બીજી સંસ્થાનું Workflow હંમેશાં "મળ્યું નહીં" કહે છે.
- **નવું મોડ્યુલ કેવી રીતે જોડાય**: એક provider ક્લાસ (કયા બનાવો, કઈ ક્રિયાઓ). નવું એન્જિન નહીં.

## ભાગ ૩. સમય કેવી રીતે સાચો રહે છે (dev પર ચકાસેલું)

- ટાઈમ-ઝોન સાથે "આગળનો સમય" એક જ ગણતરી-મશીન કાઢે છે; ડેલાઇટ-સેવિંગના દિવસો (ન્યૂ યોર્ક, લંડન, લોર્ડ હાવ) અને ૪૫ મિનિટવાળા ઝોન (કાઠમંડુ) સાથે.
- **ચકાસણી મારા સિવાય**: Python ની `dateutil` લાઇબ્રેરી સાથે ૯,૧૯૨ નિયમો સરખાવ્યા: **૦ તફાવત** (બે વાર, જુદા random બીજ સાથે).
- ચૂકી ગયેલો રન: ૬૦ મિનિટથી ઓછો મોડો હોય તો એક વાર ચાલે; વધુ મોડો હોય તો "ચૂક્યો" તરીકે નોંધાય. Workflow ચાલુ કરતાં ભૂતકાળ ફરી ચાલતો નથી.
- **મર્યાદા (ચકાસાયેલી)**: આ PC ની PHP નો time-zone ડેટા જૂનો (૨૦૨૩.૩) છે; કઝાખસ્તાન (Almaty) અને અસુન્સિયોન જેવા થોડા ઝોનમાં એક કલાકનો ફરક પડે. ભારત (Kolkata), ન્યૂ યોર્ક, લંડન, કાઠમંડુ, લોર્ડ હાવ, UTC સાચા છે. live સર્વરની PHP આવૃત્તિ **ચકાસી નથી**.

## ભાગ ૪. "એક જ વાર ચાલે" ની ખાતરી (dev પર ચકાસેલું)

- ડેટાબેઝની *unique key* (એક સમય/બનાવ/ક્લિક = એક જ રન) અને "claim" (પહેલો જ પકડે).
- **સાબિતી**: ૮ ઘડિયાળ એકસાથે, ૪૦ રન: દરેક રન **ફક્ત એક વાર** પૂરો થયો, કોઈને બે વાર સૂચના નહીં (૮/૮ તપાસ). ચાલતા રનની વચ્ચે પ્રક્રિયા કાપી નાખી: કામ **બરાબર એક વાર** થયું (૯/૯). બે વાર "Run now" દબાવ્યું: એક જ રન.

## ભાગ ૪અ. ઘડિયાળ ખરેખર જાતે ચાલે છે? (dev પર ચકાસેલું; live પર ચકાસ્યું નથી)

- પહેલાં મેં `automations:tick` આદેશ ટેસ્ટ-સ્ક્રિપ્ટથી ચલાવ્યો હતો. એ "ઘડિયાળ જાતે ચાલે છે" નો પુરાવો **નથી**. એટલે ૧૫ ડિસેમ્બરે બીજી રીતે ચકાસ્યું.
- Laravel નો પોતાનો `schedule:run` આદેશ **દર મિનિટે** ચલાવ્યો (૬ મિનિટ, IST ૧૩:૪૨ થી ૧૩:૪૭), `schedule:work` જે રીતે કરે તે જ રીતે. તે સમયે મારો વેબ સર્વર બંધ હતો, બ્રાઉઝર ખુલ્લું નહોતું, અને કોઈ ટેસ્ટ-સ્ક્રિપ્ટ Workflow ને અડતી નહોતી.
- IST ૧૩:૪૪ માટે એક-વારનું રિમાઇન્ડર બનાવ્યું હતું. તે **૧૩:૪૪ વાગ્યે જ** ચાલ્યું: ૧ રન (સફળ), ૧ સૂચના. બાકીની પાંચ મિનિટમાં કોઈ બીજો રન બન્યો નહીં. ૬ માંથી ૬ વખત કામ-નોંધ "ok" તરીકે બંધ થઈ, અને ઘડિયાળનો ધબકારો (heartbeat) ૬ વાર આગળ વધ્યો.
- **મર્યાદા:** સર્વરનાં ૨૯ કામમાંથી ફક્ત આ એક ચલાવ્યું. બાકીનાં (જેમ કે `communications:dispatch`, `reports:send-scheduled`) dev ના સહિયારા ડેટાબેઝ પર સંદેશા મોકલી શકે કે બીજા સત્રોનો ડેટા બદલી શકે, એટલે ન ચલાવ્યાં. `schedule:run` ને ઓપરેટિંગ સિસ્ટમ/cron એ શરૂ કરવું અને **live પર ચાલવું ચકાસ્યું નથી**. આ PC પર લૂપ બંધ થયા પછી કશું આપમેળે ચાલતું નથી.

## ભાગ ૪બ. કંઈ ખોટું થાય ત્યારે શું થાય? (dev પર ચકાસેલું)

મેં જાણી જોઈને એવો Workflow બનાવ્યો જે ન હોય એવા course માં લોકોને નોંધે. સાચા સર્વર અને સાચા ડેટાબેઝ પર ૨૪ માંથી ૨૪ તપાસ પાસ:
- રન **Failed** દેખાય (સફળ નહીં), અને કારણ સાદી ભાષામાં: *"That course does not exist in this organisation, so nobody was put on it."* યાદીમાં **Needs attention**, અને **Try again** બટન.
- **Try again** દબાવો તો એ જ રન ફરી કતારમાં જાય અને એ જ કારણથી ફરી નિષ્ફળ થાય; કંઈ બે વાર થતું નથી.
- સતત **૫ વાર** નિષ્ફળ જાય તો Workflow પોતે **Paused** થઈ જાય ("Paused after 5 failed runs in a row.").
- ભૂલ સુધારી **Start again** દબાવો તો પછીનો રન સફળ થાય અને "Needs attention" જતું રહે.
- બીજી સંસ્થાનો માણસ, કે જોવાનો હક ન હોય તેવો કર્મચારી, એ રન "મળ્યું નહીં" તરીકે જુએ છે.
- **એક ખામી મળી (WS-080):** ન હોય એવો course નંબર સેવ કરતી વખતે ચેતવણી આવતી નથી; ચાલતી વખતે ખબર પડે છે. સ્ક્રીનમાં course યાદીમાંથી જ પસંદ થાય છે, એટલે ફક્ત API વાપરનાર જ આ કરી શકે. મેં બદલ્યું નથી.

## ભાગ ૫. સ્ક્રીન અને વાપરવાની રીત (dev પર ચકાસેલું; પગલાં `03-USER-GUIDE-GUJARATI.md` માં)

- `/platform-services/workflow` પર છ ટેબ: **Workflows**, Approvals, **Run history**, Sales automations, Sales runs, **System jobs** (છેલ્લું ફક્ત Platform Services નો right ધરાવનારને).
- સામાન્ય કર્મચારી માટે `/platform-services/my-workflows` ("My workflows"): ફક્ત પોતાના રિમાઇન્ડર/કામ.
- બનાવવાનું ફોર્મ સાદી ભાષામાં: *કોના માટે? ક્યારે શરૂ? શરત? શું થવું જોઈએ? Try it* (આગળના પાંચ સમય તમારા ટાઈમ-ઝોનમાં બતાવે).
- **સાચા બ્રાઉઝરમાં ચકાસ્યું** (Chromium, સાચું login, સાચી ઘડિયાળ): ૧૪૪૦, ૧૦૨૪, ૩૯૦ px, ડાર્ક મોડ, ફક્ત કીબોર્ડ. કન્સોલમાં **૦ ભૂલ**, ૦ નિષ્ફળ API માંગ. બ્રાઉઝરે **ત્રણ** વાસ્તવિક ખામી પકડી જે કોડ વાંચવાથી ન દેખાઈ (ફોર્મમાં ખોટું accessibility ચિહ્ન; ડ્રોઅર બંધ કરતાં કીબોર્ડ ફોકસ ખોવાવું; સામાન્ય કર્મચારીને System jobs ટેબ દેખાવું); ત્રણેય સુધારી ફરી તપાસી.
- **સ્ક્રીન કોડ ત્રણ સ્વતંત્ર વાચકોએ વાંચ્યો**, ૪૮ મુદ્દા મળ્યા (૧૩ + ૧૭ + ૧૮), ત્રણ સુધારક ટ્રૅકે સુધાર્યા (પહેલાં ટેસ્ટ લખીને).
- **ડિઝાઇન skills:** Unslop નું ઑડિટ તૈયાર સ્ક્રીનો પર ચલાવ્યું (`_evidence/design/unslop-audit-2026-12-15.md`): મારી ફાઇલોમાં "slop" નું કોઈ ચિહ્ન નથી; ત્રણ નાના સુધારા સૂચવ્યા છે પણ **લાગુ કર્યા નથી** (skill માલિકની હા માંગે છે). **હજુ નથી થયું:** Unslop ની દિશા અને ૯ પાસ, impeccable, અને Vercel guidelines ના ઑડિટ. axe-core સાચા બ્રાઉઝરમાં ચલાવ્યું છે. કોઈ non-technical માણસે સ્ક્રીન વાપરી નથી. Team અને Role વ્યાપ્તિ બ્રાઉઝરમાં ચકાસી નથી.

## ભાગ ૬. મોડ્યુલ જોડાણ (આંશિક)

- **HR**: કર્મચારી જોડાય ત્યારે. **Competency**: skill-gap ને course ન હોય ત્યારે, certification પૂરું થવાનું હોય ત્યારે. **Learning**: assignment નો સમય નજીક, assessment પૂરું, course માં નોંધણી (ક્રિયા).
- છ તૈયાર નમૂના: મારું રિમાઇન્ડર, હું દોહરાવું તે કામ, ડિપાર્ટમેન્ટની સાપ્તાહિક સમીક્ષા, નવા જોડાનારનું સ્વાગત, skill-gap માટે course, course ની તારીખ વિશે મેનેજરને જાણ.
- Workflow ફક્ત **સ્ક્રીન પર સૂચના** આપે છે અને કામ બનાવે છે. **કોઈ ઇમેઇલ/SMS મોકલતું નથી.**
- **હજુ નથી થયું:** મોડ્યુલની પોતાની સ્ક્રીનમાં (Capability Intelligence, LMS, HR, Performance) Workflow પેનલ **જોડી નથી**; મોડ્યુલ-દૃશ્ય આજે ફક્ત `/platform-services/workflow?module=...` પર છે. Performance માટે provider નથી. CRM ની યાદી જોડી નથી.

## ભાગ ૭. જૂના કોડના દોષો અને ઉકેલ (આંશિક)

કુલ **૩૦ મુદ્દા** નોંધ્યા (૧ ગંભીર, ૮ ઊંચા, ૧૪ મધ્યમ, ૭ નીચા); દરેકમાં કારણ, ઉકેલ અને પુરાવો `00-PROGRESS.md` માં. સ્થિતિ: **૯ ઉકેલાયા**, ૨ સંભાળ્યા/નક્કી કર્યા, ૩ આંશિક ઉકેલાયા (WS-004, 011, 020), ૧ માં ફક્ત વિશ્લેષણ + audit નોંધ (WS-021), **૧૫ ખુલ્લા** (WS-025 સહિત).
- **કમિટ થયેલા સુધારા:** WS-011 (આંશિક: સંસ્થાએ "બંધ" કરેલું કામ હવે ચાલતું નથી; દિવસમાં એક વાર ચાલતા કામનો સમય બદલવાની ના), WS-012 ("Run now" રોકાયેલું/ચાલુ કામ ચલાવતું નથી, પોતાનું રેકોર્ડ બરાબર લખે), WS-022/023 (જે વિકલ્પ ઉત્પાદન પાળતું નથી તે સેવ થતો નથી; live ની ૩ chain માં ફક્ત સામાન્ય મૂલ્ય છે, એટલે એકેય નકારાશે નહીં: live માં વાંચીને ચકાસ્યું), WS-021 (અધૂરી chain હવે audit માં નોંધાય છે, વર્તન બદલ્યું નથી).
- **WS-025 (માલિકની હા: કડક નિયમ, ૧૫ ડિસેમ્બર રાત્રે):** approval chain લખવા માટે તે મોડ્યુલનો Add/Edit/Delete right જોઈએ. કોડ કમિટ થયો (`40b33d35`), ૭૯ ટેસ્ટ પાસ, તોડફોડ-ટેસ્ટ ૬/૬ પકડાયા. live અને dev બંને પર **બધા ૧૪ Administrator ને છ મોડ્યુલ પર Add/Edit/Delete ટિક આપી દીધી** (દરેકમાં ૮૪ પંક્તિ; પહેલાં-ની નકલ અને પાછા વળવાની રીત સાથે). **કોડ deploy થાય ત્યારે જ આ નિયમ live પર લાગુ થશે** (deploy માલિકનું પગલું); ત્યાં સુધી આજે ચાલતા કોડમાં છિદ્ર ખુલ્લું છે. ટિક પહેલેથી હોવાથી deploy પછી કોઈ Administrator નકારાશે નહીં.

## ભાગ ૮. ચકાસણી: કોણે સાબિત કર્યું, મારા સિવાય (dev પર; live પર કશું નહીં)

| શું | કોણ/શું નક્કી કરે છે | પરિણામ (૧૫ ડિસેમ્બર) |
|---|---|---|
| બેક-એન્ડ ટેસ્ટ | PHPUnit | **૬૫૦ ટેસ્ટ, ૨,૯૦૦ ચકાસણી**, બધા પાસ (બદલાયેલા ભાગો; આખો suite ચલાવ્યો નથી) |
| ટેસ્ટ મજબૂત છે? (બેક-એન્ડ) | mutation (દરેક સુરક્ષા એક-એક તોડી) | ૧૪ ડિસેમ્બર: ૫૮ તોડ; ૩ ખામી મળી (LC-2, RT-1, RT-2), ટેસ્ટ ઉમેર્યા પછી ૫૮/૫૮ પકડાયા. ૧૫ ડિસેમ્બર: વધુ **૧૬/૧૬** પકડાયા |
| ટેસ્ટ મજબૂત છે? (ફ્રન્ટ-એન્ડ) | mutation | ૬૬ તોડ: ૨ સમાન-અર્થવાળા બચ્યા, ૫ ખામી મળી અને ટેસ્ટ ઉમેર્યા; **૬૪/૬૪ પકડાયા** |
| સમયની ગણતરી | Python `dateutil` | ૯,૧૯૨ નિયમ, ૦ તફાવત |
| સાચું સર્વર + સાચો ડેટાબેઝ | HTTP + MariaDB | **૪૬/૪૬ + ૭/૭** (રિમાઇન્ડર ઘડિયાળના **આદેશથી** ચાલ્યું; ટેસ્ટ-સ્ક્રિપ્ટે તે આદેશ શરૂ કર્યો) |
| ભૂલનો માર્ગ | સાચું સર્વર | **૨૪/૨૪** (ભાગ ૪બ) |
| ઘડિયાળ જાતે (વેબ સર્વર/બ્રાઉઝર વગર) | Laravel નું `schedule:run` | ૬ મિનિટ, ૧ રન, ૧ સૂચના, ૬/૬ "ok" (ભાગ ૪અ; ફક્ત dev) |
| સમાંતર/કપાયેલી પ્રક્રિયા | ૮ ઘડિયાળ, kill | ૮/૮, ૯/૯ |
| ફ્રન્ટ-એન્ડ ટેસ્ટ | node ટેસ્ટ | **૧,૦૧૬ ટેસ્ટ**, બધા પાસ; type/lint/dead-control સ્વચ્છ |
| સાચું બ્રાઉઝર | Chromium + axe-core | ૦ કન્સોલ ભૂલ; ડાર્ક મોડમાં contrast સ્વચ્છ |
| ઠંડી સમીક્ષા | અલગ વાચક (ફક્ત વાંચે) | બે જોખમ અને ઘણી ખોટી/જૂની વાતો મળી; બધી તપાસીને સુધારી (`00-PROGRESS.md` ૧૪.૧) |

## ભાગ ૯. ઘડિયાળ live પર ચાલુ કરવાની રીત (પૂર્ણ દસ્તાવેજ; **live પર ચાલુ નથી**)

`04-LIVE-CLOCK-RUNBOOK.md`. live સર્વર પર `* * * * * php artisan schedule:run` ની cron લીટી જોઈએ. **સાબિતી ન મળે ત્યાં સુધી "live પર schedule ચાલે છે" એમ કહેવું નહીં** (live ની heartbeat ૨૪ કલાક જાતે આગળ વધે ત્યારે જ).

## ભાગ ૧૦. શું બાકી / શું ચકાસાયું નથી

1. **live પર:** ઘડિયાળ (cron) અને PHP time-zone આવૃત્તિ ("My workflows" મેનુ-પંક્તિ ૧૫ ડિસેમ્બર રાત્રે live પર લગાવી દીધી છે). live ની heartbeat ૨૪ કલાક જાતે આગળ વધે ત્યાં સુધી "live પર schedule ચાલે છે" એમ ન કહેવું. સર્વર સંભાળનાર પાસે `crontab -l`, `schedule:list` અને PHP time-zone આવૃત્તિ જોઈએ.
2. **મોડ્યુલની પોતાની સ્ક્રીનમાં પેનલ જોડવી** (Capability Intelligence, LMS, HR, Performance); Performance માટે provider; CRM ની યાદી.
3. **ડિઝાઇન skills:** Unslop નું ઑડિટ થઈ ગયું (ત્રણ નાના સુધારા માલિકની હા માટે બાકી); impeccable અને Vercel guidelines ના ઑડિટ તૈયાર સ્ક્રીન પર ચલાવવા બાકી.
4. જૂનું "Schedules" લૉન્ચર ઍન્ટ્રી અને તેનો હેડર-ટેક્સ્ટ (બીજા સત્રો જે ફાઇલ બદલે છે તેમાં છે; હજુ બદલ્યું નથી).
5. Team અને Role વ્યાપ્તિ સાચા બ્રાઉઝરમાં ચકાસવી.
6. જૂના એન્જિનોની "પહેલાં-પછી" સરખામણી, routes ની પહેલાં/પછી યાદી, અને આખો PHPUnit suite (ભાગોમાં).
7. કોઈ non-technical માણસે સ્ક્રીન વાપરવી; ગુજરાતી લખાણ મૂળ ગુજરાતી વાચકે વાંચવું; માલિકે `03-USER-GUIDE-GUJARATI.md` શબ્દશઃ ચલાવવી.
8. ખુલ્લી ખામીઓ: WS-001, 002, 003, 010, 016, 025, 030, 031, 040, 050, 060, 070, 078, 079, 080.

## ભાગ ૧૧. માલિક માટે આગળનાં પગલાં (નિર્ણય ફક્ત માલિક લઈ શકે)

**૧૫ ડિસેમ્બર રાત્રે માલિકે આપેલા જવાબ અને તેનું પરિણામ:**
- WS-025: "હા" (કડક નિયમ + ટિક): **થઈ ગયું** (ઉપર ભાગ ૭).
- System jobs માં લખવાનું: "ના" (વધુ કડક નહીં): **જેમનું તેમ.**
- Stage B (જૂના માર્ગ નવા એન્જિન પર): "હા": **યોજના પહેલાં.** ત્રણ વાચક-એજન્ટ કોડ વાંચે છે; પછી લેખિત યોજના, દરેક એન્જિન માટે "પહેલાં-પછી" સરખામણી, અને એક સમયે એક એન્જિન.
- live પર "My workflows" મેનુ-પંક્તિ: "હા": **live પર થઈ ગયું** (પહેલાં રિહર્સલ, પછી એક ફાઇલ; ૨૫ Administrator ને right).
- live ઘડિયાળ: "હા": **સર્વર સંભાળનાર માણસ જોઈએ.** live ના ડેટાબેઝમાં ફક્ત વાંચતાં દેખાયું કે ૧૫ ડિસેમ્બર ૦૭:૨૯ UTC એ હાથે `schedule:run` ચાલ્યું અને `automations:tick` **એક વાર "ok" ચાલ્યું**, પણ ત્યાર પછી કશું નહીં (cron લાઇન નથી).

**હજુ તમારા નિર્ણય માટે બાકી:**
1. `auto_decisions_enabled` (મેં બનાવેલી, ડિફોલ્ટ બંધ): રાખવી, નામ બદલવું કે કાઢવી? (ભલામણ: બંધ રાખવી.)
2. WS-021: જે approval chain સમજાય નહીં તેમાં request ને શું થવું જોઈએ? **આ ફક્ત ૭ જગ્યાએ લાગુ પડે છે** (ભરતી-ઑફર, ભરતી-માંગ, હાજરી સુધારણા, exit clearance, transfer, mapping review, task પૂર્ણ કરવું). **રજામાં આવું થતું નથી:** રજાની chain ન વંચાય તો તે રજાની પોતાની settings ની chain પર પાછી જાય છે (કોડમાં ચકાસ્યું). (ભલામણ: request ને અટકાવો અને Administrator ને જણાવો, approval વગર પસાર ન થવા દો.)
3. live સર્વરના માણસને runbook (`04-LIVE-CLOCK-RUNBOOK.md`) આપો અને `crontab -l` વગેરે પાછું મેળવો.
4. push અને deploy: hp_erp ની શાખા પર મારા commit push વગર છે (બીજા સત્રો જ્યારે શાખા push કરે ત્યારે સાથે જાય છે); g2gv0 નું `941a0194` (આખું ફ્રન્ટ-એન્ડ) **push થયું નથી**. મેં કશું push કર્યું નથી.
5. `03-USER-GUIDE-GUJARATI.md` ને શબ્દશઃ અનુસરી એક વાર જાતે ચલાવો.
6. નવી સંસ્થાઓના Administrator ને (live પર ૬૫ જોડી) આ છ મોડ્યુલની પંક્તિ જ નથી; તેમને chain લખવા દેવી હોય તો Role & Permissions માં right આપવો પડશે (મેં નવી પંક્તિ બનાવી નથી).

## ભાગ ૧૨. કઈ ફાઇલો બદલાઈ, જૂના કોડ સાથે સુસંગતતા, અને "ઉત્પાદન માટે તૈયાર?"

**નવી ફાઇલો (hp_erp):** `app/Domain/Automation/**` (એન્જિન), બે controller (`AutomationController`, `AutomationRunController`), એક આદેશ (`automations:tick`), છ ટેબલની migration અને "My workflows" મેનુ-પંક્તિની migration, `config/automation.php`, તેના ટેસ્ટ, અને `docs/platform-services/workflows-schedules/**`. **નવી ફાઇલો (g2gv0, કમિટ `941a0194`, push નહીં):** `components/domain/automation/**`, `lib/automation/**`, `lib/platform/{automations,scheduler,workflow-tabs}*`, `app/platform-services/workflow/**`, નવું `app/platform-services/my-workflows/page.tsx`.

**બદલેલી જૂની ફાઇલો (ફક્ત મારા ભાગ):** `routes/platform.php` (૧૬ નવા રૂટ), `routes/console.php` (ઘડિયાળની એક નોંધ), `config/platform_services.php`, `SchedulerController`, `WorkflowController`, `ApprovalEngine`, `ScheduleReader`, `SchedulerGuards`, `TaskRunLedger`, `TenantTaskSchedule`, `WorkflowChainSelector`, `RecomputeReadinessGates`, `EventCatalogue` (WS-011, 012, 021, 022, 023). g2gv0 માં: `app/platform-services/scheduler/page.tsx` પાતળું બનાવ્યું (System jobs દેખાડે).

**જૂના કોડ સાથે સુસંગતતા:**
- જૂના approval chains, Sales automations, Talent / Leave / Competency ના માર્ગ, system jobs નાં સમય: **જેમના તેમ** (ફક્ત ઉપરના સુધારા).
- જૂના ટેબ-id (`automations`, `approvals`, `runs`) એ જ રાખ્યા; `/platform-services/scheduler` હજુ ચાલે છે (System jobs દેખાડે).
- ડેટાબેઝ: ફક્ત **૬ નવાં ખાલી ટેબલ** (dev અને live). dev પર એક મેનુ-પંક્તિ (id 511). live પર કોઈ ડેટા બદલ્યો નથી.
- **ચકાસ્યું નથી:** જૂના એન્જિનોનું "પહેલાં-પછી" સરખામણી-પરીક્ષણ; routes ની પહેલાં/પછી યાદી.

**શું આ ઉત્પાદન (production) માટે તૈયાર છે? ના.** કારણો: (૧) live પર ઘડિયાળ આપમેળે ચાલતી નથી (એક વાર હાથે ચલાવતાં સારું ચાલ્યું, પણ cron નથી); (૨) મોડ્યુલની પોતાની સ્ક્રીનમાં પેનલ જોડી નથી; (૩) impeccable અને Vercel ડિઝાઇન-ઑડિટ તૈયાર સ્ક્રીન પર ચલાવ્યાં નથી (Unslop નું ઑડિટ ચલાવ્યું છે); (૪) WS-025 નો કોડ તૈયાર છે અને live ના ટિક આપી દીધા છે, પણ કોડ deploy થાય ત્યારે જ લાગુ થશે; બે નિર્ણય (`auto_decisions_enabled`, WS-021) માલિકના બાકી છે; (૫) મારા સિવાય કોઈએ સ્ક્રીન વાપરી નથી. **dev પર** એન્જિન, સ્ક્રીન અને ભૂલનો માર્ગ કામ કરે છે, અને તે મારા સિવાયની વસ્તુઓથી સાબિત થયું છે (સ્વતંત્ર ગણતરી, સમાંતર પ્રક્રિયા, કાપેલી પ્રક્રિયા, તોડફોડ-ટેસ્ટ, સાચું બ્રાઉઝર, સાચું scheduler લૂપ). **અંદાજે ૮૫ ટકા** કામ થયું છે.

## ભાગ ૧૩. ૧૫ ડિસેમ્બરની રાતનું કામ: મંજૂરી માંગતું step, "My approvals" પેજ અને જૂની મંજૂરીઓ (dev પર ચકાસેલું; live પર ફક્ત ડેટાબેઝની પંક્તિઓ અને "ફક્ત વાંચવાની" તપાસ)

> ભાગ ૧૦ થી ૧૨ માં જે "બાકી" લખ્યું હતું તેમાંથી આટલું હવે થઈ ગયું છે; બાકીનું નીચે છે. આ લખાણ મૂળ ગુજરાતી વાચકે વાંચ્યું નથી.

### ૧. તમારા જવાબો પ્રમાણે શું થયું

| તમે કહ્યું | શું થયું |
|---|---|
| Talent ના જૂના workflow ટેબલ: "kadi nakh table" | **કાઢી નાખ્યાં, dev અને live (db3) બંને પર.** પહેલાં નકલ (before-image), અલગ નકલ પર રિહર્સલ, અને પાછું લાવીને ચકાસણી (dev પર બરાબર સરખું નીકળ્યું). AI ની યાદીમાંની ત્રણ જગ્યા અને એક વણવપરાયેલ seeder પણ કાઢ્યાં. |
| live પર "My approvals" મેનુ-પંક્તિ: "haa" | **live પર થઈ ગઈ** (પંક્તિ 513, ૨૫ Administrator ને right). |
| કયા roles ને દરવાજો: "ok" (મારી ભલામણ) | **HR manager, department head, reporting manager ને View + Edit** આપ્યો: dev પર ૩૬ અને live પર ૫૫ પંક્તિ. પાછું લાવવાનો રસ્તો ચકાસ્યો છે. **પછીથી બનેલી નવી સંસ્થાઓના roles ને નથી.** |
| `auto_decisions_enabled` અને WS-021: "તું જ સૌથી સારો નિર્ણય લે" | મેં નક્કી કર્યું (નીચે ૨). |
| જૂના રસ્તાનાં pending કામ inbox માં ઉમેરો: "add kri e" | **ઉમેર્યાં** (નીચે ૩). |

### ૨. મેં જે બે નિર્ણય લીધા
- **આપમેળે approve/reject:** સ્વિચ બંધ હોય ત્યાં સુધી સ્ક્રીન આ બે વિકલ્પ બતાવતી જ નથી (જે કામ ન કરે તે બટન નથી). સ્વિચ ચાલુ કરો ત્યારે જ દેખાશે.
- **WS-021 (chain સમજાય નહીં ત્યારે):** પહેલાં request મંજૂરી વગર જ આગળ નીકળી જતી હતી. હવે એક **"Administrator check: the approval chain could not be read"** step આવે છે: Administrator મંજૂર કરે પછી જ આગળ. આ ફક્ત ૭ જગ્યાએ લાગુ પડે છે; રજા માટે અલગ સલામતી પહેલેથી હતી (રજાની settings chain).
- ચકાસણી: ૭ તોડફોડમાંથી ૭ ટેસ્ટમાં પકડાઈ.

### ૩. "My approvals" હવે એક જ જગ્યા
HR manager પેજ ખોલે તો ત્રણ વસ્તુ એક સાથે, સૌથી જૂની ઉપર:
1. **રજાની અરજી** (જૂનો રસ્તો): ફક્ત યાદી + **Open to decide** લિંક.
2. **ઑફર ની મંજૂરી** (જૂનો રસ્તો): ફક્ત યાદી + **Open to decide** લિંક.
3. **Workflow નો પ્રશ્ન** (નવો): અહીં જ **Approve / Reject** (કારણ સાથે).

**જૂના રસ્તાનું નક્કી કરવાનું કામ મેં બદલ્યું નથી** (સલામતી માટે: રજા કે ઑફર ના નિયમ જેમના તેમ). એટલે અહીંથી ફક્ત **દેખાય** છે, નક્કી ત્યાં જ થાય છે.
- **એક સાવચેતી મેં ઉમેરી:** રજા અને હાજરી-સુધારો **ફક્ત એને જ દેખાય** જેને રજાના પેજ પર પણ નક્કી કરવાનો હક હોય (role ને **approve_leave**, અરજી કરનાર તેના Team/Department/Organization માં હોય, અને અરજી તેની પોતાની ન હોય). નહીંતર લિંક દબાવતાં "નથી મળ્યું" આવત. આ નિયમ રજાના મોડ્યુલનો જ કોડ વાપરીને લીધો છે, નકલ કરીને નહીં, એટલે બંને સ્થળ સાથે જ બદલાશે.
- જૂની જગ્યાઓ વાંચી ન શકાય તો પેજ તૂટતું નથી: જે વાંચી શકાય તે બતાવે છે અને પીળી પટ્ટીમાં કહે છે કે "યાદી અધૂરી હોઈ શકે". ખાલી યાદી ત્યારે "Nothing is waiting for you" નથી કહેતી (એ ખોટું વચન થાય).
- વધુમાં: પેજ પર workflow નો પ્રશ્ન ક્યારેય ૨૦૦ ની મર્યાદામાંથી જૂની રજાના ઢગલાથી બહાર ધકેલાતો નથી.

### ૪. ચકાસણી: કોણે સાબિત કર્યું, મારા સિવાય
| શું | પરિણામ |
|---|---|
| નવા + જૂના પરીક્ષણો (Automation) | **૫૯૮ ટેસ્ટ લીલા**; સાથે Platform, Leave અને MariaDB 10.1 સલામતી-તપાસ: **૨૧૭ ટેસ્ટ લીલા** |
| તોડફોડ (હું જાણીજોઈને કોડ બગાડું અને ટેસ્ટ લાલ થવો જોઈએ) | **૧૯ માંથી ૧૯ પકડાઈ** (back end); **૬ માંથી ૬** (front end). દરેક ફાઇલ બાઇટ-બાઇટ પાછી મૂકી |
| સાચી સિસ્ટમ (સાચો server, સાચું ડેટાબેઝ, સાચું ઘડિયાળ-આદેશ, જૂના એન્જિનનો પોતાનો reminder) | **૪૪ માંથી ૪૪** |
| સાચું બ્રાઉઝર (Chromium) | HR manager નું આખું ચક્ર: ત્રણ વસ્તુ, કારણ વગર Reject ન થાય, કારણ સાથે Approve → પ્રશ્ન જાય → workflow આગળ ચાલીને પૂરો. ફોન-માપ (૩૯૦ px) પર આડું સ્ક્રોલ નથી, બટન ૪૦ px થી મોટાં. **Builder માં "Ask someone to approve" step**: ૯ માંથી ૯ (નવ ફોર્મ-તપાસ) |
| live નું ડેટાબેઝ (**ફક્ત વાંચીને**, MariaDB 10.1.48) | જોઈતાં બધાં ટેબલ અને કૉલમ છે; સાચા ડેટા પર યાદી ચાલે છે (સંસ્થા ૩: ૩૭ માંથી ૩૧ દેખાયાં; બાકીનાં ૬ એ Administrator ની પોતાની રજાઓ છે, જે તે નક્કી ન કરી શકે એટલે બરાબર નથી બતાવી) |

### ૫. મારી ભૂલો અને સુધારા (સાચું કહું છું)
- મારી સાચા-બ્રાઉઝરની પહેલી ટેસ્ટમાં ૪ તપાસ નામ કરતાં ઢીલી હતી (ખરેખર કશું ચકાસ્યા વગર "પાસ" કહેતી). મેં કડક તપાસ ફરી લખી અને ચલાવી; ઢીલા પરિણામો પર ભરોસો કર્યો નથી.
- Builder ની ટેસ્ટમાં ૩ ભૂલ મારી પોતાની ટેસ્ટની હતી, પ્રોડક્ટની નહીં (દા.ત. "કોઈ વિશે નથી એવા workflow માં Their manager ન દેખાય" એ સાચું વર્તન છે). દરેક પહેલો પ્રયત્ન પુરાવા તરીકે રાખ્યો છે.
- સફાઈ (cleanup) ની ક્રમ-ભૂલ: પહેલાં child પછી parent કાઢવું જોઈએ; ડેટાબેઝે જ મને રોક્યો. કશું અડધું નથી રહ્યું (સફાઈ એક transaction માં છે; પછી તપાસ્યું). સુધારીને ફરી કરી: **૪૮૯ ટેબલ તપાસ્યાં, ટેસ્ટ સંસ્થાની ૦ પંક્તિ બાકી.**
- બીજા સત્રનું Next server પહેલેથી ચાલતું હતું; મેં તેને બંધ ન કર્યું. મારા બ્રાઉઝરને તેના port પર ચલાવ્યું અને મારું Laravel server (8010) બંધ કર્યું.

### ૬. શું ચકાસ્યું નથી / બાકી
- Team અને Department scope નો નિયમ **બ્રાઉઝરમાં** નથી ચકાસ્યો (ટેસ્ટ અને સાચા ડેટા પર ફક્ત વાંચીને ચકાસ્યો છે).
- **Open to decide** દબાવ્યા પછી રજાના પેજ પર અરજી દેખાય છે કે નહીં તે જોયું નથી (પેજ ખુલે છે).
- બ્રાઉઝરમાં "Reject" અને "બે જણ સાથે નક્કી કરે" નું દૃશ્ય નથી જોયું (API અને સાચા ઘડિયાળથી ચકાસ્યું છે).
- ગુજરાતી લખાણ મૂળ ગુજરાતી વાચકે વાંચ્યું નથી; `03-USER-GUIDE-GUJARATI.md` (ભાગ ૧૦ અને ૧૧) તમે જાતે ચલાવીને ચકાસો.
- **કોડ deploy થયો નથી.** live ની ચાલુ application માં જૂનો inbox છે (અને કાઢેલા Talent ટેબલ વાળી AI યાદી પણ).
- બંને repository ના commit **push કર્યા નથી** (hp_erp `8b80608b`, `b3984420`; g2gv0 `bad4afdc`, `f4bf47c0`).

### ૭. તમારા નિર્ણય જોઈએ
1. મંજૂરીના પ્રશ્ન માટે **સમય-મર્યાદા** ("N દિવસમાં જવાબ ન મળે તો શું") બનાવવી? હમણાં નથી: પ્રશ્ન કાયમ રાહ જુએ છે.
2. **૭ સપ્ટેમ્બરથી પડેલાં રજાનાં ૩૮ જૂનાં pending steps** (dev અને live બંને પર ૩૮, ૨ સંસ્થામાં) નું શું કરવું? હું કશું બદલતો નથી.
3. **push અને deploy**, અને **live ઘડિયાળ** (સર્વર સંભાળનાર માણસ).
4. Stage B ના બાકી ટુકડા (Talent onboarding, ૭ ApprovalEngine બિંદુ, Agentic, Competency): દરેક પહેલાં હું યોજના બતાવીશ અને તમારો શબ્દ જોઈશ.

## ભાગ ૧૪. ૧૬ ડિસેમ્બર: Talent નું step (Stage B, S2) પૂરું, ચકાસેલું, push થયેલું અને તમે merge કરેલું (dev પર; live પર કશું deploy નથી)

> આ લખાણ મૂળ ગુજરાતી વાચકે વાંચ્યું નથી.

**શું બન્યું:** workflow માં નવું step **Start onboarding for the new hire**. નવો કર્મચારી offer સ્વીકારીને જોડાય ત્યારે તેની onboarding journey (૭ stage + ૧૫ કામ) આપમેળે બને. સાથે તૈયાર workflow **Start onboarding when someone is hired** (માર્ગદર્શિકા ભાગ ૧૨). **જૂનો રસ્તો (reactor) બંધ નથી કર્યો**, કારણ કે જેમણે આ workflow બનાવ્યો નથી તેમની સંસ્થાઓમાં onboarding બંધ થઈ જાત.

**એક સાચી ભૂલ મળી અને સુધારી (WS-082):** એક જ offer માટે બે જણ (જૂનો reactor અને નવું step, અથવા recruiter નું બટન) **એક જ ક્ષણે** આવે તો બંને journey બનાવી દેતા. સાચા database પર અલગ અલગ પ્રક્રિયાઓ (processes) એક સાથે ચલાવીને માપ્યું: **દરેક offer માટે ૬ જણ એક સાથે આવ્યા તો ૬ journey બની, અને ૮ માંથી ૮ offer માં આવું થયું.** ઘડિયાળમાં `events:react` (દર ૧૦ મિનિટે) અને `automations:tick` (દર મિનિટે) દર ૧૦ મી મિનિટે ભેગા થાય છે, એટલે આ શક્યતા વધી જાત. સુધારો: દરેક offer માટે તાળું (lock); પહેલાં તાળા વગર જોવું કે journey છે કે નહીં, ન હોય તો જ તાળું લઈને બનાવવું, અને તાળામાં ફરી ચકાસવું. **પછી: ૮ offer × ૬ જણ અને ૮ offer × ૮ જણ: કોઈ offer માં બે journey નહીં, કોઈને બે વાર "created" નહીં, કોઈ નિષ્ફળ નહીં.**

**ચકાસણી (મારા સિવાય):**
| શું | પરિણામ |
|---|---|
| જૂના reactor નું વર્તન પહેલાં લખી રાખ્યું (૩૨ ટેસ્ટ) | **જૂના કોડ પર પણ અને નવા કોડ પર પણ પાસ**; જૂના કોડની ૫૧ તોડફોડમાંથી ૫૧ પકડાઈ |
| Automation ના બધા ટેસ્ટ | **૬૨૭ ટેસ્ટ લીલા**; બાકીના (Platform, Leave, MariaDB 10.1 સલામતી, Talent) અંતિમ કોડ પર ફરી ચલાવ્યા: **૨૩૯ લીલા** (૧,૬૪૫ ચકાસણી) |
| તોડફોડ (નવા કોડ પર) | **૩૭ માંથી ૩૭ પકડાઈ** (QR-69 થી QR-105, તાળા માટેની ૧૧ સહિત; બીજા રનમાં મારી ભૂલથી ૭ અમાન્ય ગણાઈ હતી, ફરી ચલાવતાં ૭ માંથી ૭ પકડાઈ) |
| સાચી સિસ્ટમ (server, MariaDB, ઘડિયાળ, જૂનો reactor) | **૩૩ માંથી ૩૩** |
| સાચું બ્રાઉઝર | **૮ માંથી ૮** (ફોન-માપ સહિત) |

**મારી ભૂલો:** Python થી ફાઇલ ફેરવતાં એક ફાઇલના લીટીના અંત (CRLF) બદલાઈ ગયા (commit માં સાચા અંત મૂક્યા); બ્રાઉઝર-ટેસ્ટમાં મારા ત્રણ દોષ હતા (એક પેટર્ન ખોટું વાક્ય પકડતી, એક રાહ બહુ ઢીલી, એક ટેસ્ટનું નામ તેના કામથી મોટું) — બધા સુધાર્યા, દરેક પહેલો પ્રયત્ન પુરાવા તરીકે રાખ્યો છે.

**તમારા merge પછી પકડાયેલી મારી ભૂલ:** commit કરતી વખતે મારી પોતાની તોડફોડ-ચકાસણી (mutation) પાછળ ચાલતી હતી, એટલે એક ફાઇલમાં **તાળાનો સમય ૬૦ ને બદલે ૧૦ સેકન્ડ** (તોડફોડવાળી કિંમત) commit માં ચાલ્યો ગયો અને તમારા merge સાથે main માં પહોંચ્યો. કશું deploy થયું નથી એટલે નુકસાન થયું નથી. merge પછી commit થયેલી ફાઇલોને મારી સાફ ફાઇલો સાથે સરખાવી (૯૩ back-end + ૧૬૨ front-end ફાઇલ): **ફક્ત આ એક જ ફાઇલ ખોટી હતી.** એક લીટીનો સુધારો નવા pull request માં છે. નિયમ હવેથી: મારી તોડફોડ-ચકાસણી ચાલતી હોય ત્યારે commit નહીં, અને દરેક commit પછી સરખામણી.

**live (db3) માટે એક ચેતવણી:** deploy પછી live પર સીધું `php artisan migrate` ન ચલાવશો. main માં ૪ migration એવી છે જે db3 પર નોંધાઈ નથી (આ કામની એકેય નથી): Enterprise Brain ની ૨, knowledge graph ની ૧ (સલામત: ટેબલ હોય તો કશું કરતી નથી) અને `drop_g2g_partners_table` (ટેબલ **કાઢી નાખે છે**; તમે રોકી રાખેલી). migration એક એક ફાઇલ `--path=` થી જ ચલાવવી.

**નવો finding (WS-081, નાનો):** drawer નો **Close** (X) ૩૯૦ px ફોન પર ફક્ત ૧૬ px નો છે; આખા product ના બધા drawer માં એક જ shared ભાગ છે, એટલે મેં બદલ્યો નથી; તમારો શબ્દ જોઈએ.

**જે નથી થયું:** આ તબક્કે **cold-review agent** ચલાવ્યો નથી (weekly limit બાકી ઓછી હતી); ગુજરાતી લખાણ ગુજરાતી વાચકે વાંચ્યું નથી; live પર deploy નથી.

**S3, S4, S5 (મેં નક્કી કર્યું, `STAGE-B-PLAN.md` ભાગ ૯):** ૭ ApprovalEngine બિંદુ પહેલેથી એ જ engine અને એ જ ટેબલ વાપરે છે જે નવું approval step વાપરે છે (એક યાદી તમે જોઈ શકો છો); Agentic બહારના executor ને steps સોંપે છે (approval નથી); Competency ની મંજૂરી live skill ના રેકોર્ડમાં લખાય છે જે ૩૭ ફાઇલ વાંચે છે. એટલે **કશું ખસેડ્યું નથી**; તમે હા કહો તો આ બંધ.
## ભાગ ૧૭. ૧૮ ડિસેમ્બર: Codex Card 0 — હાલની સ્થિતિ

- `hp_erp` branch `Milan-2` અને `g2gv0` branch `milan1`ના Workflows paths clean છે. બીજા sessionsના files મેં touch કર્યા નથી. [ચકાસેલું]
- PR `#656` **MERGED** છે અને `origin/main`માં `LOCK_SECONDS = 60` છે. [ચકાસેલું]
- PHP wrapperથી automation tests **627/627** અને S2 tests **61/61** પાસ થયા. Frontend automation tests પણ **977/977** પાસ થયા. [ચકાસેલું]
- MariaDB/Platform suiteમાં unrelated Field Settings test red છે: configમાં 26 records છે, જૂની test 15 અપેક્ષે છે. તેથી Card 0 હજી **NOT DONE** છે. [ચકાસેલું]
- ઉદાહરણ: જેમ `Field Settings`માં જૂની test 15 tables કહે છે પણ હાલનું config 26 tables આપે છે, તેમ આ red Workflows bug નથી. [source વાંચેલું]

મારે તમારી પાસે બે વાત confirm કરવી છે:

1. PR `#656` merge થયેલું છે — શું તમે પણ આ સ્થિતિ confirm કરો છો? મારી ભલામણ: તેને ફરી ન ખોલીએ.
2. 16 December પછી કોઈ નવી business decision છે? ઉદાહરણ તરીકે approval deadline, live clock cadence અથવા જૂના Leave approvals વિશે. મારી ભલામણ: નવી વાત હોય તો પહેલાં અહીં લખી દો; પછી જ Card 1 શરૂ કરું.

## ભાગ ૧૮. ૧૮ ડિસેમ્બર: Card 1 triage recheck

મેં ત્રણ findings ફરી read-only ચેક કર્યા અને પુરાવો `_evidence/codex/card1-recheck-20261218.md` માં રાખ્યો છે.

- **WS-050 — A:** `POST /events/replay` હજુ `view` gateની અંદર છે, એટલે આ નાનું code fix છે. Recommendation: પહેલાં view-only user માટે 403 failing test, પછી edit/admin gate અને comment સુધારો.
- **WS-083 — B:** engineમાં `everyMinute()` અને runbookમાં `* * * * *` છે, પણ અગાઉના live read-only પુરાવામાં clock 30 મિનિટે ચાલે છે. Recommendation: server person cronને દર મિનિટે કરે, જો 30-minute load decision જાણીને ન લેવાયો હોય.
- **WS-040 — C:** જૂનું “Process commit નથી” કહેવું હવે ખોટું છે; `bf28467d` commit મળી ગયો. Process Builderની files બીજી sessionની છે, એટલે હું તેને touch નહીં કરું. Card 8 હવે જૂના empty-log કારણે blocked નથી.

### Ownerના B decisions

1. **Live clock (WS-083):** cron દર મિનિટે કરવો? **Recommendation:** હા, `* * * * *`, જ્યાં સુધી 30-minute cadence જાણીને રાખેલી ન હોય. ઉદાહરણ: 09:15નું schedule હાલ 09:30એ વાગે છે; minute clock હોય તો લગભગ 09:15–09:16માં ચાલશે.
2. **Approval deadline:** કોઈ approver 3 દિવસ સુધી જવાબ ન આપે તો શું કરવું? **Recommendation:** `Overdue` દેખાડો અને managerને in-app notice આપો; automatic Approve/Reject ન કરો.
3. **WS-081 Close X:** 390px mobile પર Close Xનું clickable area 40px કરવું? **Recommendation:** હા, દેખાવ 16px જ રાખીને hit-area 40px કરવી; આ shared `Sheet` primitive છે.
4. **WS-002:** 6 Octoberથી રાહ જોતી 8 `documents` queue jobs માટે worker ચલાવવો કે obsolete માનીને remove કરવી? **Recommendation:** પહેલાં owner/Document Library person confirm કરે; confirmation વગર rows remove નહીં કરું.
5. **WS-078:** `readiness:recompute`નું `Run now` એક જ દિવસે ત્રણ વાર દબાય તો ત્રણ દિવસ ગણવા? **Recommendation:** એક calendar dayમાં એક જ pass ગણવો.
6. **Close/accept:** WS-001, WS-003, WS-004, WS-010, WS-016 અને WS-060ને current evidence પ્રમાણે closed-by-design ગણવા? **Recommendation:** live માટે close કરો; devની old historyને data change કર્યા વગર નોંધ તરીકે રાખો.
7. **WS-030:** GTM engineમાં duplicate-key સિવાયના `QueryException` rethrow કરતો નાનો fix કરવાની મંજૂરી? **Recommendation:** નહીં—Agentic CRM session owner અને તેની rules મુજબ જ.

## ભાગ ૧૯. ૧૮ ડિસેમ્બર: Card 2 — WS-050 પૂર્ણ

`POST /events/replay` હવે `edit` right વગર ચાલતો નથી. `view-only` userને **403** મળે છે અને `edit` ધરાવતો user controller સુધી પહોંચે છે; reactor replay હજુ **422**થી સુરક્ષિત રીતે reject થાય છે.

- Red-first test પહેલાં fail થયું: view-onlyને 403ની જગ્યાએ 422 મળ્યું.
- Fix પછી targeted result: **OK (1 test, 7 assertions)**.
- Neighbour route tests: **OK (5 tests, 28 assertions)**.
- Mutation `QR-106`: `edit`ને પાછું `view` કરતાં test red થયું; **CAUGHT**, files byte-for-byte restore થઈ.
- Wider suiteમાં માત્ર બીજા sessionનું known Field Settings red છે: **240 tests, 1644 assertions, 1 failure** — જૂની test 15 માંગે છે, હાલનું shared config 27 આપે છે. મેં તે files touch નથી કરી.

નાનું ઉદાહરણ: જેમ `view-only` employeeને `Replay` button દેખાય તો પણ serverે POST રોકવો જોઈએ, તેમ હવે server 403 આપે છે; `edit` user આગળ જાય છે પણ `employee.hired` જેવા reactorને controller 422થી રોકે છે.

આ cardમાં live DB, migration, deploy, browser અથવા બીજા sessionનું કામ બદલ્યું નથી. હવે આગળનું A finding **WS-079a** છે; તે અલગ cardમાં થશે.

## ભાગ ૨૦. ૧૮ ડિસેમ્બર: Card 2 — WS-079a પૂર્ણ

`SchedulerController::save()`માં હવે `disabled` field requestમાં હોય ત્યારે જ બદલાય છે. એટલે કોઈ admin taskને off કર્યા પછી માત્ર `schedule` save કરે તો task ફરી on નહીં થાય.

- Red-first test: પહેલાં fail — `0` મળ્યું, `1` જોઈએ.
- Fix પછી targeted: **OK (1 test, 5 assertions)**.
- Scheduler neighbour tests: **OK (32 tests, 197 assertions)**.
- Mutation `QR-107`: guard કાઢતાં test red થયું; **CAUGHT**, file restore byte-for-byte થયું.

નાનું ઉદાહરણ: પહેલા `disabled: true`થી `readiness.recompute` off કર્યા પછી saveમાં `disabled` ન મોકલતાં તે પાછું on થતું. હવે omitted field એટલે જૂની સ્થિતિ જળવાય છે; નવી row માટે default `false` રહે છે.

WS-079b (`--tenant=abc`) અને WS-079c (બે `Run now` એકસાથે)ને મેં touch નથી કર્યા. હવે આગળનું A finding **WS-079c** છે.

## ભાગ ૨૧. ૧૮ ડિસેમ્બર: Card 2 — WS-079c પૂર્ણ

`Run now` માટે હવે દરેક organisation અને task માટે cache lock છે. એટલે એક જ task પર બે લોકો એકસાથે `Run now` દબાવે તો પહેલો run ચાલશે અને બીજાને plain 422 message મળશે; બીજી organisationનો એ જ task અલગ lockથી ચાલી શકે છે.

- Red-first test: old codeમાં expected 422ની જગ્યાએ **200** મળ્યું — `Tests: 1, Assertions: 5, Failures: 1`.
- Fix પછી refusal અને release tests: **OK (2 tests, 12 assertions)**.
- Scheduler neighbour tests: **OK (34 tests, 209 assertions)**.
- Mutation `QR-108`: lock guard કાઢતાં test red થયું; **CAUGHT**, files byte-for-byte restore થઈ.

નાનું ઉદાહરણ: Milan અને Asha બંને `Recompute readiness gates`નું `Run now` એક જ ક્ષણે દબાવે તો હવે બે readiness pass નહીં ચાલે; બીજાને “already running” કહેવામાં આવશે. `WS-079b`નું invalid `--tenant=abc` behavior હજી અલગ finding છે.

મારી નાની ભૂલ: testના પહેલા draftમાં artisan command key `readiness:recompute` રાખી હતી; સાચી catalogue key `readiness.recompute` કરીને red ફરી ચલાવ્યો. આ cardમાં migration, live DB, deploy, browser અથવા બીજા sessionનું file બદલ્યું નથી. હવે આગળનું A finding **WS-080** છે.

## ભાગ ૨૨. ૧૮ ડિસેમ્બર: Card 2 — WS-080 પૂર્ણ

હવે `lms.enrol` stepમાં પસંદ કરેલો course `preview` અને **Save and switch on** પહેલાં જ ચકાસાય છે. Course એ જ organisationનો હોવો જોઈએ અને deleted course માન્ય નથી.

- ખોટો અથવા બીજી organisationનો course હોય તો field પાસે સીધું વાક્ય આવે છે: *“That course does not exist in this organisation. Pick a course from the list.”*
- જૂનું run-time વાક્ય — *“That course does not exist in this organisation, so nobody was put on it.”* — બદલ્યું નથી; validation ચૂકી જાય તો પણ run સુરક્ષિત રહે છે.
- Red-first પછી targeted test **OK (2 tests, 6 assertions)** અને neighbour suite **OK (49 tests, 423 assertions)**.
- Mutation `QR-109`માં નવો course-check guard કાઢતાં બંને tests red થયા; **CAUGHT**. Full automation baseline **OK (629 tests, 2857 assertions)** અને files byte-for-byte restore થઈ.

નાનું ઉદાહરણ: organisation Aમાં course `987654321` નથી તો API callerને પણ workflow on નહીં કરી શકાય; organisation Bમાં એ જ નંબર હોય તો A માટે એ course માન્ય નહીં બને.

આ cardમાં migration, live DB, deploy, browser અથવા બીજા sessionનું file બદલ્યું નથી. WS-080 fixed છે; હવે A-class fixes પૂરા થયા અને આગળના cards/owner decisions બાકી છે.

## ભાગ ૨૩. ૧૮ ડિસેમ્બર: Card 3 — My approvals Unslop pass

My approvals screenમાં મોટો explanatory intro હતો. Desktop પર તે ત્રણ line અને phone પર પાંચ line જેટલો દેખાતો હતો, એટલે વ્યક્તિને સીધું pending કામ જોવા પહેલાં વધારે લખાણ વાંચવું પડતું હતું. મેં તેને ટૂંકું કર્યું:

**“Workflow questions are answered here; older requests open in their own screens”**

- પહેલાં strict test fail: `19 tests, 18 pass, 1 fail`.
- copy બદલ્યા પછી targeted screen suite: **19 tests, 19 pass, 0 fail**.
- પછી copyને ઇરાદાપૂર્વક અધૂરી કરીને test ફરી red થયું: **19 માંથી 18 pass, 1 fail**; સાચું copy પાછું મૂકીને ફરી **19/19 green**.
- Real Chromiumમાં 1440 અને 390 px પર list, empty state, `older_unavailable` notice અને reason ભરેલો decision — **8 માંથી 8 PASS**. axe sectionમાં 0 issue, overflow નહીં, console/request error નહીં.
- Relevant frontend suite: **996 tests, 996 pass, 0 fail**. ESLint 0. Dead-controls: **No dead controls. 2 files scanned.** Full TypeScriptમાં માત્ર બીજા sessionsના LeaveTypes, Intelligence Center અને Signalsના જૂના errors આવ્યા; મારા ચાર filesમાં error નથી.
- Unslop auditમાં એક જ finding મળ્યો અને fix કર્યો. Color, icons, spacing, type, layout, details, visuals, motion અને template માટે screenshot evidenceથી speculative change કર્યો નથી.

Evidence: `_evidence/codex/card3-unslop-20261218.md`, `_evidence/design/unslop-my-approvals-audit.md`, અને 16 before/after screenshots. DEV sentinel organisations cleanup પછી final scanમાં 490 tablesમાંથી **0** sentinel rows, tokens **0**, automations **0**, runs **0**.

નાનું ઉદાહરણ: પહેલાં employee ને “Everything that is waiting…” વાળો paragraph વાંચવો પડતો; હવે તે સીધું “My approvals” પછી કયા પ્રશ્નનો જવાબ અહીં આપવો અને જૂની request ક્યાં ખોલવી તે એક lineમાં સમજે છે. આ cardમાં behavior, rights અથવા API બદલ્યાં નથી.

## ભાગ 24. 18 ડિસેમ્બર: Card 4 — builder approval અને Talent stepનું Unslop કામ

આ cardમાં `New workflow` drawerના બે ભાગ ચકાસ્યા: approval stepનું **Who decides** અને Talentનું **Start onboarding for the new hire**.

- Screenshot અને source auditમાં એક નાની copy સમસ્યા મળી: દરેક ready-made workflow cardમાં `Suits: ... . Reaches: ... .` બે તૂટેલા label જેવા લાગતા હતા અને છેલ્લે અનાવશ્યક full stop હતો.
- તેને માત્ર builderમાં બદલીને `For ... · Reaches ...` કર્યું. ઉદાહરણ: `For HR and recruiters · Reaches the whole organisation`.
- Approvalનું **Who decides** બદલ્યું નથી. તે server સ્વીકારી શકે તેવા બે શબ્દો જ બતાવે છે: **A specific person** અને **Everyone with a role**.
- Talent stepમાં ભરવા માટે કોઈ parameter નથી: `fields: 0`. એટલે વ્યક્તિએ ખાલી form ભરવાની જરૂર નથી.

**ચકાસાયેલું:** પહેલાં strict test `17 tests, 16 pass, 1 fail`; fix પછી `17 tests, 17 pass, 0 fail`; ખોટો `Audience` mutant મૂકતાં ફરી `17 માંથી 16 pass, 1 fail`; restore પછી green. Builder neighbour suite `500/500` pass. Real Chromiumમાં 1440 અને 390 px પર approval અને Talent — કુલ 4/4 pass, axe `0`, overflow `false`, console/request errors `0`.

Cleanup પછી 490 tablesમાં sentinel rows `0`, tokens `0`, automations `0`, runs `0`. Live deploy કે migration કરવામાં આવ્યું નથી. સંપૂર્ણ evidence: `_evidence/codex/card4-unslop-20261218.md` અને `_evidence/design/unslop-builder-audit.md`.

નાનું ઉદાહરણ: Milan **New workflow** ખોલે, Talent card નીચે `For HR and recruiters · Reaches the whole organisation` વાંચે, card પસંદ કરે અને પછી stepમાં કંઈ ભર્યા વગર **Save and switch on** કરી શકે.

## ભાગ ૨૫. ૧૮ ડિસેમ્બર ૨૦૨૬: Card 6 — Web Interface Guidelines

**ચકાસેલું:** My approvals અને workflow builderના approval/Talent screenનું Card 6 audit થયું. `wfb-conditions` અને `wfb-step-0-when` error-focus targetsમાં keyboard focus માટે visible `focus-visible:ring-2` ring ઉમેરાઈ. પહેલાં strict test `39 માંથી 37 pass, 2 fail`; fix પછી `39 માંથી 39 pass`; એક ring કાઢતાં `39 માંથી 38 pass, 1 fail`; restore પછી ફરી `39 માંથી 39 pass`. Builder neighbour suite `500 માંથી 500 pass`.

Real Chromiumમાં My approvals desktop અને mobile બંને pass થયા (`2 pass, 0 fail`). Approval/Talent builder audit desktop અને mobile પર pass થયો (`4 pass, 0 fail`), scoped axe findings `0`, overflow `false`, અને browser console/page/request errors `0`. Shellના બે moderate findings `landmark-banner-is-top-level` અને `landmark-main-is-top-level` છે; તે shared shellના હોવાથી Card 6માં બદલાયા નથી.

નાનું ઉદાહરણ: **Save and switch on** વખતે validation error આવે તો focus હવે `wfb-conditions` અથવા `wfb-step-0-when` પર જાય છે અને keyboard userને ring દેખાય છે.

સંપૂર્ણ evidence: `_evidence/codex/card6-web-design-guidelines-20261218.md` અને `_evidence/design/web-guidelines-card6-audit.md`.

## ભાગ ૨૬. ૧૮ ડિસેમ્બર ૨૦૨૬: Card 5 — Impeccable audit

**ચકાસેલું:** My approvals અને workflow builderના approval/Talent screensનું Impeccable audit થયું. Local Impeccable launcher મળ્યો નહીં, એટલે audit degraded manual modeમાં થયું; છતાં source review અને real Chromium ચકાસણી થઈ. Empty My approvalsમાં પહેલાં `0 requests are waiting for you` અને પછી `Nothing is waiting for you.` બંને દેખાતા હતા. હવે redundant zero-count દૂર છે. Strict test પહેલાં `19 માંથી 18 pass, 1 fail`, fix પછી `19 માંથી 19 pass`, અને guard કાઢતાં ફરી `19 માંથી 18 pass, 1 fail` થયો.

Real Chromium setup `14 pass`, My approvals strict audit `5 pass`, desktop/mobile capture `2 pass`, અને builder approval/Talent `4 pass` રહ્યો. Section axeમાં finding `0`, mobile overflow `false`, અને builder drawer axe `0` મળ્યા. Shared shellના `landmark-banner-is-top-level` અને `landmark-main-is-top-level` findings record કર્યા છે; shell Card 5માં બદલ્યો નથી. Shared drawer Close Xનું WS-081 પણ Card 9c માટે જ છે.

નાનું ઉદાહરણ: કોઈ approval pending ન હોય ત્યારે હવે માત્ર **Nothing is waiting for you.** દેખાય છે; ખોટું `0 requests...` ફરીથી નથી દેખાતું.

સંપૂર્ણ evidence: `_evidence/codex/card5-impeccable-20261218.md` અને `_evidence/design/impeccable-card5-audit.md`.


## ભાગ ૨૭. ૨૧ ડિસેમ્બર ૨૦૨૬: Codex નું બાકી કામ Claude એ પૂરું કર્યું (module screens માં panel, Process ના બે પ્રસંગ, drawer નું Close)

> આ લખાણ મૂળ ગુજરાતી વાચકે વાંચ્યું નથી.

**પૃષ્ઠભૂમિ:** Codex નું Card ૦ થી ૬ ૧૮ ડિસેમ્બરે પૂરું થયું, પછી તેની મર્યાદા પૂરી થઈ. બાકીનું મેં પૂરું કર્યું. Codex ના ૪ સુધારા (replay ની પરવાનગી, `disabled` સાચવવું, Run now નું તાળું, course ની ચકાસણી) મેં કોડમાં જાતે વાંચ્યા: કોઈ ખામી મળી નથી.

**શું બન્યું:**
1. **Module ની પોતાની screen માં Workflows (Card 7):** Learning, HR, Capability Intelligence ના Dashboard માં નીચે, અને Talent > Performance માં નવો **Workflows** tab. એ જ panel, એ જ API, ફક્ત પોતાના module ના workflows. માર્ગદર્શિકા ભાગ ૧૮.
2. **Process ના બે પ્રસંગ (Card 8):** **A process is finished** અને **A process step needs attention**. ઉદાહરણ: "Employee onboarding" પૂરી થાય એટલે HR ને સૂચના. માર્ગદર્શિકા ભાગ ૧૯.
3. **Drawer નું Close (X) (WS-081):** દેખાવ એ જ, પણ ક્લિક કરવાની જગ્યા ૧૬ px ને બદલે ૪૦ px.

**ચકાસણી (મેં ચલાવી):**
| શું | પરિણામ |
|---|---|
| Automation ના બધા ટેસ્ટ | **૬૩૭ લીલા** (૨,૮૯૫ ચકાસણી) |
| Process ના પ્રસંગો ની તોડફોડ | **૫ માંથી ૫ પકડાઈ** |
| Module screens ના ટેસ્ટ | ૧૦ માંથી ૧૦; દરેક screen ની જોડ તોડી તો ટેસ્ટ લાલ થયો |
| આજુબાજુના ટેસ્ટ (Competency, Drawer) | ૧૧૫ અને ૫૨ લીલા |
| બાકીના (Platform, Leave, Talent, MariaDB 10.1) | **243 ટેસ્ટ, 1669 ચકાસણી) લીલા** |
| Routes | આ કામે ઉમેરેલો કોઈ route દરવાજા વગરનો નથી |

**જે નથી થયું, સીધું:**
- **સાચા બ્રાઉઝરમાં** આ ચાર screens અને ફોન પરનું drawer જોયું નથી. (Module ની screens મેનુ-પંક્તિ વગર sentinel સંસ્થામાં ખુલતી નથી.) તમે એક વાર જોઈ લો.
- **Performance માટે પ્રસંગો (triggers) નથી:** Performance વિભાગ કોઈ event લખતો જ નથી. Schedule વાળા અને "Run now" વાળા workflows ચાલે છે (દા.ત. દર સોમવારે "ટીમના goals જુઓ"). Triggers માટે Performance ના back end માં નવા events ઉમેરવા પડે: તમારા શબ્દ પછી.
- **"Start a process" step નથી:** builder માં process પસંદ કરવાની યાદી અને Process builder ની ફાઇલમાં નાનું wrapper જોઈએ. તમે કહો તો કરીશ.
- Cold review (નવા વાચક દ્વારા) નથી; ફક્ત મારી પોતાની સમીક્ષા.


## ભાગ ૨૮. ૨૧ ડિસેમ્બર ૨૦૨૬ (પછીથી): Performance નો પ્રસંગ, સ્વતંત્ર સમીક્ષા, અને dev database ની સમસ્યા

> આ લખાણ મૂળ ગુજરાતી વાચકે વાંચ્યું નથી.

**શું બન્યું:**
1. **Performance નો પ્રસંગ:** કોઈનો goal સાચવાય ત્યારે workflow શરૂ થાય (**A performance goal is saved**). Performance ના back end માં કશું બદલવું પડ્યું નથી, કારણ કે એ event પહેલેથી લખાતો હતો. માર્ગદર્શિકા ભાગ ૨૦.
2. **સ્વતંત્ર સમીક્ષા (cold review):** એક નવા વાચકે (કોઈ પૂર્વ જાણકારી વગર) કોડ વાંચ્યો. **ગંભીર (High) ખામી નથી મળી;** ૧૨ નાની-મધ્યમ મળી. ૪ મેં તપાસીને સુધારી:
   - Onboarding નું તાળું બીજા પાસે હોય તો step "નિષ્ફળ" થતું; હવે થોડી વાર પછી ફરી પ્રયત્ન કરે છે.
   - Approval નો પ્રશ્ન ખુલ્યા પછી સૂચના ન પહોંચે તો approver ને ક્યારેય ખબર ન પડતી; હવે બીજી વારે પહોંચે છે (એક જ વાર).
   - જેને workflows જોવાનો અધિકાર નથી તેને module screen પર ભૂલનું ખોખું અને "Try again" દેખાતું; હવે કશું દેખાતું જ નથી (માર્ગદર્શિકા ભાગ ૨૧).
   - Process ના પ્રસંગમાં કોડ જેવો "કારણ" શબ્દ દેખાતો; કાઢી નાખ્યો.
3. **બે જૂના ટેસ્ટ સુધાર્યા:** એક તારીખ બદલાતાં (૨૧ Dec પસાર થતાં) ફેલ થતો હતો, એક ૧૬-px વાળા જૂના drawer Close ની છૂટ રાખતો હતો.

**ચકાસણી (મેં ચલાવી):**
| શું | પરિણામ |
|---|---|
| Automation ના બધા ટેસ્ટ | **૬૪૪ લીલા** (૨,૯૩૬ ચકાસણી) |
| બાકીના (Platform, Leave, Talent, MariaDB 10.1) | **૨૫૦ લીલા** (૧,૬૮૮) |
| નવી તોડફોડ (Performance ૫, સમીક્ષાના સુધારા ૩) | **૮ માંથી ૮ પકડાઈ** |
| Front end ના automation ટેસ્ટ | **૧,૦૪૪ લીલા** |

**સમીક્ષામાં જે ખુલ્લું રહ્યું (નોંધ્યું, સુધાર્યું નથી):** recruiter ના "Start onboarding" બટન પર તાળું નથી (તેથી "એક offer ની એક journey" ફક્ત જૂના reactor અને workflow step માટે સાચું છે, બટન માટે નહીં); Scheduler નો દરવાજો કોઈ પણ module ની view-પરવાનગી ધરાવનારને બીજા module ના system jobs અડવા દે છે; બાકી નાની બાબતો રજિસ્ટરમાં (WS-088 થી WS-099).

**જે નથી થયું / મુશ્કેલી:**
- **Dev database ની disk ભરાઈ ગઈ છે** (બીજા યુઝરના કામ ૧૮ કલાકથી અટક્યા છે). એટલે સાચા બ્રાઉઝરમાં ચાર screens અને ફોન પરનું drawer જોઈ શકાયું નથી, અને ૨૩૧ sentinel પંક્તિઓ કાઢી શકાઈ નથી. Server વાળા વ્યક્તિએ disk ખાલી કરવી પડશે.
- **Performance screen મેનુમાં છુપાયેલી છે** (મેનુ-પંક્તિ ૪૯, dev અને live બંને પર status ૦): જ્યાં સુધી ચાલુ ન થાય ત્યાં સુધી યુઝર તેનો Workflows tab પણ ખોલી શકતા નથી.
- **"Start a process" નથી** (builder માં process પસંદ કરવાની યાદી + Process builder ની ફાઇલમાં wrapper જોઈએ), **WS-078 અને WS-030 નથી** (બીજા module નું તર્ક, તેમના ટેસ્ટ નથી અને database લખી શકાતું નથી). Cron (દર ૩૦ મિનિટ), queue jobs, deploy: કોડનું કામ નથી, તમારો અને server વ્યક્તિનો નિર્ણય.
