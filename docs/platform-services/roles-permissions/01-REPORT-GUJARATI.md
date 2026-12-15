# Platform Services > Roles and Permissions: final report (saral Gujarati, English akshar ma)

14 Dec 2026. Aa pehlu menu chhe. **Biju menu hu nathi chalu karto: tamari ha pachi j.**

**Update 14 Dec (tamari ha pachi):** commit, push ane PR thayu (PR numbers niche section 11 ma), ane **db3 par audit + ek nano change** thayo (section 11). Test mate dev database ma be nakli organisation (99001 ane 99002) banavi, test kari ane kadhi nakhi chhe (section 9).

**Update 14 Dec (sanje):** tame "d4 haa", "haa aa krvu che" ane "haa kri de proper" kahyu. **Trane kaam thayu (section 12). Commit / push / PR hajee nathi karyu: tame kaho etle karu.** PR #647 ane #447 tame pehla j merge kari didha, etle aa nava kaam mate nava PR banse.

Tag: **verified** = mein chalavi ne joyu. **read in source** = fakat code vanchyu. **unverified** = joi nathi shakyo.

## 1. Ek line ma

Role and Permissions screen "badhu barabar chale chhe" jevi dekhati hati, pan **andar thi gambhir surakshaa khami hati**: koi pan employee bija nu account lai shakto, juna editors khulla hata, bija organisation ni role dekhay, ane darek Save thi role ni keti rights chupchap kharab thati. Aa badhu sudharyu, test karyu ane screen ma pan sudharyu. **Production mate taiyar nathi** jyaa sudhi tame section 7 na nirnay nakki na karo ane deploy no kram (pehla backend, pachi front end) na pale.

## 2. Screens (URL)

| Screen | Address |
|---|---|
| Role and Permissions (mukhya) | `/module/organizational-management/user-management/role-and-permissions` (Organizational Management > User Management > Role & Permissions). Platform services launcher ma "Roles and permissions" pan eej screen khole chhe |
| Roles and access (nanu: landing page, email, data scope) | `/settings?s=roles` |
| Audit (kon e shu badlyu) | `/settings?s=audit` |
| Employee Directory (manas ne role aapvi) | `/module/organizational-management/user-management/employee-directory` |

## 3. Shu problem malyo, kem hato, shu karyu

| # | Problem | Kem hato | Shu karyu |
|---|---|---|---|
| 1 | **Koi pan login thayelo manas (employee pan) bija koi pan manas no role, admin flag, password, email badli shake ke teno account delete kari shake** (RP-001, sauthi gambhir) | Route par fakat "login thayelu hovu" ni check hati. Code `find($id)` karto: na organisation, na role ni check | Route platform-owner mate. Juna routes ma administrator/HR ane role no niyam (potano role nahi badlay, potani uchi role nahi aapi shake) |
| 2 | Juna Blade role/rights editors koi pan token wala mate khulla (role rename, delete, rights edit) (RP-005) | `auth` koi pan token swikare chhe ane `menu` "API" ne sidha aagal jaava de | Fakat administrator |
| 3 | Employee bija organisation ni role ni rights vanchi shake. Sidebar request ma lakhela profile no menu batave (RP-002) | Profile id ni owner check nahi | Organisation check (404). Sidebar hamesha potani j role mujab |
| 4 | **Darek Save role ni rights chupchap kadhi nakhe** (RP-003, RP-023): 388 row 41 role ma (hidden menu), 58 row jena parent hidden chhe, ane **4 screen 4th level par: Market Signals, Ingestion Engine, Product Portfolio, Sales Kit** (31 role ma View). Roles list kahe "170 screens", matrix kahe "157 of 157", Settings kahe "176" | Save "badhu delete, pachi je matrix ma dekhay te insert" karto. Matrix fakat 3 level dore chhe. "Screen" ni 3 jagya e 3 alag ginti | Save have fakat te rows ne ade je screen ma dekhay chhe. Matrix have koi pan depth (4 level pan) batave ane grant/revoke karva de. Ginti 3 jagya e ek sarkhi |
| 5 | Koi history nathi. Audit ma raw JSON (RP-004, RP-024) | `rights.changed` event katalog ma hato, koi emit nahotu karto | Darek Save / role create / rename / delete audit ma: `Saved the permissions of "HR": granted 2 screens (User Management, Role & Permissions).` |
| 6 | Administrator role mathi Role and Permissions screen kadhi shakay: pachi koi pan e screen kholi na shake (RP-011). Dev ma 2 profile (37, 40) aavi j chhe | Koi niyam nahotu | Niyam + saaf sentence |
| 7 | Be administrator ek j role ek sathe edit kare to bijo pehla nu chupchap overwrite kare (RP-012) | Version check nahi | `revision`. Jooni screen par "Someone else changed this role... Reload this role" |
| 8 | Role banavti vakhte duplicate / reserved nam ("Administrator"). Rename/delete nahotu. `client_id` nazuk (RP-006, 013, 020) | | Nava niyamo, Edit role, Delete role (fakat custom, ane jyare koi manas e role par na hoy) |
| 9 | HR, Employee Directory thi Administrator banavi shake. Pan Administrator bijo Administrator na banavi shake (RP-021, 022) | Niyam alag alag jagya e alag | Ek shared niyam (`RolePolicy`) |
| 10 | Bulk import koi pan employee kari shake (RP-018) | | Fakat administrator / HR |
| 11 | Employee form ma delete thayeli role pan dropdown ma dekhay (nava delete ni sathe aavyu, test ma pakdayu) | | Delete thayeli role nahi batave |
| 12 | Screen ni potani khami (RP-008, 009, 019, 025): HR ne "save" no button dekhay pan save na thay; unsaved edit chupchap jatu; role par koi nathi screen to chetavani nahi; right kadhya pachi "Loading roles..." kayam | | Read-only mode (HR), "Discard your unsaved changes?" dialog, search, lal-pili chetavani, 403 par saaf sentence |

