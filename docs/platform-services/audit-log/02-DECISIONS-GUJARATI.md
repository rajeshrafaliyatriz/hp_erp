# Audit Log: nirnayo (saral Gujarati, English akshar ma), 15 Dec 2026 sanje

Tame kidhu hatu: "baki nu badhu kaam purun karo, je nirnayo levana hoy te tame jate lo." Etle **mein badhi vaato jate nakki kari**. Niche pehla **mein shu nakki kari ane kidhu** (tame koi pan badli shako), pachhi **je faqt tame j kari shako** te.

Tag: **verified** = mein chalavi ne joyu. **read in source** = fakat code vanchyu. **unverified** = joi nathi shakyo.

## Ek line ma halat

Backend ane screens taiyar chhe ane test karyu (niche). **Update (15 Dec raat): badhu thai gayu.** Commit + PR + merge (tame), db3 par 3 migration, key, server par code, seal (tame), pachhi tamari "kri nakh" pachhi **juni nodh nu copy (2,558) ane 6 triggers** db3 par (pehla dry-run / scratch rehearsal, pachhi asli, pachhi verify). Niche je "tamare karvu" chhe te have fakt 3 vastu chhe.

## Je mein nakki kari (tame badli shako)

| # | Prashn | Mein shu nakki kari | Kem |
|---|---|---|---|
| D1 | "Activity feed" nu shu? | Hub ma thi tile gayi; control room Audit Log ma **"Pipeline" tab** tarike chalu. Koi table drop nathi. | Control room kadho to atkela events koi ne dekhay nahi. |
| D2 | Nodh na lakhay to kaam rokvu? | Rights, role, user banavvu/kadhvu, **ane have employee nu role badalvu pan**: nodh na lakhay to kaam **thase j nahi** (closed). Baki badhu chalu, nodh alag file ma sachvay ane fari lakhaay (open). | Sensitive kaam ma "kon e karyu" te vagar kaam na thavu joiye. (verified: test ane mutation check) |
| D3 | Juni nodh kyare delete? | Koi delete code j nathi; `audit:retention` fakt ganine batave. Security ane business nodh kyare delete nahi; saadharan activity 365 divas (fakt report). | Kayda (CERT-In 2022, DPDP Act 2023) lagu pade ke nahi te **unverified**: tamara salahkar ne puchho. |
| D4 | Pagar, bank, password | Password/token/OTP/key kyare store nahi. Pagar, bank, PAN/Aadhaar: "badlayu, value chhupayeli". Email/mobile: adhuru chhupayelu. **Payment ni rakam pan "badlayu" j, ketli te nahi.** | (verified: asli mobile number ke rakam kyay nathi) |
| D6 | Speed | List 300 ms, save ma 25 ms thi vadhu delay nahi (mara anumaan; **haji maapya nathi**). | |
| D7 | Branch | Milan-2 ane milan1, koi nava branch nahi. | Tamaro 23 Nov no niyam. |
| AU-012 | Employee role badalvu | **Closed karyu (done, verified).** | |
| AU-016 | Suraksha nu mojhu | **Banne reader band karya (done, verified real stack).** Have sadharan employee faqt potani nodh juve; administrator, auditor, HR vagere pura organisation ni. Talent audit-logs ane Performance activity feed banne. Mutation check: gate kadhi nakhiye to test **fail** thay chhe. | Employee bija ni pagar/role ni vigat vanchi shakto hato. |
| Floor | Je modules haji joDaya nathi | Navu **"coverage floor"**: koi pan safal fer-far (token sathe) jenu potanu nodh nathi, tene ek line: "Asha made a change in Leave: Create holiday". **Value (pehla-pachhi) nathi**, te line pote kahe chhe. `AUDIT_FLOOR=off` thi band thay. | 780 route ek-ek joDvi shakya nahi; hamna ghanu badhu dekhay chhe. |
| Juni nodh | Juna trails | **2,721 juni nodh** (competency, performance, onboarding) navi alag table ma **copy** thai (kyay `g2g_event` ma nahi, source ne aadkyo nathi). Pachhi lavva: `php artisan audit:backfill --rollback=bf-20261215-055529`. | Automation juna events par kaam na kare. |
| Wave 1 | Mukhya route | 20 route (rights, import, user signup, school setup, department, shift, leave, pagar chukvani) have **pehla-pachhi** sathe nodh kare chhe. `leave.decided` navi vapryo, kem ke te employee ne notification mokle chhe. | |

## Haji tamare nakki karvanu (mein jate nathi kari shakto)

