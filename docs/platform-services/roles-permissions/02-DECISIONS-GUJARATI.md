# Roles and Permissions: tamara nirnay (saral Gujarati, English akshar ma)

14 Dec 2026. Aa badha nirnay tamara chhe. Mein tamari ha vagar kai pan moto, jokhmi ke live data par asar karnaro badlav nathi karyo. Darek ma: **shu chhe**, **ek practical example**, **mari salah**.

Je mein joyu ane saabit karyu chhe te "verified" chhe. Je mein fakat code ma vanchyu chhe te "read in source" chhe. Je mein joi nathi shakyo te "unverified" chhe.

---

## D1. Menu rights badhi API par lagu nathi (RP-007) - sauthi mota nirnay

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

## D4. Data sudhaarva - **db3 par thodu karyu (tamari ha thi), baki tamari ha pachi**

14 Dec e tamari ha pachi mein **db3 par pan audit karyo: dev jevu j chitra**. Pachi db3 par fakat nichhe "karyu" lakhelu badlyu (before-image ane undo sathe: `_evidence/db3-change-20261214.json`). Dev par kai badlyu nathi.

| Shu | Kem problem chhe | db3 par | Mari salah (baki mate) |
|---|---|---|---|
| Administrator profile 37 (tenant 13) ane 40 (tenant 14) ne Role and Permissions nu View nathi | Aa administrators (3 active manas) screen kholi nathi sakta, ane navo niyam em ne Save pan nathi karva deto | **Karyu:** 4 View row (menu 8 ane 23) umeri, fakat View, potani organisation ni stamp sathe | - |
| User 55 (tenant 9, active) tenant 7 ni Administrator profile par | Ek organisation no manas bija organisation ni role thi chale chhe | **Karyu:** tenant 9 ni potani Administrator profile (25) par move karyo. Banne profile sarkhi rights aape chhe, fakat menu 481 (Simulation Learning, tenant 7 ni) jatu rahyu. Tenant 9 ma e ek j manas chhe, ane e kyare login thayo nathi | Undo: `UPDATE tbluser SET user_profile_id = 19 WHERE id = 55 AND user_profile_id = 25;` |
| User 23 (tenant 1, **inactive**) tenant 6 ni Administrator par | Inactive etle login nathi thai shakto, atyare harmless | Nathi karyu | Tame kaho: sahi profile ma move karvo ke role kadhi nakhvi |
| User 3 (tenant 1): `is_admin = 1` pan profile Employee | Flag ane role ek bija sathe mel nathi khata | Nathi karyu | Tame kaho shu sachu chhe, pachi e mujab |
| 42 profile jena par koi screen nathi (4 active manas) | Teo ne sidebar khali dekhay chhe ane badhi screen par grey placeholder aave chhe (D10) | Nathi karyu (konu su aapvu e business nirnay chhe) | Tame role pramane View aapo. Role ni screen ma have lal-pili chetavani dekhay chhe |
| 11 duplicate (profile, menu) jodi ane 432 jooni menu ni row | Kaun si row jite te random, gandagi | Nathi karyu | Duplicate: role ni agali Save aapo-aap saaf kari de chhe. 432 jooni row (menu j nathi): Save ene haath nathi lagadti, etle alag cleanup |
| 58 active menu row jena parent hidden chhe (1,061 grant, 26 role) | Matrix ma dekhata nathi, grant/revoke nathi thai shakta | Nathi karyu | Parent ne unhide karvo ke e rows nu cleanup: tame batavo. Have save ene kharab nathi karti (fix thayu) |

Dev par aa be fix (37 / 40 ane user 55) hajee nathi karya: kaho to e j script (`rp_db3_apply.php`) dev mate chalavi dau.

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

## D10. Jene right nathi te URL nakhe to "no access" screen (RP-026)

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
