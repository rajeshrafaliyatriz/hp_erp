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

---

## ૧૦. કોઈની મંજૂરી માંગતું step બનાવો: **Ask someone to approve** (Administrator)

> આ પગલાં ૧૫ ડિસેમ્બર ૨૦૨૬ ની રાત્રે સાચા બ્રાઉઝરમાં (Chromium) ટેસ્ટ સંસ્થા **A** માં ચલાવ્યાં. બટન અને ફીલ્ડનાં નામ સ્ક્રીન પર **અંગ્રેજીમાં** છે. **માલિકે આ પગલાં હજુ પોતે ચલાવીને ચકાસ્યાં નથી.**

**ક્યારે વાપરવું:** Workflow ને અધવચ્ચે કોઈ વ્યક્તિની "હા/ના" જોઈએ. દા.ત. નવો કર્મચારી જોડાય ત્યારે તેના મેનેજર પાસે મંજૂરી માંગો; મંજૂરી મળે પછી જ આગળનું કામ થાય.

1. **`/platform-services/workflow`** ખોલો → **New workflow** → **Start from scratch**.
2. **Name** માં લખો: `નવા જોડાનારની મંજૂરી`. **Who is it for?** = **The whole organisation**.
3. **When does it start?** માં **Something happens** પસંદ કરો. **What has to happen?** (બટન **Choose what happens…**) દબાવી યાદીમાંથી **A new person joins** પસંદ કરો.
4. **What should happen?** નીચે **Add a step** દબાવો. યાદીમાં **Ask someone to approve** દેખાશે (નીચે લખ્યું હશે: *"Asks a person (or anyone holding a role) to approve or reject. The workflow waits for the answer, with no time limit, …"*). તે પસંદ કરો.
5. પાંચ ફીલ્ડ દેખાશે:
   - **Who decides** (ફરજિયાત): **Their manager**, **Their department head**, **A specific person**, **Everyone with a role**. **આ ચાર જ.** "Me", "The person it is about" કે કોઈ department અહીં નથી, કારણ કે કોઈ પોતાની મંજૂરી જાતે ન આપી શકે. **Everyone with a role** પસંદ કરો તો નીચે **Which role?** આવે (દા.ત. **HR manager**): તે role ધરાવનાર કોઈ પણ એક જણ નક્કી કરી શકે.
   - **What they are asked** (ફરજિયાત): `Approve the new joiner`.
   - **Details**: `Please look at the plan for {{subject_name}}.` ( `{{subject_name}}` ની જગ્યાએ ખરેખર નવા કર્મચારીનું નામ આવશે; બટન **The person's name** દબાવીને પણ મૂકી શકાય.)
   - **Remind them after (hours)**: `24` (૦ = યાદ ન કરાવવું; વધુમાં વધુ ૭૨૦). યાદ એટલે ફક્ત એક સૂચના (notice), ઈમેઇલ/SMS નહીં.
   - **A reason is needed to reject** (on/off): ચાલુ કરો તો "ના" કહેવા કારણ લખવું પડે.
6. **Who decides** પસંદ કરો: **Their manager**.
7. નીચે વાક્ય જુઓ: *"When a new person joins, ask their manager to approve."* (વાક્ય જાતે બદલાય છે; જૂનું **HR manager** વાક્ય રહી ન જાય.)
8. **Save and switch on**.

**અપેક્ષિત પરિણામ:** ફોર્મ બંધ થાય; યાદીમાં નવી પંક્તિ **On** સાથે, લખાણ *"When a new person joins, ask their manager to approve."*

**એક ધ્યાન રાખવાની વાત:** જો **When does it start?** માં **I press Run** પસંદ કરો તો Workflow કોઈ ચોક્કસ વ્યક્તિ વિશે નથી, એટલે **Their manager** અને **Their department head** દેખાતા નથી (ફક્ત **A specific person** અને **Everyone with a role**). આ ભૂલ નથી.

**ખબર રાખો:** મંજૂરી માટે **સમય-મર્યાદા નથી**: જવાબ ન મળે તો Workflow ત્યાં જ રાહ જોતો રહે છે. (સમય-મર્યાદા બનાવવી કે નહીં તે માલિકનો નિર્ણય બાકી છે.) "ના" કહે તો Workflow ત્યાં અટકે છે અને **Done** ગણાય છે (નિષ્ફળતા નથી, તે ૫ નિષ્ફળતામાં ગણાતું નથી).

---

## ૧૧. **My approvals**: મને જે નક્કી કરવાનું છે તે બધું એક જગ્યાએ

**કોણ ખોલી શકે:** જેને Role and Permissions માં **My approvals** નો right (View + Edit) મળ્યો હોય. Administrator ને આપોઆપ છે. આજે (dev અને live db3 પર) **HR manager**, **department head** અને **reporting manager** ને આપ્યો છે. **પછીથી બનેલી નવી સંસ્થાઓના roles ને નથી**: તેમને Role and Permissions માં ટિક કરવો પડે. હક ન હોય તો પેજ કહે: **"Your role does not have access to this screen."**

**ખોલો:** સીધા સરનામાથી **`/platform-services/my-approvals`**, અથવા તમને મળેલી સૂચના *"Waiting for your decision: …"* ની લિંકથી (તે આ જ પેજ ખોલે છે). આ મેનુ-પંક્તિ છુપાયેલી છે, એટલે Platform services ની યાદીમાં તે દેખાય એવું ચકાસ્યું નથી. ઉપર લખ્યું હશે *"3 requests are waiting for you"* (સંખ્યા બદલાય). સૌથી **જૂની** વસ્તુ ઉપર, સૌથી નવી નીચે.

**પેજ પર ત્રણ પ્રકારની વસ્તુ આવી શકે:**

1. **Workflow નો પ્રશ્ન** (દા.ત. **Approve the purchase**): શીર્ષક, વિગત, *"From “…” · asked … · about …"*, એક ખાનું **Reason (optional)** (જો Workflow એ કારણ માંગ્યું હોય તો **Reason (needed to reject)**), અને બે બટન **Approve** અને **Reject**. **ફક્ત આ પ્રકારનો જવાબ અહીંથી અપાય છે.**
2. **રજાની અરજી** (દા.ત. *"Leave request: Emp1A WFTest, 22 to 24 Dec 2026 (casual leave)"*) અને
3. **જૂની જગ્યાની બીજી મંજૂરીઓ** (ભરતી-ઑફર, ભરતી-માંગ, હાજરી-સુધારો વગેરે; દા.ત. *"Offer approval #…"*): આમાં **Approve/Reject બટન નથી**. ફક્ત યાદી છે અને **Open to decide** લિંક. લિંક દબાવો તો તે વસ્તુ જ્યાં નક્કી થાય છે તે સ્ક્રીન ખુલે (દા.ત. **Leave Requests**) અને ત્યાં જ નક્કી કરો. (લિંક સ્ક્રીન ખોલે છે, તે ચોક્કસ અરજી નહીં; ત્યાંની યાદીમાંથી અરજી શોધો.)

**Workflow નો પ્રશ્ન નક્કી કરો:**
1. કારણ ખાનામાં કારણ લખો (જરૂર હોય ત્યારે).
2. **Approve** દબાવો. ઉપર લખાશે: *"Approve the purchase: Approved. The workflow carries on."* પ્રશ્ન યાદીમાંથી જતો રહે; Workflow ઘડિયાળ ચાલુ હોય તો ૧ મિનિટમાં આગળ ચાલે.
3. **Reject** દબાવો: કારણ **જરૂરી** હોય અને ખાનું ખાલી હોય તો લખાશે *"Say why, so the person who started this knows."* અને કાર્ડ જેમ છે તેમ રહે. કારણ લખીને ફરી **Reject** દબાવો: Workflow ત્યાં અટકે.
4. બે જણ એક જ પ્રશ્ન એક સાથે નક્કી કરે તો બીજાને *"Somebody has already decided this."* જેવું લખાય; પહેલાનો જવાબ જ માન્ય. (આ API થી ચકાસ્યું છે: ૪૦૯; બ્રાઉઝરમાં આ દૃશ્ય નથી જોયું.) "Reject" થી Workflow અટકે અને **Done** ગણાય તે પણ API/સાચા clock થી ચકાસ્યું છે, બ્રાઉઝરમાં ફક્ત **Approve** નું આખું ચક્ર જોયું છે.

**કેટલીક વસ્તુ કેમ ન દેખાય (એ ઇરાદાપૂર્વક છે):**
- તમારી **પોતાની** રજા કે હાજરી-સુધારાની અરજી તમારી યાદીમાં નથી (પોતાની અરજી જાતે નક્કી ન થાય).
- રજા અને હાજરી-સુધારો ત્યારે જ દેખાય જ્યારે Leave Management ના role-matrix માં તમારા role ને **approve_leave** હોય **અને** અરજી કરનાર તમારા scope (Team / Department / Organization) માં હોય. રજાના પેજની પોતાની "awaiting me" યાદી પણ આ જ નિયમ પાળે છે, એટલે લિંક દબાવીને "નથી મળ્યું" ન આવે.
- બીજી સંસ્થાની કોઈ વસ્તુ ક્યારેય દેખાતી નથી.
- જે ફક્ત બીજા કોઈ role કે વ્યક્તિને પૂછાયું છે તે તમને નહીં દેખાય (Administrator ને સંસ્થાનું બધું દેખાય).

**ખાલી યાદી:** *"Nothing is waiting for you."*

**જૂની જગ્યાની વસ્તુઓ વાંચી ન શકાય ત્યારે:** પીળી પટ્ટી: *"Older requests (leave, offers and similar) could not be listed just now, so this list may be missing some. Press Refresh to try again."* ત્યારે Workflow ના પ્રશ્ન દેખાય છે અને નક્કી પણ થઈ શકે છે; ખાલી યાદી હોય તો લખાય *"No workflow question is waiting for you."* (એટલે "કશું બાકી નથી" એવું નથી કહેતું). **Refresh** દબાવો.

**ફોન પર (૩૯૦ px):** કાર્ડ એક નીચે એક, આડું સ્ક્રોલ નથી, બટન ૪૦ px થી મોટાં.

**આ ભાગમાં શું ચકાસ્યું નથી:** Team અને Department scope નો નિયમ બ્રાઉઝરમાં નથી ચકાસ્યો (ટેસ્ટ અને સાચા ડેટા પર ફક્ત વાંચીને ચકાસ્યો છે); **Open to decide** દબાવ્યા પછી રજાના પેજ પર અરજી મળે છે કે નહીં તે જોયું નથી (પેજ ખુલે છે, 404 નથી).

---

## ૧૨. નવા કર્મચારી જોડાય ત્યારે onboarding આપમેળે શરૂ કરો: **Start onboarding when someone is hired** (Administrator)

> ૧૬ ડિસેમ્બર ૨૦૨૬ ના રોજ સાચા બ્રાઉઝરમાં (Chromium) ટેસ્ટ સંસ્થા **A** માં ચલાવેલાં પગલાં. બટન અને ફીલ્ડનાં નામ અંગ્રેજીમાં છે. **માલિકે આ પગલાં હજુ પોતે ચલાવ્યાં નથી; live પર કોડ deploy થયો નથી.**

1. **`/platform-services/workflow`** → **New workflow**. તૈયાર યાદીમાં **Start onboarding when someone is hired** દેખાશે (નીચે લખ્યું હશે: *"When a person joins through an accepted job offer, starts their onboarding journey. Nothing is made twice, and a person added directly in the HR directory is left alone."*). તે પસંદ કરો.
2. ફોર્મ ભરેલું ખુલે છે: **Who is it for?** = **The whole organisation**, **When does it start?** = **Something happens**, **What has to happen?** = **A new person joins**. ઉપર વાક્ય: *"When a new person joins, start onboarding for the new hire."* Step **Start onboarding for the new hire** માં **ભરવા જેવું કશું નથી**.
3. **Save and switch on**. યાદીમાં નવી પંક્તિ **On** સાથે.

**શું થાય છે (સાચા database અને સાચા ઘડિયાળથી ચકાસ્યું):** offer સ્વીકારીને જોડાયેલ કર્મચારી માટે onboarding journey (૭ stage અને ૧૫ કામ) **એક જ વાર** બને છે; તેમાં offer નો manager, સ્વીકારનાર કર્મચારી અને department આવે છે, અને કોઈ વ્યક્તિનું નામ "બનાવનાર" તરીકે નથી. **Run history** માં દરેક રનનું વાક્ય:
- *"Onboarding was started for the new hire."*
- બીજી વાર એ જ hire: *"Onboarding had already been started for this hire, so nothing new was made."*
- Directory માં સીધો ઉમેરેલ વ્યક્તિ (offer વગર): *"This person was not hired through an accepted job offer (or this workflow did not start from a hire), so there is no onboarding to start."*
- બીજી સંસ્થાનો offer: *"The job offer for this hire was not found in this organisation, so no onboarding was started."*

ચારેય **Done** ગણાય છે: એમાં કશું ખોટું નથી, વાક્ય જ કારણ કહે છે.

**જાણવા જેવું**
- **જૂની onboarding ઑટો-શરૂ (reactor) બંધ નથી કરી.** બંને ચાલુ હોય તો પણ journey **એક જ** બને: દરેક offer માટે તાળું (lock) મૂક્યું છે (સાચા database પર ૮ offer × ૮ જણ એક સાથે ચલાવીને જોયું: કોઈ offer માં બે journey નહીં).
- આ step ફક્ત **The whole organisation** અને **Everyone with a role** વાળા workflow માં મળે; **One department** કે **My team** માં **નથી મળતો** (કારણ કે તે સંસ્થાના shared records બદલે છે).
- **Only if** (શરત) માં hire વિશે ફક્ત **Their e-mail address** મળે; offer નો નંબર કે department શરતમાં વાપરી શકાતાં નથી.
- ફોન પર (૩૯૦ px) આડું સ્ક્રોલ નથી. drawer નો **Close** (X) ફક્ત ૧૬ px નો છે: આખા product ના drawer માં એવો જ છે (finding WS-081, હજુ બદલ્યો નથી); **Cancel** બટન અને **Esc** વાપરી શકાય.

## ૧૩. LMS course પસંદ કરતી વખતે

`lms.enrol` stepમાં course **Pick the course from the list**માંથી પસંદ કરો. **Try it** અથવા **Save and switch on** કરતી વખતે course તમારી organisationમાં હજુ ઉપલબ્ધ અને deleted ન થયેલો હોવો જરૂરી છે.

જો APIથી ખોટો course number આવે, તો `course_id` field પાસે સીધું વાક્ય દેખાશે: *“That course does not exist in this organisation. Pick a course from the list.”* ઉદાહરણ તરીકે બીજી organisationનો course અહીં પસંદ કરશો તો workflow on નહીં થાય.

## ૧૪. My approvals screen હવે કેવી રીતે સમજવો

ઉપરનું ટૂંકું વાક્ય કહે છે: **Workflow questions are answered here; older requests open in their own screens**.

- Workflowનું question હોય તો અહીં **Reason**, **Approve** અને **Reject** દેખાશે.
- Leave, offer અથવા બીજી જૂની request હોય તો અહીં નિર્ણયના buttons નહીં હોય; **Open to decide** દબાવી તેની પોતાની screen પર નિર્ણય કરો.
- જૂની requests વાંચવામાં અત્યારે તકલીફ હોય તો પીળી notice દેખાશે અને **Refresh** દબાવવાથી ફરી પ્રયાસ કરી શકાય.

નાનું ઉદાહરણ: “Approve the purchase” પર **Approve** દબાવશો તો question અહીંથી દૂર થશે અને workflow આગળ ચાલશે; “Leave request” પર **Open to decide** દબાવશો તો Leave Requests screen ખુલશે.

## ભાગ 15. Workflow builderમાં approval અને onboarding step

**New workflow** ખોલ્યા પછી ready-made cardની નીચે બે ટૂંકી માહિતી વાંચો: `For ... · Reaches ...`.

Approval step ઉમેરો ત્યારે **Who decides**માં server માન્ય લોકો જ આવે છે, જેમ કે **A specific person** અથવા **Everyone with a role**. આ listમાં જે શબ્દ ન દેખાય તે પસંદ કરી શકાતો નથી.

Talentનું **Start onboarding for the new hire** step પસંદ કરો ત્યારે તેમાં ભરવા માટે કોઈ extra field નથી. Trigger **A new person joins** અને scope સાચો હોય તો સીધું **Save and switch on** કરી શકો.

નાનું ઉદાહરણ: accepted job offerથી નવી વ્યક્તિ જોડાય ત્યારે whole organisation માટે onboarding workflow બનાવો. Talent step ઉમેર્યા પછી ખાલી field શોધશો નહીં; step પોતે પૂરતો છે.

## ૧૬. Validation error પછી focus સમજવું

Workflowમાં **Save and switch on** દબાવ્યા પછી required field ખાલી હોય તો screen focus સીધું ખોટી જગ્યા પર લઈ જાય છે. Conditions ખોટી હોય તો `wfb-conditions` વિસ્તાર અને stepનું **When** ખોટું હોય તો `wfb-step-0-when` વિસ્તાર focus થાય છે. Keyboardથી કામ કરતા userને ત્યાં દેખાતી ring મદદ કરે છે.

નાનું ઉદાહરણ: Trigger પસંદ કર્યા વગર **Save and switch on** દબાવો. **When** section પર focus અને visible ring દેખાય તો ત્યાંથી field ભરીને આગળ વધો. Approval અને Talent screens માટે desktop તથા mobile બંને ચકાસવામાં આવ્યા છે.

## ૧૭. My approvals ખાલી હોય ત્યારે

જો કોઈ approval pending ન હોય તો **My approvals**માં સીધું **Nothing is waiting for you.** દેખાશે. ખાલી યાદીમાં ખોટો `0 requests...` count બતાવવામાં આવતો નથી. જો જૂની Leave અથવા Offer requests લાવી ન શકાય તો screen તે વાત અલગથી કહે છે; તેને સંપૂર્ણ ખાલી list સમજી ન લેવી.

નાનું ઉદાહરણ: HR manager page ખોલે અને કોઈ workflow question ન હોય તો એક જ સ્પષ્ટ empty message વાંચે, પછી જરૂર હોય તો **Refresh** દબાવે.


## ૧૮. દરેક module ની પોતાની screen માં તેના Workflows

હવે module ની screen છોડ્યા વગર જ તેના workflows દેખાય છે, મધ્યવર્તી **Workflows** screen જેવી જ યાદી, એ જ બટનો (**Run now** સહિત) અને એ જ **Workflows** / **History** tab. ક્યાં દેખાય છે:
- **Learning** (LMS) dashboard: નીચે **Learning workflows**.
- **HR** dashboard: નીચે **HR workflows**.
- **Capability Intelligence > Dashboard**: નીચે **Capability workflows**.
- **Talent > Performance**: ઉપરના tab માં નવો **Workflows** tab (**Performance workflows**).

દરેક screen ફક્ત પોતાના module ના workflows બતાવે છે. HR screen માં Learning નો workflow નહીં દેખાય, અને કોઈ વ્યક્તિ બીજા module નો workflow જોઈ કે બદલી શકે નહીં (એ નિયમ server પર છે, screen પર નહીં).

નાનું ઉદાહરણ: HR manager **HR** dashboard ખોલે, નીચે **HR workflows** માં "Welcome a new joiner" જુએ અને **Run now** દબાવે. એ જ વ્યક્તિ **Learning** dashboard ખોલે તો ત્યાં "Welcome a new joiner" નહીં, ફક્ત learning ના workflows દેખાય.

## ૧૯. Process બાબતે બે નવા પ્રસંગ (When)

Workflow બનાવતી વખતે **When** માં હવે બે નવા પ્રસંગ મળે છે (module: Task management): **A process is finished** (process ના બધા step પૂરા) અને **A process step needs attention** (કોઈ step આગળ વધી શકતું નથી, કારણ સાથે). Condition માં **The process**, **This run of it**, અને step માટે **The step** અને **Why it needs attention** વાપરી શકાય.

નાનું ઉદાહરણ: "Employee onboarding" process પૂરી થાય ત્યારે HR ને સૂચના મોકલવી હોય તો **When** = A process is finished, **If** = The process = Employee onboarding, **Then** = સૂચના (notice) મોકલો.

આ પ્રસંગો કોઈ એક વ્યક્તિ વિશે નથી, એટલે ફક્ત **whole organisation** કે **role** માટેના workflow તેમને સાંભળી શકે; personal workflow નહીં. **Process શરૂ કરવાનું step ("Start a process") હજી બન્યું નથી**: તે માટે builder માં process પસંદ કરવાની યાદી અને Process builder ની પોતાની ફાઇલમાં એક નાનું wrapper જોઈએ.


## ૨૦. Performance: goal સાચવાય ત્યારે workflow

**Talent > Performance** ના **Workflows** tab માં (અથવા મધ્યવર્તી Workflows screen માં) નવું બનાવતી વખતે **When** માં એક નવો પ્રસંગ મળે છે: **A performance goal is saved**. કોઈનો goal ઉમેરાય કે બદલાય ત્યારે workflow શરૂ થાય; workflow **એ વ્યક્તિ વિશે** હોય છે જેનો goal છે. **If** માં **The goal's status** (draft, active, achieved, partially_achieved, missed, cancelled) અને **The goal** (શીર્ષક) વાપરી શકાય; **Then** માં સૂચના (notice) વગેરે.

નાનું ઉદાહરણ: **When** = A performance goal is saved, **If** = The goal's status = achieved, **Then** = તેમના reporting manager ને સૂચના. આથી "Close 20 deals" achieved થાય ત્યારે manager ને ખબર પડે.

બે વાત જાણી લો:
- **દરેક save ગણાય છે.** Achieved goal નું શીર્ષક ફરી સાચવો તો workflow ફરી શરૂ થાય. એટલે સૂચના એક કરતાં વધુ વાર આવી શકે.
- **Goal કાઢી નાખો** ત્યારે પણ પ્રસંગ બને છે, પણ તેમાં status હોતો નથી. **If** માં status મૂકશો તો કાઢી નાખવાથી workflow શરૂ નહીં થાય.

**Performance screen મેનુમાં છુપાયેલી છે:** "Performance Reviews & Appraisals" ની મેનુ-પંક્તિ (id 49) dev અને live બંને પર status ૦ છે. જ્યાં સુધી તે ચાલુ ન થાય ત્યાં સુધી સામાન્ય યુઝર Performance screen (અને તેનો Workflows tab) મેનુમાંથી ખોલી શકતા નથી; મધ્યવર્તી **Workflows** screen તો ખુલે જ છે.


## ૨૧. જો તમને workflows જોવાનો અધિકાર ન હોય

Module ની screen (Learning, HR, Capability Dashboard, Performance) પર નીચેનો **Workflows** ભાગ ફક્ત તેમને જ દેખાય છે જેમને તે module ના workflows જોવાનો અધિકાર છે. અધિકાર ન હોય તો આ ભાગ screen પર દેખાતો જ નથી: કોઈ ભૂલનું ખોખું નહીં, કોઈ "Try again" નહીં. મધ્યવર્તી **Workflows** screen પર એવી વ્યક્તિને હજી પણ સાદા શબ્દોમાં કહેવાય છે કે અધિકાર નથી.

નાનું ઉદાહરણ: કોઈ employee **Learning dashboard** ખોલે અને તેને workflows નો અધિકાર ન હોય તો dashboard પહેલાં જેવો જ સ્વચ્છ દેખાય; Administrator તે જ dashboard પર નીચે **Learning workflows** પણ જુએ.

અધિકાર આપવો હોય તો **Role & Permissions** માં તે module ની Workflows પંક્તિ પર View (ફેરફાર માટે Edit) આપો.
