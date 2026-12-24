# Onboarding: સરળ ગુજરાતીમાં સમજૂતી (21 ડિસેમ્બર 2026)

## આ શું છે?

Platform Services માં હવે એક **Onboarding** છે. તે દરેક વ્યક્તિને કહે છે:

- ક્યાંથી શરૂ કરવું,
- શું સેટ કરવાનું બાકી છે,
- શું થઈ ગયું છે,
- હવે પછી શું કરવું.

દરેક step માં એક વાદળી button છે. તે ક્લિક કરો એટલે **અસલી screen** ખુલે છે, જ્યાં તમે કામ કરી શકો છો. લાંબું લખાણ વાંચવાનું નથી.

## બે દરવાજા, એક જ સિસ્ટમ

1. **Central (કેન્દ્રીય):** ઉપર જમણી બાજુ નવ ટપકાંવાળું (nine-grid) button → **Onboarding**. અહીં બધા modules એક સાથે દેખાય છે.
2. **Decentral (દરેક module માં):** કોઈ પણ module ની screen માં ઉપર નીચે તરફનું તીર (down arrow) → **Onboarding** pill. અહીં ફક્ત તે module નું Onboarding ખુલે છે.

બંને દરવાજા **એક જ** page, એક જ API અને એક જ ડેટા વાપરે છે. એટલે બંનેમાં હંમેશાં સરખું દેખાય છે. દરેક module માટે અલગ Onboarding બનાવ્યું નથી.

જૂનું **Integrations** હવે નથી. નવ-ટપકાં menu અને module ની પટ્ટી, બંનેમાંથી કાઢી નાખ્યું છે.

## કોને શું દેખાય છે?

નિયમ એક જ છે: **જે screen તમે ખોલી શકો છો, તેનો જ step તમને દેખાય છે.**

- તમારી Role & Permissions માં તે screen માટે જરૂરી હક (view / add / edit) હોવો જોઈએ.
- તે screen જે module ની છે, તે module તમારી સંસ્થા માટે ચાલુ હોવું જોઈએ. એટલે કે તે screen ઉપરના બધા menu (parent) પણ ખુલ્લા હોવા જોઈએ, જેમ sidebar માં હોય છે.
- તમારી Role (administrator, HR, employee વગેરે) તે step માટે યોગ્ય હોવી જોઈએ.

જે step તમને દેખાવાનો નથી, તેનું નામ કે ગણતરી પણ ક્યાંય દેખાતી નથી.

તેથી:

- **Organisation admin:** સંસ્થા સેટ કરવાના steps ("Organisation setup").
- **HR:** HR ને લગતા setup steps (જો તેને add/edit નો હક હોય).
- **Sales employee:** CRM માં પહેલું Lead, Contact, Deal બનાવવાના steps.
- **સામાન્ય employee:** પોતાના પહેલા કામ ("My start"), જેમ કે પહેલી રજા માટે અરજી.

## "થઈ ગયું" કેવી રીતે ખબર પડે છે?

**ડેટાબેઝમાં અસલી ડેટા જોઈને.** તમારે કોઈ ખાનામાં tick કરવાનું નથી.

- Department બનાવો, તો "Set up your departments" પોતે "Done" થઈ જાય છે.
- Department કાઢી નાખો, તો તે પાછું "To do" થઈ જાય છે.
- તે screen માંથી Onboarding page પર પાછા આવો ત્યારે પોતે અપડેટ થાય છે. page refresh કરવાની જરૂર નથી.

હાથથી ફક્ત આ બે વસ્તુ થાય છે:

- **Skip this step:** કારણ સાથે (જેમ કે "અમારી એક જ branch છે"). Skip થયેલું step "Done" ગણાતું નથી, અલગ ગણાય છે.
- **Mark as done:** ફક્ત એવા steps માટે જેમાં ડેટા પરથી ખબર પડી શકતી નથી.

Skip અને Mark as done audit log માં નોંધાય છે.

## બે પ્રકારના steps

- **Organisation setup:** આખી સંસ્થા માટે. એક admin કરે તો બીજા admin ને પણ તે "Done" દેખાય છે.
- **My start:** ફક્ત મારા પોતાના પહેલા કામ. બીજાનું કામ મારું ગણાતું નથી.

એક **People** tab પણ છે. તેમાં દરેક વ્યક્તિનું "કેટલા માંથી કેટલા થયા" દેખાય છે. તે ફક્ત Administrator માટે છે. બીજા role ને આપવો હોય તો Role & Permissions માં "Onboarding progress of everyone" screen નો view હક આપો.

## સમય સાથે ફેરફાર થાય ત્યારે

| ફેરફાર | શું થાય છે |
|---|---|
| નવી સંસ્થા જોડાય | બધા setup steps "To do" થી શરૂ. admin ને ખબર પડે છે ક્યાંથી શરૂ કરવું. |
| નવો employee ઉમેરાય | તેના role ના હક પ્રમાણે પોતાના steps બને છે. બીજાના "seen" કે "done" તેને લાગુ પડતા નથી. |
| Role / permission બદલાય | તરત નવા steps દેખાય, જે હક નીકળી ગયો તેના steps ગાયબ. |
| નવું module assign થાય | તે module નો journey દેખાય અને "Not opened yet" લખાય. |
| અમુક કામ પહેલેથી થઈ ગયું હોય | ડેટા પરથી તે "Done" દેખાય. |

