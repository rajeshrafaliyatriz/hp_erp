# Audit Log: antim report (saral Gujarati, English akshar ma), 15 Dec 2026 sanje

Aa menu (Platform Services, Audit Log) nu kaam **dev par purun** chhe. **Update (15 Dec raat): tamari ijazat pachhi commit + PR thayu ane db3 par 3 migration thai gaya (rehearsal, backup, ek-ek karine, verify).** Live application no **code haji deploy nathi thayo** (tamari ane PR merge pachhi). Pachhi tamari "ha" vagar hu biju koi menu chalu nahi karu.

## 1. Pehla shu khotu hatu (verified)

1. Juno Audit screen **adhuri vaat** batavto: te ek nakal table vaanche chhe je scheduled job thi bhaaray chhe, ane aa job koi server par chalti hovanu confirm nathi. Dev par **7,482 mathi 4,289 (57%) events** screen par aavta j nahota.
2. Group admin ni asli ohkh nodh thati j nahoti (`acting_for_id` 0 events ma).
3. Role no "data scope" badalvu, employee no profile badalvu, login/login-fail: koi nodh nahotu.
4. Audit Log par click karta **Profile** ma pahunchavanu karan: Settings screen role-key jue chhe, jyare menu rights thi batave chhe (read in source). Navi screen ma ae samasya nathi (browser ma joyu).
5. **Suraksha nu mojhu (AU-016, verified):** koi pan employee Talent audit-logs ni API thi organisation na badha events (payload sathe) vaanchi shakto; Performance feed pan khulli hati. **Have banne band (real stack par nihalyu).**
6. **Mari potani bhul (AU-017, verified):** navi screen ma **administrator pan "full tier" ma nahoto** (fakt auditor), etle Export ane Technical details administrator ne nahota malta. Sudhari didhi; test ane mutation check sathe.

## 2. Shu banavyu (backend, dev par, verified)

- Event store ma 12 navi jagya (nam, module, vakya, outcome...) + field-fer-far table + seal table + juni nodh mate alag table: **3 migration, dev par ane (15 Dec raat) db3 par pan.**
- Darek event je moment e lakhay tyare **actor nu nam, record nu nam, module, ek vakya** sathe sachvay (juna ~115 writers ne kai badlavvu na pade).
- **Navi API `/api/audit/*`:** list, detail, filters, export (CSV, pote pan nodhay), health, record no history, My activity. Organisation alag-alag, role mujab dekhay.
- **Coverage floor:** je modules haji joDaya nathi, tema pan darek safal fer-far ni ek line ("Asha made a change in Leave: Create holiday"), value vagar. Anumaan (static): **1,486 mutating route mathi 498 (33.5%) potani nodh lakhe, 625 (42.1%) floor thi dekhay**; 287 web page (session login) fakt token hoy to.
- **Wave 1: 20 route** (rights, import, user signup, school setup, department, shift, leave, pagar chukvani) have **pehla-pachhi** sathe nodh kare, business transaction ni andar; rakam kyare store nahi.
- **Juni nodh:** 2,721 juni entries (competency, performance, onboarding) navi table ma copy; sources ne aadkyo nathi; nodh `g2g_event` ma nathi (Automation te par kaam na kare). Undo: `audit:backfill --rollback=bf-20261215-055529`.
- **Workflows ane schedules** na events have shabdo ma ("Asha switched on the automation Welcome new hire").
- Seal/verify, triggers (`audit:guards`), spool, retention-report (delete nahi) commands.

## 3. Screens (browser ma joya, verified)

Auditor, administrator, employee, role-key vagar no user; 1440 ane 390 px; keyboard (Tab, Enter, Escape, focus pacho aave); axe-core: audit na bhaag ma **0 violation**; **0 console error**. List divas pramane, vakyo shabdo ma, koi ID nahi; row khole to pehla-pachhi (ane juni nodh mate "Old log entry" note); Export CSV; Technical details (fakt administrator/auditor); search ("Esha"); "Done by" filter; Reset. **History tab** employee drawer ma ane **History drawer** Roles and Permissions ma (fakt full tier).

## 4. Test (sachche sachu)

- **91 unit/regression tests, 1,269 assertions OK** (audit + employee/role tests).
- **Real stack (dev, real routes, real tokens):** smoke 26/26; floor + AU-016 18/18; wave 1 (leave types) 11/11.
- **Asli MariaDB 10.4.32 (tamari live 10.1 nahi): 27/27**: migrations (re-run), FULLTEXT, strict mode, 70,000 akshar ni juni entry, triggers UPDATE/DELETE rokay, seal/verify, chhedkhani (trigger kadhine badle to pan; TRUNCATE) seal thi pakadaay.
- **Mutation checks: 8/8 unit + 3/3 real stack** (gate kadhi nakhiye to test fail thay chhe; files barabar pacha mukya).
- Front end: format tests 35/35, eslint saaf.
- Test organisations darek vakhte kadhi nakhya (SELECT thi 0 baki).

## 5. Haji nathi thayu (sachche)

Code deploy nahi (PR merge ane deploy tamara hath ma). db3 par fakt 3 migration thaya (khali tables); **juni nodh nu copy (`audit:backfill`) ane triggers db3 par nathi karya**. **MariaDB 10.1.48 par DDL chalavyu ane pass thayu** (scratch tables par, pachhi asli migration); poori app 10.1 par deploy pachi j chalshe. Append-only triggers kyay install nathi. Load/p95 maap nathi; poori PHPUnit suite nathi chalavi. History tab fakt 2 screen ma. Floor ma ~625 route ne value nathi. Floor Blade pages (session login), anonymous forms, artisan/queue/scheduler na fer-far ne nathi pakadto. "Your role has no screens yet" (AU-023) fakt tyare dekhay jyare role nu sidebar khali hoy: Audit Log ni bhul nathi (explained, ek asli manas par joi levu baaki). Biji modules ma 3 bhul malya: AU-018 (import CSV 500) **sudhari didhi**; AU-019 (bulk leave decision ma notice nathi) nathi sudhari, kem ke te employees ne message mokle; AU-020 (signup delete academic years pan delete kare) jaanibujhi lakhyu chhe, nathi badlyu. **5 sacha prashno** tamari pase thi baaki.

## 6. Production mate taiyar?

**Database db3 taiyar (migration thai gaya); code deploy baaki.** Pehla (1) PR merge, (2) `AUDIT_HMAC_KEY` live `.env` ma, (3) deploy: pehla backend, pachi front end, (4) `php artisan schedule:list | grep audit` server par, (5) pachhi tamaro nirnay: db3 par juni nodh nu copy ane triggers.
