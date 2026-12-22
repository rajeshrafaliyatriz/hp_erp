# Platform Services > Communication: final report (saral Gujarati, English akshar ma)

15 Dec 2026. Aa **biju menu** chhe (pehlu: Roles and Permissions). **Trijun menu hu nathi shuru karto: tamari ha pachi j.**

Tag: **verified** = mein chalavi ne joyu. **read in source** = fakat code vanchyu. **agent-read** = agent e vanchyu, mein pachi be vaat tapasi. **inferred** = anumaan. **unverified** = joi nathi shakyo.

**Commit, push, deploy no sthiti:** badhu `Milan-2` (hp_erp) ane `milan1` (g2gv0) par commit chhe. **15 Dec e tamari ha pachi push karyu: hp_erp PR #649 ane g2gv0 PR #449 (khuli, mergeable). Merge ane deploy tame karo: haju nathi thayu.** Live (db3) par fakat be khali migration (6 navi table) chadhi chhe (section 8).

## 1. Ek line ma

Aaje email, SMS, WhatsApp, push ane in-app notice mokalva na ghana alag alag raste hata, darekma alag code ane alag password, ane "Delivered" ghani vakhat fakat "server e swikaryu" hatu. Aaje **ek j Communication system** chhe: darek message ek j record (ledger) ma lakhay chhe, ek j darwaje thi jay chhe, ane screen par fakat te j kahe chhe je channel sachi rite jaani shake (email kyarey "Delivered" nahi, "Handed to the mail server"). **Tamara be test recipient sivay bija koine kai jatu nathi** (safety floor). **Production mate taiyar nathi** jyaa sudhi tame section 7 na nirnay (khaas karine D15) nakki na karo ane live par clock na chalu thay.

## 2. Screens (URL)

| Screen | Address |
|---|---|
| Communication (mukhya, 4 tab) | `/platform-services/communication` (Platform services launcher > Communication). Tab: `?tab=accounts`, `messages`, `activity`, `rules` |
| Darek module nu potanu view | `/platform-services/communication?module=hrms` (ane `talent`, `lms`, `competency`, `task`, `crm`, `organization`) |
| My Profile > Notifications (channel x category) | `/settings?s=notifications` |
| Juno Integrations (haju URL thi khule, launcher ma nathi) | `/platform-services/integration` (D2) |

Dev par aa back-end API: `/api/platform/communication/*` (overview, rules, accounts, message-types, templates, messages, explain, send) ane `/api/account/communication` (potani pasand).

## 3. Shu problem malyo, kem hato, shu karyu

