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

## 7h. Hiring stages (Talent)

**Settings (Administrator):** Master setup (`/platform-services/master-setup?module=talent`) → **Hiring stages** → "Words for each step": saat box (**Applied, Screened, Assessment, Interview, Offer, Hired, Rejected**), darek ni bajuma tena arth ni ek line (udaharan *"An interview is booked or done"*). Je step ne potano shabd aapvo hoy tema lakho (udaharan **Screened → Short-listed**, **Interview → Meeting**, **Hired → Joined**); khali box = standard shabd. "What this does": *"The steps of hiring are called Applied, Short-listed, Assessment, Meeting, Offer, Joined and Rejected."* → **Save**. Steps ane tamno kram fix chhe; fakt shabdo badlay chhe. Bhul box ni bajuma kahevay chhe: 30 akshar thi vadhu (*"Use at most 30 characters."*), `<` ke `>` (*"Do not use < or > in a word."*), be step ma ek j shabd (*"Two stages cannot have the same word."*).
**Asar (dev par real routes thi joyu, 40 checks ALL PASS; browser ma screen thi save pan joyu):** nav status (Pending Review, Under Review, Shortlisted, Assessment, Interview Scheduled, Offered, Hired, Rejected, Completed) ek j mapping thi 7 stage ma jaay chhe, **Completed = Hired**. Organisation e save karelo shabd aa badha vaanche: application list (`options.stages`), drop-off report (7 stage, kram ma), Talent dashboard no pipeline, HR dashboard no funnel, interview-schedule pipeline (te pehla **shunya** batavto hato kem ke te nav status na hova na nana akshar vaanchto; have sachi ganatri). Candidate nu potanu tracking page potana 5 stage ane junu shabd (**Screening**) rakhe chhe, **jyaa sudhi organisation e te stage no shabd save na karyo hoy**. Biji organisation ne kai asar nathi.
**Dhyan (tamare jaanvu jaroori):** drop-off report ma dev ane db3 par 46 `Completed` application have Interview ni jagya e **Hired** ma ganay chhe (kul same chhe); dashboards ma default shabd "Screening" ni jagya e "Screened" aave chhe. **Recruitment board na column na shabdo haju jode nathi**: te file (`recruitment-center.tsx`) bija session ni uncommitted chhe; teni pachhi jodish (12 board tests tya sudhi skip chhe).

## 7i. Outreach limits (Sales & Marketing)

**Settings (Administrator):** Master setup (`/platform-services/master-setup?module=crm`) → **Outreach limits** → "Sending limits": **Most messages in a day** (khali = system no number, 50), **Most messages per contact in 7 days** (khali = koi limit nahi), **Do not send between** (be time; khali = quiet hours nahi; 9 PM thi 8 AM jevu raat par pan chale). **Start from an example: Recommended** button box bhari de chhe (hafta ma 2 message, 9 PM thi 8 AM), save nathi karto; pachhi tame badli shako. "What this does": *"Each contact gets at most 2 messages in 7 days. No messages are sent between 9:00 PM and 8:00 AM."* ane paanch samay: *"At 7:30 AM a message waits until 8:00 AM. At 10:00 AM a message can be sent. At 8:59 PM a message can be sent. At 9:00 PM a message waits until 8:00 AM. At 11:30 PM a message waits until 8:00 AM."* → **Save**.
**Asar:** Outreach (GTM) ane CRM email, be mailer, message ne **refuse** kare chhe (HTTP 429, koi row badlay nahi) jyaare quiet hours hoy (*"Messages are not sent between 9:00 PM and 8:00 AM."*) ke te contact ne 7 divas ma limit jetla **sent** message mali gaya hoy (*"This contact has already had 2 messages in the last 7 days."*; Outreach ane CRM email ek saathe ganay). Scheduler quiet hours ma organisation ne rokay chhe, contact cap ma fakt te ek message 60 minute pachhi. **Kai save na karyu hoy tya junu j** (koi per-contact limit nahi, quiet hours nahi, daily 50).
**Sending BAND j chhe:** kai moklyu nathi; badha switches (sending, mailer driver, unsubscribe link) pehla ni jem j pehla tapasay chhe; tests ma `Mail::fake()`. **Real MariaDB par joyu:** reader e real `crm_emails` rows ginya (2 message ne cap, 1 ne allow, quiet hours 22:00 par refuse, 07:59 par haju quiet, 08:00 par khuli). **Maryada:** mailer na raste dev par nathi tapasya (array driver pehla refuse kare); `CrmEmailController::bulkSend` refuse thaya pachhi pan "sent" kahe chhe (jun, MS-080).

