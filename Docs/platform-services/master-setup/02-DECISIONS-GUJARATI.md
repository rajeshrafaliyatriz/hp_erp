# Master Setup: tamara nirnay (saral Gujarati, English akshar ma)

> 21 Dec 2026. Darek nirnay ma: **prashn**, **udaharan**, **mari bhalaman**, ane **aaje shu sthiti chhe**. Je nirnay tame pehla j aapya chhe te "tame aapyo" lakhelo chhe. Baaki badha me default tarike rakhya chhe; tame badlo tya sudhi e j chalse. Kai pan sachi (live) database par tamara "go" vagar nathi thayu.

## A. Tame aapela traNa jawab

### 1. Database: dev ane db3 saathe, safeguards sathe  (tame aapyo)
- **Prashn:** navi tables kai database ma banavvi?
- **Udaharan:** db3 e sachi LIVE database chhe (Future Varsity na sacha loko). Etle darek navi table pehla dev par, test paas thay pachi db3 par; db3 par pehla `zz_probe_ms_` naam no scratch table banavi ne tapaasvi, pachi j asli.
- **Mari bhalaman:** e j rakho. Kai delete ke drop nahi; push ane deploy tame j karo.
- **Aaje sthiti:** dev par chaar migration thaya chhe (policy versions, menu row, leave ledger, leave stamps). **db3 par haju kai nathi thayu.** Kaaran: browser ma screens ni chhelli tapas baaki chhe, ane navi tables khaali pade chhe, tethi db3 par utavad nathi. Tame "go" aapo to hu scratch-table thi shuru karu.

### 2. Employee category: Field Settings ma "Employee category" dropdown  (tame aapyo)
- **Udaharan:** HR "Add/Edit Employee" ma "Permanent / Contract / Probation" pasand kare. "Contract staff ni alag leave policy" e j dropdown vanchi ne lagu thay. Employee table ma navo column nathi.
- **Aaje sthiti:** "category" level banyu chhe ane test thayu chhe. Screen category no option **fakt tyare j batave jyare organisation ma `employee_category` field hoy**; nahi to e option dekhato j nathi (adhuru ke grey nahi).

### 3. Payroll bug: badha organisation mate sudharo, pan surakshaa sathe  (tame aapyo)
- **Prashn:** Ramesh nu leave haju "pending" chhe (approve nathi thayu), chhata payroll ma e divas "paid leave" tarike ganay chhe. Withdraw karelu leave pan ganay chhe.
- **Mari surakshaa:** sudharo **fakt aavta payroll mahina thi** lagu thay; juna mahina, locked mahina ane juna payslip e j rahe. Deploy pehla "kai organisation ma ketla loko ni pagar par asar" evo impact report tame juo.
- **Aaje sthiti:** code taiyaar ane test thayelo chhe, pan **koi organisation mate chalu nathi** (`payroll:leave-count-from` haju `--apply` thayu nathi). **Impact report haju banavyo nathi** (e db3 ma fakt vaanchi ne j banay; tame kaho tyare banavish).

## B. Baaki nirnay (default tarike me rakhya chhe)

### D4. Koi badlav kari shake?
- **Default:** fakt Administrator. HR ne aapvu hoy to Role & Permissions ma profile mujab tame j aapo (view / add / edit / delete alag).
- **Udaharan:** HR ne fakt "view" aapo to e policy vaanchi shake, pan save nahi kari shake (e test thayu chhe).
- **Mari bhalaman:** pehla Administrator j; pachhi HR Manager ne edit.

### D5. Policy badalo to junu shu thay?
- **Udaharan:** Org A ma 1 April thi 21 ni jagya e 24 divas karo. Navi policy **aagal ni tarikh thi** lagu thay. Pehla na grant, approved leave ane pagar e j rahe, kem ke darek nirnay potani tarikh ni policy mujab j ganay chhe.
- **Retro (pachhal ni tarikh thi) option aapyo nathi.**
- **Mari bhalaman:** e j rakho. Pachhal ni tarikh thi badalvu hoy to "adjust" divas ek ek vyakti ne aapva (haju screen ma nathi).
- **Ek maryada (LIM-1):** jo koi vyakti department badle, to tena juna divaso nu "kai department ni policy" e **aaj ni** department mujab fari ganay chhe. Policy ni edit juna divas ne nathi badalti, pan department badlavi ne badlay chhe.

