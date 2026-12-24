# Field settings: report (saral Gujarati, English akshar ma)

16 Dec 2026, sanjhe. Aa report ma: shu sudharyu, shu test thayu, shu **verify nathi thayu**. Aagal nu kaam Codex ne soupyu chhe: `CODEX-HANDOVER.md` (steps S0 thi S20) ane `CODEX-PROMPT.md`. Kai pan push ke deploy thayu nathi.

## 1. Cold review na 10 gap: badha sacha hata, ane sudharya

1. **Juna answers route** (`/api/platform/fields/values/...`) koi role, sensitive field ke "required" jantu nahotu ane organisation header thi leto hatu. Navu test 16 ma thi **5 juna code par fail** thaya: department head ek employee no answer vanchi ane badli shakto; role biji role no limited field vanchi shakti; required answer khali thai shakto; platform owner no header biji organisation na answers sudhi pahonchto; offered field ajnat hato. Have juna route navi engine upar chale chhe.
2. **Apply Leave** form have organisation na sawal puchhe chhe (required Leave sawal hot to koi leave apply na kari shakot).
3. **"Saved." jhuthu nathi:** refuse thayela answer par 16 screen "Saved." lakhta hata; have saacho sentence aave chhe. Employee/CRM/Leave banyo pan answers na save thaya hoy to te lakhan aave chhe.
4. **Be dead tab** ("detail", "list") 404 aapta hata: kadhi nakhya; editor ma fakt "Add employee" ane "Edit employee".
5. **Audit Log:** field ni darek pheraphar ane darek answer ni pheraphar noondhay chhe; **sensitive value kyay save nathi** (test e badha audit table select kari ne joyu).
6. **Edit employee:** darek sawal tena bhag ma dekhay; save ma fakt badlayelo answer jay. Up/Down field ni potani section ma j.
7. **Number limit** fakt sadi sankhya (`.5`, `5.`, `1e2` have refuse).
8. **Directory:** CSV ma `=`/`+`/`-`/`@` thi sharu thata cell safe (Excel formula na chalave); Suspend karya pachhi search jati hati (juno bug) te sudhari; Add Employee sawal aave tya sudhi Next/Create baand.
9. **Editor panel:** Save refuse thay ane box na hoy to sentence dekhatu nahotu; have dekhay chhe.
10. **Module-by-module checklist** (`CHECKLIST.md`): 212 rows: **15 done, 114 not applicable (karan sathe), 83 NOT REACHED** (lakhela, chhupavela nahi). Entity ni row na hoy to test fail thay.

## 2. Test je me chalavya (verified)

- Front end broad regression **1,764 / 1,764**. PHP combined **623 tests / 8,251 assertions**: ek fail hato (audit tier), sudharyo; je be class badlyi te pacha chalavi: **OK, 12 tests, 837 assertions**.
- Mutation (jaanbujhine code tode, test fail thavo joiye): 49 ma thi **47 pakdaya**; 1 equivalent (A2: pahonchi na shakay tevo bijo guard); 1 (S5) test umerya pachhi pakdayo.
- **Sachcha browser** (Chromium): editor 7/7; Add Employee 4/4; Edit employee 5/5 (PUT ma fakt badlayelo answer); CSV 3/3; Suspend search sachvay 4/4. Pehla thoda check fail thaya: te **mara script na** doso hata (puro page vanchto hato; sleep vapryo; je value pehla thi save hati te j lakhi), product na nahi; script sudharyo.

## 3. Verify NATHI thayu (spasht)

Audit pheraphar sachcha browser + dev database ma; PHP no puro combined run audit-fix pachhi; deploy no kram (pehla back end, pachhi front end) no riharsal; db3 par navi audit rows; **Unslop design ledger**, Vercel/impeccable review (aa session ma nathi chalavya); dead-controls ane axe; Leave **sachcha leave controller** thi; Employee Profile / My Profile block; custom number/date par sort; import; quote/sales-order ma thi; Stage B ni 83 rows; paanch outsiders no test; chhelli cold review. Aa badhu Codex na steps ma chhe.

## 4. Navi vaat (mari badlayi nathi)

**FS-041:** je employee ne job role nathi tena Edit sheet ma lal banner "Attempt to read property jobrole on null" aave chhe. Karan juno `tbluserController.php` line 1344 (biji session ni file). Tame kaho to nano null-safe sudharo karish.

## 5. Tamare shu karvanu