## 7j. Document numbers (Sales & Marketing)

**Settings (Administrator):** Master setup (`/platform-services/master-setup?module=crm`) → **Document numbers**. Traan group: **Invoices**, **Quotes**, **Sales orders**. Darek ma **Numbering**: **Random code** (aaje jevu, `INV-AB12CD34`) ke **Numbered series** (organisation ni potani gap vagar ganatri, udaharan `INV/2026-27/00042`). Series pasand karo to traan box aave: **Starts with** (akshar: 12 sudhi letters / digits / dash, capital ma, darek document no alag), **Number of digits** (3 thi 8; 5 = `00042`), **Start again each financial year** (Yes / No, bajuma Yes ke No lakheluu dekhay). Ek **Separator**: **Slash (/)** ke **Dash (-)**. **Start from an example: Numbered series** button box bhari de chhe (INV, QT, SO, 5 digits, varsh sathe, slash), save nathi karto. "What this does": *"Invoices are numbered INV/2026-27/00001, INV/2026-27/00002 ... and start again each financial year."* ane *"Next invoice number: INV/2026-27/00001"* + *"This financial year is 2026-27."* (server e j gane chhe, random code vala document mate "next" nathi batavtu) → **Save**.
**Asar (dev par real routes thi, 40+ checks ALL PASS, browser ma screen thi pan):** kai save na karyu hoy tya junu random code j. Series chalu thaya pachhi: invoice, quote ane sales order darek potani ganatri (`INV/2026-27/00001`, `QT/...`, `SO/...`); jun tarikh no invoice potana financial year ma (`INV/2025-26/00001`) ane tya 1 thi ganatri; **invoice sales order thi**, **sales order quote thi** ane **CSV import** e pan e j series chalave chhe; **be organisation ne ek j number** (`INV/2026-27/00001`) male chhe (index have 'organisation + number', dev ane db3 ma badlayo); be server thi ek saathe 24 quote banavya: 24 alag number, vachche kai khutatu nathi; PDF file nu naam `invoice_INV-2026-27-00001.pdf` (slash nathi). Je documents banya chhe temna number badlata nathi; kai pan vakhte kind ne pachho Random code karvo shakya chhe.
**Maryada (spasht):** db3 ma index badlayo chhe (23 Dec, tamara go thi), pan navu **code deploy nathi**, etle live ma jyaa sudhi deploy na thay tya sudhi kai badlay nahi. Financial year ni shuruaat no mahino leave year ni jem (April, jyaa sudhi organisation no leave engine bija mahina sathe chalu na hoy); `org.financial_year_start_month` haju kaai vaanchtu nathi (MS-086). Opportunity, campaign, ticket vagere na number haju random j. Invoice ane quote nu CSV import `shipping_handling_amount` ane `adjustment` vagar fail thay chhe (junu, MS-085; order import ma default chhe).

## 7k. Support ticket response time (Task priorities and deadlines)

**Settings (Administrator):** Master setup (`/platform-services/master-setup?module=task`) → **Task priorities and deadlines** → navo group **Ticket response time** → switch **Count support ticket response time in working hours only** (help: *"Weekly offs and holidays are skipped, as for tasks."*) → "What this does" ma navu udaharan: *"A support ticket with a 4-hour response made on Wed 23 Dec at 4:00 PM is due on Thu 24 Dec at 11:00 AM."* → **Save**. Aa fakt **poori organisation** mate chhe (department / category / person par save karo to server bhul kahe chhe, kem ke ticket banta tene department hotu nathi).
**Asar (dev par real routes thi, 6 hath-ganela udaharan ALL PASS):** Tickets nu `slaDueAt` (list ane detail), breach badge ane escalation sweep, badha ek j due moment vaanche chhe: working hours ma ganay chhe (organisation no zone, opening-closing, weekly off, holiday, half day); gurvar 4 PM + 4 hours = shukravar 11 AM (IST); shanivar 5 PM + 4 hours = somvar 12 PM; 0.5 ane 2.5 hours pan chale. **Switch bandh hoy to junu j** (created + hours, ek-ek byte same), biji organisation ne asar nathi.
**Dhyan:** pachhi switch **bandh** karo to kai ticket ni due samay vahelo thai jaay ane tarat breach gane, tyare ek var chalnaro sweep escalate kare. Ticket priority na shabdo (Normal / High / Urgent) haju task jevi ek list nathi (pachhi). Live ma scheduler (sweep) clock par chale chhe ke nahi te tapasyu nathi.

