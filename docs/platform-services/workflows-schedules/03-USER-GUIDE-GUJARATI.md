# Workflows અને Schedules: વાપરવાની માર્ગદર્શિકા (સરળ ગુજરાતીમાં)

> આ માર્ગદર્શિકા ૧૫ ડિસેમ્બર ૨૦૨૬ ના દિવસે સાચા બ્રાઉઝરમાં (Chromium, સાચા login સાથે) **ટેસ્ટ માટે બનાવેલી બે સંસ્થાઓમાં** ચલાવેલાં પગલાં પરથી લખી છે; એ સંસ્થાઓ હવે કાઢી નાખી છે. નીચેનાં નામ (દા.ત. **WF Dept A1**, "3 લોકો", તારીખો) એ ટેસ્ટનાં ઉદાહરણ છે: તમારી સંસ્થામાં તમારા પોતાના ડિપાર્ટમેન્ટ, લોકો અને તારીખો દેખાશે. **માલિકે આ પગલાં હજુ પોતે ચલાવીને ચકાસ્યાં નથી.** બટનનાં નામ સ્ક્રીન પર **અંગ્રેજીમાં** છે, એટલે અહીં પણ તે જ રાખ્યાં છે. "અપેક્ષિત પરિણામ" એ જ છે જે સ્ક્રીન પર ખરેખર દેખાયું. ગુજરાતી લખાણ મૂળ ગુજરાતી વાચકે વાંચ્યું નથી.

**ઘડિયાળ વિશે એક વાત પહેલાં:** Workflow તેના સમયે જાતે ચાલે તે માટે સર્વર પર ઘડિયાળ ચાલુ હોવી જોઈએ. ઉપર લાલ પટ્ટી **"The clock is not running"** લખે તો તેનો અર્થ આ સર્વરે છેલ્લી ૫ મિનિટમાં કોઈ ટિક કર્યો નથી; Workflow બની શકે છે, પણ તેના સમયે શરૂ થશે નહીં. સર્વર સંભાળનાર પાસે `04-LIVE-CLOCK-RUNBOOK.md` છે.

---

## ૧. પેજ ખોલો

1. લૉગિન કરો (Administrator તરીકે).
2. બ્રાઉઝરમાં ખોલો: **`/platform-services/workflow`** (અથવા Platform services → **Workflows**).
3. ઉપર ટેબ દેખાશે: **Workflows**, **Approvals**, **Run history**, **Sales automations**, **Sales runs**, **System jobs**.

**અપેક્ષિત પરિણામ:** **Workflows** ટેબ ખુલ્લું હોય; નીચે યાદી ("2 workflows" જેવું), **New workflow** બટન, અને ફિલ્ટર: **All / On / Paused / Drafts / Needs attention**.

સામાન્ય કર્મચારી (ફક્ત પોતાનું કામ) માટે: **`/platform-services/my-workflows`** ("My workflows"). આ પેજ ત્યારે જ કામ કરે જ્યારે Administrator એ Role and Permissions માં તમારા role ને આ right આપ્યો હોય.

---

## ૨. દર શુક્રવારે સાંજે ૪ વાગ્યે મારા માટે રિમાઇન્ડર બનાવો

1. **New workflow** દબાવો.
2. **"A reminder for me"** પસંદ કરો. (ફોર્મ ભરાયેલું ખુલે છે; હજુ કશું સેવ થયું નથી.)
3. **Name** માં લખો: `શુક્રવારનું રિપોર્ટ રિમાઇન્ડર` (અથવા કંઈ પણ).
4. નીચે જુઓ: **Who is it for?** = **Just me**; **When does it start?** = **On a schedule**; **How often?** = **Every week**; દિવસ **Friday**; સમય **4:00 PM**.
5. **Title** માં લખો: `રિપોર્ટ મોકલો`. (વૈકલ્પિક: **Message**.)
6. નીચે **Try it** માં જુઓ: **"This will run at:"** પછી આગળના પાંચ સમય.
7. **Save and switch on** દબાવો.