### D6. Chalu kevi rite karvu ("Turn on")?
- **Default:** organisation junu j chalavse jyaa sudhi tame "Turn on" confirm na karo. Turn on **aaj ni tarikh thi** j thay (bhavishya ni tarikh nathi, kem ke opening balance aajnu hoy chhe).
- **Turn on vakhate be rite:** (1) **"Aaje bacheli rajaa"** (juna system ma je bachelu hoy te), (2) **"Navi niyam mujab"** (jaane navi policy leave-year ni shuruaat thi j lagu hati). Jo organisation ma juni allocation j nathi, to default (2).
- **Udaharan (Org A, 21 divas yearly):** juni allocation nathi, etle darek ne **21** thi shuruaat; je loko ne 1 April pachhi joined thaya temne mahina pramane bhaag.
- **Mari bhalaman:** juni allocation hoy to (1), nahi to (2). Screen sauthi pehla farak ni yaadi (juno balance → navo balance) batave chhe.

### D7. Presets ("Once a year" / "Every month" / paid leave)
- **Default:** e fakt **udaharan** chhe, kanoon nahi. Darek number badli shakay.
- **Kaaran:** rajaa na kanoon rajya pramane alag chhe; encashment par tax no niyam 2023 ma badlayo ane navo Income-tax Act aavyo. Tax ni ganatri payroll ma rahe, Master Setup ma nahi.

### D8. Menu ma sthan
- **Default:** nine-grid launcher ma "Setup and configuration" ma **8mi row** "Master Setup"; ane HRMS ni down-arrow pattee pan (same records, same API, same rights).
- **Aaje sthiti:** registry ma entry banavi chhe ane launcher ni test (7+7 row) jaan-bujhi ne 8 row mate badli chhe. **Haju commit nathi thayu** (g2gv0 ma bijha sessions ni file ma mari line bhelvani baaki chhe).

### D9. CRM
- Signals ane Ingestion frozen; hu e ne aadhu nathi. Master Setup koi CRM table vaanche ke lakhe nahi. Fakt `DB-CHANGELOG` ma MS-1..MS-4 rows jodi chhe (ane CRM log ma ek line).

### D10. Payroll ni moti file
- Refactor nahi. Fakt leave-ganatri nu D3-mujab sudhaaro. **Pagar-kapat no dar (LOP)** payroll no junoj rule (mahina na divas par bhaag). PF/PT/ESIC jevu statutory aa vakhte nahi.
- **Pending leave (build vakhate mem nakki karyu):** sudhaarela mahina thi pending leave payroll ni ganatri ma **koi asar na kare**; approve thay tyare j ganay. Jo tame ichchho ke pending ne "paid" gano, to e ek line no farak chhe.

### D11. Leave year
- **Default:** leave year ni shuruaat no mahino **policy ma** lakhelo (default April = aaje jevu). Je organisation "Turn on" nathi karti tenu April hardcoded j rahe chhe, etle junu byte-barabar chalu rahe.
- Calendar-year ane joining-anniversary cycle haju nathi (pachhi).

### D12. Juna "side door" endpoints (leave-apply, leave-authorisation-store)
- Suraksha na sudhaara **badha** organisation mate (tenant, permission, status guard). Navi policy na niyam **fakt turn-on thayela** organisation mate. Mobile app no response ane group delegate approver e j rahe.
- **Udaharan:** pehla koi pan id aapi ne bija organisation nu leave approve thai shakatu; have nahi.

### D13. Rajaa kyare male (accrual na niyam)
- Fakt active employee; chhodi gayela ne navi grant nahi (juni leave e j rahe); bhoot-kaali tarikh nahi; ganatri organisation na timezone ma.
- **Divas nu balance te divas ni sanje (divas puro thaya pachhi) nu ganay.** Etle ek divas ni grant te j divase male, ane te divase leave leva ma te divas nu balance vaparay.

