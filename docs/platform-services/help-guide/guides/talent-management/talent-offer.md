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
verified: 2026-12-24
verified_commit: hp_erp@613bcf42f g2gv0@3376a0d3
---

## Before you start
- You are signed in as an Administrator, an HR Manager or a Recruiter.
- The candidate has applied, is not rejected and has not accepted an offer before: a candidate who accepted is already an employee, and a second offer for that person is refused. To practise, add a new candidate first with **Create New**, then **Candidate Apply**, as in steps 3 to 6 of [Record and shortlist candidates](talent-candidates). Use a name that is not in the list yet: names left over from earlier practice have usually accepted an offer already. The form asks for the Job Opening, First Name, Last Name, Email, Mobile, Preferred Location, Employment Type, Experience, Education, Expected salary, Skills and a Resume (any small PDF file); the Job Opening list may show the same title several times, then take the first.
- Creating an offer can send it: when your organisation's outgoing e-mail is switched on and no approval chain is set up, **Create offer** e-mails the offer letter and an accept link to the candidate at once. It also makes an offer-letter PDF and files it in the organisation's external file storage. In the demonstration organisation outgoing e-mail is off, so the offer only stays **Draft**. To check yours, type `/settings` after the address of the site and select "Email, SMS & WhatsApp": when sending is off the page says "Sending is switched off for this organisation."
- **Accept offer** records that the candidate said yes. Use it only when you really have the answer: it creates the employee record and this screen has no button to undo it. A candidate who has accepted is an employee, so a second offer for the same candidate is refused.

## Example values
- **Candidate** (required): `your new candidate, a person who has not accepted an offer yet (the pictures use Nila Sample, who is used up by now)`
- **Job** (required): `Customer Support Executive`
- **Salary / CTC (₹ per year)** (required): `600000`
- **Joining date** (required): `any day from today on`

## Steps
1. The sidebar shows only icons at first. Click the **Talent Management** icon (two people), then select **Recruitment** in the list that opens.
2. Select **Create New**, then choose **Create Offer**. A panel opens on the right.
3. Choose the **Candidate** and the **Job** the candidate applied for. If the same title is listed more than once with nothing to tell the entries apart, take the first one; if the panel answers that the application does not belong to this job posting, choose another one.
4. Type the **Salary / CTC (₹ per year)** and pick the **Joining date**.
   ![The Create offer panel](shots/talent-offer/04-offer-form.png)
   > Leave the other boxes as they are. They are optional.
5. Select **Create offer**. If the panel stays open and you see no red line, scroll down inside it: when the product refuses an offer ("does not belong to this job posting", "This candidate already accepted an offer and is an employee.") it shows a red line under **Offer notes**, below the part you can see at first. There is no pop-up.
6. Open the **Offers** tab. The new offer is listed with the status **Draft**.
   ![The new offer](shots/talent-offer/06-offers.png)
7. Open the menu at the end of the candidate's row, choose **Accept offer**, then confirm with **Accept offer** in the box that asks "Accept this offer?". A second window opens: **Offer accepted: hand over the sign-in link**. It shows a link with which the new employee sets a password (it works for 24 hours). Select **Close**; the page is blocked until you do. Give the link to the person yourself, because no e-mail went out. In an organisation where outgoing e-mail is on, the window is called "Offer accepted" and says the person was e-mailed an invitation.
8. Reload the page. It returns to the **Candidates** tab, so open **Offers** again. The status reads **Accepted**, and the row menu now offers **Start onboarding**.
   ![The row menu of an accepted offer](shots/talent-offer/08-accepted-menu.png)

## Expected result
The offer shows as **Accepted** after you reload the page, and the candidate now exists as an employee: you find the new person in Organizational Management > User Management > Employee Directory, so nothing has to be typed again there.

## Next
[Onboard a new joiner](talent-onboarding)
