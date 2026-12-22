# D - Statutory working-hours limits (primary text only)

Stage-0 agent D, shift / attendance / schedule merge. Written 22 Dec 2026. Read-only research: no repo source, git or database was touched.

How to read this file. Every figure below was read in the text of a statute, bill, ordinance, rule or gazette (PDFs downloaded and text-extracted locally; one page also checked as an image). Law-firm and HR-software pages were used only to find the primary document, never for a number. Where a limit exists only as "base Act text + amending Act text" there is no consolidated gazette, so the current figure is composed by applying the amendment; each such row says so.

Machine-readable rules: `D-compliance-rules.json` (same folder). Row IDs below match the JSON `id` where a rule was emitted.

Three corrections to the brief, found while reading:
- `Bill20of2025GJ.pdf` is the **Factories (Gujarat Amendment) Bill, 2025**, not the Shops and Establishments bill. The Shops and Establishments amendments are Ordinance No. 3 of 2025 (Gazette Extra No. 18, 16 Dec 2025), then Gujarat Bill No. 1 of 2026, which became **Gujarat Act No. 1 of 2026**: assented 27 Feb 2026, published the same day in Gazette Extra No. 1, "deemed to have come into force on the 16th December, 2025".
- The DLA Piper note dated 30 April 2026 is an article date, not a notification date. The gazette says 27 Feb 2026.
- The Gujarat Shops Act now applies in full only to establishments with **20 or more** workers (s.1(3), was 10). Below 20, only s.7 (an intimation) applies. Warnings that cite the Shops Act's hours should not fire for a tenant with fewer than 20 workers.

---

## A. Limits table

Source URL key (full URLs, all read in this session):

| Key | URL | What it is |
|---|---|---|
| U1 | https://prsindia.org/files/bills_acts/acts_states/gujarat/2019/2019Gujarat4.pdf | Guj. Act 4 of 2019 (Gazette Extra 4, 7 Mar 2019) with Guj. Act 1 of 2026 (Gazette Extra 1, 27 Feb 2026) appended. PRS hosts a copy of the gazette. |
| U2 | https://prsindia.org/files/bills_acts/bills_states/gujarat/2025/Ord3of2025GJ.pdf | Guj. Ordinance 3 of 2025 (Gazette Extra 18, 16 Dec 2025), Shops Act amendments |
| U3 | https://prsindia.org/files/bills_acts/bills_states/gujarat/2026/Bill1of2026GJ.pdf | Guj. Bill 1 of 2026 (as introduced), same amendments plus repeal of the Ordinance |
| U4 | https://prsindia.org/files/bills_acts/bills_states/gujarat/2019/BillNo3of2019Gujarat.pdf | Bill 3 of 2019 as introduced; cross-check of the base text only |
| U5 | https://www.labour.gov.in/static/uploads/2025/06/b878b8d9f3d9abc62fbe0a6c92f606e3.pdf | Factories Act, 1948 (Ministry of Labour copy) |
| U6 | https://prsindia.org/files/bills_acts/bills_states/gujarat/2025/Ord2of2025GJ.pdf | Factories (Gujarat Amendment) Ordinance 2 of 2025 (Gazette Extra 13, 1 Jul 2025) |
| U7 | https://prsindia.org/files/bills_acts/bills_states/gujarat/2025/Bill20of2025GJ.pdf | Factories (Gujarat Amendment) Bill 20 of 2025 |
| U8 | https://egazette.gov.in/WriteReadData/2020/222112.pdf | OSH Code, 2020, Act 37 of 2020 (Gazette of India, 29 Sep 2020) |
| U9 | https://styandptg.py.gov.in/2025/DECEMBER/EXTRAORDINARYPART-I/129-PART-I%20dated%2011-12-2025.pdf | Puducherry Gazette republishing S.O. 5321(E), the OSH Code commencement notification |
| U10 | https://egazette.gov.in/writeReadData/2026/272379.pdf | OSH (Central) Rules, 2026, G.S.R. 345(E), 8 May 2026 |
| U11 | https://employmentlaw.lkslaw.com/file/updates/gujarat-osh-rules.pdf | Gujarat OSH Rules, 2025 (Gujarat Gazette Extra 87, 12 Jun 2025). Copy hosted by a law firm, not the government. |
| U12 | https://prsindia.org/files/bills_acts/acts_states/gujarat/2026/Act13of2026GJ.pdf | Gujarat Ease of Doing Business Act, 2026 (Act 13 of 2026, Gazette Extra 12, 23 Sep 2026) |