### D14. Rajaa ni kimat (encashment): tame 22 Dec 2026 e jawab aapya (je recommended hata te j)
- **Pay head:** darek organisation ma **navo earning head "Leave encashment"** (payslip ma alag line; BASIC ne haath nahi).
- **Ek divas ni kimat:** **BASIC / te payroll mahina na divas** (payroll no potano LOP dar je rite ganay chhe te j; payroll sathe mel khay).
- **Kitla divas:** Leave policy ma **be setting, darek leave type mate**: *"Ochha ma ochha rakhva na divas"* ane *"Ek var ma vadhu ma vadhu divas"*; Leave policy ni jem date-wise version sathe (history khote nahi).
- **Tax (TDS):** **payroll na junoj niyam**; Master Setup tax ganto nathi (kanoon rajya/varsh mujab badlay chhe).
- **Aaje sthiti (22 Dec 2026):** **banyu ane dev par real browser ma tapasyu** (Org C: Priya e 8 divas mage, administrator e approve karyu, pay row 13,419, payroll no potano total 57,032). **db3 ma haju nathi**: be navi migration (`2027_01_22_100400` request table, `100500` menu row) tamara "go" pachhi, ane code deploy karta pehla e be db3 par hova j joiye. Whole-or-absent: settings tyare j dekhay jyare badhu (API + page) hoy, ane e dekhay chhe.
- **Ek niyam jaanvu:** "ek var ma vadhu ma vadhu divas" **ekathi waiting request ni kul** par lagu padi chhe (8 divas waiting hoy ane max 10 hoy to bija 2 divas j mangi shakay).
- **Payroll na jaal (hu dhyan rakhish):** head employee na salary structure ma hovo j joiye (nahi to payroll row ne chupchap avgane chhe); `day_count='1'` (nahi to divas par bhaag thay); Jan-Mar ma year+1; payroll month lock check; je vyakti e mahine kaam par na hoy (payable divas 0) tene e line zero thay chhe, e eka maryada chhe.

### D16. Probation ane notice period (Stage B pehlo area, B1 + B6): tame 22 Dec 2026 e jawab aapya
- **Probation ni lambai:** **koi default nahi**; organisation pote lakhe. Jyaa sudhi lakhe nahi tya sudhi navo joiner ne probation ni tarikh automatic nahi bhrati (HR haath thi lakhe, junu j).
- **Notice period:** default **30 divas** (aaje screen par je dekhay chhe te j); organisation badli shake.
- **Alag alag:** **Employee category pramane** (Field Settings na "Employee category" dropdown: Permanent / Contract / Probation vagere). Navo column nahi.
- **Udaharan:** organisation lakhe "Permanent: probation 6 mahina, notice 60 divas; Contract: probation nahi, notice 15 divas". Navo permanent joiner joining 1 Jan 2027 → probation 1 Jan thi 30 Jun 2027 aapoaap bhrai jay; rajinamu 1 Mar e aape to last working day 30 Apr (60 divas).
- **Aaje sthiti (22 Dec bapore):** **BANI GAYU, dev par real browser ane real API thi tapasyu** (`00-PROGRESS.md` section 9h). Probation end nu niyam: *same tarikh N mahina pachhi, ek divas pehla*; jyaa e tarikh na hoy (31 Aug + 6 mahina) tya e mahina no **chhello divas** (28 Feb, leap varsh ma 29 Feb). Whole-or-absent: area tyare j dekhay jyare banne reader (onboarding journey, offboarding exit form) hoy.

