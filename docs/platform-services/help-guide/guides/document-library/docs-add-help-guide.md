---
slug: docs-add-help-guide
title: Add and update a Help guide
module_link: /documents
place_link:
content_type: task
required_link: /platform-services/help-guide
summary: Publish a PDF as a Help guide from the Document Library, replace it with a new version, and take it off again.
status: published
roles: Administrator
flow:
  - Open the Document Library
  - Upload the PDF
  - Say where it belongs
  - Check it in Help guide
  - Replace with a new version
  - Take it off
order: 10
verified: 2026-12-23
verified_commit: hp_erp@4a65c8c5f g2gv0@a1b92085
---

## Before you start
- You are signed in as an Administrator. Only people who may add, edit and delete Help guides see the Help section in the upload window.
- A guide is a PDF. Its file name, without `.pdf`, becomes its title, so name the file the way you want the title to read.
- A guide you add here is kept for your own organisation only. Other organisations do not see it.
- This guide uses two practice PDFs. Any one-page PDF will do: save one copy as `Demo how-to guide.pdf` and another as `Demo how-to guide v2.pdf`. Steps 9 and 10 take the practice guide off again: skip them for a real guide.

## Example values
- The PDF to upload: `Demo how-to guide.pdf`
- The new version: `Demo how-to guide v2.pdf`
- **Module**: `Organizational Management`
- **Kind of help**: `How to`
- **What can the reader do?**: `Practise adding a Help guide`

## Steps
1. At the top right select the grid icon (**Platform services and AI**), select **Help guide**, then select **Add a guide**. The Document Library opens.
   ![The Help guide screen](shots/docs-add-help-guide/01-help-guide.png)
2. Select **Upload**, then **Upload files**, and choose the PDF in the file window of your computer.
3. Tick **Also publish as a Help guide**.
4. Under **Module** choose the module, under **Kind of help** choose how it helps, and type a line in **What can the reader do?**. Leave **Screen** as it is to place the guide on the whole module, and leave **Publish now** ticked.
   ![The upload window with the Help guide section filled in. When the section opens, Module reads Choose a module, Kind of help already reads How to and Publish now is already ticked.](shots/docs-add-help-guide/04-upload-dialog.png)
5. Select **Upload**. A small window, Reading your document, runs for about half a minute: wait until it closes.
6. Open **Help guide** again as in step 1. In the module list beside the guides (not the menu at the far left) select **Organizational Management**, then select your guide: it opens on the right. If it is not listed yet, wait a few seconds and reload the page: it stays hidden while the library reads the file.
   ![The guide in the Help guide screen. In a narrow window the module list is a drop-down called Module.](shots/docs-add-help-guide/06-central.png)
7. Select **Open in Document Library** at the bottom of the reading pane (it shows once your own guide is open). A preview opens: select **Close**. Then open the folder **Help Guides** (in the folder list on the left, under My Drive) and select the guide's picture, the page icon above its name, to open its details. Clicking the name does nothing.
8. Select the **Versions** tab, select **Upload new version** and choose the new PDF. **Version 2** is now the current one. The title stays the same, whatever the new file is called.
   ![The Versions tab](shots/docs-add-help-guide/08-versions.png)
9. Select the **Help guide** tab, select **Remove from Help guide**, then **Remove**. The document stays in the library.
   ![The Help guide tab](shots/docs-add-help-guide/09-help-tab.png)
10. Close the window, right-click the document, select **Delete** and confirm with **Remove it**. The window uses the wording "personnel record" for every document; the file goes to the **Bin**.

## Expected result
The guide appears under its module in **Help guide**, and a new version replaces the file but keeps the title. After step 9 it is gone from **Help guide** and still in the library; after step 10 it is in the **Bin**.

## Next
[Find help while you work](general-help)