Confidence key: primary-read = I read the operative words in a primary document. conflicting = primary texts in different regimes give different numbers for the same thing and no primary text settles which governs. secondary-only = nothing primary read (none of the rows below are secondary-only; those items went to section "Unsettled").

### A1. Gujarat Shops and Establishments (RoE and CoS) Act, 2019 (Guj. Act 4 of 2019), as amended

Status for every row in A1: Act in force; amended by Ordinance 3 of 2025 (from 16 Dec 2025), then by Guj. Act 1 of 2026 (deemed from 16 Dec 2025; Ordinance repealed with savings, s.7). I did not read the Act's own commencement notification (s.1(4)); the Ordinance and Act 1 of 2026 both treat it as operating law.

Applies to (all A1 rows unless stated): shops and establishments in Gujarat employing 20 or more workers (s.1(3) as amended; fewer than 20 get s.7 only). Excluded by s.3(1): Central and State Government establishments, local-authority establishments, offices of the Reserve Bank of India, a worker whose work is inherently intermittent, a member of the employer's family. "Worker" (s.2) = manual, unskilled, skilled, technical, operational or clerical work, including outsourced staff; no managerial or supervisory category is named, and an apprentice is excluded.

| ID | Section | Limit | Exact short quote | URL | Confidence |
|---|---|---|---|---|---|
| GJ-SEA-DAILY-10 | s.12, amended by Act 1/2026 s.4 | Daily hours: **10** (was 9) | Base: "no worker shall be required or allowed to work in any shop or establishment for more than nine hours in any day". Amendment: "for the words 'nine hours' and 'five hours', the words 'ten hours' and 'six hours', respectively, shall be substituted". | U1 (also U2 s.5, U3 cl.4) | primary-read (composed). Marked conflicting vs OSH s.25, see B1 |
| GJ-SEA-WEEKLY-48 | s.12, not amended | Weekly hours: **48** | "...nine hours in any day and forty-eight hours in a week." | U1, U4 | primary-read |
| GJ-SEA-REST-6H | s.12, amended | Continuous work before a break: **6 hours** (was 5); break of at least **30 minutes** | Base: "No worker shall be compelled to work continuously for more than five hours unless he has been given a break of not less than half an hour". "five hours" became "six hours" (Act 1/2026 s.4). | U1 | primary-read (composed) |
| (table only) | s.12 proviso | Relaxation | "the working hours or weekly holiday may be relaxed in case of work of urgent nature with the previous permission of the Inspector." | U1 | primary-read |
| GJ-SEA-SPREAD-10.5 / -12 | s.14, not amended | Spread-over: **10.5 hours**; **12 hours** for a worker on intermittent or urgent work | "shall not exceed ten and half hours in any day, and in case a worker entrusted with intermittent nature of work or urgent work, the spread-over shall not exceed twelve hours." Checked against the page image, not only the text layer. | U1 (PDF page 12), U4 | primary-read |
| GJ-SEA-WEEKLY-REST-24H | s.16(2), s.18(1), not amended | Weekly rest: weekly holiday of **at least 24 consecutive hours**, with wages | "every worker shall be allowed weekly holiday of at least twenty-four consecutive hours of rest"; "Every worker shall be allowed a weekly holiday with wages" | U1 | primary-read |
| GJ-SEA-COMPOFF-2M | s.16(3), s.16(5) | Compensatory off within **2 months** of the lost weekly holiday; work on the rest day paid at **2x** | "the compensatory leave in lieu thereof shall be given within two months of such weekly holiday" | U1 | primary-read |
| GJ-SEA-OT-DAILY-10 | s.15, amended by Act 1/2026 s.6(i) | Overtime starts above **10 hours/day** (was 9) or **48 hours/week** | "beyond nine hours a day or forty-eight hours a week, he shall be entitled, in respect of the overtime work, wages at the rate of twice his ordinary rate of wages"; "nine hours" became "ten hours". | U1 (U2 s.7, U3 cl.6) | primary-read (composed) |
| GJ-SEA-OT-RATE-2X | s.15 | Overtime rate **2x** ordinary rate | (same quote) | U1 | primary-read |
| GJ-SEA-OT-QTR-144 | s.15, amended by Act 1/2026 s.6(ii) | Overtime ceiling **144 hours per three months** (was 125) | Base: "The total number of overtime hours shall not exceed one hundred and twenty-five hours in a period of three months." Amended: "one hundred and forty-four hours". | U1 | primary-read (composed). The Act says "a period of three months", not "calendar quarter". |
| GJ-SEA-NIGHT-WOMEN | s.13(2) proviso (substituted), s.13(3) (new) | Women: baseline **06:00-21:00**; work **21:00-06:00** only with her consent and with employer-provided rest room, night creche, ladies toilet, protection of dignity/honour/safety, protection from sexual harassment and transport to her doorstep; State may prohibit or regulate by notification | Base: "No woman worker shall be required or allowed to work in any establishment except between the hours of 6 a.m. and 9 p.m." Amended: "a woman worker with her consent, shall be allowed to work during 9:00 p.m to 6:00 a.m" where those facilities exist. New s.13(3): the State "may, by notification in the Official Gazette, in the public interest, prohibit or regulate" it. | U1 (U2 s.6, U3 cl.5) | primary-read (composed). Consent need not be written under this text. |
| (table only) | s.16(1), s.16(4) | Shifts | Shifts at the employer's discretion; "The period and hours of work in a week for all classes of workers in such shift shall be informed to all workers in writing and shall be sent to the Inspector electronically or otherwise." | U1 | primary-read |
| (table only) | s.35(1) (24-hour opening), amended by Act 13 of 2026 | Even a 24-hour shop must run workers "in accordance with the provisions of sections 12, 14, 16 and 18" | Quote from the new s.35(1) proviso in Act 13 of 2026 schedule item 4(D). | U12 | primary-read; **pending**: Act 13 of 2026 commences on a date to be notified; no notification found |
| (table only) | s.1(3), s.7 | Threshold | "for the word 'ten', occurring at two places, the word 'twenty' shall be substituted" | U1 (Act 1/2026 s.2-3) | primary-read |

