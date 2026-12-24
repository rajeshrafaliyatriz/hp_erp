/* Walkthrough for guides/document-library/docs-add-help-guide.md (Track E3). Runs as the demo administrator of G2G Demo Branch 1 (tenant 19), which is NOT the master organisation,
 * so the guide it adds is a tenant-scope guide. It uploads a practice PDF as a Help guide, checks it in Help guide, replaces it with version 2, removes it from Help guide, and deletes the
 * document (to the Bin). The practice PDFs live outside the repository (D:/dev/hg-scratch/e3_/). A cleanup deletes the document if a step failed half way. */
const { tile, clickTile } = require('./e3-common.cjs')
const PDF1 = 'D:/dev/hg-scratch/e3_/Demo how-to guide.pdf'
const PDF2 = 'D:/dev/hg-scratch/e3_/Demo how-to guide v2.pdf'
const TITLE = 'Demo how-to guide'
const SUMMARY = 'Practise adding a Help guide'

module.exports = {
  slug: 'docs-add-help-guide',
  who: 'demo19_admin',
  viewport: { width: 1440, height: 1100 },
  async run(w) {
    const page = w.page
    const dialog = () => page.getByRole('dialog').first()

    const openHelpGuide = async () => {
      w.log('click', 'Platform services and AI')
      await page.getByRole('button', { name: /Platform services and AI/i }).first().click()
      await page.getByText('Roles and permissions', { exact: true }).first().waitFor({ state: 'visible', timeout: 30000 })
      await w.snap()
      w.log('click', 'Help guide')
      const tile = page.getByRole('link', { name: /^Help guide$/ }).or(page.getByRole('button', { name: /^Help guide$/ })).or(page.getByRole('menuitem', { name: /^Help guide$/ }))
      await tile.last().click()
      await page.getByLabel('Search guides').first().waitFor({ state: 'visible', timeout: 150000 })
    }
    // Delete the practice document from a folder listing: right-click, Delete, Remove it.
    const deleteTile = async () => {
      await tile(page, TITLE).waitFor({ state: 'visible', timeout: 60000 })
      await tile(page, TITLE).click({ button: 'right' })
      const del = page.getByRole('menuitem', { name: /^Delete$/ })
      await del.waitFor({ state: 'visible', timeout: 15000 })
      await w.snap()
      w.log('click', 'Delete')
      await del.click({ timeout: 15000 })
      await page.getByRole('button', { name: /^Remove it$/ }).waitFor({ state: 'visible', timeout: 15000 })
      await w.snap()
      await w.click('Remove it')
      await w.settleNow()
    }

    // If a step failed half way, do not leave the practice document behind.
    w.onCleanup(async () => {
      await w.open('/documents')
      await page.getByRole('button', { name: /^Upload$/ }).first().waitFor({ state: 'visible', timeout: 120000 })
      await page.getByRole('button', { name: /^Help Guides$/ }).first().click().catch(() => {})
      await w.settleNow()
      for (let i = 0; i < 4 && (await tile(page, TITLE).count()); i++) {
        // take it off the Help guide first, then delete the document
        await clickTile(page, TITLE)
        await dialog().getByRole('button', { name: /^Help guide$/ }).click()
        await page.waitForTimeout(1500)
        while (await dialog().getByRole('button', { name: /Remove from Help guide/ }).count()) {
          await dialog().getByRole('button', { name: /Remove from Help guide/ }).first().click()
          await dialog().getByRole('button', { name: /^Remove$/ }).click()
          await page.waitForTimeout(2500)
        }
        await page.keyboard.press('Escape')
        await page.waitForTimeout(800)
        await deleteTile()
      }
    })

    await w.step(1, 'open Help guide from the grid icon, then Add a guide', async () => {
      await w.open('/dashboard')
      await openHelpGuide()
      await w.settleNow()
      await w.snap()
      await w.shotTop('help-guide', 330)
      await w.click('Add a guide')
      await page.getByRole('button', { name: /^Upload$/ }).first().waitFor({ state: 'visible', timeout: 150000 })
      await w.settleNow()
    })

    await w.step(2, 'select Upload, Upload files and choose the PDF', async () => {
      await w.click('Upload')
      await dialog().getByRole('button', { name: /Upload files/i }).waitFor({ state: 'visible', timeout: 30000 })
      w.log('click', 'Upload files')
      await page.getByLabel('Choose files to upload').setInputFiles(PDF1)
      await dialog().getByText('Also publish as a Help guide').waitFor({ state: 'visible', timeout: 60000 })
    })

    await w.step(3, 'tick Also publish as a Help guide', async () => {
      await w.click('Also publish as a Help guide', { within: dialog() })
      await dialog().getByLabel('Module', { exact: true }).waitFor({ state: 'visible', timeout: 30000 })
    })

    await w.step(4, 'fill Module, Kind of help and What can the reader do?', async () => {
      const opts = await dialog().getByLabel('Module', { exact: true }).locator('option').allInnerTexts()
      w.notes.push('Module options: ' + opts.join(' | '))
      const kinds = await dialog().getByLabel('Kind of help').locator('option').allInnerTexts()
      w.notes.push('Kind of help options: ' + kinds.join(' | '))
      w.notes.push('Kind of help at the start: ' + (await dialog().getByLabel('Kind of help').inputValue()))
      const screens0 = await dialog().getByLabel(/^Screen/).locator('option').allInnerTexts()
      w.notes.push('Screen options before a module is chosen: ' + screens0.join(' | '))
      w.log('choose', 'Module', { option: 'Organizational Management' })
      await dialog().getByLabel('Module', { exact: true }).selectOption({ label: 'Organizational Management' })
      w.log('choose', 'Kind of help', { option: 'How to' })
      await dialog().getByLabel('Kind of help').selectOption({ label: 'How to' })
      await w.fill('What can the reader do?', SUMMARY, { within: dialog() })
      w.notes.push('Publish now ticked at start: ' + (await dialog().getByLabel(/Publish now/).isChecked()))
      await w.shotDialog('upload-dialog')
    })

    await w.step(5, 'select Upload', async () => {
      await dialog().getByRole('button', { name: /^Upload$/ }).click()
      await dialog().waitFor({ state: 'hidden', timeout: 120000 }).catch(() => {})
      await w.settleNow()
    })

    await w.step(6, 'open Help guide again and pick the module', async () => {
      await w.open('/dashboard')
      await openHelpGuide()
      // the guide is hidden for a few seconds while the document pipeline finishes
      await page.getByLabel('Modules and guide activity').getByRole('button', { name: /Organizational Management/ }).first().click()
      let found = false
      for (let i = 0; i < 12 && !found; i++) {
        found = (await page.getByRole('button', { name: new RegExp(TITLE) }).count()) > 0
        if (!found) { await page.waitForTimeout(5000); await page.reload({ waitUntil: 'domcontentloaded' }); await w.settleNow() }
      }
      w.notes.push('guide listed after upload: ' + found)
      await page.getByRole('button', { name: new RegExp(TITLE) }).first().click()
      await page.getByText('Was this useful?').first().waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      await w.shotMain('central')
    })

    await w.step(7, 'Open in Document Library, close the preview, open the guide', async () => {
      await w.click('Open in Document Library')
      await dialog().getByRole('button', { name: /^Close$/ }).first().waitFor({ state: 'visible', timeout: 150000 })
      await w.settleNow()
      await w.snap()
      w.notes.push('preview window text: ' + (await dialog().innerText()).replace(/\s+/g, ' ').slice(0, 200))
      await w.click('Close', { within: dialog() })
      await dialog().waitFor({ state: 'hidden', timeout: 15000 }).catch(() => {})
      w.log('click', 'Help Guides')
      await page.getByRole('button', { name: /^Help Guides$/ }).first().click()
      await w.settleNow()
      w.log('click', TITLE)
      await clickTile(page, TITLE)
      await dialog().getByRole('button', { name: /^Versions$/ }).waitFor({ state: 'visible', timeout: 60000 })
      await w.settleNow()
      w.notes.push('detail window buttons: ' + (await dialog().getByRole('button').allInnerTexts()).join(' | '))
    })

    await w.step(8, 'Versions, Upload new version', async () => {
      await w.click('Versions', { within: dialog() })
      await dialog().getByRole('button', { name: /Upload new version/ }).waitFor({ state: 'visible', timeout: 30000 })
      w.log('click', 'Upload new version')
      await dialog().getByLabel('Choose a new version to upload').setInputFiles(PDF2)
      await dialog().getByText(/Version 2/).first().waitFor({ state: 'visible', timeout: 120000 })
      await w.settleNow()
      await w.shotDialog('versions')
      w.notes.push('versions text: ' + (await dialog().innerText()).replace(/\s+/g, ' ').slice(0, 500))
    })

    await w.step(9, 'Help guide tab, Remove from Help guide, Remove', async () => {
      await w.click('Help guide', { within: dialog() })
      await dialog().getByRole('button', { name: /Remove from Help guide/ }).waitFor({ state: 'visible', timeout: 30000 })
      await w.shotDialog('help-tab')
      await w.snap()
      w.notes.push('help tab text: ' + (await dialog().innerText()).replace(/\s+/g, ' ').slice(0, 500))
      await w.click('Remove from Help guide', { within: dialog() })
      await dialog().getByRole('button', { name: /^Remove$/ }).waitFor({ state: 'visible', timeout: 15000 })
      await w.snap()
      await w.click('Remove', { within: dialog() })
      await dialog().getByText(/Removed from the Help guide/).first().waitFor({ state: 'visible', timeout: 60000 })
    })

    await w.step(10, 'close the window, right-click the document, Delete, Remove it', async () => {
      await w.press('Escape')
      await dialog().waitFor({ state: 'hidden', timeout: 15000 }).catch(() => {})
      await deleteTile()
      await page.waitForTimeout(1500)
      w.notes.push('tile still there after delete: ' + ((await tile(page, TITLE).count()) > 0))
    })
  },
}
