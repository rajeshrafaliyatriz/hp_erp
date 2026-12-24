<!-- verbatim final report of a read-only sub-agent, saved 2026-12-21 by the Master Setup session; agent-read until re-checked -->

VERDICT: the plan's architecture is strong and its Part 5 screen is not yet buildable as a first-timer's screen. Part 5 defines nine regions, hides the live/not-live state, and cannot express two of the owner's own three examples. Vendor comparisons below come from general product knowledge, not from fetching. I did not see the owner's original 12-section text, only your summary.

## Ranked findings

**1. [Critical, A] The engine switch is missing from Part 5, so "Save" can silently do nothing.**
- Evidence: the plan (4.2, line 155; D2, line 286) makes each organisation `legacy` until someone switches it. Part 5 (lines 201-204) says "Applies to 124 people from 1 April" and never shows a switch. The chip set (Not set up / Using defaults / Customised) has no "saved but not live" or "scheduled" state.
- This is the decorative-setting failure again. The plan also gives no cut-over rule for opening balances when an organisation with existing allocations is switched.
- Change: give the area header one state line (Not live / Scheduled from 1 Apr / Live). Make "turn on" an explicit step of Save, with a preview of the opening balances. Add a Gujarati decision D11 on opening balances (legacy allocation minus used days, written as ledger rows).

**2. [Critical, A] "21 days" would have three editors, and the host page gates HR differently from the plan.**
- Evidence: `LeaveTypesTab.tsx:305-356` has Annual Quota and a Carry Forward switch. `EntitlementsTab.tsx:233-250` has a department grid. `page.tsx:50-62` lists five tabs, and the plan adds a sixth (line 183). `page.tsx:136` gates on `HR_ADMIN_ROLES`, but plan 4.6 makes Master Setup Administrator-only. 4.8 says "Entitlements stays".
- Result: an HR manager sees the tab and gets a 403. For an organisation on the engine, two of the three editors are dead controls. This contradicts "consolidate".
- Change: when the engine is on, those two fields become read-only with "Managed in Leave policy". Show the tab only when the API grants the right. The embedded component must report its dirty state through the host's existing `reportDirty` (`page.tsx:89-112`).

**3. [High, A] The plan cannot express Org B, and the "category" scope has no data source.**
- Evidence: the payload (line 163) has carry-forward none/all/cap but no running-balance ceiling. Part 7 scenario 2 ("cap 24", line 228) conflates "accumulate to 24" with a year-end carry cap. I found no employee category attribute in HRMS. The only hits are recruitment files (`talent_job*`), and there are none in `components/domain/hrms`. Goal card 3 ("make contract staff follow a different policy") is unbuildable as written.
- Change: add `max_balance`. Replace the separate carry-forward control with one choice: "Unused days: expire | carry over up to [5] | keep adding up, max [24]". Either define the category source (an employee attribute or a Field Settings pick-list) or remove "category" from the picker until it is backed.

**4. [High, A] The central IA is built for Stage B scale and has an undecided UI strategy.**
- Evidence: `DECENTRALIZED_MODULES` has 7 keys (`access-links.ts:80-103`). The rail lists 8, including "Support", which has no key, and adding one is a cross-service change. Existing screens use no rail:
  - Workflows is a list with an area filter and the row `name + chip + sentence + facts` (`WorkflowRow.tsx:57-76`).
  - Field Settings uses a grouped picker (`record-picker.tsx`).
  - Communication uses `PageTabs` under a status strip (`communication/page.tsx:86`).
- Stage A has about two built areas, so a rail would be mostly empty. The prompt also says "Adding an area is one entry" (line 99) and "One screen per area" (line 107). Both cannot hold unless screens come from a few archetypes.
- Change: the central page is one grouped list, with module chips as a filter and no rail. Each row shows the current setting as a sentence ("21 days a year · 5 carry over · extra days unpaid"), plus one chip and a "changed by, when" line. Show only built areas, and link to `/platform-services/whats-coming` for the rest. Declare three archetypes in the registry (single value, table of rows, versioned policy) so Stage B areas are entries, not new UIs.

**5. [High, A] The area screen has nine regions: presets, rules, preview, who, picker, effective-from, save, history and test.**
- This breaks "no long screens, no excess sections". A "step 1 / step 2" flow also punishes the admin who just wants to change 2 to 2.5.
- Org A's third rule, "extra days are unpaid", sits in the payload (`exhausted behaviour`, line 163) but Part 5 does not say it is a visible rule.
- The preset cards (Yearly lump sum / Monthly accrual / Paid leave with cash-out) bundle three independent choices. No card matches Org A.
- Change: see the wireframe below. Make the preset the first control of the real form (a segmented "Days arrive: once a year | every month"), shown only for a new policy.

**6. [High, A] Fork versus edit is unlabelled.** "Change this policy for everyone using it (124)" and "make Sales different" are different operations, but the plan offers only an "applies to" picker, which reads as the target of the policy. Add an explicit choice at the moment of change: "Change for all 124" or "Only for [Sales]", the latter creating a named policy copy.

