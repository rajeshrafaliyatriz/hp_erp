# Platform Services > Master Setup: antim report (saral Gujarati, English akshar ma)

> 21 Dec 2026. Lakhnar: Claude. Aa report **sacha** chhe: je mem pote chalavi ne joyu te "joyu" lakhyu chhe; je nathi karyu te "nathi karyu" lakhyu chhe. Kai pan push ke deploy nathi thayu. **db3 (sachi live database) ma kai pan nathi lakhyu.**

## 1. Ek vakyma

Master Setup ma tame **ek screen** par leave ni niti (policy) lakho chho, e **tarat j asal ma leave apply, approve, balance ane payroll ma** lagu thay chhe, koi developer, database edit ke redeploy vagar. Aaje **Leave policy** puri banavi ne real browser ma A, B, C organisation par chalavi ne tapasi. Bija areas (probation, task SLA vagere) **haju nathi** (NOT REACHED).

## 2. Je banavyu (module wise)

| Bhag | Shu thayu | Kya |
|---|---|---|
| **Master Setup (kendri)** | Nine-grid ma "Setup and configuration" ma navi row **Master setup**. Ek jagya, ek list, darek area nu aajnu "vakya" (udaharan: *21 days on 1 April each year ...*) ane sthiti (Not set up / Not turned on / On from ...) | `/platform-services/master-setup` |
| **Master Setup (HRMS nu nanu rup)** | HRMS ni upar ni pattee ma **Master setup** chip. Ej records, ej API, ej rights | `/platform-services/master-setup?module=hrms` |
| **Leave Configuration ni andar** | Chhathi tab **Leave policy** (jene right hoy tene). Ej screen. Junu **Leave Types** ane **Entitlements** policy "On" hoy tyare read-only ane "Set in Leave policy" kehe chhe | `/module/hrit-solutions/leave-management/leave-configuration?tab=leave-policy` |
| **Leave engine** | Rajaa kyare male (varshik / masik), navo joiner no bhaag, vadharanu aagal, ketlo sudhi jama, divas khuti jay to shu (block / vadhara na divas vagar pagar / thoda mainas ma), apply na niyam (kamthi kam / vadhare vadhu divas, notice, aadha divas, pachhal ni tarikh) | `app/Services/Leave/Policy/*` |
| **Policy no itihas** | Darek badlav ek **navi version**; junu kyare khotu nathi thatu; darek leave potani tarikh ni policy mujab ganay | `g2g_ms_policy_version` |
| **Leave screens** | Apply, approve, balance, attendance overlay, reports, dashboards: badha engine nu balance vaape chhe (jyare "On") | `LeaveRequestApiController` vagere |
| **Payroll** | Approve thayelo "unpaid" bhaag **je `approved_lwp` row** bane chhe, te payroll junoj niyam mujab kapay chhe. Pending ane withdraw karelu leave payroll ma "paid" ganay evo bug **sudharyo** (fakt aavta mahina thi; haju koi organisation par chalu nathi) | `PayrollController`, `LeaveCountingPolicy` |
| **Juna "side door"** | `leave-apply`, `leave-authorisation-store` vagere ma suraksha na sudhaara (tenant, permission, status guard) badha organisation mate | |
| **Rights** | Master Setup mate alag hidden menu right; navi organisation banto ja Administrator ne aapoaap male; HR ne fakt view hoy to save na kari shake | `ProvisionRights`, `platformright:` |

## 3. Kendri ane vikendri (central ane decentral): ek j

Kendri page, HRMS ni pattee ane Leave Configuration ni chhathi tab **ek j screen, ek j API, ek j database records** vaape chhe. Real browser ma jovayu: traneya ma **same** row: *"On from 21 Dec · 21 days on 1 April each year ... · Changed by Asha Admin on 21 Dec"*.

## 4. Tamari udaharan na traNa organisation (real browser, dev database)

| Org | Policy | Real result |
|---|---|---|
| **A** (varshik 21) | Casual Leave: **Once a year**, 21 divas 1 April e, 5 aagal chaale, vadharana divas vagar pagar | Opening: Priya 21, Meera Joshi (15 Oct e joined) **10.5**. Priya 3 divas lage, approve → balance **18 of 21**. Priya 27 divas lage (18 j bachela) → **18 divas Approved + 9 divas Approved LWP** (vagar pagar). Payroll: Meera ni 5 divas ni unpaid leave thi November payroll divas **26 → 21** |
| **B** (masik 2) | **Every month**: 2 divas 1 tarikhe, 24 sudhi jama | Opening **18** (9 mahina x 2), Meera **5.1**. 27 divas ni leave → *"You have 20 days left. This leave cannot go below zero."* |
| **C** (thoda divas mainas) | Once a year + **Allow below zero 3** | 23 divas ni leave **approve** thay; balance **-2** |
| **D** (kai nathi karyu) | -- | Junu j: 12 - 3 = 9; Leave Types ane Entitlements edit thai shake |

