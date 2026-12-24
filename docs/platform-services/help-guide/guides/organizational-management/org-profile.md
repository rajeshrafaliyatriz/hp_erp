---
slug: org-profile
title: Update the organisation profile
module_link: /module/organizational-management
place_link: /module/organizational-management/organization-setup/organization-profile
content_type: task
required_link: /module/organizational-management/organization-setup/organization-profile
summary: Fill in your company name, registration number, industry, contact details and address, and know what the screen does not keep.
status: published
roles: Administrator, HR Manager
flow:
  - Open Organization Profile
  - Select Edit Information
  - Fill in company details
  - Add contact and address
  - Save and publish
  - Check the profile
order: 20
verified: 2026-12-21
verified_commit: hp_erp@c82cbad44 g2gv0@bd2d9c8c
---

## Before you start
- You are signed in as an Administrator or an HR Manager. Other roles can read the profile but cannot change it.
- Have the legal name, registration number, email, phone and address of the organisation to hand.
- Some boxes already hold values from when the organisation was created. In each box you change, select the old text and type over it.

## Example values
- **Company Name** (required): `Brightwave Services Pvt Ltd`
- **Registration Number**: `U74999GJ2020PTC000001`
- **Industry**: `Information Technology`
- **Organization Type**: `Private Limited`
- **Email Address**: `hello@brightwave.example`
- **Phone Number**: `9800000000`
- **Address Line 1**: `12 Ashram Road`
- **Address Line 2**: `Near Law Garden`
- **City**: `Ahmedabad`
- **State**: `Gujarat`
- **Postal Code**: `380009`
- **Country**: `India`

## Steps
1. The sidebar shows only icons at first. Select the building icon (Organizational Management), open **Organization Setup**, then select **Organization Profile**.
2. Select **Edit Information**.
3. Under **Company Details**, type the legal name in **Company Name**. The box may already hold a name: select it and type over it.
   > **Company Code** and **Company Description** carry a required star, but the screen saves without them, so leave them empty. It does not keep **Company Description** at all, and it keeps **Company Code** only when **Registration Number** is empty, in the same place as the registration number.
4. Pick the **Industry** and the **Organization Type** from the lists, and type the **Registration Number** if you have one.
   ![Company Details while editing](shots/org-profile/04-company-details.png)
5. Under **Contact Information**, fill in **Email Address** and **Phone Number**. The phone box may already hold "+91": delete the old text first and type only the number. The screen adds the +91 itself.
6. Under **Registered Address**, fill in all six boxes: **Address Line 1**, **Address Line 2**, **City**, **State**, **Postal Code** and **Country**. Replace any old text.
   > The address is stored as one line. If **Address Line 2** is empty, the next time you open Edit Information every part after it appears one box too early (the city in Address Line 2, the state in City, and so on), and saving again would store that wrong order.
   ![Registered Address filled in](shots/org-profile/06-address.png)
7. Select **Save & Publish**.
   > **Save Draft** sits beside it, but it saves the same way: both buttons store the profile straight away.
8. Look at the page again: the values you typed are shown under **Company Details**, **Contact Information** (the phone number as +91 9800000000) and **Registered Address**.
   ![The saved Company Details](shots/org-profile/08-saved-details.png)

## Expected result
The page shows the notice "Organization profile updated successfully." and your new details. The page does not show Company Code or Company Description, and after a reload **Edit Information** shows the registration number in the Company Code box and an empty Company Description. There is no undo: to change a value, select **Edit Information** again.

## Next
[Create and manage departments](org-departments)