### D17. Task ane Support SLA (Stage B, B2): tame 22 Dec 2026 e jawab aapya
- **Clock:** **fakt kaam na hours** ganay; weekly off ane holiday chhodine. Kaam na hours organisation pote lakhe (default 9 thi 6); holiday ane weekly off Holiday Calendar tab thi aave.
- **Udaharan:** Critical ticket Friday 5 PM e aave, SLA 4 hours, Sat-Sun off: clock Monday savare 9 thi chalu thay, SLA Monday 1 PM e puro (24x7 hot to Friday 9 PM).
- **Priority shabdo:** **ek j list** badha mate: Low, Medium, High, Urgent (level ni sankhya ane krama fix; shabdo organisation badli shake, jem ke Urgent ne "P1"). Darek level no SLA hours organisation lakhe.
- **Aaje sthiti (22 Dec raate): slice 1 BANI GAYU, dev par real browser ane real API thi tapasyu** (`00-PROGRESS.md` 9i-result): working hours ane Urgent/High/Medium/Low na hours Master setup ma; Create Task ma priority pasand karo to due date aapoaap sujhave (tame badli shako); Urgent badha task screens ma. **Baaki (slice 2):** level na **shabdo** badalvanu (Urgent ne "P1" kahevu) haju nathi banavyu; Support ticket na priority (Normal/High/Urgent) B9 ma. **Support ticket no response-time clock BANI GAYO (23 Dec), dev par real routes ane hath-ganela 6 udaharan thi tapasyo:** navo switch "Count support ticket response time in working hours only" (bandh hoy to junu j; fakt poori organisation mate); Tickets list/detail, breach badge ane escalation sweep ek j due moment vaanche chhe. Ticket priority na shabdo (Normal/High/Urgent) ne task ni list sathe ek karvu haju baaki (live data mapping joshe).

### D18. Capability scale (Stage B, B3): tame 22 Dec 2026 e jawab aapya
- **Scale:** **fix 1 thi 5**; level na naam (Beginner...Expert) organisation badli shake, **sankhya nahi**. Ek j jagya e define: aaje bands be file ma (`AssessmentScoringService.php`, `EvidenceRules.php`) ane traN word set chhe.
- **Aaje sthiti (22 Dec raate): slice 1 (aankda) BANI GAYU, dev par real browser ane real database thi tapasyu** (`00-PROGRESS.md` 9j-result): 4 score bands (90/75/60/40) ane "ochha ma ochha scored prashno" (2) organisation badli shake; ek j jagya e define. **Baaki (slice 2):** level na **shabdo** (Beginner...Expert) ek jagya e karva; aaje shabdo `s_proficiency_levels` (Frameworks and requirements > Levels) ma j chhe.

### D19. Performance rating scale (Stage B, B5): tame 22 Dec 2026 (raate) jawab aapyo
- **Darek cycle pote 3 thi 10 point pasand kare** (aaje cycle form je aape chhe te j sachu). Juna review potani j scale rakhe; junu data badlay nahi.
- **Aaje sthiti (22 Dec raate): BANI GAYU, dev par tapasyu ane PUSH thayu** (`00-PROGRESS.md` 9k): rating cycle ni potani scale sudhi j swikaray; 3 thi 10 point ma pan words (Below Expectations ... Outstanding) cheda sacvine goth vay chhe, 5-point ma junu j; cycle ni scale ratings aavya pachhi badlay nahi; navi cycle mate organisation default points (default 5).

### D20. Numbering series (B7): jawab
- **Darek financial year ma ek krama-vadh (gap vagar) series**, udaharan `INV/2026-27/00042`; prefix organisation badli shake. Aaje 6 prakar na document ne random 8-akshar no code male chhe. **BANI GAYU (23 Dec), dev par real HTTP thi tapasyu; db3 par index-badlav tamara go thi thai gayo:** Invoice, Quote ane Sales order ni series (`INV/2026-27/00001`, financial year badlay to pachho 1 thi; jun tarikh no invoice potana varsh ma); badha 9 jagya e (store, import, convert) ek j counter vape chhe ane save fail thay to number pachho aave; be organisation ne **ek j number** male chhe (index have 'organisation + number'); jyaa sudhi organisation series chalu na kare tya sudhi junu random code j. Be server thi ek saathe 24 quote banavya: 24 alag number, vachche kai khutatu nathi. **Screen no real browser pass pan thayo (23 Dec):** example button ane hath thi lakhelu, banne save (201), axe ma fakt shell na be landmark note.

