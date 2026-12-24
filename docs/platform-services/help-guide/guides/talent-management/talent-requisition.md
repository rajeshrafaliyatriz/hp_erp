---
slug: talent-requisition
title: Raise a job requisition and post the job
module_link: /module/talent-management
place_link: /module/talent-management/recruitment
content_type: task
required_link: /module/talent-management/recruitment
summary: Open a job posting for a role in a department, publish it, and find it in the Requisitions and Job Openings lists.
status: published
roles: Administrator, HR Manager, Recruiter
flow:
  - Open Recruitment
  - New Job Opening
  - Department and Job Title
  - Hiring details
  - Create Job Posting
  - Check the lists
verified: 2026-12-24
verified_commit: hp_erp@613bcf42f g2gv0@3376a0d3
---

## Before you start
- You are signed in as an Administrator, an HR Manager or a Recruiter, and Talent Management is switched on for your organisation on the Modules screen.
- The department exists, and the job title exists as a job role in Capability Intelligence under Roles, Tasks & Skills. The **Job Title** list shows only the roles of the department you picked, so it stays empty until the role exists.
- In this product a requisition and a job opening are one record: **New Job Opening** raises the requisition and posts the job in one go.

## Example values
- **Department**: `Sales`
- **Job Title** (required): `Customer Support Executive`
- **Employment Type**: `Full-Time`
- **Work Mode**: `On-site`
- **Priority Level**: `High`
- **Number of Positions**: `2`
- **Publication status**: `Active`

## Steps
1. At first the sidebar may show only icons. Click the **Talent Management** icon (a group of people), then select **Recruitment** in the list that opens.
   ![Recruitment with its tabs](shots/talent-requisition/01-recruitment.png)
2. Select **Create New**, then choose **New Job Opening**. A panel titled **Create New Job Posting** opens on the right.
3. Open the **Department** list and choose `Sales`. If the list shows `Sales` twice (two departments can have the same name), either one works.
4. Open the **Job Title** list and choose `Customer Support Executive`.
5. Choose `Full-Time` in **Employment Type**, `On-site` in **Work Mode** and `High` in **Priority Level**.
6. In **Number of Positions**, select the 1 that is already there and type `2`.
   ![The Create New Job Posting panel](shots/talent-requisition/06-form.png)
   > Leave every other box as it is. They are optional: only **Job Title** is required.
7. Look at **Publication status**. It already says **Active**, so the job opens for applications as soon as you save. Choose **Inactive** instead to keep it unpublished.
8. Scroll down to the bottom of the panel: below the boxes in the picture there are more optional ones (Required Skills, Certifications, Job Description, Benefits), and a line "Loading skills…" may show for a moment. Select **Create Job Posting**. The panel closes and no notice appears.
9. Open the **Requisitions** tab. If earlier practice postings with the same title are listed, the new one is the row with the highest Requisition ID, at the bottom of the list. It shows the title, department, `0/2` under Headcount, status `Open` and priority `High`.
   ![The new requisition](shots/talent-requisition/09-requisitions.png)
10. Open the **Job Openings** tab. The same posting is listed there, status `Open`.
   ![The new job opening](shots/talent-requisition/10-job-openings.png)

## Expected result
**Customer Support Executive** is listed under **Requisitions** and under **Job Openings**, and it is still there after you reload the page. Work Mode is saved with the posting, but neither list nor the details panel shows it afterwards.

## Next
[Record and shortlist candidates](talent-candidates)
