# Master Setup: vaparvani margdarshika (saral Gujarati, English akshar ma)

> 21 Dec 2026. Aa guide ma darek pagla ma: **kya jawu (URL)**, **kone tarike login karvu**, **kayu button dabavu**, **kya example number nakhva**, ane **su result aavvu joiye**. Badha number mara real browser na run mathi lidha chhe (test organisation A, B, C ma, dev database par). Tamara pote na organisation par pehla "Not turned on" sthiti ma j raho; aapna "Turn on" par j navi policy chalu thay chhe.

## 0. Pehla jaano

| Shu | Kya |
|---|---|
| Master Setup (kendri) | `/platform-services/master-setup`. Nine-grid icon (jamni upar na khuna ma) ne dabavo, "Setup and configuration" ma **Master setup**. |
| Master Setup (HRMS nu nanu rup) | `/platform-services/master-setup?module=hrms`. HRMS ni upar ni pattee (down-arrow) ma **Master setup** chip. **Ek j screen, ek j records.** |
| Leave Configuration ni andar | `/module/hrit-solutions/leave-management/leave-configuration?tab=leave-policy`. Chhathi tab **Leave policy** (jene Master Setup ni right hoy tene j dekhay). |
| Karmchari leave mate | `/module/hrit-solutions/leave-management/leave-requests` ma **Apply Leave**. |

**Kone login karvu:** Administrator (jema Master Setup ni right hoy). HR ne fakt "view" ni right hoy to e policy vanchi shake, pan save/turn on nahi kari shake.

## 1. Organisation A: "darek ne varsh ma 21 divas" (ek var)

1. Administrator tarike login → **Master setup** → **Leave policy** par dabavo.
2. Upar leave types ni tab: **Casual Leave** (haju "not set").
3. "Start from an example" ma **Once a year** dabavo. (Example: 21 divas, varsh ni shuruaat e; vadharanu 5 divas aagal chaalshe.)
4. Jamni baju "What this does" ma vaancho: *"21 days on 1 April each year. Someone who joins part-way through the year gets a share for the months left. Up to 5 unused days carry over. Days beyond the balance are unpaid."*
5. Nichhe "From when" ma **Today** pasand karo, **Save** dabavo. Lili patti: *"Saved. The new rules apply to everyone from 21 Dec."*
6. Jamni baju **Turn on Leave policy** ni patti aapoaap khulshe. "How should people start?" ma be vikalp:
   - **The days people have left now** (juni system ma je bachelu hoy te),
   - **The new rules, as if they had applied since the leave year began** (navi policy varsh ni shuruaat thi lagu hati evu).
   Tabal ma darek vyakti nu "Left now" ane "By the new rules" dekhay chhe. Example: Priya 12 → **21**, Meera Joshi 12 → **10.5** (e varsh ni vachche, 15 Oct 2026 e, joined thai chhe, tethi varsh no bhaag male chhe).
7. **The new rules...** pasand karo → **Turn on for 6 people**. Result: *"Leave policy is on for 6 people from 21 Dec."* ane upar chip **On from 21 Dec**.

**Karmchari (Priya Patel) leave le:** Leave Requests → **Apply Leave** → Leave Type = Casual Leave, 2 Feb 2027 thi 4 Feb 2027, Reason lakho → **Submit Request**. Result: *"Leave applied successfully"*, status **Pending**, 3 days.
**Administrator approve kare:** Leave Requests ma Priya ni row → "View ... details" → **Approve**. Details ma "Leave balance snapshot" ma **Casual Leave 18 days, 3 of 21 used**.

**Divas khuti jay to:** Priya 1 Mar thi 31 Mar 2027 (27 divas) ni leave mage ane 18 divas j bachela hoy. Administrator approve kare. Result: be row banshe: **18 days, 1 Mar - 20 Mar, Approved** ane **9 days, 22 Mar - 31 Mar, Approved LWP** (vagar pagar). Paycheck ma e unpaid divas payroll na junoj niyam mujab kapay (example: Meera ni 5 divas ni unpaid leave thi November ni payroll ganatri 26 thi 21 thay chhe).

