/* Admin (HR) in a real browser: the Interviews tab row of Smoke Echo (the panel with a guest), the guest's note, Access details (secrets masked in the log), Add guest. */
const L = require('./ui_lib.cjs')

const mask = (s) => String(s).replace(/IV-[A-Z2-9]{8}/g, 'IV-********').replace(/\b[A-Z2-9]{4}-[A-Z2-9]{4}\b/g, '****-****').replace(/(token|session|id)=[^&\s]+/g, '$1=***')

;(async () => {
  const { browser, page, inflight, log } = await L.open('admin', { width: 1440, height: 900 })
  try {
    await page.goto(L.ORIGIN + '/module/talent-management/recruitment', { waitUntil: 'domcontentloaded', timeout: 90000 })
    await L.settle(page, inflight, 150000)
    await page.getByRole('tab', { name: 'Interviews', exact: true }).click()
    console.log('interviews tab:', await L.settle(page, inflight, 120000))
    const row = page.locator('tr', { hasText: 'Smoke Echo' }).first()
    console.log('row found:', (await row.count()) > 0)
    console.log('row text:', mask((await row.innerText()).replace(/\s+/g, ' ')))
    console.log('row buttons:', (await row.getByRole('button').evaluateAll((els) => els.map((e) => (e.getAttribute('aria-label') || e.innerText || '').trim().replace(/\s+/g, ' ')))).join(' | '))
    await L.shot(page, 'adm-5-interviews')

    // Access details of the guest
    const access = row.getByRole('button', { name: /Access details|Details of/i }).first()
    if ((await access.count()) === 0) {
      console.log('no Access details button in the row; looking for the guest chip as a button...')
      const chip = row.getByRole('button', { name: /Guest Browser/i }).first()
      console.log('guest chip button:', (await chip.count()) > 0)
      if ((await chip.count()) > 0) await chip.click()
    } else {
      await access.click()
    }
    await L.sleep(2500)
    await L.settle(page, inflight, 60000)
    await L.shot(page, 'adm-5-access', false)
    const dialog = page.getByRole('dialog').first()
    console.log('dialog text (masked):')
    console.log(mask(((await dialog.count()) ? await dialog.innerText() : await L.text(page)).split('\n').map((x) => x.trim()).filter(Boolean).slice(0, 40).join('\n')))
  } catch (e) {
    console.log('ERROR', mask(String(e)).slice(0, 600))
    await L.shot(page, 'adm-5-error', true).catch(() => {})
  } finally {
    L.report('admin interviews 2', log)
    await browser.close()
  }
})()
