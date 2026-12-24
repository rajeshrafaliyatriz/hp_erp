# Platform Services > Master Setup: antim report (saral Gujarati, English akshar ma)

> **24 Dec 2026 ni note: aa report 22 Dec ni sthiti no chhe. Navi sthiti (23 ane 24 Dec ma banelu, tapasyelu, haju push nathi) mate vancho `HANDOVER-master-setup-2026-12-24.md` ane `00-PROGRESS.md` section 9q; darek navi area nu "kevi rite vaparvu" `03-USER-GUIDE-GUJARATI.md` ma (7c thi 7t).**

> 21 Dec 2026 (22 Dec ma vadhaaro). Lakhnar: Claude. Aa report **sacha** chhe: je mem pote chalavi ne joyu te "joyu" lakhyu chhe; je nathi karyu te "nathi karyu" lakhyu chhe. Kai pan push ke deploy nathi thayu. **db3 (sachi live database) ma 22 Dec e tamara go pachhi 6 migration lagi chhe** (4 + encashment ni 2): navi tables khaali, ek hidden menu row (Master Setup) ane ek visible menu row (Leave encashment), koi organisation ma kai ON nathi, ane code deploy nathi thayo.

## 1. Ek vakyma

Master Setup ma tame **ek screen** par leave ni niti (policy) lakho chho, e **tarat j asal ma leave apply, approve, balance ane payroll ma** lagu thay chhe, koi developer, database edit ke redeploy vagar. Aaje **Leave policy** puri banavi ne real browser ma A, B, C organisation par chalavi ne tapasi. Bija area **Probation ane notice** (22 Dec) puro thayo (dev par); task SLA vagere bija areas **haju nathi** (NOT REACHED).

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
| **Rajaa na paisa (encashment)** | Leave policy ma darek leave type mate **Cash in days**: *Days can be cashed in*, *Days a person must keep*, *Most days to cash in at a time*. Karmchari **Leave encashment** page par mage ("About ₹13,419 will be added to your pay for December 2026"), approver approve kare, divas balance mathi jay (ledger ma ek row), ane payroll ma navo pay head **"Leave encashment"** ma **BASIC ÷ te mahina na divas x divas** ni ek line bane. Tax payroll no potano | `LeaveEncashment*`, `/module/hrit-solutions/leave-management/leave-encashment` |
| **Probation ane notice (Talent)** | Master setup ma navo area. Probation **koi default nahi** (organisation lakhe, khali = HR tarikh lakhe); notice **30 divas** jyaa sudhi badle nahi; **employee category pramane alag** (Permanent / Contract), department pramane ane vyakti pramane pan. **Navo joiner (onboarding journey)** ne joining date hoy ane HR e probation end na lakhi hoy to probation start-end **aapoaap** bhrai jay; **Offboarding > Create exit case** ma employee ane notice date pasand karo to **last working day aapoaap** aave (HR badli shake). Dev par real browser ane real API thi tapasyu: Contract 15 divas = 6 Jan 2027, Permanent 60 divas = 20 Feb 2027 | `ProbationNoticePolicy`, `NoticeDefaultController`, `OnboardingJourneyFactory` |
| **Task priority ane deadline (Task)** | Master setup ma navo area. **Kaam na hours** (default 9 thi 6; weekly off ane holiday Holiday Calendar thi) ane **Urgent / High / Medium / Low** darek na kaam na hours (khali = automatic due time nahi). **Create Task** ma priority pasand karo to **due date + time aapoaap sujhave** (tame badli shako; tame lakhelu kyare nahi badlay). Urgent badha task screens ma (create, My Tasks filter, backlog, board). Dev par tapasyu: Urgent (4 hours) 4:04 PM e banavyu to due **23 Dec 11:04 AM**; sheni-ravi-holiday ni gaps chhodi ne ganatri sachi (alag, swatantra ganatri sathe 5 case match). Haju nathi: level na shabdo badalvana, Support ticket priority (B9), recurring/linked task, front-desk create | `TaskSla`, `SlaDefaultController`, `TaskOptionSetService` |
| **Capability scale (Capability)** | Master setup ma navo area. Test na score thi level 1-5 ni **4 sima** (default 90/75/60/40) ane **ochha ma ochha scored prashno** (default 2) organisation badli shake; pehla 4-5 jagya e nakal hati, have ek j jagya (`CapabilityScale`). Dev par tapasyu: 85/70/55/35 ane 3 prashno save kar_ya pachhi proposal, automatic course level ane screen par dekhata bands e j sima vapare; je organisation e kai save nathi karyu (D) tene junu 90/75/60/40 j. Level na **shabdo** haju nathi (slice 2) | `CapabilityScale`, `AssessmentScoringService`, `EvidenceRules` |
| **Performance rating scale (Talent)** | Darek review cycle potani 3 thi 10 point ni scale pasand kare; rating te cycle ni scale thi vadhu na lakhay (*"A rating on this cycle is from 0 to 7."*); 5-point cycle ma words junaj, 3-10 ma pehlo point *Below Expectations* ane chhello *Outstanding*; ratings aavya pachhi cycle ni scale badlay nahi. Master setup ma **navi cycle mate default points** (default 5). Dev par: 7 save karyu, navi cycle e 7 lidhu, 9 pasand karyu to 9, 11 refuse | `RatingScale`, `PerformanceCycleController` |
| **Credential reminders (Capability)** | *"Expiring soon"* ni sima (default 90 divas) ane **yaad na divas** (default 90, 60, 30; 1 thi 4) organisation badli shake. Dev par: 60 ane 14 save karya to 10 divas baaki wala credential ne 14 ni yaad (nahi to 30 ni), 100 divas wala ne kai nahi; je organisation e kai save nathi karyu tene 90/60/30 j | `CredentialWindows`, `ScanCertificationExpiry`, `CertificationCompliance` |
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