**અપેક્ષિત પરિણામ:** ફોર્મ બંધ થાય; ઉપર લીલી પટ્ટી **"Saved, and switched on."**; યાદીમાં નવી પંક્તિ, **On** ની નિશાની સાથે, લખાણ **"Every week on Friday at 4:00 PM (Asia/Kolkata), tell you."** અને **"Next run Fri 18 Dec 2026, 4:00 PM (Asia/Kolkata)"**.

**જો કંઈ ખૂટતું હોય:** **Try it** માં લખેલું આવશે કે શું ખૂટે છે (દા.ત. "Choose who this reaches."). **Save as draft** દબાવો તો અધૂરું પણ સચવાય છે (નામ આપવું જરૂરી); પછી **Drafts** ફિલ્ટરમાંથી ખોલી પૂરું કરી શકાય.

**એક જ વાર ચાલે એવું:** **How often?** માં **Once** પસંદ કરો અને તારીખ/સમય આપો. સમય વીતી ગયો હોય તો **Try it** માં લખાશે: *"This schedule has no time left in the future, so it would never run."*

---

## ૩. હમણાં જ ચલાવો (Run now) અને પરિણામ જુઓ

1. યાદીમાં તમારી પંક્તિમાં **Run now** દબાવો.
2. પંક્તિમાં થોડી વાર **Working…** પછી લખાશે: **"Started. It runs within a minute."**
3. **Run history** ટેબ ખોલો.

**અપેક્ષિત પરિણામ:** ઘડિયાળ ચાલુ હોય તો ૧ મિનિટમાં **Done**. પંક્તિ પર દબાવો: જમણી બાજુ વિગત ખુલે: *"તમે Run દબાવ્યું. … Created 3 tasks, due 17 Dec 2026. Told 1 person: …"* (કેટલાં કામ/લોકોને જાણ તે Workflow પર આધારિત). બંધ કરવા **Close** અથવા **Esc**. ઘડિયાળ ચાલુ ન હોય તો સ્થિતિ **"Waiting to start"** રહે અને લખાય **"It will start within a minute."**

ભૂલ આવે તો: સ્થિતિ **Needs attention**; વિગતમાં કારણ અને **Try again** બટન (વધુમાં વધુ ૫ વાર હાથે).

---

## ૪. રોકો, ફરી ચાલુ કરો, કાઢી નાખો

પંક્તિની જમણી બાજુ **…** ("More actions") દબાવો:

- **Edit**: જે સેવ કર્યું હતું તે ભરેલું ખુલે. **કોના માટે** વાળો વિકલ્પ હવે શબ્દોમાં દેખાય ("cannot be changed once it is made"). બદલીને **Save changes**.
- **Pause**: પહેલાં પૂછે, પછી સ્થિતિ **Paused**. ચાલતો રન રોકાતો નથી; નવા રન શરૂ નહીં થાય.
- **Start again** (Paused હોય ત્યારે): ફરી **On**. રોકાયેલા સમય દરમિયાન ચૂકેલા રન **ફરી ચાલતા નથી**.
- **Archive**: પૂછે: *"It stops for good and leaves the list. Its history stays. Runs that are waiting to start, and runs that are waiting for a later step, are cancelled."* **Archive** દબાવો: યાદીમાંથી ગાયબ; History માં રેકોર્ડ રહે.

**અધૂરા ફેરફાર સાથે બંધ કરો તો:** **Esc** દબાવતાં પૂછે **"Leave without saving?"**: **Cancel** (રહો) અથવા **Leave without saving**.

---

## ૫. ડિપાર્ટમેન્ટ માટે સાપ્તાહિક સમીક્ષા (દર સોમવારે)

1. **New workflow** → **"A weekly review for my department"**.
2. **Name** આપો: `Finance સમીક્ષા`.
3. **Choose a department…** માં ડિપાર્ટમેન્ટ પસંદ કરો (દા.ત. **WF Dept A1**). જ્યાં સુધી પસંદ ન કરો, ત્યાં સુધી લખેલું રહે: *"Choose the department first, then this shows what the workflow does."*
4. પસંદ કરતાં **"Reaches 3 people"** જેવું (કેટલા લોકોને કામ મળશે) અને આગળના પાંચ સમય દેખાશે.
5. **Save and switch on**.

