---
slug: docs-upload-organise
title: Upload a document and keep it in a folder
module_link: /documents
place_link:
content_type: task
required_link:
summary: Make a folder, upload a PDF into it, find it again by a word inside it, star it, and delete it when you no longer need it.
status: published
roles: Everyone
flow:
  - Make a folder
  - Upload a file
  - Check its details
  - Search inside it
  - Star it
  - Delete it
order: 20
verified: 2026-12-24
verified_commit: hp_erp@613bcf42f g2gv0@3376a0d3
---

## Before you start
- You can upload PDF, Word, Excel, image, text and zip files, up to 50 MB each.
- Each file keeps its own name as its title. After the upload the library reads the file: its text can be searched at once, and its type and keywords are filled in a little later, usually within a minute. On a busy system this can take longer: a dash in **Type** does not stop the search from working.
- You need a small PDF that has some readable text in it; any PDF will do. The pictures use a one-page practice note about travel allowance.
- At the end this guide deletes the practice folder and file. A deleted file waits 30 days in the Bin and is then gone for good.

## Example values
- **Folder name**: `Practice policies`
- The PDF to upload: any small PDF with text in it (the pictures use `Travel allowance practice note.pdf`)
- **Search documents**: a word you can read inside your PDF that is not in its file name (the pictures use `quarterly`)

## Steps
1. Open the **Document Library**. It has no icon in the sidebar, so type `/documents` after the address of the site.
   ![The Document Library](shots/docs-upload-organise/01-library.png)
2. Select **New folder**, above the list of files. Type the name in **Folder name** and select **Create**.
   ![The New folder window](shots/docs-upload-organise/02-new-folder.png)
3. Open the new folder: select **Practice policies** under **My Drive** in the list on the left. The path above the files now reads **Home** and then the folder's name, and the folder is empty. In the main area a click on a folder's picture also opens it; a click on its name does nothing, and a double click on the name renames it.
4. Select **Upload**, then select **Upload files** in the **Upload documents** window. Your browser's own window opens: choose the PDF and press Open. The window now says **1 file selected**.
   ![The Upload documents window with the file chosen. An administrator also sees the box Also publish as a Help guide under Type: leave it unticked.](shots/docs-upload-organise/04-upload.png)
5. Leave **Type** empty, because the library works it out, and leave **Also publish as a Help guide** unticked: that box is only for administrators who add Help guides. Select **Upload** in the window. It shows its progress and closes by itself, after up to about 30 seconds (you may close it yourself: the file is already filed). A notice says the document is filed and searchable, and the document is listed in the folder.
   ![The document in the practice folder, with the notice above the list. Its star is the small outline at the top right of the picture.](shots/docs-upload-organise/05-folder.png)
6. Select the document's picture to see its details. A window opens with the tabs **Details**, **Versions**, **Activity** and **Related** (and **Help guide**, for people who may add Help guides). **Details** shows the **Type** (a dash until the library has worked it out), the **Category** (Personal), the **Visibility** (Private until you use **Share**) and the size. **Edit**, **Preview** and **Download** are buttons of this window.
   ![The details window. Type shows a dash until the library has worked it out.](shots/docs-upload-organise/06-details.png)
7. Close the window. In the search box at the top, which reads "Search by title, or a word inside a document…" (**Search documents**), type a word from inside the file, one that is not in its name. The document is listed: the library found it by what is written inside it. A date range, **All departments** and the buttons **Everywhere** and **This folder** appear under the box once you type.
   ![Searching for quarterly, a word that is only inside the file: the document is found, and the date range, All departments, Everywhere and This folder appear under the box.](shots/docs-upload-organise/07-search.png)
8. Clear the search with the x at the right end of the search box. Select the star on the document's picture (**Star**), then select **Starred** in the list on the left. The document is listed there, and still is after you reload the page and select **Starred** again.
9. Select **My Drive**, open the practice folder, right-click the document and select **Delete**, then **Remove it** (the window says an administrator can restore it). Select **Bin** in the list on the left: the Bin lists the newest deletions first, so your document is the top row. It waits there for 30 days and has a **Restore** button.
   ![The Bin: the deleted document with PURGES IN 30D and a Restore button. Your own Bin may list other deleted documents too.](shots/docs-upload-organise/09-bin.png)
10. Select **My Drive**, right-click the practice folder, select **Delete** and confirm with **Remove it**. The window first checks what is inside the folder.

## Expected result
The document is listed in the folder, found by a word inside it, and listed under **Starred**. After step 9 it is in the **Bin**, and after step 10 the practice folder is gone.

## Next
[Add and update a Help guide](docs-add-help-guide)