## મેં શું બનાવ્યું

- **61 steps, 8 journeys:** Organization, HRMS, Talent, LMS, Capability, Task, CRM, Platform.
- **Backend engine + API:** steps ની યાદી (catalogue), "done" નો પુરાવો, હક તપાસ, skip / mark done, People અહેવાલ.
- **Screen:** Organisation setup, My start, People tabs. ડાબે modules ની યાદી (phone પર dropdown), જમણે steps.
- **Return bar:** step ની screen પર ઉપર "Onboarding: <step>" અને "Back to checklist".
- **Dashboard ની જૂની "What to do next" યાદી:** હવે એ જ engine વાપરે છે (એક જ સિસ્ટમ). ત્યાં "See all setup steps" link ઉમેરી છે.
- **નવ-ટપકાંમાં** HR hiring વાળું જૂનું "Onboarding" tile કાઢ્યું છે. તે screen Talent ના sidebar માંથી હજી ખુલે છે.
- **Integrations** નું page, તેનું API અને pill કાઢી નાખ્યા.
- **ડેટાબેઝ:** એક નવું table `g2g_onboarding_state` (ફક્ત skip / mark done માટે) અને એક hidden menu row.

## શું ચકાસ્યું (સાચી સિસ્ટમ પર)

- Backend ના automated tests લીલા. રક્ષણના દરેક સ્તર તોડીને જોયું: 60 માંથી 60 તૂટફૂટ ટેસ્ટે પકડી.
- **ત્રણ સ્વતંત્ર ચકાસણી** (મારા કોડથી અલગ):
  - product ના પોતાના sidebar સાથે સરખામણી,
  - હાથે લખેલા SQL થી હક ની ગણતરી,
  - "હુમલા" ની યાદી (ખોટો token, બીજાની સંસ્થા, ન દેખાતું step).
  
  બધા લોકો માટે ત્રણેય સરખા આવ્યા. આ ચકાસણીમાં મને એક **સાચી ભૂલ** મળી: parent menu બંધ હોવા છતાં step દેખાતું હતું. તે સુધારી.
- **Lifecycle ટેસ્ટ:**
  - હક આપવો અને પાછો લેવો,
  - અસલી department બનાવવો અને કાઢવો,
  - નવો employee,
  - Skip / Reopen,
  - People નો હક આપવો,
  - Module ચાલુ અને બંધ.
  
  બધા પાસ.
- **અસલી browser (Chromium):** બંને દરવાજા, ક્લિક કરીને screen ખોલવી અને પાછા આવવું, Skip, ફક્ત keyboard થી ચલાવવું, ફોનની પહોળાઈ (390px) અને accessibility ચકાસણી (axe) માં 0 ખામી.
- **Frontend tests:** 374 પાસ.

## હજી બાકી / સાવધાની (સાચું કહું છું)

1. **Live અને db3 પર migration ચાલી ગયું છે (21 ડિસેમ્બર, તમારી "go" પછી).** પહેલાં backup, `zz_probe_` રિહર્સલ અને rollback વાળું રિહર્સલ કર્યું; પછી એક પછી એક બે migration ચલાવ્યા. live અને db3 એક જ database છે. ચાલેલા migration:
   - `2027_01_20_100000_create_g2g_onboarding_state`
   - `2027_01_20_100100_add_onboarding_menu_row`
2. **નવી સંસ્થાના admin ને People tab હવે પોતે મળે છે** (code deploy થયા પછી બનેલી સંસ્થાઓ માટે). બીજા role (જેમ કે HR) ને આપવો હોય તો Role & Permissions માં "Onboarding progress of everyone" નો view હક આપો.
3. **Setup steps ત્યારે જ દેખાય જ્યારે add/edit નો હક હોય.** ઘણા administrator profile માં અમુક screens પર ફક્ત view નો હક છે. તેમને તે setup steps દેખાશે નહીં, જ્યાં સુધી Role & Permissions માં add/edit આપો નહીં.
4. **Integrations નું એક editor ગયું:** "Outbound webhook" નું credential form. product માં કંઈ તેની તરફ મોકલતું નથી, એટલે બીજું કંઈ તૂટ્યું નથી. SMTP / SMS / WhatsApp નું સંચાલન Communication > Accounts માં જ છે. ડેટા કાઢ્યો નથી.
5. **કોઈ પહેલી વાર વાપરનાર (non-technical) વ્યક્તિએ હજી વાપરી નથી.** આગળની `03-USER-GUIDE-GUJARATI.md` માં તમારા માટે ટેસ્ટ સ્ક્રિપ્ટ આપી છે.
6. **Push અને Pull Request થઈ ગયા છે.** કોડ production માં ત્યારે જ આવશે જ્યારે PR merge થઈને deploy થાય.
7. **બીજા sessions નું કામ:** Help guide, Master setup, Audit, Talent વગેરે બીજા sessions નું કામ મેં અડક્યું નથી. મારા commit માં ફક્ત મારી લીટીઓ છે.