### D21. Hiring stages (B8) ane CRM discount approval (B11): jawab
- **Hiring:** **ek standard list** (Applied, Screened, Assessment, Interview, Offer, Hired, Rejected), meaning ane krama fix, **shabdo badli shakay**. Aaje 4 alag list chhe. **BANI GAYU (23 Dec), dev par real HTTP thi tapasyu:** ek j mapping (nav status -> 7 stage; `Completed` = Hired) board, report, dashboard ane interview-pipeline badha vaanche; organisation shabdo badle to badha reader ma te dekhay; candidate ne potanu 5-stage page ane junu shabd (Screening) jyaa sudhi org te stage no shabd save na kare. **Dhyan:** drop-off report ma dev/db3 par 46 `Completed` application have Interview ni jagya e Hired ma ganay chhe (kul same); Recruitment board na column na shabdo haju jode nathi (bija session ni file `recruitment-center.tsx` pachhi; patch taiyar chhe ane **patched copy ma browser ma board na column Applied, Short-listed, Test, Meeting, Deal, Joined dekhaya**). Master Setup screen no real browser pass thayo (shabdo save, 201).
- **CRM discount approval:** **koi approval nahi (junu)**: aa mate kai banavvanu nathi (B11 no aa bhaag band). Baaki B11 (stage meaning, loss reason, quote terms) mate hajuu prashn puchish.

### D22. Certificate / credential reminder (Stage B, B4): jawab
- **Default 90, 60, 30 divas pehla** (tamari 5 Dec 2026 ni decision DEC7, `certifications:scan-expiry` ma aaje e j chhe); **organisation badli shake**. (Maro prashn pehla bhul vala hato: te 7/30/90 kahto hato; tame sudhaaryu.) Aaje je jagya e alag alag number chhe: `CertificationCompliance::EXPIRING_WINDOW_DAYS` = 90, `lms.certificate_warning_days` = 90, assessment cycle `reminder_days_before` = 7 (te alag vastu chhe, assessment ni). **BANI GAYU (22 Dec raate), dev par tapasyu, push thayu**: "expiring soon" ni sima ane reminder na divas organisation badli shake; kai save na kare to 90/60/30 j.

### D23. Document retention (B10): jawab
- **Organisation retention divas lakhe; automatic delete NAHI**: samay puro thay to document par chinha / yaad, delete manas j kare. `DocumentLibraryController.php` haju bija session ni uncommitted file chhe: te mukt thaya pachhi j hath lagadish. **Banavvanu baaki.**

### D24. Outreach limits (B12): jawab
- **Hafta ma 2 message per contact, quiet hours 9 PM thi 8 AM** (organisation badli shake). **Sending BAND j rahe**: hu kai moklto nathi; fakt niyam, preview ane reader (Communication session no sender tene vaanche che). **BANI GAYU (23 Dec), dev par real HTTP ane real MariaDB rows thi tapasyu:** weekly per-contact cap, quiet hours ane daily cap; **default junu j (koi limit nahi) jyaa sudhi org save na kare**, tamara 2/hafta ane 9 PM-8 AM ek click no example chhe (tame kaho to default banavi dau). Mailer refusal (HTTP 429) tests ma tapasyu (225); dev par mailer nu raste jaay nahi (array driver pehla refuse kare) etle reader real DB par tapasyu. **Screen no real browser pass pan thayo (23 Dec):** example button ane hath thi lakhelu, banne save (201); axe ma fakt shell na be landmark note.

### D25. Numbering index (B7): tamaro jawab 23 Dec 2026
- **Index "organisation + number" karo:** aaje invoice_no, quote_no, so_no ni unique index badha organisation maate ek j chhe (global), etle be organisation ne ek j number male to insert tute. Tame **"Index 'organisation + number' karo"** pasand karyu: darek organisation ni potani series `INV/2026-27/00001` (tamara udaharan jevi). 3 CRM table ma nano index-badlav (dev ma 9/15/10 row, db3 ma 5/9/5); column VARCHAR(100) hovathi MariaDB 10.1 ni 767-byte limit ma aave chhe, prefix index nahi joiye.
- **Kya sudhi:** migration file banavi ne **dev par hu chalavish ane db3 par scratch table par rehearsal**; **live (db3) par asli index badalvani pehla tamaro navo go puchish.** Pehlethi chalti random code (`INV-XXXXXXXX`) badha organisation ne tya sudhi male jyaa sudhi te series chalu na kare. Pahela slice ma fakt Invoice, Quote ane Sales order.