| # | Problem | Status | Shu karyu |
|---|---|---|---|
| COM-001 | **Critical.** Tamari organisation ma SMS gateway na hoy to bija organisation (1 ane 6) no gateway URL ane `apikey=` dekhato hato | **Fixed** (`2b97aee6`, tenant isolation test; mutation: pachu todyu to test red) | Bija organisation no gateway have kyarey nathi aavto. **Key rotate karvi (D12): tamaro action** |
| COM-002 | **Critical.** CRM `bulk-message` + 2 proxy gate / consent / cap vagar khara mail, SMS, WhatsApp mokalta | **Fixed** (g2gv0 `05cf264b`; 35 test) | `COMM_NEXT_SEND_ENABLED=true` na hoy tya sudhi refuse |
| COM-003 | Juna Communication console 3 nakli contact ne khara message mokalto, log browser ma | **Fixed** (g2gv0 `feb112db`) | Console kadhi didhu, navi 4 tab screen |
| COM-004 | Integration save / test / delete ne fakat View right joiye | **Navi Communication API mate fixed (D15, 15 Dec, dev + live); juna Integration page nu write-right baki (D2)** | Real administrators pase write flags nathi (dev 18 mathi 2, live 14 mathi 0) hata: hve hidden row `/platform-services/communication` 22 (dev) / 25 (live) administrator ne 4 right sathe malyo. Code deploy pachi asar |
| COM-005 | SMTP / webhook tile koi sender vanchto nathi | **Partly** | Navi Accounts tab asli tables (`smtp_details`, SMS, WhatsApp) vanche chhe. Juna Integration tile haju URL thi chhe (D2) |
| COM-006 | Koi clock nathi: 8 job 6 Oct thi padya chhe | **Built, live par chalu nathi** | `communications:dispatch` + potano heartbeat + screen par strip. Live par clock chalu karvu tamaro action (D19) |
| COM-007 | "Sent" = "accepted" | **Fixed navi raste** | Ledger: waiting, sending, accepted, delivered, read, failed, bounced, not sent, unknown. Email / SMS / push "Delivered" nahi kahe. WhatsApp status Meta nu signed webhook thi (`e9ee9c61`) |
| COM-008 | `/newsletter/send` koi pan login manas thi; OTP URLs par throttle nahi | **Fixed** (`2b97aee6`) | Gate controller ma; OTP throttle |
| COM-009 | Signup-OTP public mail relay | **Fixed: 410, kyarey chalu nahi** | |
| COM-010 | Connection testers koi pan host / address par | **Fixed** (`2b97aee6`) | Private network refuse, safety floor |
| COM-011 | Plaintext credential, 3 code file ma secret | **Open: fakat report** | Code fix Stage B (D9); secret badli nakho |
| COM-012 | DLT / WhatsApp template / consent | **Built, data nathi** | Template ma compliance field, SMS segment counter, WhatsApp parameters. Tamari DLT ids / template joiye (D17, D18) |
| COM-013 | 6 template store, edit screen nathi | **Partly** | Messages tab ma darek message type nu wording edit thay (organisation override), preview |
| COM-014 | Be in-app inbox | **Stage B** | |
| COM-015 | Push sender ni file nathi | **Left out** (D17) | |
| COM-016 | Toast kaam nathi karto | **Navi screens ma toast nathi** | Inline message |
| COM-017 | My Profile ma channel pasand nathi | **Fixed** | Notifications ma channel grid |
| COM-018 | Safety floor nathi | **Fixed** | `enforce` (host thi: D13): tamara be test recipient sivay kai nathi jatu. Mari PC par verified |
| COM-019 | Juna hidden communication menu rows | Open | Kai row nathi aadi (Stage B) |
| COM-020 | Live par WhatsApp table nathi | Handled | Navo code absence sahan kare chhe (read in source) |
| COM-021 | SMTP test "Connected" aape jyare authenticate nathi thayu | Open | Navi Test e e j existing tester vapre chhe: haju sudhari nathi |
| COM-022 | Live par koi "sent" history nathi | Open | Reset / invite history Stage B |
| COM-023 | Live par debug chalu | **Tamaro action** | `APP_DEBUG=false` |

## 4. Sauthi mota sudharo (potani jaat ma jovo)

- **Ek darwajo, ek record:** `Communicator::send`. Darek message nu ledger row **pehla** khule chhe, pachi send; ek j message be vakhat nahi jay (UNIQUE key; double click safe).
- **Honest status:** email / SMS / push "Handed to ..." (Delivered nahi); WhatsApp Meta na report thi delivered / read; timeout pachi "Not sure it arrived" (**kyarey blindly retry nahi**).
- **Safety floor:** tamari PC par fakat tamara be test recipient. Production host par juna kaam jem chale chhe tem j (kai nathi toduyu).
- **Mode:** Watching only / Test only / Live per organisation (D4). Live tame j karo.
- **Clock:** potanu heartbeat; screen par "never run" ke "running, last tick ...".
- **Accounts:** organisation / module / manas; password kyarey pacho nathi dekhato.
- **Templates:** edit + preview; "send a test to me".
- **Activity:** ledger filter, "Details" ma timeline ane "why this account".
- **My Profile:** category x channel; "required by your organisation" row locked.

## 5. Test kya kya karyu (badhu verified, mein chalavya)