1. **PR merge ane deploy: thai gayu** (tame). Hu db3 par seal verify kari ane badhu barabar chhe.
2. **Server par (fakt tame):** (a) har minute `schedule:run` (tame chalavyu: te 3 kaam chalaavyu; audit na 3 kaam have schedule ma umerya chhe, `AUDIT_HMAC_KEY` hoy to j chalshe); (b) database mate restricted user (UPDATE/DELETE nahi) athva faqt triggers; (c) `AUDIT_HMAC_KEY` live `.env` ma (key mein banavi ne aapi) ane tenu copy surakshit; (d) db3 vaanchvani ijazat: **aapi didhi, vaanchyu ane migration karya**.
3. **5 sacha prashno** ("Aa karmchari no role koni e badalyo?"): aapo, hu te mujab filters ane test banavish. (Aaj sudhi kai aapya nathi.)
4. **Biji modules ma 3 bhul (mein banavi nathi, mane maltaa mali). Mein jate nakki kari:** (AU-018) import-users ma bagdeli CSV line thi 500 error: **mein sudhari didhu** (te line skip thay ane ganay). (AU-019) leave bulk decision ma employee ne notice nathi jati: **mein nathi sudharyu**, kem ke sudharu to system asli employees ne message mokle, je tamari "ha" vagar na thavu joiye; Leave na malik ne kaho. (AU-020) `DELETE /api/user-signup/{id}` organisation na academic years pan delete kare chhe: **mein vanchyu: te jaanibujhi lakhyu chhe** (signup user + academic year banave, aa tene pacho kare), fakt platform-owner mate; **nathi badlyu**, pan jaano ke organisation ma bija users hoy to pan academic years jase.
5. **"Your role has no screens yet" (AU-023): mein karan shodhyu:** aa shabdo tyare j dekhay jyare te role nu sidebar menu vaanchay ane **khali** hoy. Jene faqt "Audit" no right hoy ane biju kai nahi (mara test no user), tene sidebar khali hoy (Platform Services ni vastu launcher ma hoy, sidebar ma nahi). Asli manas ne Audit right uparant bija screens hoy to sidebar khali nathi hoy, to aa nahi aave. **Audit Log ni bhul nathi: mein band karyu (explained).** Koi ek asli manas par ek var jovanu baaki.
6. **Communication session** (REQUEST-TO-COMMUNICATION-SESSION.md): temni rule badlavani nodh faqt log line chhe, Audit Log ma nathi.
7. **Juna trails na navi nodh** (AU-025): `audit:backfill --apply` fari chalavvu (surakshit, duplicate nahi). Schedule karvu? **Ha / Naa**.
8. **Floor production ma pehla thi chalu** (default "on")? Mari bhalaman: **ha**, kem ke te fakt ek line lakhe chhe ane kaam kyare rokti nathi.

## 5 sacha prashno: mein jate nakki karya (tame badli shako)

Tame prashno nathi aapya, etle mein HR/Admin na sauthi vaaram-vaar puchaata 5 prashno nakki karya. Darek ne Audit Log ma **3 click ma** jawab malvo joiye.

| # | Prashn | Kya joyu / kya jovu | Status |
|---|---|---|---|
| 1 | "Aa karmchari no **role** koni e badalyo?" | Employee Directory, employee kholo, **History** tab | real stack par verified (role change nodh) |
| 2 | "Aa **role** (ni data scope / permission) koni e badli?" | Roles and Permissions, role, **History** | real stack par verified |
| 3 | "Aa karmchari no **mobile / department / profile** koni e badlyo, ane pehla shu hatu?" | History tab, row par click, **What changed** | real stack par verified (mobile adhuru chhupayelu) |
| 4 | "Koi e **khotu password** nakhi login no prayatn karyo?" | Audit log, Module = Sign-in and security | real stack par verified |
| 5 | "Aa **leave type** koni e banavyo / badlyo / band karyo?" | Audit log, Module = Leave | real stack par verified |

Nota: "pagar chukvani koni e reverse kari?" jeva prashno nodh lakhe chhe pan fakt sqlite test ma tapasyu chhe, asli stack par nahi.

## Haji baaki (sachche)

MariaDB **10.1.48** par DDL ane triggers chalavya (scratch par pass, pachhi asli); poori app tyare 10.1 par chale chhe te asli manas na upyog thi j jaanvu; append-only triggers db3 par **chalu** chhe, dev par nathi (dev ma biji sessions na tests nodh delete kare); restricted database user baaki (tamaro kaam); load/p95 maap nathi; module screens ma history tab faqt 2 jagya e (employee, Roles): Capability, LMS, Development Plans, Workflows, Schedules, Communication, Process Builder ma haji nathi; floor ma ~625 route ne value nathi; Blade pages (session login) ane anonymous forms floor ma nathi.
