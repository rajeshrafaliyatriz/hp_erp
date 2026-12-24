---
slug: talent-candidates
title: Record and shortlist candidates
module_link: /module/talent-management
place_link: /module/talent-management/recruitment
content_type: task
required_link: /module/talent-management/recruitment
summary: Record a candidate against an open job and shortlist them. Shows where booking an interview stops today.
status: published
roles: Administrator, HR Manager, Recruiter
flow:
  - Open Candidates
  - Candidate Apply
  - Submit
  - Shortlist
  - Interview panels
verified: 2026-12-23
verified_commit: hp_erp@758d788d5 g2gv0@0dbfbb26
---

> Recording and shortlisting a candidate works. Booking an interview does not work yet in an organisation that has never saved interview feedback: the **Interview panels** screen then lists nobody to put on a panel, and a panel without members cannot be used. Step 10 shows exactly what you will see.

## Before you start
- You are signed in as an Administrator, an HR Manager or a Recruiter. An HR Manager or a Recruiter sees **Recruitment** only if an administrator has given that role the screen in Role & Permissions.
- A job opening is open for the role (see the guide on raising a requisition).
- A candidate here is entered by you on the candidate's behalf. Nothing is sent to the candidate.

## Example values
- **Job Opening** (required): `Customer Support Executive`
- **First Name** (required): `Rohan`
- **Last Name** (required): `Sample`
- **Email** (required): `rohan.sample@g2g-demo.example`
- **Mobile** (required): `9800000002`
- **Preferred Location** (required): `Ahmedabad`
- **Employment Type** (required): `Full-Time`
- **Experience** (required): `Entry Level (0-2 years)`
- **Education** (required): `Bachelor's Degree`
- **Expected salary (₹ per year)** (required): `600000`
- **Skills** (required): `Customer service, Ticketing`
- **Resume** (required): `a PDF file such as rohan-sample-cv.pdf`

## Steps
1. The sidebar shows only icons at first. Click the **Talent Management** icon (a group of people), then select **Recruitment** in the list that opens.
2. Open the **Candidates** tab.
   ![The Candidates tab](shots/talent-candidates/02-candidates.png)
3. Select **Create New**, then choose **Candidate Apply**. A panel opens on the right.
4. Choose the **Job Opening**, then type **First Name**, **Last Name**, **Email** and **Mobile**. If the Job Opening list shows the same title more than once, pick the first.
5. Fill in **Preferred Location**, **Employment Type**, **Experience**, **Education**, **Expected salary (₹ per year)** and **Skills**, and attach the **Resume**.
   ![The Candidate Apply panel](shots/talent-candidates/05-form.png)
   > Leave **Middle Name** and **Certifications** empty: they are optional, and the grey words in them are only hints.
6. Select **Submit**. A pop-up says "Job application added successfully!": select OK. The candidate appears in the **Applied** column.
7. Select **Table**, then open the menu at the end of the candidate's row. If the same name appears on more than one row (earlier practice runs leave rejected ones), use the row whose Current Stage is Applied.
   ![The candidate's row menu](shots/talent-candidates/07-row-menu.png)
8. Choose **Shortlist**, then confirm with **Shortlist** in the box that appears.
9. Reload the page, open **Candidates** and **Table** again. The row's Current Stage now reads **Screened**. That is this screen's name for a shortlisted candidate, although the box in step 8 says the application "moves to Shortlisted".
10. Select **More Actions**, then choose **Interview panels**. Look at **Panel members**: it should list the people of your organisation. If it says **No interviewers available.** with a red **No feedback found** below, nobody can be put on a panel yet, so an interview cannot be booked. Select **Close**.
   ![The Interview panels screen with no interviewers](shots/talent-candidates/10-panels.png)
   > The cause: this screen loads the interview feedback together with the people, and an organisation that has never saved any interview feedback gets an error and an empty list. Typing a panel name and selecting **Create panel** does save a panel, but with 0 members, and the form that books an interview then refuses it with "The selected interview panel has no interviewers assigned." Worse, a panel saved with no member is not listed under **View Panels** the next time you open the sheet, so it can no longer be edited or deleted. Do not save one as a trial. Tell your administrator. **View Panels** reads "No panels found" for the same reason, even when saved panels exist; only the form that books an interview lists them.

## Expected result
The candidate is in the **Screened** stage (shortlisted) and is still there after you reload the page. No interview exists yet.

## Next
[Make an offer and hire](talent-offer)