| Test | Kem | Result |
|---|---|---|
| **Back end automatic tests (badha Communication + padosi)** | PHPUnit, asli routes / middleware / controllers, lock script thi (bija session sathe serial). Communication, scheduler, route gate, menu rights, mail, SMS, WhatsApp, Outreach gate | **366 tests, 2932 assertions, badha pass** (7 min 6 s) |
| **Pehla na run** | Subah 20 file; bapor e 259 | 192 / 986 OK; 259 / 1773 OK |
| **Mutation proof** | Darek safeguard jaanbujh ne todyu, test red thay chhe ke nahi, file byte-for-byte parat | **14 mathi vadhare, badha pakdaya** (floor hold na kare, required type bypass, sandbox badha ne mokle, WhatsApp defect, MailSeam floor, ledger duplicate, send-time re-check, permanent refusal retry, seam double record, mail valve ignore, ek failure account lock, expiry sweep ulto, SMS stand-back kadhyu; T3a: tenant fallback, tester guard) |
| **Race (asli dev MariaDB)** | 8 process ek j message mate; kill -9 mid-send | **ALL PASS:** ek j winner, kill pachi "unknown" (kyarey be vakhat nahi) |
| **Live (db3) par migration** | Scratch table probe `zz_probe_` MariaDB 10.1.48 par; before-image; undo; SELECT | **12 mathi 12 pass**, live structure dev jevu j |
| **Front end** | node test, eslint, dead-controls, tsc (scoped) | 61 / 61, eslint 0, dead controls clean, tsc 0 error |
| **Google driver** | contract test | 7 pass (hidden) |
| **Asli browser (Chromium)** | Sentinel organisation A ane B, 1440 / 1024 / 390 px, axe-core, look-only (kyarey Send / Test nahi) | **23 page-load** (A admin: 4 tab x 3 width + row / template / Edit drawer / module view / My Profile; A employee: 4; B admin: 2), 1440 / 1024 / 390 px, axe-core. **Communication na darek page par axe 0 violation.** Ek serious colour-contrast My Profile ma Settings sidebar ni active item par (shared Settings shell, mara file nathi). **Isolation:** bija organisation (B) na admin ne A nu mailbox / message / manas kai nathi dekhayu; employee ne server e 403 aapyo ane kai nathi dekhayu. **Kyarey Send / Test / Retry / Save / Disable / Remove / Live / Add nathi dabavyu.** **7 asli khami malli, badhi sudhari (g2gv0 `499cd81b`) ane fari photograph thi confirm:** phone (390 px) par Activity table thi poru page sideways scroll (have cards); employee ne 4 red box + bekar Retry (have ek saaf vaakya); account Edit khali khulto (have saved value sathe, secret nahi); pehlo message screen par pehlo nahi (sudhaaryu); "on In the app"; nam vachche tuti jay; search placeholder kapayo |

**Shu test NATHI thayu (imandari thi):** asli email / SMS / WhatsApp delivery (tamara pase sending mailbox, WhatsApp number + approved template, SMS DLT ids nathi); live par resolver ane clock (live par clock nathi); asli login form (token inject karyo); dark mode; juna 3 screens par Test / Send (tamaro niyam).

## 6. Baki rahelu (remaining gaps)

1. ~~D15 (rights row)~~ **Thayu 15 Dec (dev + live)**; code deploy pachi asar. Real-login browser check baki (PHPUnit ane database check thi sidhdh).
2. **SMS ane WhatsApp channel koi message type ma nathi** (known defect): gateway ane approved template aavya pachi.
3. **Template test endpoint** badhi channel caller ne mokle chhe (T4 deviation): floor ni andar safe, pan faithful test nathi.
4. **Account Test (SMS)** ledger ma record nathi thatu.
5. **Juna senders on / off switch ignore kare chhe.**
6. **Person-owned Google connect flow** banavyo nathi (driver chhupo chhe).
7. **Template editor ma raw placeholder** (`{payload.task_title}`, `{term:task}`) dekhay chhe: variable chips friendly chhe pan text ma raw token chhe. Stage B ma "friendly chips" ni salah.
8. **Stage B** (D1).
9. **Live par resolver / clock test nathi** (clock nathi).
10. **Workflows session ne be nana badlav** joiye (`REQUEST-TO-WORKFLOWS-SESSION.md`): provider listing + docblock. Hu e files nathi aadto.
11. **Push nathi** (D17).
12. **Module panel ane "message mokalo" dialog banya chhe pan koi module screen ma jodya nathi** (D22; read in source: koi import nathi). "Darek module nu view" fakat `?module=` URL thi chhe.
13. **My Profile > Notifications par be set:** juno "Email" event-by-event section ane navo "Where you get messages" channel grid ek j page par chhe. Banne ni salah: Stage B ma ek list ma bheli karvu.
14. **Settings sidebar ma active item ("Notifications") no colour contrast axe ma serious** (shared Settings shell, mara file nathi).

## 7. Tamara nirnay

Poora Gujarati explanation, example ane mari salah: **`02-DECISIONS-GUJARATI.md`**. Short ma: **D15** (rights row), **D12** (SMS key rotate), **COM-023** (live debug band), **WhatsApp INR billing 31 Dec pehla**, ane je vastu fakat tame api shako (Google client, mailbox, WhatsApp, DLT, clock). Baki D1 thi D21 mara default par chalyu chhe, badha pacha vali shakay.

## 8. Live (db3) par shu thayu