### A2. Factories Act, 1948 (central) and the Gujarat amendment

Applies to: adult workers (women: s.66) in factories. Status of the whole block: OSH Code s.143(1)(a) lists the Factories Act, 1948 as repealed "on and from the dates the notification referred to in sub-section (2) of section 1 is issued" (U8). S.O. 5321(E) (U9) appoints 21 Nov 2025 as the date the Code's provisions come into force. s.143(3) keeps rules and notifications made under repealed laws alive "to the extent they are not contrary to the provisions of this Code". I read this as: Factories Act repealed from 21 Nov 2025. I have not found any official transition statement, and this is a legal reading, not a settled fact (see Unsettled U5). Treat every A2 row as **status: repealed per Code s.143, counsel to confirm**.

| ID | Section | Limit | Exact short quote | URL | Confidence |
|---|---|---|---|---|---|
| FA-WEEKLY-48 | s.51 | Weekly hours **48** | "No adult worker shall be required or allowed to work in a factory for more than forty-eight hours in any week." | U5 | primary-read |
| FA-WEEKLY-REST | s.52(1) proviso, s.53(1) | Weekly holiday; no more than **10 consecutive days** without a whole-day holiday when a holiday is substituted; compensatory holidays within the month or the two months after | "no substitution shall be made which will result in any worker working for more than ten days consecutively without a holiday for a whole day" | U5 | primary-read |
| FA-DAILY-9 | s.54 | Daily hours **9** (proviso: Chief Inspector may allow more to facilitate shift change) | "no [adult] worker shall be required or allowed to work in a factory for more than nine hours in any day" | U5 | primary-read |
| FA-REST-5H | s.55(1), (2) | **5 hours** before an interval of **at least half an hour**; exemptible up to **6 hours** by written order | "no worker shall work for more than five hours before he has had an interval for rest of at least half an hour" | U5 | primary-read |
| FA-SPREAD-10.5 | s.56 | Spread-over **10.5 hours** incl. rest; Chief Inspector may raise to **12** | "they shall not spread over more than ten and a half hours in any day"; proviso "increase the spread over up to twelve hours" | U5 | primary-read |
| (table only) | s.57, s.58 | Night shifts: a shift past midnight counts the after-midnight hours to the previous day and the holiday is 24 consecutive hours from shift end; overlapping relays prohibited | "the hours he has worked after midnight shall be counted in the previous day" | U5 | primary-read |
| FA-OT-DAILY-9 | s.59(1) | Overtime above **9 hours/day** or **48/week**, **2x** ordinary rate | "for more than nine hours in any day or for more than forty-eight hours in any week, he shall, in respect of overtime work, be entitled to wages at the rate of twice his ordinary rate of wages" | U5 | primary-read |
| (table only) | s.64(4) | Ceilings that State exempting rules may not exceed: **10 h/day, 12 h spread, 60 h/week incl. overtime, 50 h overtime per quarter** | "the total number of hours of overtime shall not exceed fifty for any one quarter" | U5 | primary-read |
| (table only) | s.65(3) | Exceptional press of work: **12 h/day, 13 h spread, 60 h/week, overtime no more than 7 days at a stretch, 75 h overtime per quarter** | "no worker shall be allowed to work overtime, for more than seven days at a stretch and the total number of hours of overtime work in any quarter shall not exceed seventy-five" | U5 | primary-read |
| FA-NIGHT-WOMEN | s.66(1)(b), (c) | Women **06:00-19:00**; no change of shifts except after a weekly or other holiday. A State may vary the limits but not to allow work between 22:00 and 05:00. | "no woman shall be required or allowed to work in any factory except between the hours of 6 A.M. and 7 P.M." | U5 | primary-read |
| (table only) | Gujarat Ord. 2/2025 s.3 (new s.54(2)) | Daily hours up to **12 incl. rest**, max 48/week, only for factories the State notifies, with the worker's written consent, remaining days of the week paid holidays | "extend the daily maximum hours of work specified in this section up to twelve hours inclusive of interval for rest in any day, subject to a maximum of forty-eight hours in any week" | U6, U7 | primary-read (text). **Pending / unsettled** (U1 in JSON): needs a State notification naming factories; none found |
| (table only) | Gujarat Ord. 2/2025 s.4 (new s.55(3)) | **6 hours** without an interval, by State notification | "extend the total number of hours of work of a worker without an interval to six hours" | U6 | primary-read (text); pending |
| (table only) | Gujarat Ord. 2/2025 s.5 (new s.56(2)) | Spread-over up to **12** by State notification | "increase the spread over up to 12 hours inclusive of his intervals for rest" (the Bill, U7, prints "twelve") | U6, U7 | primary-read (text); pending |
| (table only) | Gujarat Ord. 2/2025 s.6 (new s.59(1)) | Overtime above 9 h (6-day week), 10 h (5-day week), 11.5 h (4-day week), or 48 h/week; **2x** | "for more than ten hours in any day or for more than forty eight hours in any week, working for five days in any week" | U6 | primary-read (text); operative status unconfirmed |
| (table only) | Gujarat Ord. 2/2025 s.7 (s.65(3)) | Quarterly overtime **75 -> 125**; overtime needs "written consent" | "for the words 'seventy-five', the words 'one hundred and twenty-five' shall be substituted" | U6 | primary-read (text); operative status unconfirmed |
| (table only) | Gujarat Ord. 2/2025 s.8 (new s.66(1)) | Women **06:00-19:00**, State may exempt 19:00-06:00 on 17 conditions incl. written consent, transport with CCTV/GPS, 12-hour gap on a day/night change | "(xii) There shall be not less than twelve consecutive hours of rest or gap between the last shifts and the night shift wherever a women worker is changed from day shift to night shift and so also from night shift to day shift"; "(xvi) ... Written consent shall be obtained" | U6, U7 | primary-read (text); operative status unconfirmed |