**Policy badli ne itihas:** A ma 21 → **24**, **next leave year** thi. History ma bane version dekhay chhe. Database ma **fakt policy version ni ek navi row** aavi (1 → 2); leave, balance, opening, pagar badhu **checksum thi barabar j** rahyu. **Organisation alag:** A nu poru kaam karyu pachhi B, C, D, E ni **ek pan table ni ek pan row** badlai nathi.

## 5. Kaise tapasyu (ane kone tame bharoso rakhi shako)

- **PHP tests:** **591 tests, 318,427 assertions, badha lila** (Master Setup, Leave, Payroll). **Front-end tests:** 208 (Master Setup 165 + Leave door 43). **Golden master:** payroll-divas ane balance ni 232 row, kam shuru karya pehla na record sathe **IDENTICAL**.
- **"Darek setting ne kai vachnar chhe?":** 17 setting ne bani-ne be kimat aapi, tene vanchnara code ne same savaal puchhyo: jawab alag aavya. Pach jagya e code toditi ne tapasyu: darek vakhat **fakt te j** test lal thayo.
- **Be sachi PHP process, ek MariaDB** (barrier thi ek sathe): sarkhi tarikh be var → ek j request; be apply je sathe nahi samay → ek j swikar; ek request ni be approval → ek asar; approval + reject → ek; "block" policy ma be approval jemathi overdraw → ek approve, ek refuse (kaaran lakheli); "vadharana divas vagar pagar" ma be sathe approval → paid divas **barobar 21**, baaki unpaid (be vyakti par).
- **MariaDB 10.1 surakshaa scan:** chaar migration ane badha code: JSON, foreign key, TIMESTAMP vagere nathi; pancho index 767 byte ni andar (sauthi motu column 256, sauthi motu key 592 / 3072). Aa scan ma **maru j junu payroll command** pakadayu (`Schema::hasTable` live par fatke) ane sudhaaryu.
- **axe (accessibility):** 1440 / 1024 / 390 px par fakt app shell nu "landmark nesting" (moderate). Mara screens ma bijo koi vandho nahi. Sideways scroll 0.
- **Design:** Unslop disha (copy, spacing, icons, layout; rang ane type tokens thi bandhela), Vercel Web Interface Guidelines (be sudhaara), impeccable critique **adhuri** (detector chalyo nahi; fakt design review, **29/40**), dead-controls 0.

## 6. Je nathi karyu (spasht)

1. **db3 (live) ma kai nathi lakhyu.** Chaar migration dev par j. Tamari "go" pachhi: scratch table → ek ek migration → check. **Hu kai pan live par tamari ruchi vagar nahi karu.**
2. **Rajaa na paisa (encashment):** BLOCKED; tamara 4 prashn `02-DECISIONS-GUJARATI.md` D14 ma.
3. **Bija areas (Stage B):** probation, task priority/SLA, capability scale, learning, performance rating, offboarding, numbering, hiring, support SLA, documents, CRM, outreach, shared lists: **0 mathi 0** pahonchya. Machine taiyaar chhe (registry + wiring ledger + screen + module slice), pan darek ne potano reader ane owner no prashn joiye.
4. **Manas-mate ni tapas:** paanch alag manas ne kaam soNpvu, ane tamaro pote no walkthrough: **NOT RUN**.
5. **Payroll leave-counting sudhaaro** koi organisation par chalu nathi; impact report haju banavyo nathi.
6. **Design baaki:** phone par header ma "from ..." draft ni tarikh batave chhe; turn-on sheet ma ek j yaadi be var; 1024 px par tab ni patti kapay chhe (`_evidence/design-review-20261221.md`).
7. **Jaanva jevu:** (a) engine darek request ne tena **potana pehla divas** sudhi ni balance thi jue chhe (te divas pehla ni leave gane chhe, pachhi ni nahi), tethi be request je bhega overdraw kare te bane **apply ma swikarai shake** (jyare moda divas wali pehla aave), pan **approve ma** ek refuse thay chhe (saaf sentence sathe). Aa design chhe, bug nahi; (b) jyaa sudhi administrator "Roles & Access" ek var khole nahi tya sudhi leave roles table banti nathi, tethi leave requests ni list khali dekhay (MS-058); (c) jo karmchari department badle to ena junaa divas fari ganay (LIM-1); (d) g2gv0 ma ek **authentication vagar, tenant vagar** nu MCP leave route mali aavyu (MS-046): alag thi sudhaaravo joiye.

## 7. Kya kya jovu (files)

`Docs/platform-services/master-setup/`: `00-PROGRESS.md` (sauthi pehla vanchvu), `01-REPORT-GUJARATI.md` (aa), `02-DECISIONS-GUJARATI.md`, `03-USER-GUIDE-GUJARATI.md` (URL ane pagla), `01-REQUIREMENTS-CHECKLIST.md` (132 row), `01b-K12-COVERAGE-MAP.md`, `_evidence/` (badhi script, screenshot, CSV, checksum, race na result, design review).

**Git:** hp_erp `Milan-2` ane g2gv0 `milan1` ma local commits; **push ane deploy tame j karo.**