### D26. CRM deal stages: "Jeet" ane "Haar" (B11): tamaro jawab 23 Dec 2026
- **Master Setup ma 'Jeet' (won) ane 'Haar' (lost) stage chuntay** (tame recommended pasand karyu): aaje code ma `'Closed Won'` / `'Closed Lost'` naam fix lakhela chhe (lagbhag 10 jagya e), ane CRM ane GTM ni stage list alag chhe (`Proposal/Price Quote` vs `Proposal/Quotation`). Org stage nu naam badle to jeet-haar na report khotta thai shake. Have: org potani stage na naam, kram, rang Field Settings ma rakhe (e tya j raheshe), pan **kai stage 'jeet' ane kai 'haar' che** te Master Setup ma chuntay; forecast, report ane GTM e j vanche. Kai save na kare tya sudhi aajna `Closed Won` / `Closed Lost` j.
- **Kya sudhi:** pehla brief ane read-only evidence, pachhi build. CRM files badha `docs/agentic-crm/00-PROGRESS.md` ma nondhaay. **Banavvanu baaki.**

### D27. Deal 'Lost' reasons (B11): tamaro jawab 23 Dec 2026
- **Org potani reasons ni list + 'reason jaroori' no switch** (recommended): aaje 7 fix reasons chhe (`cfg/crm_sales.php`) ane `loss_reason_required = false`. Udaharan: Org A 'Price vadhare', 'Competitor jityo' rakhe ane switch chalu kare to reason vagar deal Lost nahi thay. Kai save na kare tya sudhi aajna 7 reasons ane "jaroori nathi" j. **BANI GAYU (23 Dec), dev par real routes ane browser thi tapasyu:** potani list (20 sudhi, kram ma, Gujarati ma pan), 'reason jaroori' switch, server code banave; CSV import / GTM sync / workflow action reason ni tapas nathi karta (jem pehla). 'Lost' kone kehvay te naam haju Closed Lost j (D26 ma aavshe).

### D28. Quote ane invoice terms (B11): tamaro jawab 23 Dec 2026
- **Validity divas + payment divas org lakhe** (recommended): aaje quote kyarey automatic 'Expired' nathi thatu ane payment 30 divas fix chhe. Udaharan: Org A validity 15 divas, payment 45 divas: 15 divas pachhi quote automatic 'Expired', invoice no due-date 45 divas thi. Kai save na kare tya sudhi aajna jevu j (auto-Expire nahi, 30 divas). **BANI GAYU (23 Dec), dev par real routes, real expiry pass ane browser thi tapasyu:** save pehla preview kahe che ketla open quote tarikh vatavi gaya chhe (te save pachhi Expired thashe); tame lakhelo divas hamesha jite; sales order bani gayo hoy tevo quote Expired nathi thato (mari review no sudhaaro). **Live ma scheduler chale chhe ke nahi te tapasyu nathi** (Expired fakt scheduler chale tyare j thay).

### D29. Designation ane grade ni list (B14): tamaro jawab 23 Dec 2026
- **Ha, designation + grade ni list kram sathe** (recommended): aaje designation darek person ma free text chhe (`org_designation`), koi master nathi. Org list banave (udaharan G1, G2, G3, kram sathe); pachhi probation ane notice **grade pramane** alag rakhi shakay, 'employee category' sathe. List na banave to aajnu j chalu. Pehlo bhag (list + kram) nano chhe. "Grade pramane" policy mate Resolver ma "grade" ek navo scope umervo pade (maro anuman, haju vachyu nathi): e moto badlav chhe, etle pehla brief ane read-only evidence, pachhi tamari sathe check, pachhi build. **Banavvanu baaki.**

### D30. CRM 'Jeet / Haar' stage: shared list ma thi chuntay (B11): tamaro jawab 23 Dec 2026
- **Hamna ni shared stage list ma thi 'jeet' ane 'haar' chuntay** (recommended): aaje stage ni list (`crm_picklist_values`, field `opportunities.sales_stage`) ma organisation nu column j nathi, etle badha organisation ni stage list ek j chhe. Tame **nanu, surakshit** raste kahyu: darek organisation Master Setup ma shared stages ma thi potani 'jeet' ane 'haar' stage chunte (kai save na kare to `Closed Won` / `Closed Lost`); darek organisation ni alag stage list **banavvi nathi** (te moto alag project, pachhi jarur lage to). Badlata pehla screen batavshe "ketla deal juni stage ma chhe" (jethi juna deal ni ganatri khotti na thay). **Banavvanu baaki**, Loss reasons (D27) ane Quote terms (D28) pachhi.