**અપેક્ષિત પરિણામ:** યાદીમાં **For: Department: WF Dept A1**, **On**. **Run now** કરવાથી ડિપાર્ટમેન્ટના દરેકને કામ બને (દા.ત. "Created 3 tasks, due 17 Dec 2026").

*(ડિપાર્ટમેન્ટ/role/આખી સંસ્થા માટે બનાવવા Administrator કે યોગ્ય right જોઈએ; સામાન્ય કર્મચારીને ફક્ત **Just me** દેખાય.)*

---

## ૬. કંઈક બને ત્યારે આપમેળે (દા.ત. નવો કર્મચારી જોડાય)

1. **New workflow** → **"Welcome a new joiner"**.
2. **Name** આપો: `નવા જોડાનારનું સ્વાગત`.
3. નીચે વાક્ય જુઓ: *"When a new person joins, give everyone who is an HR manager a task, then tell their manager."*
4. **Save and switch on**.

**અપેક્ષિત પરિણામ:** યાદીમાં **On**. ઘડિયાળ ચાલુ હોય ત્યારે નવો કર્મચારી ઉમેરાય તો Run history માં રન દેખાય. આ Workflow હાથથી "Run now" થી ચાલતો નથી (કારણ કે તે બનાવથી શરૂ થાય છે); **Try it** માં નમૂનાનો બનાવ જોઈ શકાય.

---

## ૭. History જોવી

**Run history** ટેબ: નવું ઉપર; દરેક દિવસનું શીર્ષક (તમારી સંસ્થાના કૅલેન્ડર મુજબ). ફિલ્ટર: **All / Needs attention / Running and waiting / Done / Skipped**; **Workflow** પસંદ કરો; **Any time / Today / Last 7 days / Last 30 days**. કોઈ રન પર દબાવો: વિગત; **Esc** થી બંધ (કીબોર્ડ ફોકસ એ જ રન પર પાછું આવે).

---

## ૮. System jobs (ફક્ત Platform Services right વાળા માટે)

**System jobs** ટેબ: સર્વર જાતે ચલાવે તેવાં કામ (જેમ કે જૂની ફાઇલો સાફ કરવી). દરેકમાં છેલ્લો રન ("Last run: Done, 36 minutes ago") અને આગળનો સમય. **Switch off** (તમારી સંસ્થા માટે બંધ), **Edit schedule** (ફક્ત એવાં કામ માટે જે કલાકે-કલાકે ચાલે; દિવસમાં એક વાર ચાલતા કામનો સમય બદલી શકાતો નથી અને તે કારણ લખેલું દેખાય), **Run now**. કોઈ કામ **"Held: it will not start by itself."** દેખાય તો તેને ફક્ત સર્વર સંભાળનાર છૂટું કરી શકે.

---

## ૯. કંઈ ખોટું લાગે ત્યારે

| શું દેખાય | શું કરવું |
|---|---|
| લાલ પટ્ટી "The clock is not running" | સર્વર સંભાળનારને કહો (runbook). Workflow બને છે, પણ સમયે શરૂ નહીં થાય. |
| Workflow પર **Paused** અને "Needs attention" | સતત ૫ રન નિષ્ફળ જાય તો તે જાતે રોકાઈ જાય છે. કારણ સુધારી **Start again**. |
| "Your sign-in has run out. Sign in again; what you typed is kept." | ફરી લૉગિન કરો; ફોર્મમાં લખેલું સચવાયેલું રહે છે. |
| "Your role does not have access to this screen." | તમને આ કામનો right નથી; Administrator ને કહો. |
| તમારી સંસ્થા સિવાયનું કશું દેખાતું નથી | એ ઇરાદાપૂર્વક છે: બીજી સંસ્થાનું ક્યારેય દેખાતું નથી. |

**કશું ઈમેઇલ/SMS નથી જતું:** Workflow ફક્ત સ્ક્રીન પર સૂચના આપે છે અને કામ બનાવે છે.
