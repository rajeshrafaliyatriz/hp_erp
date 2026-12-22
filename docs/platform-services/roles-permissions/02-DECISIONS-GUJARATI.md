# Roles and Permissions: tamara nirnay (saral Gujarati, English akshar ma)

14 Dec 2026. Aa badha nirnay tamara chhe. Mein tamari ha vagar kai pan moto, jokhmi ke live data par asar karnaro badlav nathi karyo. Darek ma: **shu chhe**, **ek practical example**, **mari salah**.

Je mein joyu ane saabit karyu chhe te "verified" chhe. Je mein fakat code ma vanchyu chhe te "read in source" chhe. Je mein joi nathi shakyo te "unverified" chhe.

---

## D1. Menu rights badhi API par lagu nathi (RP-007) - sauthi mota nirnay - **phase 1 (shadow mode) banavyo, tame "haa aa krvu che" kahyu (14 Dec)**

**Aaje shu thayu:** 24 rule, jena 205 write route (employees, payroll, performance / compensation, leave configuration, expenses, attendance admin, departments, recruitment, onboarding, offboarding, mobility, disciplinary...) ne hve "role ma Add / Edit / Delete chhe?" e pucchay chhe. **Shuruaat ma kai block nathi thatu (shadow mode)**: fakat kon roki sakat te ek table (`menu_right_shadow_log`) ma gane chhe. 2 hafta pachi `php artisan rights:shadow-report` report aapse; tyar pachi j rule-by-rule enforce karishu. Kill switch: `MENU_RIGHTS_MODE=off`. Badhu dev par saabit karyu (24 + 7 test, 30 mutation, ane khara server par 20 check). **db3 par fakat navi khali table banavi** (code deploy nathi thayo, etle atyare kai asar nathi). Puro hisaab: `03-D1-ENFORCEMENT-RULES.md`.

**Be vaat tamara dhyan mate:** (1) **Performance / Compensation** na rule ne atyare enforce na karvo: e screen hidden chhe ane **koi pan role pase tena par Add / Edit / Delete nathi** (dev ane db3 banne par 0), etle enforce karta HR pan band thai jaay. Pehla rights aapva padse. (2) Bija ghana rule ma **HR manager (3 role, 14 manas), HR executive, department head, reporting manager, recruiter** ne e screen par write right nathi, jyare route atyare tene jave chhe (`profile:admin,hr`). Etle 2 hafta na report par tame nakki karsho: ae role ne right aapvo ke block karvu.

**Tamare shu karvanu (baki):** 2 hafta pachi mane "report joi lo" kaho (mane yaad apavjo). Tyare hu report vanchi ne kai rule enforce thay tem kahis.

---

(Mool salah, jema thi nirnay lidho:)

**Shu chhe:** Role and Permissions ma je View / Add / Edit / Delete tick karo chho, te sidebar ma screen dekhadvama to lagu padey chhe. Pan backend ni ghani API tene tapaselti nathi. 1,460 write route ma thi 398 ma fakat "login thayelu hovu" j joiye. (verified: route list)

**Example:** HR role ma "Employee Directory > Edit" untick karyu. HR ne sidebar ma e screen nahi dekhay. Pan jo koi HR user browser ma direct API URL jaanto hoy ane e route par bijo role-check na hoy, to e edit API chalavi sake. Etle Add / Edit / Delete tick hajee "sidebar mate" chhe, "kharekhar taalu" nathi.

**Mari salah:** Ek saathe badhu nahi. Pehla sauthi sensitive 10 module (employees, compensation, leave, rights) thi shuru. Pehla 2 week "shadow mode": block nahi karvu, fakat log karvu ke kon kya ne roki sakat. Pachi j enforce. Jethi achanak "Forbidden" aavi ne loko nu kaam na atke.

**Tamare shu karvanu:** "Haa, phased enforcement" ke "Atyare nahi" kehvu.

---

## D2. `data_scope` (RP-014)

**Shu chhe:** Role ma "Data scope" (potana record / department / badha) sachavay chhe, pan koi query ene vanchati nathi. Settings > Roles and access screen e pan saachu kahe chhe: "Data scope is recorded, not enforced". (verified on screen)

**Example:** "Reporting Manager" ne "only my team" scope aapyo. Chhata e badha employees joi sake chhe, kemke employee list scope jovati nathi.

**Mari salah:** Pehla 3 jagya (Employee list, Leave, Tasks) ma ek j shared helper thi scope lagadvo. Tya sudhi "not enforced" lakhelu rakhvu. Ardhu kaam kari ne "enforced" kehvu nahi.