## 4. Sauthi mota sudhaaro (potaani jaat ma jovo)

- **Surakshaa:** employee ab bija nu account nathi lai shakto (real stack par 20 hamla refused). Bija organisation ni role/rights 404.
- **Rights sachvaay chhe:** Save thi hidden / 4-level screen ni rights nathi jati.
- **Role management:** add, rename, describe, delete (soft), reserved / duplicate nam, built-in role protected.
- **Do administrator ek sathe:** overwrite nahi, "Reload this role".
- **Lock-out nahi:** Administrator role pase Role and Permissions screen hamesha rahe.
- **History:** Settings > Audit ma vachay tevi.
- **UX:** HR mate read-only, search (roles ane screens), role par screens ni ginti, 0-screen chetavani, unsaved dialog, saaf error.

## 5. Test kya kya karyu (badhu verified)

Darek test nu naam, kem chalavyu ane result (badhu mein chalavi ne joyu):

| Test | Kem | Result |
|---|---|---|
| **Back end automatic tests** | PHPUnit, in-memory SQLite, **asli routes, middleware, controllers ane asli Sanctum token**. 4 file: `RolePermissionsApiTest`, `UserRoleEscalationTest`, `EmployeeRoleAssignmentTest`, `RightsChangeTextTest` | **52 tests, 310 assertions, badha pass** |
| **Mutation proof (backend)** | Darek surakshaa/niyam ne jaanbujh ne pachi today (jaane bug parat aavyo) ane test "red" thay chhe ke nahi jovu. Pachi file byte-for-byte parat | **25 of 25 pakdaya** (user-signup open, legacy editors, rights wipe, stale save, lock-out, tenant check, rank rule, audit, reserved name, delete, sidebar, import, directory, nava 4-level / count / audit sentence / deleted role) |
| **Asli stack par API** | Local `php artisan serve` + dev database, 6 nakli manas, 2 nakli organisation. `rp_api_probe.cjs` | **56 of 56** (20 hamla refused, 36 administrator / directory / Settings flows, ane "role ma koi right nathi to sidebar khali, badhu nahi") |
| **Asli browser (Chromium) ma asli screens** | Admin / HR / Employee / bija organisation no admin. `rp_browser_pass.cjs` | **78 of 78 checks** (20 scenario). Pehli run ma 71 pass, 7 fail: e 7 **mara test-helper ni bhool** hati (product no checkbox native `<input>` chhe, ema `aria-checked` nathi). Helper sudhari ne e 7 (ane 3 khali pass thata check) fari chalavya: **37 of 37 pass**. (`00-PROGRESS.md` section 6b) |
| **Front end tests** | node:test + jsdom, asli hook + nakli back end. Agent e lakhya, mein pachi jate chalavya | **173 tests pass**. eslint 0 problem, tsc 0 error |
| **Mutation (front end)** | Agent e 28 pakdya (hu e 5 jate pharithi karya) | **28 of 28 (agent) + mara 5 of 5 pakdaya**; darek file SHA-256 thi byte-for-byte parat |
| **Regression** | Aa kam sathe sambandhit test file: shuru ma 46 file / 948 test, late badlav pachi bajuni 4 file / 45 test | **Mara kam ni koi failure nathi.** 6 juna failure bija modules na chhe (CRM pricing / purchase orders / GTM removed routes, ProductCanarySweep, GroupDelegateGates): inferred, saaf checkout par saabit nathi |
| **Real data audit (dev, read-only)** | `rp_db_audit.php` (fakat SELECT) | 388 hidden rows 41 role ma, 58 unplaced rows, 2 administrator profile lock-out, user 55 / 23 bija organisation ni role par, vagere (section 5a of `00-PROGRESS.md`) |
| **Phone width (390 px)** | Browser, 390 x 844 | 1024 px: barabar. **390 px (phone): role list dekhay chhe, pan permissions pane dekhatu nathi** (fixed 320 px list ne jagya nathi rakhti). Aa desktop admin screen chhe, etle badlyu nathi |