1. `02-DECISIONS-GUJARATI.md` ma 6 mudda: haa / na.
2. Push + deploy tame j karo: **pehla back end, pachhi front end**.
3. 5 outsiders + 1 platform-owner login (test mate).
4. Codex ne `CODEX-PROMPT.md` no prompt aapo.

## 6. 21 Dec: antim sthiti (Codex na kaam pachhi)

- Codex e **S0 thi S11** pura karya ane Stage B ni **31 rows DONE** kari (hata 15). **61 rows haju NOT REACHED** chhe (Talent 20, Task 10, Capability 8, Sales & Marketing 6, LMS 3, HRIT 3, Support 1, biji 9): `CHECKLIST.md`.
- Codex e puro PHP batch chalavyo nahoto, etle **4 juna test** hata je "15 records" par atkela hata. Mein sudharya (test ne config sathe sarkhavyo; behaviour no koi test halko nathi karyo). Have **PHP 637 tests / 7,739 assertions OK**; front end **877 / 877 OK**.
- **Haju baki:** 61 rows (darek ek form + ek save route), S13 import (tamaro nirnay), mutation no final record, chhelli cold review, 5 outsiders no kit, antim documents, clean-up. Aa badhu **Codex na steps (S12 thi S20)** ma chhe; Codex ne pacho chalu rakho athva tame kaho te 61 mathi pahela konu karvu.
- Push: hp_erp 38 ane g2gv0 14 commits origin thi aagal chhe (merge/deploy nathi thayu). Push/PR tame ke Codex (tamari mandi pachhi).

## 7. 21 Dec sanje: antim sthiti (Claude e Codex nu kaam puru karyu)

**Shu thayu:**
- Stage B ma **11 navi records** (holiday, expense category, training session, email template, backlog item, hiring team, renewal, competency framework, review cycle, performance goal, appraisal) custom field le chhe. **18 rows "NOT APPLICABLE"** (version snapshot, child rows, link tables, setting) karan sathe. `CHECKLIST.md` ma have: **42 DONE, 138 NOT APPLICABLE, 32 NOT REACHED**.
- **Mutation (jaanbujhine tode):** 5 harness, 108 mutations, **107 pakdaya**; 1 equivalent (pahonchi na shakay tevo bijo guard).
- **Chhelli cold review** (bahar no reviewer, fakt prompt + code): 10 gap. **3 sacha ane sudharya:** (1) **Gujarati naam** vala field: bijo field "already exist" kahi ne refuse thato (Gujarati ne English akshar ma badalatu nathi) - have chale chhe; (2) **navi organisation** ka Administrator ne Field settings no right nahoto (403) - have male chhe; (3) juna delete thi nikaleli field nu naam fari vapri shakatu nahotu - sudharyu. Baki gap `00-PROGRESS.md` section 43 ma lakhya chhe.
- Test: PHP field batch **700 tests / 8,421 assertions OK**; front end **1,946 / 1,946 OK**.

**Haju baki (spasht):**
- **32 rows:** 6 ma biji session (Talent) ni adhuri file/controller aadi chhe (offboarding, mobility jobs, succession plans, job applications, performance cycles, interview schedules); 2 mate registry ma "organisation via parent" joiye (workstreams, KPIs); 8 saral (data connectors, signal contacts, report schedules, compensation, bonus, mobility applications, dependencies, deadline extensions); 7 medium; 7 moti (wizard/nested save); 2 tamara nirnay (product offers, document master). Yadi: `00-PROGRESS.md` section 42.
- **Sachcha browser** ma aaje na tapasyu: navi 11 screens (fakt jsdom + PHP test). **db3** par kai test nathi. **Guide (`03`)** hu browser ma follow nathi kari shakyo. **5 outsiders nu test** nathi thayu (kit taiyar: `_evidence/usertest/USERTEST-KIT.md`). **Clean-up (S19)** nathi karyu: sentinel data dev par chhe, test pachhi.
- **Biji session ni bhool (mari nathi):** `talent_interviewschedulescontroller::update` ma tenant check nathi (HEAD par biji organisation ni row badli shakay); `hiring-team.ts add()` employee no `user_id` signed-in user no kari de chhe. Banne `00-PROGRESS.md` ma noondhya.

**Tamare shu karvanu:** 1) push + PR (hp_erp ~50, g2gv0 ~17 commits origin thi aagal): pehla back end, pachhi front end, deploy tame; 2) `02-DECISIONS` na 6 nirnay ane aa 32 mathi konu pehla; 3) 5 outsiders; 4) Talent session ne kaho ke tenant check commit kare, pachhi `_evidence/s12-batch/parked/` na interview schedule ne pacho lavish.
