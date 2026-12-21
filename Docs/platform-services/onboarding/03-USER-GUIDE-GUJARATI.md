# Onboarding: તમે જાતે કેવી રીતે ટેસ્ટ કરશો (અસલી screens પર)

આ યાદી એવી રીતે લખી છે કે કોઈ પણ non-technical વ્યક્તિ પણ કરી શકે. દરેક પગલા પછી "શું દેખાવું જોઈએ" લખ્યું છે.

## શરૂ કરતાં પહેલાં

- તમારા PC પર backend અને frontend ચાલુ હોવા જોઈએ (dev database સાથે). dev database પર migration થઈ ગયું છે.
- તમારા પોતાના **administrator** તરીકે login કરો.
- ટેસ્ટ માટે એક **સામાન્ય employee** નું login પણ જોઈએ.

## ટેસ્ટ 1: નવ-ટપકાંનો દરવાજો (central)

1. ઉપર જમણી બાજુ **નવ ટપકાંવાળા** button પર ક્લિક કરો.
   - **દેખાવું જોઈએ:** યાદીમાં **Onboarding** નામનું tile.
   - **ન દેખાવું જોઈએ:** "Integrations". અને HR hiring વાળું જૂનું "Onboarding".
2. **Onboarding** પર ક્લિક કરો.
   - **દેખાવું જોઈએ:**
     - Page નું નામ "Onboarding".
     - ઉપર લખાણ "Steps for your role: Administrator".
     - Tabs: **Organisation setup** (પહેલું, ખુલ્લું), **My start**, **People**.
     - ડાબે modules ની યાદી, દરેકની સામે "2 of 5" જેવો આંકડો અને પાતળી લીટી.
     - જમણે steps: ખુલ્લો પહેલો step ("Next step") અને ફક્ત **એક** વાદળી button.

## ટેસ્ટ 2: step થી અસલી screen સુધી અને પાછા

3. ખુલ્લા step નો વાદળી button ક્લિક કરો (જેમ કે "Open centers").
   - **દેખાવું જોઈએ:** તે કામની અસલી screen ખુલે છે. ઉપર પટ્ટી: **"Onboarding: <step નું નામ>"** અને જમણે **"Back to checklist"**.
4. ત્યાં કામ કરો (જેમ કે એક Center અથવા Department ઉમેરો).
5. **"Back to checklist"** પર ક્લિક કરો.
   - **દેખાવું જોઈએ:** તમે checklist પર પાછા. તે step હવે "Done" થઈને **"Show completed (n)"** માં ગયું છે. ખોલો તો "Found 1 department" જેવી લીટી દેખાય (જે વસ્તુ બનાવી તેના પ્રમાણે).
   - **મહત્ત્વનું:** તમે કોઈ ખાનામાં tick કર્યું નથી. સિસ્ટમે ડેટા જોઈને પોતે નક્કી કર્યું.

## ટેસ્ટ 3: બીજી window માં કામ કરો, page refresh વગર

6. Onboarding ખુલ્લું રાખો. બીજી browser tab માં Department Management માં એક Department ઉમેરો.
7. Onboarding વાળી tab પર પાછા આવો.
   - **દેખાવું જોઈએ:** થોડી સેકન્ડમાં "Set up your departments" પોતે "Done" થઈ જાય (refresh વિના).
8. તે Department કાઢી નાખો અને ફરી પાછા આવો.
   - **દેખાવું જોઈએ:** step પાછું "To do".

## ટેસ્ટ 4: Skip અને Reopen

9. કોઈ step ખોલો અને **"Skip this step"** ક્લિક કરો.
   - **દેખાવું જોઈએ:** એક નાનો સવાલ "Skip this step?" અને "Reason (optional)".
10. કારણ લખો ("અમારી એક જ branch છે") અને **"Skip step"** ક્લિક કરો.
    - **દેખાવું જોઈએ:** step "Skipped" વાંચાય. ગણતરીમાં "Done" તરીકે નહીં.
11. Page **reload** કરો.
    - **દેખાવું જોઈએ:** હજી "Skipped". ખોલો તો કોણે અને શા માટે skip કર્યું તે દેખાય.
12. **"Reopen"** ક્લિક કરો.
    - **દેખાવું જોઈએ:** પાછું "To do".

## ટેસ્ટ 5: દરેક module માંથી (decentral)

13. કોઈ module ની screen ખોલો (જેમ કે HRMS માં કોઈ screen).
14. ઉપર **નીચે તરફના તીર** (down arrow) પર ક્લિક કરો. pills ની પટ્ટી ખુલે છે.
    - **દેખાવું જોઈએ:** **Onboarding** pill.
    - **ન દેખાવું જોઈએ:** "Integrations".
15. **Onboarding** pill ક્લિક કરો.
    - **દેખાવું જોઈએ:** તે જ page, પણ ફક્ત **તે module** નો journey. ડાબી modules યાદી નથી. ઉપર નાનું "<module> · Setup and configuration".