**7. [High, B] The Stage A / Stage B / NOT REACHED framing pre-authorises partial delivery.**
- Evidence: D3 (line 288) asks the owner to bless "jya sudhi pahonchay" (as far as it gets). Prompt line 92 lists NOT REACHED as a terminal status. Field Settings is the precedent. It ended at 31 of 212 rows, with the five-outsiders kit, the Gujarati documents and the final review undone (`field-settings/00-PROGRESS.md:64,445`).
- Suggested wording:
  - "Coverage is delivered in ordered slices. A slice is whole or absent: no area appears in the product until its reader, screen, flip test and browser pass are green. QUEUED is not a result. The run does not report complete while any row is QUEUED. A row may be closed only as DONE, N/A (with reason) or BLOCKED (with the named owner, decision or other session's file). If the session ends first, the handover carries the exact queue and a resume prompt, and the status line reads 'IN PROGRESS, n of 35 areas complete'. Only the owner can stop the queue."
  - Replace D3 with "Which order? And is 'whole area' defined as reader plus screen plus test plus browser pass?" so the owner approves the order and the definition of done, not the incompleteness.

**8. [High, B] Items from the 12 sections that are dropped, weakened or contradicted.**
- **Section 3, checklist.** The checklist is status-only (prompt line 92) and appears at the end (Phase 8). The owner asked for columns: configurable / hardcoded / exists / missing / Master Setup vs module / process effect. He should approve it after Phase 1, before any build.
- **Section 3, breadth.** The rail and Stage B omit Portfolio, Gantt, Assessment, Partners, Agentic/Intelligence, Group, Reports and the org onboarding wizard.
- **Section 1, K12.** There is no K12-to-G2G coverage map. The plan never names both repos (`next_lms_erp` and `lms_k12`), and its K12 verdict rests on agent reads.
- **Section 5, inheritance.** The product already has parent and branch inheritance (`copy.ts:137` "and its N branches"; `rules-tab.tsx:30` `inherit_from_parent`). Assignment scopes (4.2, line 153) omit it.
- **Section 5, history.** "Native, simple" areas rely on the Audit Log only, so open tickets or past reviews are not protected from a later change.
- **Section 6, overlap.** 4.8 omits existing systems:
  - `app/Domain/Numbering/NumberSequence.php`
  - `ProductMaster`
  - `Money/Currencies`
  - CRM SLA policies and tax rates, already tabs in Field Settings (`fields-configuration/page.tsx:74-78`), which overlap Stage B's "priority and SLA".
- **Section 2, Org C.** "Rates and calculation rules" shrinks to an encashment basis. Per-day pay for LOP and for half-pay leave, and the divisor, are not settings. "The organisation's pay basis" (line 227) is undefined.
- **Section 12.** The plan has 7 verification scenarios against the owner's 9-step test, with no mapping. Part 7 does not say each scenario runs through the browser. Payroll for sentinel organisations needs salary data, and the plan does not say how it is seeded.
- **Section 10.** MS-003 is fixed only for engine organisations (D6), so it cannot be marked resolved.
- **Section 9.** Part 9 says "traNa prashno" (three questions) but lists D1-D10.
- **Section 8 gate.** The "5 unaided people" gate depends on the owner supplying people. That already blocked Field Settings. Add an interim gate (a Playwright run by a cold agent with goal cards) and label the human gate "pending".
- **Section 7, design order.** Design skills run after the build (Phases 4 and 7). The Unslop direction and wireframe should come first, and the plan should state that `design-tokens.md` locks colour and type, so the Unslop colour and type passes are no-ops.

**9. [Medium, A] Accessibility gaps (WCAG 2.2 AA).**
- 2.4.11 Focus Not Obscured: the sticky Save bar covers controls focused during tabbing. Add `scroll-padding-bottom` equal to the bar height.
- 4.1.3 Status Messages: server-computed preview needs a debounce (about 400 ms) and abortable requests. Put `aria-live="polite"` on the sentence only, not on the chart. Disable Save while the preview is in flight, so the count and the sentence cannot be stale.
- Errors: use `FormErrorSummary` plus per-field messages from the server (`form-layout.tsx:6` says the server is the one source). Move focus to the first invalid field on Save.
- Chips: reuse the existing look (word, icon and coloured border; `look.ts:1-8`). Do not use filled badges. By my arithmetic, white on `--warning` (`38 92% 50%`) is about 2.1:1 and on `--success` about 2.3:1 (`design-tokens.md:90-93`), both below 4.5:1.
- The 12-month bar and balance chart need a text equivalent and non-colour encoding (1.4.11).
- Ordering: the rail or list should be a `nav` or list with `aria-current`; the sticky bar comes last in the DOM; reflow to 320 px (1.4.10).