## 2. Organisation B: "darek mahine 2 divas, jama thata jay (24 sudhi)"

1. Master setup → Leave policy → Casual Leave → **Every month** pasand karo.
2. "What this does": *"2 days on the 1st of every month; unused days keep adding up to 24."* **Save** (From when = Today) → **Turn on** ma "new rules" pasand karo.
3. Opening: Priya 12 → **18** (April thi December: 9 mahina x 2); Meera Joshi 12 → **5.1** (mahina ni vachche aavi, tethi pehla mahina no bhaag).
4. **Priya 4 Jan thi 30 Jan 2027 ni leave mage (27 divas, e tarikh sudhi 20 divas ni balance)** → screen par laal patti: *"You have 20 days left. This leave cannot go below zero."* Request banti nathi.

## 3. Organisation C: "thoda divas mainas ma ja shake"

1. Master setup → Leave policy → Casual Leave → **Once a year**.
2. "When days run out" ma **Allow below zero** pasand karo; "Days below zero allowed" ma **3** lakho. "What this does" ma: *"The balance may go down to -3 days."* → **Save** → **Turn on** ("new rules").
3. Priya 4 Jan - 30 Jan 2027 (23 divas) lagve → **approve** thay. Balance: **-2 days (23 of 21 used)**, badha divas paid.

## 4. Organisation D: "kai nathi karyu" (junu j chale)

Master setup ma **Leave policy** "Not set up". Leave Types ane Entitlements junu j (edit thai shake). Leave 3 divas ni lo → balance 12 - 3 = 9 (junu ganit).

## 5. Policy badalvi (history khote nahi)

1. **Leave policy** ma fer-far karo (udaharan: 21 ni jagya e 24).
2. "From when": **Next leave year (1 Apr 2027)** (surakshit default), **Today**, ke **Pick a date**. Aagal ni tarikh j chale.
3. **Save**. Junu badhu **History** ma rahe (**History** button). "Use this again" thi junu pachhu form ma aave (pachhi Save).
4. Approved leave, juna grant ane juni pagar badlatu nathi.

**Ek department/category/vyakti mate alag niyam:** "Applies to" ma **Add an exception** (A department / A category / One person). Pehla "everyone" no niyam save karvo pade. Exception **End exception** thi pachhi sab ne lagu padi jay.

## 6. Junu Leave screens (jyaare policy "On" hoy)

- **Leave Configuration > Leave Types:** Annual Quota ane Carry Forward grey (read-only) ane niche: *"Set in Leave policy"* (link chhathi tab par laaje). Name, order, Active bijum badhu chalu.
- **Leave Configuration > Entitlements:** grid read-only; ek patti: *"Leave days are set in Leave policy while it is on."* ane **Open Leave policy** button.
- **Policy "Off" hoy to** e badhu junu j, edit thai shake.

## 7. Jyaare policy "Turn off" karvi hoy

Leave policy screen par **Turn off** → confirm. Saved niyam rahe; leave junu rite chale. Bachela divas junu screens ma e j dekhay (employee-level allocation thi).

## 8. Je haju nathi (spasht)

- **Encashment** (rajaa na paisa): banavyu nathi (BLOCKED, juo `02-DECISIONS-GUJARATI.md` D14). Screen par dekhatu j nathi.
- **Bija areas** (probation, task SLA, performance scale vagere): **NOT REACHED**. Master Setup aaje fakt **Leave policy** ni whole-area chhe.
- **Pachhal ni tarikh thi (retro) policy:** nathi.
- **Pending leave payroll ma:** je organisation mate `payroll:leave-count-from` chalu karyu hoy tya j navi ganatri; haju koi organisation par chalu nathi.
