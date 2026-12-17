# Field settings: tamara nirnay (saral Gujarati, English akshar ma)

16 Dec 2026. Aa nirnayo mate database ma kai pan badalvanu nathi. CODEX-HANDOVER.md na 17 Dec owner-approved amendment pramane Codex private-index commits push kari ane PR banavi shake chhe; merge ane deploy Milan j karse. Darek mudda ma: **shu chhe**, **udaharan**, **mari salah**, **tamare shu kehvanu**.

---

## A. Tamare "haa" ke "na" kehvanu chhe (6 mudda)

**1. Quote ma thi Sales Order, ane Sales Order ma thi Invoice.**
*Shu chhe:* CRM ma "Quote ma thi Sales Order banavo" ane "Sales Order ma thi Invoice banavo" evi be rite navo record bane chhe. Aa be raste custom field puchhata nathi.
*Udaharan:* tame Sales Order ma "PO number" field ne **Required** karyu. Quote ma thi Sales Order banavo to PO number puchhatu j nathi, ane e khali rahi jay chhe.
*Mari salah:* **Haa**, fakt Required field mate: banne raste server ma check umerva ane e dialog ma "Additional details" section batavvo.
*Tamare:* "haa" ke "na".
*Codex no nirnay (17 Dec 2026):* **haa**. Required custom fields banne conversion routes par server-side check thashe ane existing project dialog pattern ma "Additional details" batavાશે.

**2. Employee import ma custom field na column.**
*Shu chhe:* Excel/CSV thi ek sathe employees import thay chhe; aaje tema custom field na column nathi.
*Udaharan:* 200 employees ni "Emergency contact number" ek sathe bharvi.
*Mari salah:* **Pachhi**, alag kaam tarike. Tene darek row nu result joiye (kai row ma kayu field khotu) ane e nano kaam nathi.
*Tamare:* "pachhi" ke "aaje j".
*Codex no nirnay (17 Dec 2026):* **pachhi**. Import ne alag, per-row result vala kaam tarike rakhyu.

**3. Directory ma "Columns" chooser.**
*Shu chhe:* aaje custom field na column window ni width pramane dekhay chhe (motu window 3, madhyam 2, nanu 1, mobile 0). Export CSV ma badha field aave j chhe. Chooser = darek manas potani pasand na column pasand kare.
*Mari salah:* **Aaje width no niyam j rakho.** Chooser pachhi.
*Tamare:* "rakho" ke "chooser joiye".
*Codex no nirnay (17 Dec 2026):* **rakho**. Haju chooser nahi; jo pachhi chooser aave to project ma already vaprati dropdown/select UI j reuse thashe, navi visual pattern nahi.

**4. Launcher no juno subtitle.**
*Shu chhe:* 9-grid ma Field settings tile nu lakhan juna jamana nu chhe ("Add the fields this organisation needs to records the product ships..."). Te file `packages/platform-services-core/src/registry.ts` ma chhe, jema biji session na na-commit karela pheraphar chhe, etle hu bijani file ne aadi na aavun.
*Mari salah:* **Haa**, hu chhelle ek nano patch tarike badalish.
*Tamare:* "haa" ke "na".
*Codex no nirnay (17 Dec 2026):* **haa**, pan S9c ma registry file anya session thi clean hoy tyare j nano patch karishu.

**5. Phone no niyam: 7 thi 15 digit.**
*Shu chhe:* aaje ek pan digit vagar nu lakhan ("N/A") pan phone number gaNay chhe.
*Mari salah:* **Haa**: 7 thi 15 digit (+, space, - chale). PHP, TypeScript ane test na udaharan ek sathe badlish.
*Tamare:* "haa" ke "na".
*Codex no nirnay (17 Dec 2026):* **haa**. 7–15 digits; `+`, space ane `-` allowed. PHP, TypeScript ane shared vectors sathe badlase.