**Shu test NATHI thayu (imandari thi):** asli login form / 2FA, Employee Directory form click karine (API thi verified), Settings > Roles and access ma data scope dropdown click karine (API thi verified: landing page ane email toggle browser ma pan), puro test suite (700 file).

## 6. Baki rahelu (remaining gaps)

1. **db3 (live):** audit 14 Dec e tamari ha pachi thayo: **dev jevu j chitra** (section 11). Je tamari ha vagar nathi badlyu te niche chhe (D4).
2. **Menu rights badhi API par nahi (D1):** Add / Edit / Delete tick ghani API mate sidebar jetlu j chhe.
3. **Right vagar URL (D10):** API 403 aape chhe, pan page par grey placeholder, sentence nahi. Je role ma koi screen nathi tene badhi screen par aavu j dekhay.
4. **Ek manas ek role, "Approve" nahi, per-person exception nahi (D3).** `data_scope` vaprato nathi (D2).
5. **Data sudhaaro (D4):** db3 par karyu: profile 37 / 40 ne View, user 55 ni profile. **Baki:** user 23 (inactive), user 3 no flag, 42 profile jena par koi screen nathi, 58 hidden-parent rows. Dev par kai nathi karyu.
6. **Browser ma asli login form nathi chalavyo:** asli Sanctum token browser ma nakhyo (login form ma kai password lakhvo nahi padyo). Login / 2FA no flow aa review ma nathi.
7. **Employee Directory form ma role pasand karvi:** API ane test thi verified (asli stack par pan), pan form click karine nathi joyu.
8. **Full test suite nathi chalavyo:** aa kam sathe sambandhit 50 file chalavi (46 + 4). Tema 6 juna failure chhe je aa kam na nathi (inferred, saaf checkout par saabit nathi).
9. **Deploy no kram:** pehla backend, pachi front end. Jooni front end + navo backend vachhe 4-level screen ni rights save par jati rahe (je aaje pan thay chhe).
10. **Nano cleanup:** LMS ane Employee Directory potana alag role-niyam rakhe chhe (RolePolicy ma bheli karva ni vaat), dead file `services/organization/role-permissions.ts`.
11. **Phone width (390 px):** permissions pane dekhatu nathi (upar section 5 ma).
12. **Sidebar link par click karine screen chhodo to unsaved edit chupchap jay chhe** (browser tab band / reload par chetavani aave chhe, role badalva / Add / Delete par dialog aave chhe). Next.js App Router ma eno koi hook nathi, etle roki nathi shakyo.

## 7. Tamara nirnay

Pura gujarati explanation, example ane mari salah: **`02-DECISIONS-GUJARATI.md`**. Short ma:

| D | Vishay | Mari salah |
|---|---|---|
| D1 | Menu rights badhi API par lagu nathi (398 write route ma fakat login) | Phased: sauthi sensitive 10 pehla, 2 week shadow mode, pachi enforce |
| D2 | `data_scope` sachavay chhe, vaprato nathi | 3 jagya (employees, leave, tasks) ma shared helper |
| D3 | "Approve" right nathi, ek manas ek j role | Ek role rakho, "extra permissions per person" pachi |
| D4 | Data sudhaaro: **db3 par karyu** (profile 37 / 40, user 55); baki (user 23, user 3, 42 khali profile, 58 rows) | Tamari ha pachi, nakal sathe |
| D5 | Live (db3) audit | **Thayu** (tamari ha pachi). Migration jaruri nathi |
| D13 | **db3 par audit projector 18 Nov thi chalto nathi** (820 event ne audit row nathi) | Server par `schedule:run` / `events:project` cron |
| D6 | Administrator bijo Administrator banavi shake | Haa (LMS jevu) |
| D7 | Juna Blade editors kadhva | 2 week log pachi |
| D8 | Sidebar 5 minute cache | Focus par refetch |
| D9 | Commit / push / deploy no kram | Pehla backend, pachi front end |
| D10 | Right vagar URL nakhe to "no access" screen (shared shell) | Tamari ha pachi |
| D11 | HR ne employee dropdown ma evi role pan dekhay je e aapi na shake | Filter |

## 8. Production readiness

**Aaje production mate taiyar nathi. Kaaran:** (a) tame D1 ane D10 nakki karo, (b) D4 nu baki data tamari ha pachi sudharvu, ane db3 par audit projector chalu karvo (D13), (c) deploy no kram pale (pehla backend, pachi front end), (d) PR review nathi thayo (hajee commit j nathi).

**Surakshaa ni drashti e taiyar:** employee ab bija nu account nathi lai shakto, juna editors fakat administrator mate, bija organisation ni role nathi dekhati, Save thi rights nathi jati, lock-out nathi, history chhe. Aa badhu asli stack ane asli browser par verified. Koi database migration jaruri nathi (schema nathi badlyu).

## 9. Test records (kadhi nakhya)

Dev database ma 2 nakli organisation (id 99001 ane 99002), temna 6 nakli manas, role, rights, events ane tokens banavi test karyu. **Badhu kadhi nakhyu** (`rp_e2e_cleanup.php`): 6 token, 372 rights row, 26 event + 14 audit + 14 delivery row, 2 setting, 6 manas, 9 role, 2 organisation. **Kai baki nathi** (0 sentinel role, 0 orphan row). Table counts pehla jetla j, **ek apvad:** `tblgroupwise_rights_g2g` 6,717 > 6,722. E 5 row mari nathi: 15:26 vage (UTC 09:56) bija session e "Capability Intelligence" View 5 profile (37, 49, 50, 51, 67) ne aapyo. Token file pan delete karyo. Backend ane front-end dev server band karya (port 3000 / 8000 khali), `next-env.d.ts` parat karyu.

db3 par fakat 5 write thaya (4 View row + user 55 ni profile), tamari ha thi, before-image ane undo sathe (section 11). Dev par kai change nathi.

## 10. UI/UX review (Unslop design skill)

Skill nu pehlu pagalu "screen no sacho audit" chhe, pachi nakki karvu ke ketlu badlavu. Screens ne asli screenshot par audit kari (`_evidence/screens/`): **slop nathi** (gradient, glow, emoji, hype copy nathi; ek accent, ek icon set, quiet border). Etle skill nu niyam: **redesign nahi**, ane tame pan kahyu "unnecessary redesign nahi". Je nani vato malli te product na shared components (table header uppercase, checkbox hover, alert dialog buttons) ni chhe, etle ek screen mate nathi badli. Mane malela asli UX khami (3 alag "screens" ni ginti, audit ma raw JSON, kharab "Loading" khali sthiti) sudhari. **3 nani suggestion (tamari ha pachi):** pehli column paholi (`min-w-[16rem]`), har role-switch par 500 ms animation nai 150 ms fade, "Main Dashboard: 0 of 0 screens granted" chhupavvu. Pura table: `00-PROGRESS.md` section 6c.

## 11. Commit, PR ane db3 (14 Dec, tamari ha pachi)