## 7l. Quote ane invoice terms (Sales & Marketing)

**Settings (Administrator):** Master setup (`/platform-services/master-setup?module=crm`) → **Quote and invoice terms** → **Quotes are valid for** (divas, khali = limit nahi, 1 thi 3650) ane **Invoices are due after** (invoice ni tarikh pachhi ketla divas, khali = due date nahi jyaa sudhi koi lakhe, 0 thi 365; 0 = invoice ni potani tarikh e due). "What this does": *"Quotes stay valid for 15 days; after that they are marked Expired. Invoices are due 45 days after their date. A quote made on 23 Dec 2026 is valid till 7 Jan 2027. An invoice dated 23 Dec 2026 is due on 6 Feb 2027."* ane jo koi open quote potani tarikh vatavi gayo hoy to: *"1 open quote is already past its date. The daily check will mark it Expired after you save."* (pehla j khabar pade, chupchap mota badlav nahi) → **Save**.
**Asar (dev par real routes thi ALL PASS, browser ma pan):** kai save na karyu hoy tya junu j (quote ne tarikh nahi, kyarey Expired nahi, invoice ne due date jyaa sudhi koi lakhe nahi). Save karya pachhi: quote **valid-till** vagar banyu to aaj + 15 divas; invoice **due date** vagar banyu to teni date + 45 divas (button thi, form thi, CSV import thi, sales order mathi invoice, automation e banavelo quote); **tame lakhelo tarikh hamesha jite**. Roj nu check: Draft / Sent / Revised quote jeni valid-till **organisation na potana divas** pramane vitai gai hoy te **Expired** thay (history ma noondh ane stage-event, koi manas na nam vagar); **Accepted / Rejected** nahi, ane je quote par **sales order bani gayo hoy te nahi**; biji organisation ne asar nahi.
**Maryada (spasht):** Expired kartu "roj nu check" fakt **scheduler chale tyare** j chale (live par chale chhe ke nahi te tapasyu nathi; screen par pan lakhyu chhe). Pachhi save karya pachhi navi quote ni validity badlay chhe, **juna banela quote/invoice nahi** (fakt je juna open quote tarikh vatavi gaya te Expired thay). `quote.days_to_expiry` workflow condition haju UTC divas vape chhe.

## 7m. Loss reasons (Sales & Marketing)

**Settings (Administrator):** Master setup (`/platform-services/master-setup?module=crm`) → **Loss reasons** → **Reasons a deal can be lost**: darek reason ni ek line (60 akshar sudhi), **up / down** button kram badalva, **Remove <reason>**, **Add a reason** (20 sudhi); **Start from an example: Standard reasons** aaj na 7 reasons bhari de chhe (save nathi karto); khali list = standard 7. Switch **A reason is required before a deal can be marked Lost** (bajuma samjuti lakheli). "What this does": *"A lost deal gets one of 3 reasons. A reason is required before a deal can be marked Lost."* ane "Reasons people will see" ma list → **Save**.
**Asar (dev par real routes thi ALL PASS, browser ma pan):** kai save na karyu tya sudhi **aajna 7 reasons** (Price too high ... Other) ane switch bandh. Save karya pachhi: deal ni stage 'Closed Lost' karti vakhte organisation ni **potani list** j aave (pipeline ma, validation ma, darek deal par reason na shabd ma); switch **on** hoy to reason (list no code) vagar Lost nahi thay (*"Choose why this opportunity was lost."*) ane fakt lakhelu karan pan pugatu nathi; switch **off** hoy to list no code **athva** lakhelu karan chale; list no code pasand karo to lakhelu karan te na shabdo thi bharay. **Gujarati ma lakhelu reason pan chale** (server tene `reason`, `reason_2` jevo code aape). Juna deal ni reason ni nondh badlay nahi (code same rahe).
**Maryada (spasht):** CSV import, GTM sync, GTM convert ane workflow action reason ni tapas nathi karta (jem pehla na karta, screen par lakhyu chhe). "Lost" kone kehvay (Closed Lost stage nu naam) te haju badli shakatu nathi: te **Won and lost stages** area ma aavshe (banavi rahyu).