### D31. Outreach limits default (B12): tamaro jawab 23 Dec 2026
- **Example j rahe, default junu**: tamara 2/hafta ane 9 PM-8 AM ek click no example (Recommended button) chhe; jyaa sudhi organisation te save na kare tya sudhi koi limit nahi (junu behaviour). Sending badha ne bandh chhe etle live ma kai farak nathi; pachhi tame kaho to default badlish. **Aa j rite banavyu chhe** (B12 pehla thi).

### D32. Designation + grade ni list (B14): tamara chaar jawab 23 Dec 2026 (D29 no vistaar)
Maro evidence (`_evidence/b14-grade-evidence-20261223.md`): aaje koi master list j nathi (`org_designation` darek person ma free text, 43 row live; grade Mobility ma 'je lakhelu hoy te' list tarike), ane **koi policy (probation, notice, leave, approval, payroll) designation ke grade par nirbhar nathi**. Tame chaar vaat nakki kari:
1. **List nu swarup:** darek pagathiyu = **grade + designation** (ek j list, kram ma): G1 = Trainee, G2 = Executive, G3 = Manager.
2. **Grade ke category:** koi karmchari Contract (category) pan hoy ane G3 (grade) pan, ane banne ni policy hoy to **grade ni policy jite**; grade ni na hoy to category ni lagu. Kram: person > department > **grade** > category > organisation. Aaje koi grade policy nathi etle junu badhu j rahe. ('G3 ane Contract' sanyog ni ek policy nathi.)
3. **Grade koni pase thi set thay:** **HR, Add/Edit Employee ma ane navi joiner ni offer ma.** (Aaje Add/Edit Employee ma grade no box j nathi; navo 'Grade' select jodvo padshe.)
4. **List ni fareej:** **pehla list batavo, fareej pachhi.** Mobility ma grade drop-down organisation ni list kram ma batave; jyaare org e list banavi hoy tyare 'navo grade lakho' option chhupay; list ma na hoy tevo grade refuse karvo te pachhi tame kaho tyare. Junu typed grade (jem ke G5) list sathe match karvu ane baaki ne 'list ma nathi' batavvu te alag command.
- **Kram:** **A (nano): BANI GAYU (23 Dec), dev par real routes ane real Mobility screen thi tapasyu:** list no area + pehlo reader (Mobility grade drop-down: "G2 - Executive", 'navo grade' nahi); migration nahi, Resolver ne hath nahi; kai refuse nathi thatu. **B (motu, pachhi):** Add/Edit Employee ma Grade, ane probation/notice **grade pramane** (Resolver ma navo 'grade' scope, lagbhag 9 back-end + 4 front-end file). Fakt probation ane notice pehla (leave ane task deadline pachhi). **Banavvanu baaki.**

### D33. Capability level na 5 shabdo (B3, slice 2): tamaro jawab 23 Dec 2026
- **Badhe ek j set (Recommended):** je organisation e Levels ma shabdo badlya nathi tene badhi jagya e **Awareness, Working Knowledge, Applied Expertise, Advanced Practice, Strategic Leadership** dekhay (aa shabdo aaje 13 screens vaape chhe; tamara D18 'ek j jagya' pramane). Organisation Levels (Frameworks and requirements > Levels) ma shabdo badle to **test-result screen, course sheet, employee profile list ane vakyo** ma pan te j shabdo dekhay. Level ni sankhya 1 thi 5 fix; **shabdo badalvani jagya Levels j rahe** (Master Setup ma copy nahi, ek j jagya e define). Navi organisation ne test-result par juna Expert / Advanced / Intermediate / Basic na badle aa set dekhase: **jaan-bujhi ne badlelu shabd-parivartan** (D18 pramane).
- **Server ma pan fix:** level umervu / kadhvu API ma pan bandh (aaje fakt screen ma bandh hatu).