**db3 (live, 128.199.17.97):**
- **Read-only audit** (`db-audit-db3-20261214.json`): dev jevu j chitra (7,026 rights rows, administrator profile 37 / 40 ne View nathi, user 23 ane 55 bija organisation ni role par, vagere).
- **Schema check:** code ne jaruri badhi table / column db3 par chhe (`g2g_event.payload` ane `g2g_audit_log.detail` `longtext`). **Koi migration jaruri nathi.**
- **Change (ek transaction, dry run pehla, idempotent):** (A) Administrator profile 37 (tenant 13) ane 40 (tenant 14) ne menu 8 ane 23 par View: 4 row (14361-14364). (B) User 55 (tenant 9) ne tenant 7 ni Administrator profile (19) mathi tenant 9 ni potani Administrator profile (25) par moved. Banne profile sarkhi rights aape chhe, fakat Simulation Learning (menu 481, tenant 7 ni) jatu rahyu. Tenant 9 ma e ek j manas chhe, kyare login nathi thayo.
- **Undo:** `DELETE FROM tblgroupwise_rights_g2g WHERE id IN (14361,14362,14363,14364);` ane `UPDATE tbluser SET user_profile_id = 19 WHERE id = 55 AND user_profile_id = 25;`
- **Verify:** navo lock-out niyam (asli code) db3 ni asli rights par: profile 37 (91 screens) ane 40 (78 screens) ne **have swikare chhe** (pehla na-manjur karto). Administrator profile bina View: koi nahi. Bija organisation ni profile par active manas: koi nahi.
- **Nathi karyu:** user 23 (inactive), user 3 no flag, 42 khali profile (4 manas), hidden-parent rows, 432 orphan / 11 duplicate rows. Tamari ha pachi.
- **Ops (code nahi):** db3 par audit projector 18 Nov thi chalto nathi, etle nava `rights.changed` events note thase pan Settings > Audit ma nahi dekhay jyaa sudhi server par scheduler (`events:project`) chalu na thay.

**PR ane commit:** **hp_erp PR #647** (https://github.com/rajeshrafaliyatriz/hp_erp/pull/647, commit `1d1f3dd9`, 19 files) ane **g2gv0 PR #447** (https://github.com/zeeltank/g2gv0/pull/447, commit `78cb4bfe`, 16 files). Banne **existing branch** (`Milan-2` / `milan1`) par, navi branch nathi banavi. Commit ma fakat mara paths j. Commits: `1d1f3dd9` (back end), `85b66f75` (docs), `70b20a2c` (bhool sudhari: docs commit ma bija session nu `workflows-schedules` folder pan chadhi gayu hatu, te branch mathi kadhi nakhyu; e files e session na working tree ma salamat chhe). **Merge no kram: pehla hp_erp, pachi g2gv0.**

**Yaad rakhjo: push etle deploy nathi.** PR merge karo (pehla hp_erp, pachi g2gv0), ane production server par backend update karo. Tya sudhi aa badhu live ma nathi.

## 12. Aaje sanje (14 Dec): D4, D1, D10

| Kaam | Sthiti | Ek line ma |
|---|---|---|
| **D4** data sudhaaro | **thayu, db3 ane dev banne par** | user 23 potani organisation ni Administrator par; Executive role (organisation 18, 4 manas) ne "Main Dashboard" nu View; dev par pan 37 / 40 ane user 55 |
| **D1** menu rights API par | **shadow mode banavyo: kai block nathi thatu** | 24 rule, 205 write route; kon roki sakat te ek table ma gane chhe; 2 hafta pachi report joi ne rule-by-rule enforce |
| **D10** "no access" screen | **banavyu, khara browser ma 23 mathi 23** | role pase screen nu View na hoy to "You don't have access to this screen"; role pase ek pan screen na hoy to "Your role has no screens yet" |

### db3 par aaje shu badlyu (traan vastu, badhi undo sathe)