- **PHP tests:** **2513 tests, 333,253 assertions badha lila** (Master Setup, Leave, Payroll, Task, Assessment, Evidence, Security; pehla nu MS-069 band thayu kem ke bija session e potanu kaam commit kari didhu). **Front-end tests:** 1222 badha lila. **Golden master:** payroll-divas ane balance ni 232 row, kam shuru karya pehla na record sathe **IDENTICAL**.
- **"Darek setting ne kai vachnar chhe?":** 17 setting ne bani-ne be kimat aapi, tene vanchnara code ne same savaal puchhyo: jawab alag aavya. Pach jagya e code toditi ne tapasyu: darek vakhat **fakt te j** test lal thayo.
- **Be sachi PHP process, ek MariaDB** (barrier thi ek sathe): sarkhi tarikh be var → ek j request; be apply je sathe nahi samay → ek j swikar; ek request ni be approval → ek asar; approval + reject → ek; "block" policy ma be approval jemathi overdraw → ek approve, ek refuse (kaaran lakheli); "vadharana divas vagar pagar" ma be sathe approval → paid divas **barobar 21**, baaki unpaid (be vyakti par).
- **MariaDB 10.1 surakshaa scan:** chaar migration ane badha code: JSON, foreign key, TIMESTAMP vagere nathi; pancho index 767 byte ni andar (sauthi motu column 256, sauthi motu key 592 / 3072). Aa scan ma **maru j junu payroll command** pakadayu (`Schema::hasTable` live par fatke) ane sudhaaryu.
- **axe (accessibility):** 1440 / 1024 / 390 px par fakt app shell nu "landmark nesting" (moderate). Mara screens ma bijo koi vandho nahi. Sideways scroll 0.
- **Design:** Unslop disha (copy, spacing, icons, layout; rang ane type tokens thi bandhela), Vercel Web Interface Guidelines (be sudhaara), impeccable critique **adhuri** (detector chalyo nahi; fakt design review, **29/40**), dead-controls 0.