Status of the Gujarat factory amendments: Ordinance promulgated 1 Jul 2025 after the President's instructions (recited in U6). Bill 20 of 2025 repeats the text and says it is "deemed to have come into force on the 1st July, 2025". Press reports say the Assembly passed it on 10-11 Sep 2025. I found no Act number, no presidential assent and no State notification under the new s.54(2)/55(3)/56(2). So the 12-hour factory day is **not shown to be in operation**, and the whole Factories Act is repealed on the reading above.

### A3. Occupational Safety, Health and Working Conditions Code, 2020 (Act 37 of 2020)

Commencement: S.O. 5321(E), Ministry of Labour and Employment, 21 Nov 2025: "the Central Government hereby appoints the 21st day of November, 2025 as the date on which the provisions of the said Code, shall come into force." (U9, a State gazette republication of the Union notification; I could not open the labour.gov.in or PIB originals.) Status of all A3 rows: **in force from 21 Nov 2025**.

Applies to: an "establishment" with ten or more workers (s.2(1)(v)); not to Central or State Government offices (s.1(3)). "Worker" (s.2(1)(zzl)) excludes anyone "employed mainly in a managerial or administrative capacity" and a supervisor "drawing wage exceeding eighteen thousand rupees per month" (or the notified amount). "Appropriate Government" (s.2(1)(d)) is the Centre for central-sphere establishments (the text lists, among others, railways, mines, major ports, air transport, telecommunication, banking and insurance companies established by a Central Act, central public sector undertakings and their contractors) and, for the other kinds of establishment, the State. A private Gujarat shop, office or IT firm is normally State-sphere; a bank, insurer or telecom unit in Gujarat is central-sphere, so the Central Rules (not Gujarat's) would apply to it.

| ID | Section | Limit | Exact short quote | URL | Confidence |
|---|---|---|---|---|---|
| OSH-DAILY-8 | s.25(1)(a) | Daily hours **8** | "No worker shall be required or allowed to work, in any establishment or class of establishment for more than - (a) eight hours in a day" | U8 | primary-read. **conflicting** with GJ-SEA-DAILY-10, see B1 |
| (table only) | s.25(1)(b) | Intervals and spread-overs | "with such intervals and spread overs, as may be notified by the appropriate Government" | U8 | primary-read: the Act gives **no number**. Gujarat notification not found (JSON U2) |
| OSH-WEEKLY-DAYS-6 | s.26(1), (3) | Max **6 working days** in any week; compensatory holidays within the month the holidays were due or the two months after | "No worker shall be allowed to work in an establishment for more than six days in any one week" | U8 | primary-read |
| OSH-OT-RATE-CONSENT | s.27 | Overtime **2x**; needs the worker's **consent**; the daily/weekly threshold and any total are left to the appropriate Government | "There shall be paid wages at the rate of twice the rate of wages in respect of overtime work"; "subject to the consent of such worker for such work" | U8 | primary-read |
| (table only) | s.28, s.29 | Shift past midnight: the weekly holiday is 24 consecutive hours from shift end; no overlapping relays (exemptible) | "a period of twenty-four consecutive hours beginning when his shift ends" | U8 | primary-read |
| OSH-NIGHT-WOMEN | s.43 | Women: with **consent**, before **06:00** and beyond **19:00**, subject to safety, holiday and hours conditions prescribed by the appropriate Government | "they may also be employed, with their consent before 6 a.m. and beyond 7 p.m. subject to such conditions" | U8 | primary-read |
| (table only) | s.143(1)(a), (3) | Repeals the Factories Act, 1948 and 12 other central Acts; saves rules and notifications to the extent not contrary to the Code. State Shops Acts are **not** on the repeal list. | "(a) The Factories Act, 1948" | U8 | primary-read |

Rules under the Code:

| ID | Rule | Limit | Exact short quote | URL | Status | Confidence |
|---|---|---|---|---|---|---|
| COSH-WEEKLY-48 | Central Rules 2026 r.64(1) | **48 hours/week** | "No worker shall be required or allowed to work in an establishment for more than forty eight hours in a week." | U10 | Final, G.S.R. 345(E), 8 May 2026, in force on publication. **Central sphere only**. Draft was G.S.R. 934(E), 30 Dec 2025. | primary-read |
| COSH-OT-DAILY-8 | Central Rules r.69(1) | Overtime above **8 h/day** (daily wager) or **48 h/week** (others), **2x** | "a worker works for more than eight hours in any day as daily wager or (b) a worker, other than daily wager, for more than forty-eight hours in any week" | U10 | as above | primary-read |
| COSH-OT-QTR-144 | Central Rules r.69(4) proviso | **144 overtime hours per quarter** | "no worker shall be allowed to work overtime exceeding one hundred forty-four hours in any quarter of a year" | U10 | as above | primary-read, **scope ambiguous**: sits under a sub-rule about dock, mine and building work |
| (table only) | Central Rules r.67-68 | Weekly holiday notice; compensatory holidays spaced so "not more than two compensatory holidays are given in one week" | (quoted) | U10 | as above | primary-read |
| COSH-NIGHT-WOMEN | Central Rules r.83 | Night / before 06:00 / beyond 19:00: consent **in writing**, transport, lit and CCTV-covered routes, helpline numbers, POSH Act | "the consent of woman employee shall be taken in writing" | U10 | as above, central sphere | primary-read |
| GJ-OSH-NIGHT-WOMEN | Gujarat OSH Rules 2025 r.45 | Same seven conditions as the central rule except "consent" is not stated as written | "the consent of women employ shall be taken" | U11 | Rules notified 6 Jun 2025, published 12 Jun 2025; r.1(4): "They shall come into force from the date on which the Occupational Safety, Health and Working Conditions Code, 2020, come into force." So in force from 21 Nov 2025 for State-sphere establishments. | primary-read |
| GJ-OSH-OT-FACTORY | Gujarat OSH Rules r.25(A)(1) | Overtime above **8 h/day** or **48 h/week**, **2x**; **factories only** | "Where a worker works in a factory for more than eight hours in any day or for more than forty-eight hours in any week" | U11 | as above | primary-read |
| GJ-OSH-OT-QTR-BUILDING-125 | Gujarat OSH Rules r.25(B)(4) | **125 overtime hours per quarter**; **building/construction only** | "no worker shall be allowed to work overtime exceeding one hundred twenty-five hours in any quarter of a year" | U11 | as above | primary-read |
| (table only) | Gujarat OSH Rules r.24 | Weekly holiday detail for factories and building work: no more than 10 consecutive days without a whole holiday; compensatory holidays at most 2 per week | "no substitution shall made which will result in any worker working for more than ten days consecutively without a holiday for a whole day" (r.24(A)(1) proviso; the missing "be" is in the gazette text) | U11 | as above | primary-read |

Gujarat evidence that the Code regime is live: Gujarat Gazette Extra 56 and 51 (29 May 2026) appoint officers "under section 46 / section 4 of the Occupational Safety, Health and Working Conditions Code, 2020 ... in its application to the State of Gujarat". I did not find any Gujarat rule or notification that fixes daily hours, intervals, spread-over or an overtime ceiling for ordinary shops, offices or IT establishments under the Code (Gujarat r.25 covers factories and building work only).

### A4. Minimum rest between shifts and compensatory off (summary)

- **Between shifts, ordinary workers:** none of the four statutes sets a minimum gap. Confirmed absence in the text read. The only gaps found are for women in factories (Gujarat Ord. 2/2025 s.8, cond. (xii): 12 hours, operative status unconfirmed) and working journalists (Central Rules r.65(7): 24 hours day/night change, 12 hours otherwise). Related but not a gap: OSH s.30 bars working in a mine or factory if the worker "has already been working in any other such similar establishment within the preceding twelve hours".
- **Compensatory off:** Gujarat Shops Act within 2 months (s.16(3)); Factories Act within the month or the two months after (s.53(1)); OSH Code s.26(3) same as the Factories Act.

---

## B. Where sources conflict

1. **Daily hours: 8 vs 9 vs 10 vs 12.** Each is correct for its own text. Gujarat Shops Act s.12: 10 (from 16 Dec 2025; 20+ workers). Factories Act s.54: 9. OSH Code s.25(1)(a): 8. Gujarat's 12-hour day exists only as a power to notify for factories (s.54(2)), and I found no notification. Settled: what each text says. **Unsettled: which of OSH s.25 (8) and Shops Act s.12 (10) governs a Gujarat establishment with 20+ workers.** The OSH Code does not repeal State Shops Acts, and no primary text read resolves the overlap. Blogs argue three ways (stricter wins, most beneficial wins, both apply). Needs: a government clarification, a court ruling, a State amendment, or counsel.
2. **Spread-over: 10.5 vs 12.** Both are in the same sections. Shops Act s.14 and Factories Act s.56 both set 10.5 as the rule. 12 is the ceiling for intermittent/urgent work (Shops Act s.14) or by Chief Inspector (Factories s.56 proviso) or by State notification (Gujarat s.56(2), pending). The OSH Code gives no number (s.25(1)(b)). Settled by primary text.
3. **Hours before a break: 5 vs 6.** Shops Act s.12: 5 until 15 Dec 2025, **6 from 16 Dec 2025** (Act 1 of 2026 s.4). Factories s.55(1): 5; 6 only by written exemption (s.55(2)) or Gujarat State notification (s.55(3), pending). OSH Code: no number in the Act; interval and spread-over are to be notified. Settled for the Shops Act; OSH figure unsettled (need a Gujarat notification under s.25(1)(b)).
4. **Quarterly overtime: 50 vs 75 vs 125 vs 144.** Shops Act s.15: 125 until 15 Dec 2025, **144 from 16 Dec 2025**, counted per "period of three months". Factories s.64(4)(iv): 50 (rule-making ceiling), s.65(3)(iv): 75 (exceptional press); Gujarat factory amendment: 125 (pending). Central Rules r.69(4): 144 (scope ambiguous). Gujarat OSH Rules r.25(B)(4): 125 (building work only). Secondary sources mix these up (one search summary said the 125 came from the 2020 draft central rules; the final central rules say 144). Settled: Shops Act = 144.
5. **When the Shops Act amendment took effect.** Gazette: Ordinance in force at once on 16 Dec 2025; Act 1 of 2026 assented and published 27 Feb 2026, deemed in force 16 Dec 2025. Secondary dates (29 Dec 2025, 19 Mar 2026, 30 Apr 2026) are the dates of the firms' notes. Settled: 16 Dec 2025.
6. **Threshold 10 vs 20.** Shops Act s.1(3): 20 or more workers (was 10). Under 20: s.7 only. OSH Code establishment threshold: 10. So a 10-19 worker Gujarat establishment is outside the Shops Act's hours chapter but inside the OSH Code. Settled by text.
7. **Women's night window: 21:00 vs 19:00.** Shops Act: 21:00-06:00 needs consent and facilities. OSH s.43, Central r.83, Gujarat r.45 and the Factories regime: 19:00-06:00 needs consent and conditions. Different regimes, not an error. "Written" consent is required by Central r.83 and the Gujarat factory ordinance conditions; the Shops Act and Gujarat r.45 say only "consent". Unsettled: which window the product should warn on (see D).
8. **Is the Factories Act still law?** OSH s.143(1)(a) lists it as repealed from the commencement notification; one news report (not read in full) says old laws continue until rules are final. **Unsettled: need an official transition statement or counsel.**
9. **Is the 12-hour Gujarat factory day live?** Text read (Ord. 2/2025, Bill 20/2025). Operation needs a notification I could not find. Unsettled: need the Gujarat Gazette notification under s.54(2), the Bill's assent/Act number, and a view on repeal (item 8).
10. **Are the Central Rules 144 hours general?** Unsettled (JSON U8).

---

## C. Machine-readable rules

See `D-compliance-rules.json`. It has three arrays:
- `rules`: 16 rules, all primary-read, all severity `warn`. Gujarat Shops Act (11), OSH Code (4), Gujarat OSH Rules r.45 (1). The rules whose regime or precedence is open carry `needs_legal_review: true`; OSH-DAILY-8 is `default_enabled: false` because it contradicts GJ-SEA-DAILY-10 on the same fact.
- `informational_rules_not_default`: 13 primary-read rules for factories, central-sphere or construction scopes (all `default_enabled: false`).
- `unsettled`: 9 items with what is needed to settle each.

Two extension metrics were added beyond the eight requested: `overtime_rate` and `compensatory_off_window`.

---

## D. What the product must NOT claim

1. Do not state a "legal daily limit" as a single number. Say which law the warning cites and show its limit; where the Shops Act (10) and the OSH Code (8) both apply, either show both or let the owner pick, and do not call either one "the" limit.
2. Do not cite a 12-hour factory day, a 6-hour factory interval or a 12-hour factory spread-over as in force. The text exists; the State notification that switches it on was not found; and the Factories Act is repealed on a plain reading of OSH s.143.
3. Do not state an interval or spread-over figure under the OSH Code. The Act delegates both to a notification that was not found.
4. Do not invent a minimum rest gap between shifts (for example 11 hours). No statute read sets one for ordinary workers.
5. Do not apply the Shops Act hours limits to an establishment with fewer than 20 workers, to Government establishments, to local authorities, to RBI offices, to an employer's family members, or to a worker whose work is "inherently intermittent".
6. Do not apply the OSH Code limits to managerial or administrative staff, or to supervisors paid more than Rs 18,000 a month (or the notified amount), or to establishments with fewer than 10 workers.
7. Do not describe the Shops Act's "period of three months" overtime ceiling as a calendar quarter.
8. Do not say the woman's consent must be written under the Shops Act or Gujarat OSH r.45; only the Central rule 83 and the Gujarat factory ordinance conditions use "written".
9. Do not quote the 144-hour Central Rules figure as a general overtime cap.
10. Do not present a figure that comes from a law-firm or HR-software page. Every figure in the JSON can be traced to a primary text and URL above.
11. Do not use "legal advice" language. These are text extracts for warning labels, composed from base Acts plus amending Acts where no consolidated gazette exists; a lawyer should review before any figure is shown as a legal conclusion.

---

## Sources read and sources I could not read

Read (text extracted): U1-U12 above, plus the PRS copy of Bill 3 of 2019 (U4) and Gujarat Gazette Extra 56 / 51 of 29 May 2026 (officer appointments under the Code, via simpliance.in).

Could not read or not relied on:
- indiacode.nic.in / indiacode.gov.in PDFs (redirect or block); the egazette copy of the OSH Code was read instead.
- labour.gov.in `e-noti-osh-1.pdf` (404) and the PIB release PRID 2192463 (HTTP 403); the commencement notification text was read in the Puducherry Gazette republication instead.
- The Gujarat Gazette original of Extra No. 87: only the law-firm-hosted copy (U11) was read.
- The Act's own commencement notification under s.1(4) of the Shops Act, the Gujarat Shops Rules, the Gujarat Factories Rules, and any Gujarat notification under OSH s.25(1)(b), OSH s.27 or Shops Act s.13(3).
- Secondary pages consulted only to locate primary documents: Khaitan, JSA, DLA Piper, Mondaq, Lawrbit, SCC Online, Lexology, Deshgujarat, Deccan Herald, People Matters, Indian Television, LKS (tracker pages). None supplied a figure used above.
- PRS disclaimer: PRS-hosted gazette copies say they are not authoritative. The gazette headers and digital-signature blocks are visible in the PDFs.
