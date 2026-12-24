---
slug: org-centers
title: Add a centre
module_link: /module/organizational-management
place_link: /module/organizational-management/organization-setup/centers
content_type: task
required_link: /module/organizational-management/organization-setup/centers
summary: Add a centre (a place inside your organisation) with its address and manager, and switch it off when it closes.
status: published
roles: Administrator, HR Manager
flow:
  - Open Centers
  - Add Center
  - Name and address
  - Choose a manager
  - Save the centre
order: 40
verified: 2026-12-24
verified_commit: hp_erp@613bcf42f g2gv0@3376a0d3
---

## Before you start
- You are signed in as an Administrator or an HR Manager.
- The person who will manage the centre exists in the Employee Directory (optional).

## Example values
- **Center Name** (required): `Adajan Annex`
- **Code**: `SRT-ADJ-AX`
- **Address**: `14 Station Road`
- **City**: `Surat`
- **State**: `Gujarat`
- **Pincode**: `395009`

## Steps
1. The sidebar shows only icons at first. Select the building icon (Organizational Management), open **Organization Setup**, then select **Centers**.
2. Select **Add Center**.
3. Type the **Center Name** and, if you want one, a **Code**.
4. Fill in **Address**, **City**, **State** and **Pincode**.
   ![The Add Center window](shots/org-centers/04-form.png)
5. Choose the **Center Manager**, or leave it empty.
6. Select **Add Center** at the bottom of the window to save it.

## Expected result
The centre appears in the **Centers** list. A centre can be switched off later with the power icon at the end of its row (it has no label; its hover title is Deactivate). The row then reads Inactive, and an inactive centre no longer appears in pickers, for example the All centers picker on the dashboard.

## Next
[Create and manage departments](org-departments)