---

## D3. "Approve" right, ek manas = ek j role, per-person exception (RP-015)

**Shu chhe:** Model ma View / Add / Edit / Delete / Dashboard / Mobile chhe. "Approve" nathi. Ek manas ne ek j role (`user_profile_id` ek j column). Per-person allow/deny exception code ma chhe, pan dev ma 0 row ma vaprayu chhe ane tena mate koi screen nathi.

**Example:** Priya "Reporting Manager" pan chhe ane "Trainer" pan. Atyare ek j role hovathi tene ek j pasand karvo pade.

**Mari salah:** Ek manas = ek role rakho (saral ane surakshit). Pachi "extra permissions per person" nani list tarike umero. "Approve" tick tyare j umero jyare koi workflow (leave / expense approval) ne sachi jaroor pade. Nahi to khali tick hase jena par kai chalse nahi.

---

## D4. Data sudhaarva - **karyu (db3 ane dev banne par), tame "d4 haa" kahyu pachi (14 Dec)**

14 Dec e tamari ha pachi mein **db3 par pan audit karyo: dev jevu j chitra**. Pachi tame "d4 haa" kahyu, etle bakina sudhaara pan db3 ane dev banne par karya (before-image ane undo sathe: `_evidence/db3-change-20261214.json`, `d4-change-db3-20261214.json`, `d4-change-mysql-20261214.json`). Je kai nathi karyu te tamari pasand mate chhodyu chhe: niche juo.

| Shu | Kem problem chhe | db3 par | Mari salah (baki mate) |
|---|---|---|---|
| Administrator profile 37 (tenant 13) ane 40 (tenant 14) ne Role and Permissions nu View nathi | Aa administrators (3 active manas) screen kholi nathi sakta, ane navo niyam em ne Save pan nathi karva deto | **Karyu:** 4 View row (menu 8 ane 23) umeri, fakat View, potani organisation ni stamp sathe | - |
| User 55 (tenant 9, active) tenant 7 ni Administrator profile par | Ek organisation no manas bija organisation ni role thi chale chhe | **Karyu:** tenant 9 ni potani Administrator profile (25) par move karyo. Banne profile sarkhi rights aape chhe, fakat menu 481 (Simulation Learning, tenant 7 ni) jatu rahyu. Tenant 9 ma e ek j manas chhe, ane e kyare login thayo nathi | Undo: `UPDATE tbluser SET user_profile_id = 19 WHERE id = 55 AND user_profile_id = 25;` |
| User 23 (tenant 1, **inactive**) tenant 6 ni Administrator par | Inactive etle login nathi thai shakto, atyare harmless | **Karyu (db3 ane dev):** tenant 1 ni potani Administrator profile (1) par move karyo (role e j rahi, fakat potani organisation ma) | Undo: `UPDATE tbluser SET user_profile_id = 16 WHERE id = 23 AND user_profile_id = 1;` |
| User 3 (tenant 1): `is_admin = 1` pan profile Employee | Flag ane role ek bija sathe mel nathi khata. 60 administrator ma thi 46 par e flag nathi, etle aadhunik code e flag vaparto j nathi | **Nathi karyu** (tame "haa" kahyu, pan "shu sachu chhe" e kahyu nathi) | Tame kaho: e manas administrator chhe ke Employee? Pachi e mujab flag ya role sudharu |
| Profile jena par koi screen nathi (db3: 4 active manas, badhi tenant 18 ni "Executive" role par; dev: tenant 22 ni 3 role, 22 manas, `role_key` vagar) | Teo ne sidebar khali dekhay chhe ane badhi screen par grey placeholder aave chhe (D10) | **Aanshik karyu (db3):** Executive role (profile 91) ne fakat "Main Dashboard" nu View aapyu: e j sauthi nichlu baseline chhe je tenant 18 ni Employee role pase pan chhe (1 row, id 14391). Dev par kai nathi karyu: e 3 role ne `role_key` nathi, etle e tamara hath ma chhe | Baki screen tame role pramane View aapo. Undo: `DELETE FROM tblgroupwise_rights_g2g WHERE id = 14391;` |
| 11 duplicate (profile, menu) jodi ane 432 jooni menu ni row | Kaun si row jite te random, gandagi | Nathi karyu | Duplicate: role ni agali Save aapo-aap saaf kari de chhe. 432 jooni row (menu j nathi): Save ene haath nathi lagadti, etle alag cleanup |
| 58 active menu row jena parent hidden chhe (1,061 grant, 26 role) | Matrix ma dekhata nathi, grant/revoke nathi thai shakta | Nathi karyu | Parent ne unhide karvo ke e rows nu cleanup: tame batavo. Have save ene kharab nathi karti (fix thayu) |

