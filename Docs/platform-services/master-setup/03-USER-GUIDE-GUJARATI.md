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

## 7b. Rajaa na paisa (encashment)

**Settings (Administrator):** Master setup → Leave policy → Casual Leave → **Cash in days** (jyaa sudhi aa group dekhay nahi, tya sudhi puru feature chalu nathi) → **Days can be cashed in** chalu karo → **Days a person must keep** = 5, **Most days to cash in at a time** = 10 (khali = limit nahi) → "What this does" ma vaancho: *"Days can be cashed in: keep at least 5 days, at most 10 days at a time."* → Save.

**Karmchari (Priya):** `/module/hrit-solutions/leave-management/leave-encashment` (menu: Leave management → **Leave encashment**). "Cash in leave": Leave type **Casual Leave (21 days left)**, Days to cash in **8**, Reason "Year-end expenses". Niche ek line: *"About ₹13,419 will be added to your pay for December 2026."* (BASIC 52,000 ÷ December na 31 divas x 8). **Send request**. Pachhi balance **13 days left**, request **Waiting** (divas reserve thay chhe). 9 divas lakho to: *"Enter 8 days or fewer."* (13 - rakhva na 5 = 8).

**Administrator:** ej page par **Waiting for you** → **Approve** → *"Approved for Priya Patel."*

**Payroll ma shu thayu (real database ma jovu):** navo pay head **"Leave encashment"** (allowance, fixed amount, divas par bhaag nahi) banyo ane Priya na salary structure ma 0 tarike mukayo; December pay ma **₹13,419** ni ek line. Payroll no potano total (26 payable divas): BASIC 43,613 + Leave encashment 13,419 = **57,032**. Be request ek j mahine hoy to line **badhi approved request no sarvalo** thay chhe.

**Jyaare "nahi":** policy "Not turned on" hoy → *"Leave policy is not turned on for your organisation."*; leave type ma Cash in nathi → *"Days of this leave cannot be cashed in."*; payroll mahino locked → bijo mahino (banne locked → *"Payroll for December 2026 and January 2027 is locked. Ask payroll to reopen a month."*); salary structure ke BASIC nathi / percentage chhe → saaf sentence, kai lakhatu nathi; potani request potane approve nathi thati.

**Maryada (spasht):** je vyakti e mahine kaam par na hoy (payable divas 0) tene payroll e j mahine badhi line zero kare chhe; je payslip pehla thi save thai gayo hoy te payroll fari save kare tyaare j navi line batave.

## 7c. Probation ane notice period (Talent)

**Settings (Administrator):** Platform Services → **Master setup** (`/platform-services/master-setup?module=talent`) → **Probation and notice**. Pehli var screen kahe: *"Nothing is saved yet. Until you save, a new joiner has no probation length and the notice period is 30 days."* **Use these values** dabavo (athva sidhu number lakho). **Months of probation for a new joiner** = **6** (khali = *No default*: HR tarikh haath thi lakhe). **Days of notice** = **60**. "What this does" ma vaancho: *"New joiners are on probation for 6 months. Notice period: 60 days. Someone who joins on 1 Jan 2027 is on probation until 30 Jun 2027. Someone who gives notice on 22 Dec 2026 leaves on 20 Feb 2027."* From when = **Today** → **Save** → *"Saved. The new rules apply to everyone from 22 Dec."*

**Contract mate alag:** **Applies to: Everyone** → **Add an exception** → **A category** → **Contract** → **Add exception** → 3 months, 15 days → Save → *"... apply to Contract staff from 22 Dec."* (Field Settings ma "Employee category" field hovi joiye; nahi to category no option j nathi.)

**Real module ma shu thay (je dev par joyu):**
- **Talent → Offboarding** (`/module/talent-management/offboarding`) → **Create exit case** → Employee **Priya (Contract)**: Notice date 22 Dec 2026, **Last working day aapoaap 6 Jan 2027** (22 Dec + 15). **Ravi (Permanent)**: **20 Feb 2027** (22 Dec + 60). Employee pasand na karo tyaare junu 30 divas (21 Jan 2027). HR potani tarikh pasand kare to **e j rahe**, niyam tene badlato nathi.
- **Onboarding journey:** joining date lakho, probation end na lakho → Contract employee joining 15 Jan 2027: probation **15 Jan thi 14 Apr 2027**; Permanent joining 31 Jan: **31 Jan thi 30 Jul**; employee vagar (fakt candidate) joining 31 Aug 2027: **31 Aug thi 29 Feb 2028** (organisation no niyam). HR e probation end lakhi hoy to **e j jite**. Joining date na hoy, ke organisation e probation lakhi na hoy, to **kai bhrata nathi** (junu j).
- **Tarikh pramane:** niyam 22 Dec thi; 21 Dec ni notice date ne **junu 30 divas** j male (effective-dated).

**Maryada (spasht):** Onboarding **screen** browser ma khulyu nathi (fakt API thi reader tapasyo); exit form 390 px par joyu nathi; pehla thi banelo journey / exit case badlato nathi.

## 7d. Task priority ane deadline (Task)

**Settings (Administrator):** Platform Services → **Master setup** (`/platform-services/master-setup?module=task`) → **Task priorities and deadlines**. **Use these values** (athva sidhu lakho). **Time the working day opens** = 09:00, **closes** = 18:00; **Working hours to finish an Urgent task** = **4**, **a High task** = **8**, **a Medium task** = **24**, **a Low task** = khali (*No automatic due time*). "What this does": *"An Urgent task is due 4 working hours after it is made. ... An Urgent task made on Tue 22 Dec at 4:00 PM is due on Wed 23 Dec at 11:00 AM."* From when = **Today** → **Save** → *"Saved. The new rules apply to everyone from 22 Dec."* Weekly off ane holiday **ahiya nathi**: te Holiday Calendar tab (Leave Configuration) thi aave chhe.