**6. Pancha manas (5 outsiders) ane ek platform-owner login.**
*Shu chhe:* "navo manas ekla ekla kari shake?" nu sacha praman te j chhe. Hu nahi.
*Udaharan:* HR / office na 5 manas jemne aa screen kyarey joyi nathi; ek bija pase platform-owner login (field "All organisations" ne offer karva mate).
*Mari salah:* tame vyavastha karo. Goal-card, observer script ane result table hu taiyar karish (aa kaam haju baki chhe).
*Tamare:* manas nu naam / samay.
*Codex no nirnay (17 Dec 2026):* outsiders na naam/time hu kalpish nahi. Test kit taiyar karvanu chhe; actual five-person test owner participants male tyare j pending rehse.

---

## B. Aaje mein pote lidhela nirnay (pacha vali shakay; tame "na" kaho to badli dau)

1. **Editor ma fakt be tab: "Add employee" ane "Edit employee".** Pehla "detail" ane "list" tab pan batavta hata; te khali (404) aavta.
2. **Up / Down button field ni potani section ma j farey.** Biji section ma nahi.
3. **Number ni limit fakt sadi sankhya** (5, -5, 2.5). ".5", "5." ane "1e2" have refuse thay chhe (pehla save thata hata ane limit lagti nahi).
4. **CSV export ma je cell "=", "+", "-" ke "@" thi sharu thay, tema aagal apostrophe (') mukay chhe**, jethi Excel te ne formula tarike chalave nahi. *Trade-off:* "+91 98200 11111" Excel ma "'+91 98200 11111" jevu dekhay shake. *Salah:* suraksha rakho.
5. **Juno answers route rakhyo chhe**, pan have te navi engine upar chale chhe (rights, sensitive, required, badhu same). *Deploy no kram:* pehla back end, pachhi front end.
6. **Audit Log ma:** field ni darek pheraphar (banavyu, badlayu, hide, show, move, offer, switch) ane darek answer ni pheraphar noondhay chhe. **"Sensitive" field ni value kyay save thati nathi**, fakt "badlayu" evi noondh.
7. **Directory:** custom column width pramane (3/2/1/0) ane export ma badha field; list filter fakt tene male je badha records joi shake; jeno navo record hamna j bane te tena field bhari shake (jyare record ma haju ek pan answer na hoy); reports ma role-limited ane sensitive field aave nahi.
8. **Add Employee:** organisation na sawal aavi na jay tya sudhi "Next" ane "Create" baand (pehla khali list sathe check thatu hatu).
9. **Edit employee:** darek field tena "place" na bhag ma dekhay; save ma fakt je answer badlayo te j jay.
10. **Leave apply:** drawer ma "Reason" ni niche organisation na sawal; "Required" Leave field hoy to te vagar apply na thay (aaje live ma Leave no ek j field chhe ane te optional chhe, etle koi ne roke nahi).

---

## C. Pehla thi chalu defaults (D4 thi D17; tame badlo nahi tya sudhi)

D4 platform field fakt platform owner banave. D5 delete button nahi: "Hide from forms" (answers rahe). D6 "Required" navi save par lagu, juna record ne rokay nahi. D7 ek "Sensitive" switch. D8 ek record par 40 field, ek field ma 50 choice. D9 taiyar format (phone, e-mail, pincode, PAN), custom regex nahi. D10 K-12 no `ALTER TABLE` code fakt report. D11 Field settings no right Role & Permissions ma apay (administrator ne male). D12 aaj na 15 records chalu j rahe. D13 jyan form ke record table nathi tyan "NOT APPLICABLE" karan sathe. D14 "file" type batavavo nahi. D15 default value, placeholder, show-when, custom pattern, per-field import/export switch: pachhi. D16 pehla Stage A, pachhi Stage B (je pura na thay te "NOT REACHED" lakhyu). D17 5 outsiders tame lavo.

Tame 15 Dec e aapela javab: **D1** Offer + ON/OFF; **D2** branch ni pasand darek field ma (default: fakt aa organisation); **D3** dev ane db3 banne ma sathe, safeguards sathe.