16. ટેસ્ટ 1 ના central page પર તે જ module ખોલો.
    - **દેખાવું જોઈએ:** steps અને તેમની સ્થિતિ બંને જગ્યાએ સરખી.

## ટેસ્ટ 6: સામાન્ય employee

17. Logout કરી સામાન્ય employee તરીકે login કરો. નવ-ટપકાં → Onboarding.
    - **દેખાવું જોઈએ:**
      - ફક્ત પોતાના પહેલા કામના steps ("My start"), જેમ કે "Apply for your first leave".
      - **Organisation setup** કે **People** tab નહીં.
      - જે modules ની તમને પરવાનગી નથી તે દેખાતા નથી.
    - જો employee પાસે કોઈ screen ની પરવાનગી ન હોય તો લખાણ આવે: "There is nothing to set up or start for your role yet" (ખાલી page નહીં).

## ટેસ્ટ 7: હક બદલો, તરત અસર

18. Administrator તરીકે **Role & Permissions** ખોલો. employee role માટે કોઈ screen (જેમ કે Leave Requests) ની **view અને add** tick કરો. તેની ઉપરના menu (parent) પણ view સાથે tick કરો. Save કરો.
19. Employee ની browser માં Onboarding page reload કરો.
    - **દેખાવું જોઈએ:** તે module નું નવું journey, સાથે "Not opened yet".
    - **ખાસ ચકાસો:** જો ફક્ત screen tick કરો અને તેની ઉપરનું menu નહીં, તો journey દેખાતું **નથી** (કારણ કે sidebar માં પણ તે screen દેખાતી નથી). આ જાણીજોઈને છે.
20. હક પાછો લો અને reload કરો.
    - **દેખાવું જોઈએ:** તે journey ગાયબ.

## ટેસ્ટ 8: People tab

21. Administrator તરીકે **People** tab ખોલો.
    - **દેખાવું જોઈએ:** સંસ્થાના દરેક વ્યક્તિની યાદી: નામ, role, "2 of 5" અને આગલું કામ.
    - **નવી સંસ્થાના admin** ને આ tab પોતે દેખાય છે (code deploy પછી બનેલી સંસ્થાઓ માટે). જૂની સંસ્થા કે બીજા role માટે Role & Permissions માં **"Onboarding progress of everyone"** નો view હક આપો, પછી દેખાશે.

## ટેસ્ટ 9: નવી સંસ્થા

22. Platform owner તરીકે **Create organisation** થી નવી સંસ્થા બનાવો. તેના નવા admin તરીકે login કરો. Onboarding ખોલો.
    - **દેખાવું જોઈએ:** ઘણા steps "To do" (જેમ કે "Complete your organisation profile": "Still blank: registered address").
    - જે steps માટે તે admin પાસે add/edit નો હક નથી, તે દેખાશે નહીં.

## ટેસ્ટ 10: ફોન જેવી પહોળાઈ

23. Browser window ને ખૂબ સાંકડી કરો (લગભગ 390 pixel) અથવા DevTools માં phone view.
    - **દેખાવું જોઈએ:**
      - ડાબી યાદી બદલે **dropdown** "Module".
      - આડું scroll નહીં.
      - Buttons આંગળીથી દબાવી શકાય એટલા મોટા.

## ટેસ્ટ 11: ફક્ત keyboard

24. Mouse છોડી દો. **Tab** દબાવતા રહો.
    - **દેખાવું જોઈએ:** દરેક step અને વાદળી button પર ફોકસની રેખા દેખાય.
25. કોઈ step પર **Enter** દબાવો. તે ખુલે અને બંધ થાય.
26. "Skip this step" ખોલીને **Esc** દબાવો. સવાલ બંધ થાય અને કંઈ skip ન થાય.

## કંઈ ખોટું લાગે તો શું જોવું

- Step દેખાતું નથી: તમારી Role & Permissions માં તે screen નો જરૂરી હક (view / add / edit) અને તેના parent menu ના view હક તપાસો.
- "People" tab નથી: ઉપર ટેસ્ટ 8.
- Page "Your steps could not be loaded": backend ચાલુ છે અને dev database પર `g2g_onboarding_state` table છે કે નહીં તે જુઓ.
- જો કોઈ ટેસ્ટમાં લખ્યા કરતાં જુદું દેખાય, તો screen નો screenshot અને કયા user તરીકે login હતા તે મોકલજો. એનાથી હું સાચું કારણ શોધી શકું.

## કોઈ પહેલી વાર વાપરનાર પાસે ટેસ્ટ કરાવવો હોય તો

3 થી 5 non-technical લોકોને (જેમ કે Future Varsity ના સ્ટાફ) આ ફક્ત બે કામ આપો, અને **તમે કંઈ સમજાવશો નહીં**:

1. "તમારી સંસ્થાનું પહેલું Department ઉમેરો."
2. "તમારા પોતાના પહેલા કામ માટે શું કરવું તે શોધો."

નોંધો: કેટલી મિનિટ લાગી, ક્યાં અટક્યા, કયો શબ્દ સમજાયો નહીં. આ ચકાસણી હજી થઈ નથી.
