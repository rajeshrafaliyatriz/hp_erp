# Releases અને Version docs: ટૂંકો અહેવાલ

> **lead માટે (owner ને મોકલતા પહેલાં આ નોંધ કાઢી નાખવી):** આ ઢાંચો છે. `[[LEAD: ...]]` અને `[[LIVE URL: ...]]` વાળી દરેક જગ્યા ચકાસણી પછી જ ભરવી. ચકાસ્યા વગર કોઈ દાવો લખવો નહીં. જે વાત સાચી ન ઠરે તે લીટી કાઢી નાખવી. password, token કે `?token=` વાળું address ક્યાંય લખવું નહીં.
> (Track C wrote this skeleton; the lead saved it from the track's report because the track could not write it. The lead rewrites it at the end.)

## 1. શું બનાવ્યું

[[LEAD: નીચેની દરેક વાત live પર ચકાસ્યા પછી જ રાખવી]]

- Platform services માં નવી **Releases** સ્ક્રીન: product ના દરેક version માં શું બદલાયું તે એક જગ્યાએ દેખાય છે.
- **Release notes** ટૅબ: દરેક ફેરફાર એક લાઇન. પ્રકાર: New feature, Improvement, Fix, Security, Deprecated, Removed. Module અને પ્રકાર પ્રમાણે filter, અને search.
- **Version docs** ટૅબ: દરેક version ના documentation પાના વાંચવા માટે.
- Platform owner જ release લખી, schedule, publish, withdraw કે delete કરી શકે. બીજા બધા ફક્ત વાંચી શકે.
- વાંચનારને ફક્ત એ module ની લાઇનો દેખાય છે જે module તે ખોલી શકે છે. કોઈ module સાથે ન જોડાયેલી લાઇનો બધાને દેખાય છે.
- બધું screen પરથી manage થાય છે. Version નંબર કે release notes code માં લખેલા નથી.
- પહેલું release **1.0.0**: છેલ્લા 30 દિવસના merged PR માંથી 30 સાદી લાઇનો અને "How releases work" doc. [[LEAD: આંકડો અને તારીખ seed પ્રમાણે ફરી તપાસવી]]
- ત્રણ નવા database tables: `g2g_releases`, `g2g_release_items`, `g2g_release_docs`.

## 2. કેવી રીતે ખોલવું

1. ઉપરની પટ્ટીમાં **nine-grid** બટન દબાવો.
2. **Platform services** માં **Setup and configuration** નીચે **Releases** પર ક્લિક કરો.

Live address:

- Releases: [[LIVE URL: https://…/platform-services/releases]]
- Version docs (1.0.0): [[LIVE URL: https://…/platform-services/releases?v=1.0.0&tab=docs]]
- "How releases work" doc: [[LIVE URL: https://…/platform-services/releases?v=1.0.0&tab=docs&doc=how-releases-work]]

## 3. ટેસ્ટ માટે 6 સ્ટેપ (તમારે live પર કરવાના)

1. **Platform owner** ના account થી login કરો અને Releases ખોલો. [[LEAD: ક્યો owner account વાપરવો તે લખવું; password કે token ક્યારેય નહીં]]
2. ડાબી યાદીમાં **1.0.0** ની સામે **Current** લખેલું છે તે જુઓ. ઉપર તારીખ (23 Dec 2026) અને ફેરફારોની ટૂંકી ગણતરી દેખાશે.
3. **Version docs** ટૅબ ખોલો અને "How releases work" વાંચો.
4. **Search** વાપરો: search બટન દબાવો (અથવા Ctrl+K, અથવા /), કોઈ શબ્દ લખો, જેમ કે "Gantt", અને Enter દબાવો.
5. નવી **draft release 1.0.1** બનાવો: **New release** દબાવો, version 1.0.1 અને title લખો, **Changes** માં એક લાઇન અને **Docs** માં એક doc ઉમેરો, પછી **Save** કરો.
6. તેને **Publish** કરો (confirm કરવું પડશે) અને reader view માં જુઓ કે 1.0.1 હવે **Current** છે. ધ્યાન રાખો: live પર Publish કરશો તો બધા users ને દેખાશે. ફક્ત ટેસ્ટ હોય તો પછી **Withdraw** કરો (કારણ લખવું પડશે); પછી 1.0.0 ફરી Current થશે.

## 4. તમારે શું કરવાનું છે

1. Backend **PR** (hp_erp) ને **merge** કરો: [[LEAD: PR link]]
2. Server પર backend **pull** કરો: [[LEAD: ચોક્કસ commands ભરવી]]
3. પછી frontend **PR** (g2gv0) ને **merge** કરો: [[LEAD: PR link]]. Merge થતાં Vercel જાતે deploy કરે છે. [[LEAD: આ project માટે ચકાસવું]]

ક્રમ મહત્વનો છે: પહેલા backend, પછી frontend. જો frontend પહેલા ચાલુ થઈ જાય તો screen પર "Releases are not available right now" દેખાશે; backend pull થતાં તે ઠીક થઈ જશે.

Live database માં ત્રણ નવા tables અને published **1.0.0** પહેલેથી મૂકેલા છે, એટલે database માં તમારે કંઈ ચલાવવાનું નથી. [[LEAD: ચકાસ્યા પછી જ આ લખવું: તારીખ, કેવી રીતે ચકાસ્યું, પરિણામ]]

## 5. વિકાસ અને પ્રાથમિક ચકાસણી પૂરી (development and basic checks done)

[[LEAD: દરેક લીટીમાં સાચું પરિણામ અને તારીખ ભરવી. જે ન કર્યું હોય તે "કર્યું નથી" લખવું.]]

- Backend tests: [[LEAD: ...]]
- Frontend tests, type check, lint: [[LEAD: ...]]
- MariaDB 10.1 safety scan (migration): [[LEAD: ...]]
- Dev database પર migration અને 1.0.0 seed: [[LEAD: ...]]
- Live database પર migration અને 1.0.0 seed (પહેલા scratch table પર રિહર્સલ): [[LEAD: ...]]
- Dev browser pass (platform owner, HR, employee): [[LEAD: ...]]
- બે PR ખોલ્યા (hp_erp અને g2gv0): [[LEAD: ...]]

## 6. તમારી અંતિમ સમીક્ષા બાકી (your final review pending)

- Live પર Releases સ્ક્રીનની design અને શબ્દો (computer, phone અને dark theme માં).
- 1.0.0 ની 30 લાઇનો વાંચો: ભાષા સાદી છે? માહિતી સાચી છે? ખોટી કે ન ગમતી લાઇન Edit માં સુધારો કે કાઢી નાખો.
- ઉપરના 6 સ્ટેપ live પર ચલાવો.
- એક સામાન્ય user (HR કે Employee) તરીકે તપાસો કે તેને ફક્ત તેના module ની લાઇનો દેખાય છે અને New release કે Edit બટન દેખાતું નથી.
- કંઈ ખામી મળે તો મને મોકલો; સુધારીને નવો PR બનાવીશું.