## 7n. Designations ane grades (Talent), pehlo bhag

**Settings (Administrator):** Master setup (`/platform-services/master-setup?module=talent`) → **Designations and grades** → **Grades, in order**: darek pagathiyani ek line, **be box**: **Grade** (20 akshar sudhi, udaharan G1) ane **Designation** (60 sudhi, khali chale, udaharan Trainee); **up / down** button kram badalva, **Remove <grade>**, **Add a grade** (30 sudhi); **Start from an example: Example: G1 to G5** button G1 Trainee ... G5 Senior Manager bhari de chhe (save nathi karto). "What this does": *"The grades are G1, G2, G3, G4 and G5, in this order. G1 is Trainee, G2 is Executive ..."* ane "Grades people will choose from": *G1 - Trainee, G2 - Executive ...* → **Save**.
**Asar (dev par real routes thi ALL PASS ane real Mobility screen par joyu):** jyaa sudhi list save na karo tya sudhi Mobility junu j (grade box ma typed, "No grades are recorded yet. Type the grade to set the first one."). List save karya pachhi Mobility & Succession ma internal job ane promotion na **Grade / level** drop-down ma **tamari list kram ma** ("Not set, G1 - Trainee, G2 - Executive ..."), stored kimmat fakt "G2", ane "Add a new grade..." batavtu nathi. Je record par list ma na hoy tevo juno grade "X (not on the list)" tarike dekhay chhe. **Kai refuse nathi thatu**: list ma na hoy tevo typed grade pan save thay chhe (D32: pehla list batavo, fareej pachhi). Server darek grade no code j banave chhe (Gujarati grade pan chale); khali list = pachhu junu.
**Maryada (spasht):** haju **koi karmchari ne grade nathi** ane **koi policy grade pramane nathi** (probation / notice grade pramane, Add/Edit Employee ma Grade, offer ma grade: bijo bhag, moto kaam, tamara D32 pramane). Jobs list na **Grade filter** ma list save karya pachhi fakt list na grade dekhay chhe; juna typed grade vala job "All" ma dekhay chhe.

## 7o. Won and lost stages (Sales & Marketing)

**Settings (Administrator):** Master setup (`/platform-services/master-setup?module=crm`) → **Won and lost stages** → be drop-down: **Stage that counts as won** (je stage ma deal jay to company customer bane) ane **Stage that counts as lost** (je stage ma deal jay to karan lakhvu pade). Banne **hamna ni shared stage list** ma thi j chuntay (stage ni list badha organisation mate ek j chhe, Field settings ma), ane be alag stage hovi joiye. **Use these values** button aajna be (Closed Won ane Closed Lost) save kare chhe. "What changes for your deals" ma ginti: ketla deal navi rite won, lost ke open ganashe; save pachhi te j lagu.
**Asar (dev par real routes thi ALL PASS, SQL real MariaDB par pan, browser ma pan):** kai save na karyu tya sudhi **Closed Won = won** ane **Closed Lost = lost** (junu j). Save karya pachhi board ane forms tamara be stage vaape chhe: **tamara won stage ma deal jay to company customer bane**, **tamara lost stage ma jay to karan joiye**; **Closed Won / Closed Lost** have saamanya stage (customer nahi, karan nahi, GTM deal ma pan won / lost nahi). Forecast, weekly deal check, Organisation 360 ni open ginti, deal-health, task mirror, Ask, ane workflow ('stage badlo' action ane 'deal won thay tyare' recommended workflow) badha tamara stage pramane. **Je deal pehla thi tamara navi won stage ma hoy te 'won' ganashe pan customer navi nahi bane** (customer fakt navi move par bane); koi deal ni stage badlay nahi.
**Maryada (spasht):** stage ni list badha organisation ne same chhe; stage nu naam badalvu / umervu Field settings ma. Pehla thi banela starter report "Closed Opportunities" ane pehla add karela recommended workflow potana junna shabdo rakhe (navi copy navi rite bane). GTM ni potani close niyam (won / lost fixed) badlay nathi.