**10. [Medium, A] Vocabulary guard and hardcoded lists.**
- Evidence: `fields/editor/copy.ts` plus `copy.test.ts` fail the build on developer words.
- Change: add a Master Setup `copy.ts` with a banned-word test: engine, ledger, version, accrual, LOP, resolver, payload, effective-dated. Serve presets, leave types, departments and the scope list from the API, never from component constants.

## Competitor and product comparison

| Source | What to copy | What to do better |
|---|---|---|
| Odoo accrual levels | The sentence-style rule ("gain 1 day per month; carry over up to N") | Put it on one screen with a preview |
| Workday | Effective date asked as an explicit step | Default to the next period, with three radio choices |
| BambooHR | One policy per page; max balance and carry-over limit as separate fields | Fits Org B |
| Zoho / Keka | "Leave plan" bundles assigned by group | Closest to the owner's market |
| SAP | (counter-example) accrual rules live in implementer tables | |
| Workflows rows | Name, one status word, a sentence, 3 muted facts | |
| Field Settings | `quietHeader` (the gradient banner reads as AI-look), the `?module=` pin, a status line that takes focus | |
| EntitlementsTab | "person-days granted" weight (`:257-268`) | Add it to the preview: "124 people × 21 days" |

## Wireframe (1440 px, about 600 px of body after the shell header, no scroll)

```
Master Setup > HRMS > Leave policy                        [History]
Leave policy   [Live from 1 Apr 2027]     Applies to: Everyone (124) [Change]
------------------------------------------------------------------------------
[Casual] [Sick] [Earned] [+ Add]       | What this does for  [Priya Shah, Sales v]
                                       |  balance
Days arrive  (o) Once a year ( ) Monthly|  24|      ____/-- keep adding
  Everyone gets [21] days on [1 Apr v]  |  12|  ___/       (cap 24)
Joiners      Pro rata by [month v]      |   0|_/ Apr      Oct      Apr
Unused days  ( ) Expire                 | "On 1 Apr 2027 Priya gets 21 days.
             (o) Carry over up to [5]   |  At year end 5 carry over. Extra
             ( ) Keep adding, max [  ]  |  days are unpaid."
Runs out     ( ) Block                  | Now 12 -> New 21     124 people x 21
             (o) Extra days unpaid      |
             ( ) Allow below zero       |
This leave is paid  [on]                |
> More rules (notice, half days, cash-out)  2 set
------------------------------------------------------------------------------
124 people, from [1 Apr 2027 v]. Approved leave is not changed.  [Cancel] [Save]
```

- **Regions:** header, rules, preview and the save bar, four in total.
- **Preview is the test.** It defaults to a typical person, and the combobox swaps in a named person (with department shown for disambiguation). There is no separate "test" box.
- **Who is affected** is the header chip. It opens a drawer with groups and counts, exceptions and names on demand.
- **History** is a `RecordDrawer` entry written in the same sentence grammar. Restoring creates a new version.
- **Effective from** sits in the save bar, as "Next period / Today / Pick a date".
- **One grammar** ("Everyone gets 21 days on 1 April each year") is reused in the hub row, the preview, the save bar and the history, so the screen teaches itself.

**Mobile (390 px):**
- Header is two lines: the title with a state chip, and "Everyone (124) · from 1 Apr" as a tappable summary that opens a sheet for who, when and history.
- Leave types are horizontally scrolling `PageTabs`.
- Rules are stacked rows with 40-44 px targets.
- The preview is a collapsed row ("Priya: 21 days from 1 Apr") that expands in place.
- A one-line sticky bar ("124 people · 1 Apr") has a Save button. The long sentence appears in a confirm sheet.

## Five changes to make to the plan first

1. Add the live/not-live state, the engine switch inside Save, and an opening-balance cut-over decision (D11).
2. Add `max_balance`. Replace the carry-forward control with the single "unused days" choice. Define the category source or drop "category".
3. Replace the rail with a grouped list of sentence rows. Declare the three archetypes. Build the wireframe above, and run the design direction before the build.
4. When the engine is on, make Leave Types and Entitlements read-only and link them to Leave policy. Fix the HR gate. Add `copy.ts` with a banned-word test.
5. Rewrite the scoping and the owner's decisions. Use "whole or absent area, QUEUED is not a result" wording, and replace D3. Add an approved-before-build checklist with the owner's columns, plus a K12 coverage map. Map the owner's 9-step test explicitly, and name the interim gate for the five-person test.

### Critical Files for Implementation
- C:/Users/MILAN/.claude/plans/pasted-content-id-3bd1-i-want-cheeky-curry.md
- C:/Users/MILAN/Downloads/g2gv0/components/domain/hrms/hrit/leave-management/leave-configuration/page.tsx
- C:/Users/MILAN/Downloads/g2gv0/components/domain/automation/panel/WorkflowRow.tsx
- C:/Users/MILAN/Downloads/g2gv0/components/domain/fields/editor/copy.ts
- C:/Users/MILAN/Downloads/g2gv0/lib/platform/access-links.ts