**Real screen ma shu thay (dev par joyu):**
- **Task Management → Dashboard → Assign Task** (`/module/task-management/task-management-dashboard`): Task priority ma **Urgent, High, Medium, Low** (Urgent pehla, jambli). **Urgent** dabavo to due date aapoaap bhrai jay ane niche ek line: *"Due 23 Dec, 11:08 AM: 4 working hours after you create it. You can change it."* **High** → *3:08 PM, 8 working hours*; **Low** (hours nathi) → te aapoaap bharelo date nikli jay; tame **pote date lakhi hoy** (jem ke 15 Mar 2027) to Urgent pharithi dabavo to pan **tamaro j date rahe**.
- **Task Management → Priority Management** (`/module/task-management/task-priority`): system levels ma *SLA 4h / 8h / 24h / No SLA* ane link *Open Task priorities and deadlines*. Custom priority ni potani SLA hours pan have kaam kare chhe.
- **Sheni-ravi-holiday:** Saturday 4 PM e banelo 8-hour High task Sunday (off) ane Monday 11 Jan (holiday) kudine **Tuesday 12 Jan 3 PM** e due (real API ma 5 case swatantra ganatri sathe match).

**Maryada (spasht):** pehla thi banela task badlata nathi; recurring, linked (CRM/ticket), published task ane front-desk create ma haju nathi (te Urgent pan nathi swikaarta); level na shabdo badalvana (Urgent ne "P1") haju nathi; Support ticket priority B9.

## 7e. Capability scale (score thi level)

**Settings (Administrator):** Master setup (`/platform-services/master-setup?module=competency`) → **Capability scale and scoring**. **Lowest score for Level 5 / 4 / 3 / 2, in percent** = 85 / 70 / 55 / 35 (default 90/75/60/40; kram utarto hovo joiye), **Scored questions needed before a level is proposed** = 3 (default 2). "What this does": *"A score of 85% or more is level 5. ... A level is proposed only when at least 3 scored questions were marked."* Save → *"Saved. The new rules apply to everyone from 22 Dec."* Level na **shabdo** mate niche link: *Frameworks and requirements, under Levels* (tya j rahe chhe).

**Asar:** have test no percent level ma tya j badlay jya organisation ni sima pramane: 84.5% = Level 4, 85% = Level 5 (proposal, automatic course level ane Assessment screens ma dekhata bands, badhu ek j sima thi). **Je organisation e kai save nathi karyu te junu 90/75/60/40 ane 2 prashno j vapare.** Pehla thi apayela ratings badlata nathi.

**Maryada (spasht):** level na shabdo (slice 2) haju nathi; automatic level ni upar-sima 4 fix chhe ("Expert" mate manas joiye); real assessment end-to-end browser ma haju nathi chalavyu (readers sidha real database par tapasya).

## 7f. Performance rating scale (Talent)

**Settings (Administrator):** Master setup (`/platform-services/master-setup?module=talent`) → **Performance rating scale** → **Points on a new review cycle's rating scale** = **7** (3 thi 10) → "What this does": *"A new review cycle is rated on 7 points. ... A rating of 4 out of 7 is 4 - Meets."* → Save. **Darek cycle potani scale pan pasand kari shake** (cycle form ma); je cycle e kai pasand na karyu te default (7) le.
**Asar:** rating te cycle ni scale thi vadhu na lakhay (*"A rating on this cycle is from 0 to 7."*); ratings aavya pachhi cycle ni scale **badlay nahi** (*"This cycle already has ratings, so its scale cannot be changed."*); rating ni bajuma nu shabd (Below Expectations ... Outstanding) cycle ni scale pramane goth vay chhe, 5-point ma junu j.
**Maryada (spasht):** Goal na self/manager rating haju 0-10 chhe; real launched review par rating-vadhu-refuse browser ma joyu nathi (tests ma chhe).

## 7g. Credential reminders (Capability)

**Settings (Administrator):** Master setup (`/platform-services/master-setup?module=competency`) → **Credential reminders** → **Show as expiring soon this many days before it lapses** = 60; **Remind people this many days before** = 60 ane 14 (**Add a reminder** / **Remove**; 1 thi 4, motu pehla). Pehlo reminder "expiring soon" ni sima thi vadhu na hoy (45 + 60 lakho to server refuse kare chhe ane screen ma bhul dekhay chhe). *"A credential with 5 days left reads as expiring soon. The 14-day reminder applies to it."*
**Asar (dev par real sweep dry-run thi joyu):** 100 divas baaki = compliant, kai yaad nahi; 50 divas = expiring, 60 ni yaad; 10 divas = expiring, **14** ni yaad (junu hot to 30). **Kai save na karyu hoy tya 90/60/30 j** (tamari 5 Dec ni decision).
**Maryada:** requirement ni potani reminder day hamesha pehla; assessment cycle ni reminder alag vastu chhe; real mail/SMS kai moklyu nathi (dry run).

## 8. Je haju nathi (spasht)

- **Encashment db3 (live) ma:** be migration haju db3 ma nathi (tamara go pachhi). Dev ma puru chalyu.
- **Bija areas** (numbering, hiring stages, documents, outreach vagere): **NOT REACHED**. Master Setup ma aaje chha area chhe: **Leave policy**, **Probation and notice**, **Task priorities and deadlines**, **Capability scale and scoring**, **Performance rating scale**, **Credential reminders** (Task ane Capability fakt slice 1, level na shabdo baaki).
- **Pachhal ni tarikh thi (retro) policy:** nathi.
- **Pending leave payroll ma:** je organisation mate `payroll:leave-count-from` chalu karyu hoy tya j navi ganatri; haju koi organisation par chalu nathi.