## 7p. Task priority na shabdo (Task), bijo bhag

**Settings (Administrator):** Master setup (`/platform-services/master-setup?module=task`) → **Task priorities and deadlines** → group **Words for the priorities**: Urgent, High, Medium, Low mate darek ni potani box **Word for Urgent** (vagere). Khali box = standard shabd. Screen kahe: *"Reports, exports and answers use these words too. The stored word is not changed."* Udaharan: Urgent ni box ma **P1** lakho → Save.
**Asar (dev par real routes thi ALL PASS, `ms_task_words_check.py`):** Task ni badhi screens (list, filter, Create Task, bulk, Projects, dashboard ni chart), reports ane CSV export, AI na jawab (`tasks.priority_summary`) ane audit line **"P1"** batave chhe. **Stored kimmat badlati nathi**: database ma "Urgent" j rahe chhe, etle sort, filter ane juna report sachvay chhe. Kai save na karo to badhu junu j.
**Maryada (spasht):** CSV import, Automation ane My dashboard chart Urgent ne have swikare chhe (pehla te Medium ke "Unset" thai jatu); mobile app ane juna Blade pages ma shabdo tapasya nathi.

## 7q. Ticket finish time (Support), B9

**Settings (Administrator):** Master setup ni row **Support response times and who is told** ne dabavo (athva Sales & Marketing → Field settings → **SLA policies** tab). Je priority ni SLA hoy tena niche navi line **Finish within**: hours (0.25 thi 8760; khali = e priority ne finish time nathi) → Save. **Count support ticket response time in working hours only** switch (7k) finish time ne pan lagu pade chhe.
**Asar (dev par real routes thi ALL PASS ane real browser ma 1440 / 1024 / 390 px par joyu):** ticket list ane ticket page par **On track to finish**, **Finished on time** ke **Late to finish** badge; ticket page par **Finish time** field ma **Finish by <samay>** ane **<N> hours to finish**. **Koine khabar nathi aapti** (mail, notification, escalation ke reassign nathi): tame "fakt badge" kahyu hatu (D36). Je priority ne finish hours nathi tya kai navu dekhatu nathi.
**Database:** navu column `crm_sla_policies.resolution_hours` (khali chale). Dev par batch 583, **db3 par batch 577** (tamara explicit go thi; table ma 0 row hati). Jo koi host par column na hoy to badhu junu j chale; finish hours save karvanu 422 aape (*"Finish hours cannot be saved on this system yet..."*).
**Maryada (spasht):** "late" thay tyare koi mail ke escalation nathi; switch fakt poori organisation ne; scheduler live ma tapasyo nathi.

## 7r. Grade pramane probation ane notice (Talent), bijo bhag

**Settings (Administrator):** Master setup (`/platform-services/master-setup?module=talent`) → **Probation and notice** → **Applies to** → **Add an exception** → **A grade** → grade chuno → months ane days → **Add exception** → **Save**. Grade ni list **Designations and grades** ma lakhelhi hovi joiye; jo list na hoy to *"To make an exception for a grade, first write the list of grades under Designations and grades."* lakhelu dekhay chhe ane "A grade" nathi aavtu.
**Kone kai rule lage (tamaro jawab D37, grade jite):** Employee > Department > **Grade** > Category > Organisation. Udaharan (dev par real routes thi ALL PASS): Priya "Contract" ane "G3" banne → G3 ni rule **90 divas** (grade); Ravi ni potani exception **15 divas** → e jite; Meera "G1" (grade ni rule nathi) → "Contract" ni rule **45**; Karan → organisation **60**; HR e "G9" lakhyu (list ma nathi) → organisation 60. Fakt **probation ane notice** grade pramane judaa chhe (leave ane task deadline jem chhe tem).
**Grade kyathi vanchay chhe:** karmchari ni designation (`org_designation.level`) thi, organisation ni grade list na code sathe malavine (" G3 " ke "g3" lakhelu pan malay). Real browser ma 1440 / 1024 / 390 px par drawer joyu: grade list ma G1, G2 (G3 ni rule pehlethi hoy tyare te nathi), "Grade G2" **Not saved yet** tarike dekhay chhe.
**Maryada (spasht):** **Add/Edit Employee ma Grade select haju nathi** (bija session e te form fari lakhe chhe, tame D37 ma kahyu); offer ma grade ane "pehla lakhela grade ne list sathe malavvano" command pan nathi.

