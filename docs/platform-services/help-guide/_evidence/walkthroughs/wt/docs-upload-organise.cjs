/* Walkthrough for guides/document-library/docs-upload-organise.md (Track E3; rewritten by Track E4 on 23 Dec 2026). Runs as the demo administrator of G2G Demo Branch 1 (tenant 19).
 * Makes a folder, opens it from the list on the left, uploads a practice PDF into it (outside the repository), looks at its details, finds it by a word inside it, stars it (and checks Starred after a
 * reload), then deletes the document and the folder. The cleanup deletes whatever of this is left if a step failed. The document goes to the Bin (the product keeps deleted documents there for 30 days;
 * there is no way to purge it from the screen). The upload runs the product's own document pipeline once (its classifier is AI with a rule-based fallback). */
const { tile, clickTile } = require('./e3-common.cjs')
const FILE = 'D:/dev/hg-scratch/e3_/Travel allowance practice note.pdf'
const TITLE = 'Travel allowance practice note'
const FOLDER = 'Practice policies'

module.exports = {
  slug: 'docs-upload-organise',
  who: 'demo19_admin',
  viewport: { width: 1440, height: 1100 },
  async run(w) {
    const page = w.page
    const dialog = () => page.getByRole('dialog').first()
    const treeFolder = () => page.getByRole('button', { name: FOLDER, exact: true }).first()

    const deleteDoc = async () => {
      await tile(page, TITLE).click({ button: 'right' })
      await page.getByRole('menuitem', { name: /^Delete$/ }).click()
      await page.getByRole('button', { name: /^Remove it$/ }).click()
      await w.settleNow()
    }
    const deleteFolder = async () => {
      await tile(page, FOLDER).click({ button: 'right' })
      await page.getByRole('menuitem', { name: /^Delete$/ }).click()
      await page.getByRole('button', { name: /^Remove it$/ }).waitFor({ state: 'visible', timeout: 15000 })
      await w.snap()
      w.notes.push('folder delete confirmation: ' + (await page.getByRole('dialog').or(page.getByRole('alertdialog')).first().innerText().catch(() => '(no dialog text)')).replace(/\s+/g, ' ').slice(0, 400))
      await page.getByRole('button', { name: /^Remove it$/ }).click()
      await w.settleNow()
    }

    w.onCleanup(async () => {
      await w.open('/documents')
      await page.getByRole('button', { name: /^Upload$/ }).first().waitFor({ state: 'visible', timeout: 120000 })
      if (await tile(page, FOLDER).count()) {
        await clickTile(page, FOLDER)
        await w.settleNow()
        if (await tile(page, TITLE).count()) await deleteDoc().catch(() => {})
        await page.getByRole('button', { name: /^My Drive$/ }).first().click().catch(() => {})
        await w.settleNow()
        if (await tile(page, FOLDER).count()) await deleteFolder().catch(() => {})
      }
    })

    await w.step(1, 'open the Document Library', async () => {
      await w.open('/documents')
      await page.getByRole('button', { name: /^Upload$/ }).first().waitFor({ state: 'visible', timeout: 420000 })
      await w.settleNow()
      await w.shotMain('library')
    })

    await w.step(2, 'New folder, Folder name, Create', async () => {
      await w.click('New folder')
      await dialog().waitFor({ state: 'visible' })
      await w.fill('Folder name', FOLDER, { within: dialog() })
      await w.snap()
      w.notes.push('New folder window: ' + (await dialog().innerText()).replace(/\s+/g, ' '))
      await w.shotDialog('new-folder')
      await w.click('Create', { within: dialog() })
      await tile(page, FOLDER).waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
    })

    await w.step(3, 'open the new folder from the list on the left', async () => {
      await treeFolder().waitFor({ state: 'visible', timeout: 60000 })
      w.log('click', FOLDER)
      await treeFolder().click()
      await page.getByRole('navigation', { name: 'Folder path' }).getByRole('button', { name: FOLDER, exact: true }).waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      w.notes.push('folder path after opening the folder: ' + (await page.getByRole('navigation', { name: 'Folder path' }).innerText()).replace(/\s+/g, ' '))
      w.notes.push('main after opening the folder: ' + (await page.locator('main').innerText()).replace(/\s+/g, ' ').slice(0, 400))
    })

    await w.step(4, 'Upload, Upload files, choose the PDF', async () => {
      await w.click('Upload')
      await dialog().getByRole('button', { name: /Upload files/i }).waitFor({ state: 'visible', timeout: 30000 })
      await w.snap()
      w.log('click', 'Upload files')
      await page.getByLabel('Choose files to upload').setInputFiles(FILE)
      await dialog().getByText(/1 file selected/i).first().waitFor({ state: 'visible', timeout: 30000 })
      await w.snap()
      w.notes.push('Upload window after choosing the file: ' + (await dialog().innerText()).replace(/\s+/g, ' ').slice(0, 600))
      await w.shotDialog('upload')
    })

    await w.step(5, 'leave Type empty, Upload', async () => {
      w.log('click', 'Upload')
      await dialog().getByRole('button', { name: /^Upload$/ }).click()
      await tile(page, TITLE).waitFor({ state: 'visible', timeout: 180000 })
      await dialog().waitFor({ state: 'hidden', timeout: 180000 }).catch(() => w.notes.push('the upload window did not close by itself within 180 s'))
      const notice = await page.getByText(/filed, read, and classified|filed and searchable|snag/).first().innerText().catch(() => '(no notice seen)')
      w.notes.push('notice after the upload: ' + notice.replace(/\s+/g, ' '))
      await page.waitForTimeout(4000) // the library finishes reading the file
      await w.settleNow()
      await w.shotMain('folder')
    })

    await w.step(6, 'select the document to see its details', async () => {
      w.log('click', TITLE)
      await clickTile(page, TITLE)
      await dialog().getByRole('button', { name: /^Details$/ }).waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      w.notes.push('details text: ' + (await dialog().innerText()).replace(/\s+/g, ' ').slice(0, 800))
      w.notes.push('details tabs: ' + (await dialog().getByRole('tab').allInnerTexts().catch(() => [])).join(' | ') + ' / buttons: ' + (await dialog().getByRole('button').allInnerTexts().catch(() => [])).map((t) => t.trim()).filter(Boolean).join(' | '))
      await w.shotDialog('details')
    })

    await w.step(7, 'close the window and search for a word inside the file', async () => {
      await w.press('Escape')
      await dialog().waitFor({ state: 'hidden', timeout: 15000 }).catch(() => {})
      await w.fill('Search documents', 'quarterly') // a word inside the file that is NOT in its title
      await page.waitForTimeout(3500)
      await w.settleNow()
      w.notes.push('search "quarterly" (a word only inside the file) shows the document: ' + ((await page.getByText(TITLE).count()) > 0))
      await w.shotMain('search')
    })

    await w.step(8, 'clear the search, star the document and open Starred', async () => {
      await w.fill('Search documents', '')
      await page.waitForTimeout(1500)
      await w.settleNow()
      await page.getByRole('button', { name: /^Star$/ }).first().click()
      await page.waitForTimeout(1500)
      await w.click('Starred')
      await w.settleNow()
      w.notes.push('Starred shows the document: ' + ((await page.getByText(TITLE).count()) > 0))
      await w.shotMain('starred')
      // after a reload (the star is kept on the server, the place is not kept in the address)
      await page.reload({ waitUntil: 'domcontentloaded', timeout: 420000 })
      await page.getByRole('button', { name: /^Starred$/ }).first().waitFor({ state: 'visible', timeout: 420000 })
      await w.settleNow()
      await page.getByRole('button', { name: /^Starred$/ }).first().click()
      await w.settleNow()
      w.notes.push('VERIFIED after a reload, Starred shows the document: ' + ((await page.getByText(TITLE).count()) > 0))
    })

    await w.step(9, 'delete the document, then open the Bin', async () => {
      await w.click('My Drive')
      await w.settleNow()
      await treeFolder().click()
      await w.settleNow()
      await tile(page, TITLE).waitFor({ state: 'visible', timeout: 60000 })
      await tile(page, TITLE).click({ button: 'right' })
      await page.getByRole('menuitem', { name: /^Delete$/ }).waitFor({ state: 'visible', timeout: 15000 })
      w.notes.push('context menu: ' + (await page.getByRole('menu').innerText()).replace(/\s+/g, ' '))
      await w.shot('menu', '[role=menu]', { pad: 6 })
      await w.snap()
      w.log('click', 'Delete')
      await page.getByRole('menuitem', { name: /^Delete$/ }).click()
      await page.getByRole('button', { name: /^Remove it$/ }).waitFor({ state: 'visible', timeout: 15000 })
      await w.snap()
      w.notes.push('document delete confirmation: ' + (await page.getByRole('dialog').or(page.getByRole('alertdialog')).first().innerText().catch(() => '(no dialog text)')).replace(/\s+/g, ' ').slice(0, 300))
      await w.click('Remove it')
      await w.settleNow()
      await w.click('Bin')
      await w.settleNow()
      await page.waitForTimeout(1200)
      w.notes.push('Bin shows the document: ' + ((await page.getByText(TITLE).count()) > 0))
      w.notes.push('Bin text: ' + (await page.locator('main').innerText()).replace(/\s+/g, ' ').slice(0, 400))
      await w.shotMain('bin')
    })

    await w.step(10, 'delete the folder', async () => {
      await w.click('My Drive')
      await w.settleNow()
      await deleteFolder()
      await page.waitForTimeout(1500)
      w.notes.push('folder still listed: ' + ((await tile(page, FOLDER).count()) > 0))
    })
  },
}