Dev par pan have aa badhu thai gayu chhe (37 / 40 ni 4 View row, user 55, user 23): `rp_d4_apply.php` baki banne database par ek j transaction ma chalyu; biju vakhat chalavo to kai karto nathi.

**Navi vaat (mari bhul nathi, tamara dhyan mate):** db3 par aaje 11:22 ane 11:23 UTC e **be navi organisation (26 ane 27) bijaa koi e banavi** ane darek ne 6 standard role (reporting manager, department head, HR executive, executive, auditor, recruiter) malya jema **koi screen nathi**. Etle 53 khali profile thaya (jena par atyare koi manas nathi). Navi organisation banavo tyare darek vakhat 6 khali role ume rahe chhe. Jyare e role par koi manas muko tyare te manas ne "Your role has no screens yet" dekhase (D10). Tame kaho to organisation banavatiye e 6 role ne Employee jeva baseline View aapi dau.

---

## D5. Live (db3) par fakat vanchvanu audit - **thayu, tamari ha pachi (14 Dec)**

Pehla permission system e roki hati ("Unauthorized Access"), mein bypass nathi karyu. Tame "db3 ma change kari de" kahyu pachi audit chalyo: `_evidence/db-audit-db3-20261214.json` (39 measures, kai error nathi) ane schema check `rp_db_schema_check.php db3`: **db3 par code ne jaruri badhi table / column chhe, migration jaruri nathi**.

---

## D6. Administrator bijo Administrator banavi shake? (RP-022)

**Shu chhe:** Employee Directory ma "tamari potani role jeva ke tenathi uchi role na api shakay" evo niyam hato. Eni asar thi Administrator pan bijo Administrator nahi banavi shakto hato. LMS screen ma aa rite nathi chalu (LMS-235: administrator koi pan role aapi shake). Mein LMS jevu kari didhu.

**Example:** Company e navo IT head rakhyo. Administrator ene Administrator role aapva mange chhe. Pehla e shakya nahi hatu.

**Mari salah:** Raakho. Dar vakhte kon ne Administrator banavyo te Settings > Audit ma dekhay chhe. Jo tame na-pasand karo to 1 line thi parat kari shakay.

---

## D7. Juna Blade (jooni) role-rights screens kadhi nakhva

**Shu chhe:** Juna `add_user_profile`, `add_groupwise_rights`, `add_individual_rights` jevi screens pehla koi pan token wala mate khulli hati. Have fakat Administrator mate chhe. Nava React screen sathe aa dublicate chhe.

**Mari salah:** 2 week log karo ke koi vapare chhe? Na vapre to route kadhi nakho. Atyare kadhta nathi.

---

## D8. Sidebar ma badlav 5 minute pachi dekhay (browser cache)

**Shu chhe:** Server ni check dar request par live chhe. Role mathi right kadho to e manas ni API e aavta j roki didhi (verified browser pass ma: right kadhya pachi jooni token pan tarat 403). Pan sidebar browser ma 5 minute sudhi cache thay chhe. Etle screen 5 minute sudhi dekhay, chhata click kare to roki didhelu aave. (read in source + browser)

**Mari salah:** Window focus par sidebar refetch karvu (saru ane saste).

---

## D9. Commit / push / PR ane deploy no kram

Hu kai commit ke push nathi karto. Tame kaho tyare. **Kram: pehla hp_erp (backend), pachi g2gv0 (front end)**. Kemke nava front end ne nava backend jaruri chhe (revision, role edit/delete, 4-level menu). Jooni front end + navo backend vachhe thodo samay chalshe pan 4-level screen (Market Signals vagere) nu bachav navi front end aave tya sudhi adhuru raheshe.

---

## D10. Jene right nathi te URL nakhe to "no access" screen (RP-026) - **banavyu ane khara browser ma joyu, tame "haa kri de proper" kahyu (14 Dec)**

**Aaje shu thayu:** shell have server ne puche chhe "aa role ne kai screens kholvani chhoot nathi" (`/user/ajax_screen_access_g2g`). **Jo role pase e screen nu View nathi** to grey dabba ne badle lakhelu aave chhe: **"You don't have access to this screen"** (sathe "Back to my screens" button). **Jo role pase ek pan screen nathi** to: **"Your role has no screens yet"** (kayam grey dabba nahi). Administrator ne kyare pan roke nahi. **Jo server no jawab na aave (juno server, error) to screen pehla jevi j khule** (e fakat salah chhe, taalu nathi; asli taalu screen ni potani API j chhe). Role ni Save pachi jawab fari vanchay chhe.