## 7s. Documents keeping time (Document Library), B10

**Settings (Administrator):** Master setup (`/platform-services/master-setup?module=documents`) → **Keeping time of documents** → **Mark a document for review this many days after it was added** = 30 thi 36500 (khali = no keeping time) → **Save**. Screen kahe: *"Nothing is deleted and nobody is told."* Aa area nu potanu Platform Services menu row nathi (te mate migration ane tamaro go joiye), etle fakt **Master setup** row vala ne dekhay chhe.
**Asar (dev par real routes thi ALL PASS ane real browser ma joyu):** Document Library (`/documents`) ma je document library ma umeryaa ne tamari sankhya karta vadhu divas thaya (organisation ni potani calendar tarikh pramane) tene **Keeping time over** nu nishan (cards, table ane detail); detail ma line **Keep until <tarikh>**; ane filter button **Keeping time over** (badha folder ma fakt te document batave). Udaharan 365 divas: 400 divas jooni file ane 366 divas jooni file **over**, aaje 365 divas purā thatu document **over nathi**, ratre moda UTC ma umeryaa (Kolkata ma bijo divas) pan junu j ganatri. Nishan fakt **manase upload karela** document par (onboarding, LMS certificate jeva bija feature na index-copy par nahi; trash ma hoy te par nahi). **Kai delete nathi thatu ane koine khabar nathi aapti.** Kai save na karo to library junu j.
**Maryada (spasht):** trash na 30 divas ane purge command ne hath nathi lagadyo; automatic delete tame D23 ma "nahi" kahyu.

## 7t. Attendance dashboard nu leave year (B15a)

**Settings:** koi navu setting nathi: **Leave policy** ma tame je year-start (mahino ane divas) set karyo hoy te vaapray chhe.
**Asar (dev par real routes thi ALL PASS, be dashboard par):** pehla be attendance dashboard (`/api/attendance/kpi` ane HRIT `/api/KPI-HRITDashboard`) "April thi March" ane chaltu calendar year vaapta hata, etle January thi chaltu leave year hoy tya khotu dekhatu. Have teo **organisation nu potanu leave year** (aaj no divas organisation ni calendar ma) vaape chhe. Kai save na karo to junu (April thi March). Udaharan (5 divas ni rajaa): default April year 5 mathi 2 divas ganya, January start 5, March start 2, December start (hajuu shuru nathi thayu) 0; bijo organisation badlayo nahi. Koi screen nathi badlai.

## 8. Je haju nathi (spasht)

- **db3 (live) ma migrations:** badha (leave, encashment ane 23 Dec no document-number index) db3 ma lagi gaya chhe (tamara go thi). **Code haju deploy nathi** (tame merge ane deploy karo chho): jyaa sudhi deploy na thay tya sudhi live ma kai badlay nahi.
- **Master Setup ma aaje area:** **Leave policy** (encashment sathe), **Probation and notice** (have grade pramane pan), **Task priorities and deadlines** (ticket switch sathe; priority na shabdo pan), **Capability scale and scoring** (level na shabdo pan), **Performance rating scale**, **Credential reminders**, **Hiring stages** (Recruitment board na column na shabdo pan), **Outreach limits**, **Document numbers**, **Quote and invoice terms**, **Loss reasons**, **Designations and grades**, **Won and lost stages**, ane 24 Dec na **Keeping time of documents**; sathe ticket **finish time** (SLA policies ma) ane attendance dashboard nu **leave year** (navu setting nathi). **Baaki:** Add/Edit Employee ma **Grade select** ane offer ma grade (bija session e form fari lakhe chhe), Keeping time of documents mate Platform Services menu row (migration ane tamaro go), people gates (paanch jaan, tamaro potano walk-through), scheduler live ma.
- **Pachhal ni tarikh thi (retro) policy:** nathi.
- **Pending leave payroll ma:** je organisation mate `payroll:leave-count-from` chalu karyu hoy tya j navi ganatri; haju koi organisation par chalu nathi.