**Be migration** (`2027_01_14_100000_*`, `2027_01_14_100100_*`) live par chadhi: 6 navi khali table `g2g_comm_*`. **Ane 15 Dec bapore ek triji** (`2027_01_14_110000_add_communication_menu_row`): navi hidden row `/platform-services/communication` (id 508) ane 25 administrator role ne 4 right (kai juno badlyu nathi; dev par pehla test: row 512 -> undo test -> 513; changelog row 119). DB-RULES na safeguard: dry run, scratch probe (12 / 12), before-image, undo, SELECT, `DB-CHANGELOG` row 117. **Kai data row nathi lakhyo. Menu / rights row nathi badli. Koi organisation observe thi aagal nathi.** Undo: table drop (khali).

Dev par: 6 table (khali), ane test mate sentinel organisation 99351 / 99352 (section 9).

## 9. Test records

Dev database ma 2 nakli organisation (**99351, 99352**), 3 nakli manas (`@comm-test.invalid`), role, rights, mailbox, 4 ledger row, token. **Badhu kadhi nakhyu** (`com_e2e_cleanup.php`, `_evidence/e2e/cleanup-dev-20261215.json`): 3 token, 368 rights row, 4 message + 6 event (ledger), 2 notice, 1 mailbox, 3 manas, 3 role, 2 academic year, 2 organisation. **Kai baki nathi** (`left_behind` khali; pachi read-only SELECT: 99351 / 99352 na 0 row, `g2g_comm_*` table parat 0 row, `com-e2e` naam no koi token nathi). Cleanup script na count-difference (school_setup 2 ochha, tbluser 10 ochha ...) **mara nathi**: bija session ni potani 99301 / 99302 sentinel organisation e vache kadhi nakhi (aaje 99000 thi upar fakat 99201 / 99202 chhe, e mara nathi). DB-CHANGELOG row **118**. Back end server (port 8040) band karyo. Front end (port 3000) bija session nu chhe, tene nathi aadyu.

**Ek vaat:** tamara test recipient ni value tracked docs ma bija session ni 5 file ma pan chhe (`docs/capability-intelligence/*`, `docs/talent-audit/SPRINT-1-SECURITY.md`, mara nathi). Mara Communication docs / evidence ma e value nathi (scan karyo, mara ek doc ma bhoolthi aavi gai hati ane commit pehla kadhi didhi).

## 10. UI/UX review

**Formal skill passes (Unslop, impeccable, Vercel web-design-guidelines) aa session ma nathi chalavya (unverified).** Mein asli screenshot par e j list mujab hathe audit karyu: gradient / glow / emoji / navo colour nathi; house UI kit; inline message (toast nahi); ek accent; saral vaakya. Je malyu te sudharyu (upar section 5). **Baki (saachu):** template editor ma raw placeholder (`{payload.task_title}`, `{term:task}`) text ma dekhay chhe; My Profile > Notifications par be set switch; shared header nu "Live" pill "Watching only" ni upar; phone par strip 3 line jagya le chhe. Formal skill pass baki chhe. Screenshots: `_evidence/web-reports/browser-2026-12-15/`.

## 11. 17-section check

| Section | Sthiti |
|---|---|
| 1 Integration + Communication ne ek karvu | Navu Communication; juno Integration URL thi haju (D2) |
| 2 Platform review | `CLASSIFICATION.md` (9 tile + darek mechanism) |
| 3 Research + design skills | `_evidence/web-reports/`, Unslop / impeccable / Vercel guidelines (section 10) |
| 4 Architecture | `CONTRACT.md` |
| 5 Central management | 4 tab |
| 6 Decentralised | `?module=` view chhe; module panel + send dialog banya pan jodya nathi (D22) |
| 7 My Profile | Notifications channel grid |
| 8 Inheritance | Ek resolver + `explain`; dept / team D3 |
| 9 Templates + automation | Messages tab; Workflows provider (request pending) |
| 10 UX | section 10 |
| 11 Delivery + monitoring | ledger, clock, strip |
| 12 Security | COM-001..011 |
| 13 Gaps checklist | findings register |
| 14 Migration | additive, live par chadhi, parity Stage B |
| 15 Parallel sessions | file ownership, index blob |
| 16 Testing | section 5 |
| 17 Gujarati report + guide | 01, 02, 03 |

**Have hu ahi aaj ruki jaun chhu. Biju koi Platform Services menu tamari ha vagar nahi.**