**Saabiti:** real Chromium ma 23 mathi 23 check pass (admin screen khole chhe; HR ane employee Role and Permissions no address nakhe to "no access" juve chhe ane screen ni API bilkul nathi bolavati; je screen role pase chhe te khule chhe; dashboard kyare roke nahi; role vagar nu manas "no screens yet" juve chhe; server 404 aape to screen khule chhe; View aapya pachi fari khule chhe). 125 + 173 test, 12 + 6 + 4 mutation pakadaya, eslint ane tsc saaf.

**Ek vadhaaru mein karyu:** sidebar no nakal browser ma 5 minute rakhay chhe. **Khali menu** e nakal ma na rakhvi, nahi to "no screens yet" juta manas ne administrator e screens aapya pachi pan e j dekhaat. 5 test ane 4 mutation sathe.

**Baki (nirnay nathi, jaaneva mate):** je pages potani content aape chhe (dashboard, documents, my learning, signals) te gate ma nathi (jaanbujhine). Dark mode ane phone width joya nathi. Hajee commit nathi thayu.

---

(Mool salah, jema thi nirnay lidho:)

**Shu chhe (verified):**
1. Employee ke HR (right kadhya pachi) screen no address direct nakhe to API tene 403 aape chhe (data surakshit chhe). Pan page par fakat grey placeholder dekhay chhe, koi sentence nathi.
2. Je manas ni role ma ek pan screen nathi tene badhi screen par aavu j dekhay chhe.
3. Shared shell content-map thi screen kholi nakhe chhe bhale sidebar ma na hoy. Etle kai screen ma API gate na hoy to data pan dekhay (D1 sathe jodayelu).

**Example:** Employee ne email ma purani link aavi. Teno role e screen mate allowed nathi. Tene "Tamne aa screen no access nathi, administrator ne puchho" kehvu joiye. Atyare grey dabba dekhay chhe.

**Mari salah:** Shell ma ek nano "No access" screen (sidebar load thaya pachi address menu ma na hoy to). Aa shared file (`gtg-app-shell.tsx`) chhe, badhi screen ne asar kare. Etle tamari ha pachi j. Role and Permissions screen par mein potani jagya e (403 par saaf sentence) sudharyu chhe.

---

## D11. HR ne employee form ma evi role pan dekhay je e aapi nathi shakto

**Shu chhe:** Employee Directory ma role dropdown ma badhi role dekhay (HR ne pan "Administrator"). Save par server saaf sentence sathe 403 aape chhe ("You can only assign a role below your own."), etle surakshit chhe, pan dropdown ma batavi ne pachi roki levu saru nathi.

**Mari salah:** Dropdown ma HR ne fakat te j role batavi je e aapi shake. Nani vaat chhe, tamari ha pachi.

---

## D12. Roles ma "hardcoded" shu chhe (jaanvaa mate, nirnay nathi)

- Route par `profile:admin,hr` jevi role-key checks hardcoded chhe. Role no stable key (`administrator`, `hr_manager` ...) saaro chhe, nam badalay to pan kaam chale. Eno matlab: "kaun admin" code ma chhe, "admin ne kai kai screen" matrix ma (badlay shake).
- Juna 9 role (tenant 17 ane 22) ne `role_key` nathi. Teo ne exact nam ("Admin", "HR") thi olkhay chhe. Nam badalo to olakh jashe. Mari salah: te 9 ne role_key aapi devi (data sudhaaro, D4 jevi).
- `lib/gtg-nav-visibility.ts` ma role ni yaadi chhe pan koi vaparto nathi (fakat lakhan). Kai asar nathi.

---

## D13. db3 par audit projector chalto nathi (ops, code nathi)

**Shu chhe (verified):** db3 par `g2g_event` taaja chhe (chhello event 14 Dec 10:33 UTC), pan `g2g_audit_log` **18 Nov** par ubhu chhe: 820 event ne audit row nathi. Aa kaam server no scheduler (`events:project`) kare chhe.

**Example:** Role ma Save karyu. Event db3 ma note thay chhe, pan Settings > Audit ma dekhatu nathi, kemke projector chalto nathi.

**Mari salah:** Server par `schedule:run` cron (ke `events:project`) chalu karvo. Mein pachlo backlog (820 event, badhi organisation) nathi chalavyo: e badhi organisation na audit ma write chhe, aa kaam ni bahar chhe.