1. **User 23** (tenant 1, inactive) tenant 6 ni Administrator par hato; have tenant 1 ni potani Administrator profile (1) par. Undo: `UPDATE tbluser SET user_profile_id = 16 WHERE id = 23 AND user_profile_id = 1;`
2. **1 row** (id 14391): organisation 18 ni Executive role ne "Main Dashboard" nu View (e j sauthi nichlu baseline chhe je tema Employee role pase pan chhe). Jethi e 4 manas khali sidebar ma na aave. **Aa mari potani samjan chhe**: konu su aapvu e tamaro nirnay chhe, etle fakat sauthi nichlu aapyu. Undo: `DELETE FROM tblgroupwise_rights_g2g WHERE id = 14391;`
3. **Navi khali table** `menu_right_shadow_log` (D1 no hisaab rakhva). Pehla scratch table par rehearsal karyu. Kai data nathi, code deploy thaya vagar kai asar nathi. Undo: table drop.

Dev par: 4 View row (37 / 40), user 55, user 23 ane e j navi table. Badhu before-image ane undo sathe: `_evidence/d4-change-*.json`.

### Tamare mate (nirnay / yaad)

1. **Commit + push + PR kari dau?** (haa kaho). Dhyan: `Milan-2` branch par bija session na 4 commit (Workflows and Schedules) pan chhe, push karu to e pan sathe jase.
2. **2 hafta pachi mane kaho "report joi lo".** Hu `php artisan rights:shadow-report --days=14 --connection=live` chalavi ne kai rule enforce thay te kahis. Code deploy thaya pachi j ganatri chalu thase.
3. **Performance / Compensation rule ne enforce na karvo:** e screen hidden chhe ane **koi pan role pase tena par Add / Edit / Delete nathi** (dev ane db3 banne par 0). Enforce karta HR pan band thai jaay.
4. **HR manager (3 role, 14 manas), HR executive, department head, reporting manager, recruiter** ne ghani HR screens par write right nathi, jyare route atyare tene jave chhe. 2 hafta na report par tame nakki karsho: right aapvo ke block karvu.
5. **User 3** (tenant 1): `is_admin = 1` pan Employee profile. Tame kaho e manas administrator chhe ke employee, pachi flag ke role sudharu.
6. **Navi organisation = 6 khali role** (RP-030): aaje 26 ane 27 navi organisation bani (bija e), darek ne 6 role malya jema koi screen nathi. Tame kaho to banavti vakhate Employee jeva baseline View aapi dau.
7. **Juna write routes jena par gate nathi** (RP-029): `hrms/update_user_att`, `hrms-in-time/store`, `hrms-out-time/store`, `hrms-general-setting/store` (executive / auditor pan lakhi shake), ane 4 orphan library routes. Koi screen e vaparta nathi. Tame kaho to gate lagavi dau ke kadhi nakhu.
8. **db3 par audit projector** (D13) haju chalto nathi: nava `rights.changed` events Settings > Audit ma nahi dekhay.

### Kya joi shako

- **No access screen:** HR ke employee login thai ne `/module/organizational-management/user-management/role-and-permissions` nakhe. Screenshots: `_evidence/screens/d10-*.png`.
- **Shadow report:** `php artisan rights:shadow-report --days=14` (dev par atyare khali, kemke kai chalyu nathi).
- **Dastavej:** `03-D1-ENFORCEMENT-RULES.md` (24 rule, shu judge thay ane shu nahi, enforce kem karvu), `00-PROGRESS.md` section 5c ane 9.

### Saabiti (badhu mein chalavi ne joyu)

- **D1:** 31 test (24 + 7), **30 mutation badhi pakadai**, khara server par **20 mathi 20** (shadow 10, ek rule enforce 7, kill switch 3).
- **D10:** back end 8 test + 6 mutation; front end **125 test**, **173 test (juna, kai tutyu nathi)**, 12 mutation (sub-agent) + 6 (mari) + 4 (mari vadhaaru) badhi pakadai, eslint ane tsc saaf; **khara browser ma 23 mathi 23**. Pehla be run mara test set-up ni bhul thi fail thaya (server dhimo + HR ne khali sidebar), product ni nahi: section 9b ma lakhyu chhe.
- **Test records:** dev par 2 nakli organisation (99001 / 99002) banavi, kadhi nakhi (kai baki nathi). Dev par bija session ni potani nakli organisation (99201 / 99202) pan chhe, e meri nathi.

### Haju verify nathi thayu (saachu)

Dark mode, phone width, asli login flow (token inject karyo), `next/link` thi screen badalvu, ane front end ni 14 mutation (test chhe pan mutation thi sidhdh nathi). D1 ne asli production ma nathi chalavyu (deploy baki).