## 6. Je nathi karyu (spasht)

1. **db3 (live):** 22 Dec e tamara go pachhi 6 migration lagi (batch 554-559), pehla scratch table / rolled-back transaction ma rehearse karine. **Code deploy nathi thayo**, etle live par screens haju nathi. **Hu kai pan live par tamari ruchi vagar nahi karu.**
2. **Rajaa na paisa (encashment): dev par puru, real browser ma tapasyu** (Org C: Priya 8 divas mage → ₹13,419 → administrator approve → payroll nu potanu total 57,032). Jo be vyakti ni request ek sathe approve thay to pehla 5,032 aavtu hatu, 9,058 nahi: **sachi bug** (InnoDB read-before-lock), sudhari ane test karyo. Maryada: je vyakti e mahine kaam par na hoy tene payroll line zero kare chhe.
3. **Bija areas (Stage B):** probation, task priority/SLA, capability scale, learning, performance rating, offboarding, numbering, hiring, support SLA, documents, CRM, outreach, shared lists: **haju 5** puru (*Probation ane notice*, *Task priority ane deadline*, *Capability scale*, *Performance rating scale*, *Credential reminders*; Task ane Capability fakt slice 1, level na shabdo baaki). **Badhu GitHub par push thayu** (PR hp_erp #670, g2gv0 #467); deploy tamari taraf thi. Numbering, hiring stages, documents, outreach na jawab male chhe, banavvanu baaki. Machine taiyaar chhe (registry + wiring ledger + screen + module slice), pan darek ne potano reader ane owner no prashn joiye.
4. **Manas-mate ni tapas:** paanch alag manas ne kaam soNpvu, ane tamaro pote no walkthrough: **NOT RUN**.
5. **Payroll leave-counting sudhaaro** koi organisation par chalu nathi; impact report haju banavyo nathi.
6. **Design baaki:** phone par header ma "from ..." draft ni tarikh batave chhe; turn-on sheet ma ek j yaadi be var; 1024 px par tab ni patti kapay chhe (`_evidence/design-review-20261221.md`).
7. **Jaanva jevu:** (a) engine darek request ne tena **potana pehla divas** sudhi ni balance thi jue chhe (te divas pehla ni leave gane chhe, pachhi ni nahi), tethi be request je bhega overdraw kare te bane **apply ma swikarai shake** (jyare moda divas wali pehla aave), pan **approve ma** ek refuse thay chhe (saaf sentence sathe). Aa design chhe, bug nahi; (b) jyaa sudhi administrator "Roles & Access" ek var khole nahi tya sudhi leave roles table banti nathi, tethi leave requests ni list khali dekhay (MS-058); (c) jo karmchari department badle to ena junaa divas fari ganay (LIM-1); (d) g2gv0 ma ek **authentication vagar, tenant vagar** nu MCP leave route mali aavyu (MS-046): alag thi sudhaaravo joiye. (e) jo koi transaction pehla plain read kare ane pachhi lock ni rah jue, to MariaDB (REPEATABLE READ) ma te jutu chitra juve chhe: aa mara potana junaa leave-decision code ma pan hatu; badhe jagya e "pehla lock, pachhi vaanch" kari didhu (MS-066).

## 7. Kya kya jovu (files)

`Docs/platform-services/master-setup/`: `00-PROGRESS.md` (sauthi pehla vanchvu), `01-REPORT-GUJARATI.md` (aa), `02-DECISIONS-GUJARATI.md`, `03-USER-GUIDE-GUJARATI.md` (URL ane pagla), `01-REQUIREMENTS-CHECKLIST.md` (132 row), `01b-K12-COVERAGE-MAP.md`, `_evidence/` (badhi script, screenshot, CSV, checksum, race na result, design review).

**Git:** hp_erp `Milan-2` ane g2gv0 `milan1` ma local commits; **push ane deploy tame j karo.**
