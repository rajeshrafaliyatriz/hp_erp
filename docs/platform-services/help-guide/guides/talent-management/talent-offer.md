---
slug: talent-offer
title: Make an offer and hire
module_link: /module/talent-management
place_link: /module/talent-management/recruitment
content_type: task
required_link: /module/talent-management/recruitment
summary: Create an offer for a candidate, record that the candidate accepted, and turn the candidate into an employee record.
status: published
roles: Administrator, HR Manager, Recruiter
flow:
  - Open Recruitment
  - Create Offer
  - Salary and joining date
  - Check Offers
  - Accept offer
  - Start onboarding
verified: 2026-12-23
verified_commit: hp_erp@233a2ce85 g2gv0@30ad51f2
---

## Before you start
- You are signed in as an Administrator, an HR Manager or a Recruiter.
- The candidate has applied and is not rejected (see the guide on reviewing candidates).
- Creating an offer can send it: when your organisation's outgoing e-mail is switched on and no approval chain is set up, **Create offer** e-mails the offer letter and an accept link to the candidate at once. In the demonstration organisation outgoing e-mail is off, so the offer only stays **Draft**.
- **Accept offer** records that the candidate said yes. Use it only when you really have the answer: it creates the employee record and this screen has no button to undo it. A candidate who has accepted is an employee, so a second offer for the same candidate is refused.

## Example values
- **Candidate** (required): `Kavya Sample`
- **Job** (required): `Customer Support Executive`
- **Salary / CTC (₹ per year)** (required): `600000`
- **Joining date** (required): `any day from today on`

## Steps
1. The sidebar shows only icons at first. Click the **Talent Management** icon (two people), then select **Recruitment** in the list that opens.
2. Select **Create New**, then choose **Create Offer**. A panel opens on the right.
3. Choose the **Candidate** and the **Job** the candidate applied for. If the same title is listed more than once and the panel answers that the application does not belong to this job posting, choose another one.
4. Type the **Salary / CTC (₹ per year)** and pick the **Joining date**.
   ![The Create offer panel](shots/talent-offer/04-offer-form.png)
   > Leave the other boxes as they are. They are optional.
5. Select **Create offer**.
6. Open the **Offers** tab. The new offer is listed with the status **Draft**.
   ![The new offer](shots/talent-offer/06-offers.png)
7. Open the menu at the end of the candidate's row, choose **Accept offer**, then confirm with **Accept offer** in the box that asks "Accept this offer?".
8. Look at the **Offers** list again: the status reads **Accepted**, and the row menu now offers **Start onboarding**.
   ![The row menu of an accepted offer](shots/talent-offer/08-accepted-menu.png)

## Expected result
The offer shows as **Accepted** after you reload the page, and the candidate now exists as an employee, so nothing has to be typed again in the Employee Directory.

## Next
[Onboard a new joiner](talent-onboarding)