### D34. Task priority na shabdo (B2, slice 2): tamaro jawab 23 Dec 2026
- **Badhe: screens, reports, export, AI jawab (Recommended):** Urgent ne 'P1' kaho to task screens, My dashboard, CSV import, Automation, reports, export ane AI na jawab ma 'P1' dekhay. Database ma shabdo 'Urgent' j rahe (key), koi junu data badlay nahi; label fakt Master Setup ma. **Sathe sudharo:** CSV import ma Urgent ab Medium nathi banto; bulk job-role panel, new-project form, Automation create-task ane My dashboard chart ma Urgent ane potana shabdo chale; Create Task ma label bhulthi pan save nathi thatu. Support ticket (Normal / High / Urgent) nu ekikaran B9 ma (live data joiye), aa slice ma nahi.

### D35. Attendance dashboard nu leave year (B15a): tamaro jawab 24 Dec 2026
- **Haa, darek organisation nu potanu year (Recommended):** be attendance dashboard (`AttendanceDashboardApiController::kpi` ane HRIT `AttendanceApiController::KPI`) April thi March nu year ane `Carbon::now()->year` vaapre chhe, etle January thi chaltu leave year hoy tya khotu dekhay. Have teo organisation nu Leave policy ma set karelu year-start vaape (`LeaveCycle::currentYearFor`, aaj no divas organisation ni potani calendar ma). Kai save na kare to junu j (April thi March).

### D36. Support ticket finish time (B9): tamaro jawab 24 Dec 2026
- **Haa, fakt badge (Recommended):** reply time uparant darek priority ne "finish hours" male, reply time jevi j working-hours ghadiyal (Task priorities ma "Count support ticket response time in working hours only" switch banne ne lagu). Time vatay to ticket par **"Late to finish"** badge ane **"Finish by"** line dekhay. **Koine khabar nathi apati** (mail, notification, escalation nahi). Priority ne finish hours na hoy to kai navu dekhatu nathi (junu j).
- **Database:** navu column `crm_sla_policies.resolution_hours` (decimal, khali chale). **Migration FILE taiyar (`2027_01_28_100000_add_resolution_hours_to_crm_sla_policies.php`), koi host par chalavi nathi; dev par tamara go pachhi, db3 par alag navo go.** Column vagar na host par pan badhu junu j chale; finish hours save karvanu "have thai shakshe nahi" kahine 422 aape.

### D37. Grade part B (B14): tamara jawab 24 Dec 2026
- **Grade ni rule jite (Recommended):** manas "Contract" (category) ane "G3" (grade) banne hoy ane banne ni rule hoy to **grade ni rule jite**. Kram: **employee > department > grade > category > organisation**.
- **Grade koi set kare:** HR, **Add/Edit Employee ma Grade select (Recommended)**. Aa form hal bija session (Organisation Management) badli rahyu chhe, etle te bhaag **B2 tarike rahyo**; hu te file ne hath nathi lagadto. Grade jyaa aaje sachvay chhe (`org_designation.level`) tyathi j vanchay chhe.
- **Fakt probation ane notice** grade pramane judaa (leave ane task deadline hal jem chhe tem).

### D38. Documents keeping time (B10), baki ni vigato: meri safe-side pasand 24 Dec 2026 (tame "badha decision safe ma leje" kahyu)
- D23 pramane: organisation retention divas lakhe, **automatic delete nahi**, samay puro thay to document par chinha. Meri pasand (tame badli shako): (1) **ek j number badhi document-prakar mate**, khali = kai nahi (junu); (2) divas **library ma umervani tarikh** (`created_at`) thi ganay, document_date thi nahi; (3) chinha **fakt manase upload karela** document par (onboarding, LMS certificate jeva bija feature na index-copy par nahi); trash ma hoy te par nahi; (4) **koi delete nahi, koine khabar nahi**; trash na 30 divas ane held purge command ne hath nahi. Kai save na kare to badhu junu j.

### D15. Kaam kyare "puru"?
- Ek area tyare j "puru" jyare teno reader, screen, flip-test ane browser pass badha green. "Pachhi karishu" ne puru nathi ganatu. Aa report ma jo kai **NOT RUN / BLOCKED / NOT REACHED** hoy, to te spasht lakhyu chhe.
